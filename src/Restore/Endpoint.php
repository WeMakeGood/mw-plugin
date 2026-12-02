<?php
/**
 * restore.php's work: a restore's signed requests (restore.create, restore.get, restore.apply, from Backups), and its
 * pushes, answered whether or not WordPress can start.
 *
 *   POST {plugin}/restore.php
 *     X-MW-Key, X-MW-Signature and a signed request's JSON body (as the signed route takes it), or
 *     X-MW-Token and a push (a body beginning "MWSTREAM 1", its first frame naming the restore: Stream\Push)
 *
 * Protected as the signed route and stream.php are: a request without well-formed headers, or larger than either takes,
 * is refused before anything of WordPress is touched. A signed request then passes every check the signed route makes
 * (Request\Envelope: the key held here and allowed the operation, the signature over the raw body, the site's own ID,
 * the time, the one-use value, the site not moved, the arguments' contract), with the keys, the link and the one-use
 * values read and written on the plugin's own connection; only Backups' keys can ever be allowed these operations
 * (Ops). A push needs the restore's own token (only its SHA-256 is kept), and is taken only while the restore is created.
 *
 * WordPress is loaded only as far as its database layer (SHORTINIT: no plugin, no theme), with MW_PLUGIN_STREAM
 * defined so a restore's own maintenance lets it through. When that fails (a broken WordPress file: an error thrown, a
 * fatal error, or WordPress ending the request while it loads), whatever it printed is dropped and the request is
 * answered with nothing of WordPress loaded (Env::bare). Either way the answer is the same.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Keys;
use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Request\Envelope;
use ManagedWord\Plugin\Stream\Push;
use ManagedWord\Plugin\Stream\Stream;
use ManagedWord\Plugin\Update\Maintenance;

final class Endpoint {

	private string $body = '';
	private bool $push   = false;
	private bool $loading = false;
	private bool $served  = false;

	/** @param string $dir The plugin's folder. */
	public function __construct( private string $dir ) {}

	/**
	 * Takes the request: true when it may go on; otherwise it has been answered (refused) before anything of WordPress
	 * was touched.
	 */
	public function admit(): bool {
		$post       = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ); // phpcs:ignore WordPress.Security
		$this->body = $post ? (string) file_get_contents( 'php://input' ) : '';
		$this->push = Push::is_push( $this->body );
		if ( ! $post ) {
			$this->refuse( 400, 'malformed', 'POST only.' );
			return false;
		}
		if ( $this->push ) {
			if ( ! preg_match( Stream::TOKEN_RE, (string) ( $_SERVER['HTTP_X_MW_TOKEN'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security
				$this->refuse( 403, 'bad_token', 'No restore has this token.' );
				return false;
			}
			if ( strlen( $this->body ) > Push::limit() + Push::OVERHEAD ) {
				$this->refuse( 413, 'too_large', 'The push is larger than this site takes (restore.create says push_max).' );
				return false;
			}
			return true;
		}
		if ( ! preg_match( '/^key_[0-7][0-9A-HJKMNP-TV-Z]{25}$/', (string) ( $_SERVER['HTTP_X_MW_KEY'] ?? '' ) ) || '' === (string) ( $_SERVER['HTTP_X_MW_SIGNATURE'] ?? '' ) ) { // phpcs:ignore WordPress.Security
			$this->refuse( 403, 'unknown_key', 'No key named in X-MW-Key is held here.' );
			return false;
		}
		if ( strlen( $this->body ) > Envelope::MAX_BODY ) {
			$this->refuse( 400, 'too_large', 'The request is larger than ' . Envelope::MAX_BODY . ' bytes.' );
			return false;
		}
		return true;
	}

	/**
	 * Around WordPress's loader: output held from the start (what WordPress prints is dropped), and, should the request
	 * end while it loads (a fatal error, or WordPress ending it), answered then with nothing of WordPress.
	 */
	public function loading( bool $now, string $abspath = '' ): void {
		$this->loading = $now;
		if ( $now ) {
			ob_start();
			register_shutdown_function( function () use ( $abspath ): void {
				if ( $this->loading && ! $this->served ) {
					$this->loading = false;
					while ( ob_get_level() ) {
						ob_end_clean();
					}
					$this->serve( $abspath, true );
				}
			} );
			return;
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
	}

	/** Answers the request: with WordPress's database layer when it loaded, else with nothing of WordPress ($bare). */
	public function serve( string $abspath, bool $bare ): void {
		$this->served = true;
		Out::quietly( function () use ( $abspath, $bare ): void {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			try {
				$env = $bare ? Env::bare( $abspath ) : Env::wordpress();
			} catch ( \Throwable $e ) {
				$this->unavailable( '' ); // nothing about the site said before a signature is checked, and none can be
				return;
			}
			try {
				if ( ! function_exists( 'rest_get_url_prefix' ) ) {
					$path = rtrim( (string) parse_url( $env->home() . '/', PHP_URL_PATH ), '/' );
					Maintenance::place( $path . '/wp-json', basename( $env->plugin ) . '/managedword.php' );
				}
				$this->push ? self::push( $env, $this->body, (string) ( $_SERVER['HTTP_X_MW_TOKEN'] ?? '' ), Push::http() ) : $this->request( $env ); // phpcs:ignore WordPress.Security
			} finally {
				$env->close();
			}
		} );
	}

	/* ------------------------------------------------------------------------------------------ answers */

	/** Answered as unavailable (it may pass): nothing could be done here; $why only to whom it may be said. */
	public function unavailable( string $why ): void {
		$this->refuse( 503, 'unavailable', $why );
	}

	/** How far WordPress loaded to answer, said once a request is verified: for our team, and the tests. */
	private static function loaded( Env $env ): void {
		if ( ! headers_sent() ) {
			header( 'X-MW-WordPress: ' . ( Env::BARE === $env->mode ? 'none' : 'database' ) );
		}
	}

	private function refuse( int $status, string $code, string $why ): void {
		if ( $this->push ) {
			$code = in_array( $code, array( 'malformed', 'bad_token', 'release_state', 'too_large' ), true ) ? $code : null;
			null === $code ? Push::http()->unavailable( $why ) : Push::http()->refuse( $status, $code, $why );
			return;
		}
		$this->json( $status, array( 'refused' => $code, 'why' => $why, 'passes' => Envelope::passes( $code ) ) );
	}

	private function json( int $status, array $body ): void {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			http_response_code( $status );
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: no-store' );
			header( 'X-Content-Type-Options: nosniff' );
		}
		echo Out::json( $body ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** A signed request: checked as the signed route checks it, then run. */
	private function request( Env $env ): void {
		$ops = new Ops();
		Restores::register( $ops, static fn(): Env => $env );
		$link     = $env->option_array( Link::OPTION );
		$envelope = new Envelope(
			static function ( string $key_id ) use ( $env ): ?array {
				if ( ! preg_match( Keys::ID_RE, $key_id ) ) {
					return null;
				}
				$row = $env->db->all( 'SELECT * FROM `' . $env->prefix . 'mw_keys` WHERE key_id = ' . $env->db->str( $key_id ) );
				return isset( $row[0] ) ? Keys::from_row( $row[0] ) : null;
			},
			is_array( $link ) && isset( $link['site'] ) ? (string) $link['site'] : null,
			$ops,
			Contracts::get(),
			static function ( string $nonce, int $now ) use ( $env ): bool {
				$t = $env->options();
				$env->db->q( "DELETE FROM `{$t}` WHERE option_name LIKE 'mw\\_nonce\\_%' AND CAST(option_value AS UNSIGNED) < " . ( $now - 2 * Envelope::WINDOW ) );
				return 1 === $env->db->q( "INSERT IGNORE INTO `{$t}` (option_name, option_value, autoload) VALUES (" . $env->db->str( 'mw_nonce_' . $nonce ) . ', ' . $env->db->str( (string) $now ) . ", 'off')" );
			},
			static fn( string $op ): bool => is_array( $link ) && Link::differs( (string) ( $link['home'] ?? '' ), $env->home() ) && ! in_array( $op, array( 'site.get', 'site.link' ), true )
		);
		[ $ok, $out ] = $envelope->verify( $this->body, (string) ( $_SERVER['HTTP_X_MW_KEY'] ?? '' ), (string) ( $_SERVER['HTTP_X_MW_SIGNATURE'] ?? '' ), time() ); // phpcs:ignore WordPress.Security
		if ( ! $ok ) {
			$status = in_array( $out['refused'], array( 'unknown_op', 'malformed', 'too_large' ), true ) ? 400 : 403;
			$this->json( $status, $out + array( 'passes' => Envelope::passes( $out['refused'] ) ) );
			return;
		}
		self::loaded( $env );
		if ( null !== $env->problem ) {
			$this->json( 409, array( 'refused' => 'config_not_literal', 'why' => $env->problem, 'passes' => false ) );
			return;
		}
		try {
			$result = $ops->run( $out['op'], (array) $out['args'], $out );
			$this->json( 200, array( 'op' => $out['op'], 'result' => (object) $result ) );
		} catch ( Refusal $r ) {
			$this->json( 409, array( 'refused' => $r->refused, 'why' => $r->getMessage(), 'passes' => Envelope::passes( $r->refused ) ) + $r->more );
		}
	}

	/** A push of a restore's units, into its folder (Stream\Push::receive), on the plugin's own connection. */
	public static function push( Env $env, string $body, string $token, Push $push ): void {
		[ $id, $pos ] = Push::head( $body );
		if ( null === $id || ! preg_match( Restores::ID_RE, $id ) ) {
			$push->refuse( 400, 'malformed', 'A push begins with a push frame naming its restore.' );
			return;
		}
		$r = $env->store()->release( $id );
		if ( null === $r || 'restore' !== ( $r['kind'] ?? '' ) || null === $r['token_hash'] || ! hash_equals( (string) $r['token_hash'], hash( 'sha256', $token ) ) ) {
			$push->refuse( 403, 'bad_token', 'No restore has this token.' ); // the same answer whether it isn't there or the token isn't its
			return;
		}
		self::loaded( $env );
		if ( null !== $env->problem ) {
			$push->unavailable( $env->problem );
			return;
		}
		if ( ! in_array( $r['state'], array( 'created', 'applying' ), true ) ) { // applying: one stopped part-way may need a file the site no longer holds
			$push->refuse( 409, 'release_state', 'The restore is ' . preg_replace( '/[^a-z_]/', '', (string) $r['state'] ) . ': its units are pushed only until it has been applied.' );
			return;
		}
		$base = $env->private_dir();
		$dir  = '' === $base ? '' : "{$base}/release-{$id}/in";
		$st   = '' === $dir ? false : @lstat( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $st || 0040000 !== ( $st['mode'] & 0170000 ) ) {
			$push->refuse( 409, 'release_state', "The restore's folder is gone." );
			return;
		}
		$db    = $env->db;
		$table = $env->prefix . 'mw_release_units';
		$push->receive(
			$body,
			$pos,
			$dir,
			static function ( array $named ) use ( $db, $table, $id ): array {
				$out = array();
				foreach ( array_chunk( $named, 500 ) as $chunk ) {
					$in = implode( ',', array_map( static fn( $u ) => '(' . (int) $u[0] . ',' . (int) $u[1] . ')', $chunk ) );
					foreach ( $db->all( "SELECT n, f, size, sha256 FROM `{$table}` WHERE release_id = " . $db->str( $id ) . " AND (n, f) IN ({$in})", MYSQLI_NUM ) as $u ) {
						$out[ Manifest::unit_name( (int) $u[0], -1 === (int) $u[1] ? null : (int) $u[1] ) ] = "{$u[2]}:{$u[3]}";
					}
				}
				return $out;
			},
			static function ( array $got ) use ( $db, $table, $id ): void {
				foreach ( Push::record_sql( "`{$table}`", $db->str( $id ), $got ) as $sql ) {
					$db->q( $sql );
				}
			}
		);
	}
}
