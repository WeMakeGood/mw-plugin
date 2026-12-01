<?php
/**
 * The pull: a copy of the site as one moment's database and its file list, for Staging, Backups or hosting
 * (pull.create, pull.get, pull.delete). The caller polls pull.get until the pull is ready, then reads its outputs and
 * the files it lists through the stream (stream.php) with the pull's token.
 *
 * Each caller pulls at its own level: Staging at staging, Backups at backup, hosting at move. backup and move take
 * the whole database; staging takes it but for what the caller's leave_out names (tables as structure only, columns
 * at their stand-in value). Every level takes the files but for what leave_out_files names, and hashes the site's own
 * code at the paths own names. The plugin holds no rules of its own about a site's data or files: the caller sends
 * what each pull needs.
 *
 * A pull belongs to the key that made it: pull.get and pull.delete answer only that key, and any other is told there
 * is no such pull.
 *
 * A pull takes the site's lease (holder the pull's ID, op pull.create) before it starts and keeps it until its outputs
 * are written, so no release, update or restore changes the site mid-copy; a pull asked for while the lease is held is
 * refused as busy, which passes with time. The lease is extended as the export, the file walk and the hashing go, so a
 * pull that dies leaves the site locked for at most LEASE seconds, and pull.get then reports it failed.
 *
 * Under PHP-FPM, pull.create answers "running" at once and the work carries on after the answer is sent; under the
 * CLI or mod_php it runs before answering. Running after the answer isn't proof against every host limit: PHP-FPM's
 * request_terminate_timeout still applies, and LiteSpeed has no fastcgi_finish_request, so the pull runs before its
 * answer there and the proxy's timeout applies. A pull cut off that way fails when its lease expires.
 *
 * Each pull's record is a row in {prefix}mw_pulls. Its token (64 hex) is made when pull.get first finds the pull
 * ready, or when the pull's own key asks for a new one (renew_token, when a token was lost); only its SHA-256 is kept.
 * The outputs are written only while the pull is still running and its lease still held: a pull deleted part-way
 * stays deleted, and a failed pull leaves no partial outputs. Pull folders older than a day, and their records, are
 * removed by an hourly cron.
 */

namespace ManagedWord\Plugin\Pull;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\Ids;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Schema;

final class Pull {

	const ID_RE = '/^pull_[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

	/** The pull's outputs, in the stream's order for list "pull". */
	const OUTPUTS = array( 'database.sql.gz', 'fingerprints.json', 'manifest.json', 'files.json' );

	/** How long the lease is taken for; the work extends it every TICK seconds. */
	const LEASE = 300;
	const TICK  = 30;

	const CRON = 'mw_pull_cleanup';

	/** Each caller's level. */
	const LEVELS = array( 'staging' => 'staging', 'backups' => 'backup', 'hosting' => 'move' );

	public static function register( Ops $ops ): void {
		$callers = array_keys( self::LEVELS );
		$ops->add( 'pull.create', $callers, static fn( array $args, array $request ): array => self::create( $args, (string) $request['key'], (string) $request['caller'] ) );
		$ops->add( 'pull.get', $callers, static fn( array $args, array $request ): array => self::get( (string) $args['pull'], (string) $request['key'], ! empty( $args['renew_token'] ) ) );
		$ops->add( 'pull.delete', $callers, static fn( array $args, array $request ): array => self::delete( (string) $args['pull'], (string) $request['key'] ) );
		add_action( self::CRON, array( self::class, 'cleanup' ) );
		add_action( 'init', static function (): void {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
			}
		} );
	}

	/* ------------------------------------------------------------------------------------------ operations */

	/** pull.create: checks the level and what's left out, takes the lease, records the pull, and runs it. */
	public static function create( array $args, string $key, string $caller, ?bool $background = null ): array {
		global $wpdb;
		$level = (string) $args['level'];
		if ( ( self::LEVELS[ $caller ] ?? null ) !== $level ) {
			throw new Refusal( 'not_allowed', ucfirst( $caller ) . ' pulls at level ' . ( self::LEVELS[ $caller ] ?? 'none' ) . " only, not {$level}." );
		}
		$leave_out = (array) ( $args['leave_out'] ?? array() );
		if ( $leave_out ) {
			$db  = Export::connect();
			$why = ( new Export( $db, $wpdb->prefix, $leave_out ) )->check_leave_out();
			$db->close();
			if ( null !== $why ) {
				throw new Refusal( 'bad_leave_out', $why );
			}
		}
		$layout = Layout::current();
		$id     = Ids::make( 'pull' );
		Lease::wordpress()->take( $id, 'pull.create', self::LEASE, time() ); // busy, if another holds it
		$wpdb->insert( Schema::pulls(), array(
			'pull_id'     => $id,
			'owner_key'   => $key,
			'level'       => $level,
			'state'       => 'running',
			'created'     => gmdate( 'Y-m-d H:i:s' ),
			'root'        => $layout['root'],
			'change_mark' => Changes::mark(),
		) );
		$background ??= function_exists( 'fastcgi_finish_request' ) && 'cli' !== PHP_SAPI;
		if ( $background ) {
			register_shutdown_function( static function () use ( $id, $level, $args, $layout ): void {
				fastcgi_finish_request(); // the answer has been written: send it, then work
				ignore_user_abort( true );
				self::run( $id, $level, $args, $layout );
			} );
			return array( 'pull' => $id, 'state' => 'running' );
		}
		return array( 'pull' => $id, 'state' => self::run( $id, $level, $args, $layout ) );
	}

	/** pull.get: running, ready (with a token when one is made now), or failed with why. */
	public static function get( string $id, string $key, bool $renew = false ): array {
		global $wpdb;
		$p = self::mine( $id, $key );
		if ( 'running' === $p['state'] && ! self::holds_lease( $id ) ) {
			// The lease is released only after the state is written, so a running pull without it has stopped.
			$wpdb->update( Schema::pulls(), array( 'state' => 'failed', 'why' => 'The pull stopped before it finished.', 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pull_id' => $id, 'state' => 'running' ) );
			$p = self::mine( $id, $key );
		}
		$out = array( 'pull' => $id, 'level' => $p['level'], 'state' => $p['state'] );
		if ( 'failed' === $p['state'] ) {
			return $out + array( 'why' => (string) $p['why'] );
		}
		if ( 'ready' !== $p['state'] ) {
			return $out;
		}
		if ( null === $p['token_hash'] || $renew ) {
			$token = self::issue( $id, $p['token_hash'] );
			if ( null !== $token ) {
				$out['token'] = $token;
			}
		}
		return $out + array( 'files' => json_decode( (string) $p['files'], true ), 'not_consistent' => json_decode( (string) $p['not_consistent'], true ) ?: array() );
	}

	/**
	 * A new token for a ready pull, replacing the one whose hash was read ($was, null for none yet), or null when
	 * another pull.get replaced it first. The swap is one conditional UPDATE on the hash that was read, so of two
	 * pull.gets at once only one gets a token that works; the other gets none and may ask again.
	 */
	public static function issue( string $id, ?string $was ): ?string {
		global $wpdb;
		$token = bin2hex( random_bytes( 32 ) );
		$sql   = null === $was
			? $wpdb->prepare( 'UPDATE ' . Schema::pulls() . " SET token_hash = %s WHERE pull_id = %s AND state = 'ready' AND token_hash IS NULL", hash( 'sha256', $token ), $id ) // phpcs:ignore WordPress.DB.PreparedSQL
			: $wpdb->prepare( 'UPDATE ' . Schema::pulls() . " SET token_hash = %s WHERE pull_id = %s AND state = 'ready' AND token_hash = %s", hash( 'sha256', $token ), $id, $was ); // phpcs:ignore WordPress.DB.PreparedSQL
		return 1 === (int) $wpdb->query( $sql ) ? $token : null;
	}

	/** pull.delete: the pull's folder and record removed. A pull still running is busy until it ends. */
	public static function delete( string $id, string $key ): array {
		global $wpdb;
		$p = self::record( $id );
		if ( null === $p ) {
			return array( 'pull' => $id, 'outcome' => 'already_gone' );
		}
		self::mine( $id, $key );
		if ( 'running' === $p['state'] && self::holds_lease( $id ) ) {
			throw new Refusal( 'busy', 'The pull is still running; delete it once pull.get says it has ended.' );
		}
		// The record goes first: a run that outlived its lease finds no running record and writes nothing more.
		$wpdb->delete( Schema::pulls(), array( 'pull_id' => $id ) );
		Out::quietly( static fn() => PrivateDir::remove_tree( self::dir( $id, false ) ) );
		return array( 'pull' => $id, 'outcome' => 'removed' );
	}

	/* ------------------------------------------------------------------------------------------ the work */

	/** Writes the pull's outputs and records the outcome; the lease is given up after. Returns ready, failed or deleted. */
	public static function run( string $id, string $level, array $args, array $layout ): string {
		return Out::quietly( static fn(): string => self::work( $id, $level, $args, $layout ) );
	}

	private static function work( string $id, string $level, array $args, array $layout ): string {
		global $wpdb;
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		$lease = Lease::wordpress();
		$last  = time();
		$tick  = static function () use ( $lease, $id, &$last ): void {
			if ( time() - $last >= self::TICK ) {
				$last = time();
				$lease->take( $id, 'pull.create', self::LEASE, $last ); // busy (and the pull fails) if it was lost
			}
		};
		$dir  = '';
		$root = $layout['root'];
		try {
			$dir = self::dir( $id, true );
			$db  = Export::connect();
			try {
				$export = new Export( $db, $wpdb->prefix, (array) ( $args['leave_out'] ?? array() ), $tick );
				$at     = gmdate( 'c' );
				$report = $export->run( "{$dir}/database.sql.gz", "{$dir}/fingerprints.json", "Managed Word pull {$id}, {$at}, level {$level}" );
			} finally {
				$db->close();
			}
			$private                    = PrivateDir::path( false );
			[ $list, $skipped, $bytes ] = FileList::walk( $root, (array) ( $args['leave_out_files'] ?? array() ), $layout['uploads'], array( $private ), array( WP_CONTENT_DIR, dirname( rtrim( ABSPATH, '/' ) ) ), $tick );
			Out::put( "{$dir}/files.json", Out::json( $list ) );
			$own = array();
			foreach ( (array) ( $args['own'] ?? array() ) as $rel ) {
				$abs         = Layout::inside( $root, (string) $rel );
				$own[ $rel ] = null === $abs || is_link( $abs ) || ! file_exists( $abs ) ? array( 'missing' => true ) : OwnCode::hash( $abs, $tick );
			}
			$manifest = array(
				'format'            => 'mw-pull-1',
				'pull'              => $id,
				'site'              => Link::site(),
				'home'              => home_url(),
				'level'             => $level,
				'at'                => $at,
				'prefix'            => $wpdb->prefix,
				'layout'            => array( 'wordpress' => $layout['wordpress'], 'content' => $layout['content'], 'uploads' => $layout['uploads'] ),
				'tables'            => (object) $report['tables'],
				'not_consistent'    => $report['not_consistent'],
				'not_fingerprinted' => $report['not_fingerprinted'],
				'left_out'          => $report['left_out'],
				'leave_out'         => (object) ( $args['leave_out'] ?? array() ),
				'leave_out_files'   => array_values( (array) ( $args['leave_out_files'] ?? array() ) ),
				'files'             => array( 'count' => count( $list ), 'bytes' => $bytes, 'left_out' => (object) $skipped ),
				'own'               => (object) $own,
			);
			Out::put( "{$dir}/manifest.json", Out::json( $manifest, JSON_PRETTY_PRINT ) );
			$files = array();
			foreach ( self::OUTPUTS as $f ) {
				$files[ $f ] = array( 'size' => (int) filesize( "{$dir}/{$f}" ), 'sha256' => Out::sha256( "{$dir}/{$f}", $tick ) );
			}
			$lease->take( $id, 'pull.create', self::LEASE, time() ); // still ours, or busy: the outputs may no longer be the site's
			$set = $wpdb->update(
				Schema::pulls(),
				array( 'state' => 'ready', 'files' => Out::json( $files ), 'not_consistent' => Out::json( $report['not_consistent'] ), 'finished' => gmdate( 'Y-m-d H:i:s' ) ),
				array( 'pull_id' => $id, 'state' => 'running' )
			);
			$state = 1 === (int) $set ? 'ready' : 'deleted';
		} catch ( \Throwable $e ) {
			$why   = Out::scrub( $e->getMessage(), array( 'pull' => $dir, 'private' => PrivateDir::path( false ), 'root' => $root, 'wordpress' => ABSPATH, 'content' => WP_CONTENT_DIR ) );
			$set   = $wpdb->update( Schema::pulls(), array( 'state' => 'failed', 'why' => substr( $why, 0, 900 ), 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pull_id' => $id, 'state' => 'running' ) );
			$state = 1 === (int) $set ? 'failed' : 'deleted';
		}
		if ( 'ready' !== $state && '' !== $dir ) {
			PrivateDir::remove_tree( $dir ); // no partial outputs, and nothing written for a pull deleted meanwhile
		}
		$lease->release( $id );
		return $state;
	}

	/* ------------------------------------------------------------------------------------------ records */

	/** @return ?array<string,?string> */
	public static function record( string $id ): ?array {
		global $wpdb;
		if ( ! preg_match( self::ID_RE, $id ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::pulls() . ' WHERE pull_id = %s', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return is_array( $row ) ? $row : null;
	}

	/** The pull's record when it's this key's; otherwise, as when there's none, unknown_pull. */
	private static function mine( string $id, string $key ): array {
		$p = self::record( $id );
		if ( null === $p || ! hash_equals( (string) $p['owner_key'], $key ) ) {
			throw new Refusal( 'unknown_pull', 'No such pull: it was never made here, was deleted, or is another key\'s.' );
		}
		return $p;
	}

	/** The pull's folder inside the private folder; its ID is checked before it names a path. */
	public static function dir( string $id, bool $make ): string {
		if ( ! preg_match( self::ID_RE, $id ) ) {
			throw new \InvalidArgumentException( 'Not a pull ID.' );
		}
		$dir = PrivateDir::path( $make ) . "/pull-{$id}";
		if ( $make && ! is_dir( $dir ) && ! @mkdir( $dir, 0700, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new \RuntimeException( "The pull's folder couldn't be made." );
		}
		return $dir;
	}

	private static function holds_lease( string $id ): bool {
		$held = Lease::wordpress()->held( time() );
		return null !== $held && $held['holder'] === $id;
	}

	/** Pull folders older than a day, and records older than a day, removed. */
	public static function cleanup( int $age = DAY_IN_SECONDS ): int {
		global $wpdb;
		$n    = 0;
		$base = PrivateDir::path( false );
		foreach ( '' === $base ? array() : ( glob( "{$base}/pull-*", GLOB_ONLYDIR ) ?: array() ) as $d ) {
			if ( filemtime( $d ) < time() - $age ) {
				Out::quietly( static fn() => PrivateDir::remove_tree( $d ) );
				++$n;
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::pulls() . ' WHERE created < %s', gmdate( 'Y-m-d H:i:s', time() - $age ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $n;
	}
}
