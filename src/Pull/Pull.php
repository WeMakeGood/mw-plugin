<?php
/**
 * The pull: a copy of the site as one moment's database and its file list, for Staging, Backups or hosting
 * (pull.create, pull.get, pull.delete). The caller polls pull.get until the pull is ready, then reads its outputs and
 * the files it lists through the stream (stream.php) with the pull's token.
 *
 * Levels: backup and move take everything; staging takes everything but what the caller's leave_out names (tables
 * as structure only, columns at their stand-in value). The plugin holds no rules of its own about a site's data:
 * the caller sends what each pull leaves out.
 *
 * A pull takes the site's lease (holder the pull's ID, op pull.create) before it starts and keeps it until its outputs
 * are written, so no release, update or restore changes the site mid-copy; a pull asked for while the lease is held is
 * refused as busy, which passes with time. The lease is extended as the export goes, so a pull that dies leaves the
 * site locked for at most LEASE seconds.
 *
 * Under PHP-FPM, pull.create answers "running" at once and the work carries on after the answer is sent, so no
 * host's request limit can cut it off; under the CLI or mod_php it runs before answering.
 *
 * Each pull's record is a row in {prefix}mw_pulls. Its token (64 hex) is made when pull.get first finds the pull
 * ready, returned that once, and only its SHA-256 is kept. Pull folders older than a day, and their records, are
 * removed by an hourly cron.
 */

namespace ManagedWord\Plugin\Pull;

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

	/** How long the lease is taken for; the export extends it as it goes. */
	const LEASE = 300;

	const CRON = 'mw_pull_cleanup';

	const CALLERS = array( 'staging', 'backups', 'hosting' );

	public static function register( Ops $ops ): void {
		$ops->add( 'pull.create', self::CALLERS, static fn( array $args, array $request ): array => self::create( $args ) );
		$ops->add( 'pull.get', self::CALLERS, static fn( array $args, array $request ): array => self::get( (string) $args['pull'] ) );
		$ops->add( 'pull.delete', self::CALLERS, static fn( array $args, array $request ): array => self::delete( (string) $args['pull'] ) );
		add_action( self::CRON, array( self::class, 'cleanup' ) );
		add_action( 'init', static function (): void {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
			}
		} );
	}

	/* ------------------------------------------------------------------------------------------ operations */

	/** pull.create: checks what's left out, takes the lease, records the pull, and runs it (after answering, under FPM). */
	public static function create( array $args, ?bool $background = null ): array {
		global $wpdb;
		$level     = (string) $args['level'];
		$leave_out = (array) ( $args['leave_out'] ?? array() );
		if ( $leave_out ) {
			$db  = Export::connect();
			$why = ( new Export( $db, $wpdb->prefix, $leave_out ) )->check_leave_out();
			$db->close();
			if ( null !== $why ) {
				throw new Refusal( 'bad_leave_out', $why );
			}
		}
		$id = Ids::make( 'pull' );
		Lease::wordpress()->take( $id, 'pull.create', self::LEASE, time() ); // busy, if another holds it
		$wpdb->insert( Schema::pulls(), array( 'pull_id' => $id, 'level' => $level, 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s' ) ) );
		$background ??= function_exists( 'fastcgi_finish_request' ) && 'cli' !== PHP_SAPI;
		if ( $background ) {
			register_shutdown_function( static function () use ( $id, $level, $leave_out ): void {
				fastcgi_finish_request(); // the answer has been written: send it, then work
				ignore_user_abort( true );
				self::run( $id, $level, $leave_out );
			} );
			return array( 'pull' => $id, 'state' => 'running' );
		}
		return array( 'pull' => $id, 'state' => self::run( $id, $level, $leave_out ) );
	}

	/** pull.get: running, ready (with its token, the first time), or failed with why. */
	public static function get( string $id ): array {
		global $wpdb;
		$p = self::record( $id );
		if ( null === $p ) {
			throw new Refusal( 'unknown_pull', 'No such pull: it was never made here, or it was deleted.' );
		}
		if ( 'running' === $p['state'] && ! self::holds_lease( $id ) ) {
			// The lease is released only after the state is written, so a running pull without it has stopped.
			$wpdb->update( Schema::pulls(), array( 'state' => 'failed', 'why' => 'The pull stopped before it finished.', 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pull_id' => $id, 'state' => 'running' ) );
			$p = self::record( $id );
		}
		$out = array( 'pull' => $id, 'level' => $p['level'], 'state' => $p['state'] );
		if ( 'failed' === $p['state'] ) {
			return $out + array( 'why' => (string) $p['why'] );
		}
		if ( 'ready' !== $p['state'] ) {
			return $out;
		}
		if ( null === $p['token_hash'] ) {
			$token = bin2hex( random_bytes( 32 ) );
			// Only the first pull.get to set the hash returns the token: two at once can't both get one.
			$set = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::pulls() . ' SET token_hash = %s WHERE pull_id = %s AND token_hash IS NULL', hash( 'sha256', $token ), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( 1 === (int) $set ) {
				$out['token'] = $token;
			}
		}
		return $out + array( 'files' => json_decode( (string) $p['files'], true ), 'not_consistent' => json_decode( (string) $p['not_consistent'], true ) ?: array() );
	}

	/** pull.delete: the pull's folder and record removed. A pull still running is busy until it ends. */
	public static function delete( string $id ): array {
		global $wpdb;
		$p   = self::record( $id );
		$dir = self::dir( $id, false );
		if ( null !== $p && 'running' === $p['state'] && self::holds_lease( $id ) ) {
			throw new Refusal( 'busy', 'The pull is still running; delete it once pull.get says it has ended.' );
		}
		if ( null === $p && ! is_dir( $dir ) ) {
			return array( 'pull' => $id, 'outcome' => 'already_gone' );
		}
		PrivateDir::remove_tree( $dir );
		$wpdb->delete( Schema::pulls(), array( 'pull_id' => $id ) );
		return array( 'pull' => $id, 'outcome' => 'removed' );
	}

	/* ------------------------------------------------------------------------------------------ the work */

	/** Writes the pull's outputs and records the outcome; the lease is given up after. Returns ready or failed. */
	public static function run( string $id, string $level, array $leave_out ): string {
		global $wpdb;
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		$lease = Lease::wordpress();
		try {
			$dir = self::dir( $id, true );
			$db  = Export::connect();
			try {
				$export = new Export( $db, $wpdb->prefix, $leave_out, static fn() => $lease->take( $id, 'pull.create', self::LEASE, time() ) );
				$at     = gmdate( 'c' );
				$report = $export->run( "{$dir}/database.sql.gz", "{$dir}/fingerprints.json", "Managed Word pull {$id} of " . home_url() . ", {$at}, level {$level}" );
			} finally {
				$db->close();
			}
			[ $list, $skipped, $bytes ] = FileList::walk( ABSPATH );
			file_put_contents( "{$dir}/files.json", (string) json_encode( $list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			$manifest = array(
				'format'            => 'mw-pull-1',
				'pull'              => $id,
				'site'              => Link::site(),
				'home'              => home_url(),
				'level'             => $level,
				'at'                => $at,
				'prefix'            => $wpdb->prefix,
				'tables'            => (object) $report['tables'],
				'not_consistent'    => $report['not_consistent'],
				'not_fingerprinted' => $report['not_fingerprinted'],
				'left_out'          => $report['left_out'],
				'leave_out'         => (object) $leave_out,
				'files'             => array( 'count' => count( $list ), 'bytes' => $bytes, 'left_out' => (object) $skipped ),
				// The site's own code, by component: which paths are the site's own is for the caller to say, and no
				// request says it yet, so none are hashed (OwnCode::hash is the rule when they are).
				'own'               => new \stdClass(),
			);
			file_put_contents( "{$dir}/manifest.json", (string) json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			$files = array();
			foreach ( self::OUTPUTS as $f ) {
				$files[ $f ] = array( 'size' => (int) filesize( "{$dir}/{$f}" ), 'sha256' => (string) hash_file( 'sha256', "{$dir}/{$f}" ) );
			}
			$done = array( 'state' => 'ready', 'files' => (string) json_encode( $files ), 'not_consistent' => (string) json_encode( $report['not_consistent'] ) );
		} catch ( \Throwable $e ) {
			$done = array( 'state' => 'failed', 'why' => substr( $e->getMessage(), 0, 900 ) );
		}
		$wpdb->update( Schema::pulls(), $done + array( 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pull_id' => $id ) );
		$lease->release( $id );
		return $done['state'];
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

	/** The pull's folder inside the private folder; its ID is checked before it names a path. */
	public static function dir( string $id, bool $make ): string {
		if ( ! preg_match( self::ID_RE, $id ) ) {
			throw new \InvalidArgumentException( 'Not a pull ID.' );
		}
		$dir = PrivateDir::path( $make ) . "/pull-{$id}";
		if ( $make && ! is_dir( $dir ) ) {
			mkdir( $dir, 0700, true );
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
				PrivateDir::remove_tree( $d );
				++$n;
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::pulls() . ' WHERE created < %s', gmdate( 'Y-m-d H:i:s', time() - $age ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $n;
	}
}
