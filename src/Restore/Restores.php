<?php
/**
 * Restores (the agreed design: Design/System.md, Managed Word Plugin: "restore (Backups only), through an endpoint that
 * runs without WordPress, so a site that won't start can be recovered"; Backups "pushes a restore through the plugin
 * when asked"). Four operations, for Backups only:
 *   restore.create  a restore from its manifest's summary, kept, with a token to push its units (as a release's)
 *   restore.get     its state, how far its push and its apply got, how it ended
 *   restore.apply   applies it (Run), under the site's lease; sent again, takes up one that stopped part-way
 *   restore.update  ends one stopped part-way that a person has decided not to take up again (abandoned)
 * Answered by restore.php (Endpoint), which runs under SHORTINIT, or with nothing of WordPress when even that can't
 * load; and by the signed route where WordPress runs whole. Its units are pushed to restore.php only.
 *
 * A restore is kept in the release tables (Release\Store) as a record of kind restore, ID rst_ and a UUIDv7 (Backups'):
 * its record, its units and how far each got, its folder in the private folder (release-<id>, in/ for what's pushed),
 * kept 90 days and expired after 7 unapplied, as a release is (Releases::cleanup). Its units: 0 the manifest
 * (files/restore-manifest); once that's checked (Lists), 1 the database dump and 2 to 4 the roots' file lists
 * (files/restore-list); once those are checked, each file of a root's list (n 5 to 7, f its line). A restore belongs to
 * Backups as a whole: any of Backups' keys reads, applies and resumes it, whichever made it.
 *
 * Whether the owner wants it is care's and Backups' to settle before restore.apply (a full restore over live only with
 * the owner's approval); putting back one file or record is a release, not a restore. Backups takes a backup of the
 * site as it is before a restore when it can; the plugin takes none.
 *
 * While a restore is applying, or stopped part-way after its database was swapped in (ACTIVE names it, state
 * applying), releases, updates, reservations, pulls and pauses are refused as busy, the restore named (refuse()), and
 * site.get names it (blocked_by), so our team is told.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Store;
use ManagedWord\Plugin\Stream\Push;

final class Restores {

	const ID_RE = '/^rst_[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

	/** The option naming the restore applying now, or stopped part-way. */
	const ACTIVE = 'mw_restore_active';

	/** The unit of each root's list (n), and of its files (n + 3). */
	const LIST_UNIT = array( 'wordpress' => 2, 'content' => 3, 'uploads' => 4 );
	const FILES     = 3;

	/** The database dump's unit. */
	const DATABASE = 1;

	/** The largest manifest taken (it describes; the lists are units of their own). */
	const MANIFEST_MAX = 1048576;

	/** Failures that pass with time. */
	const PASSES = array( 'lock_timeout', 'stopped', 'lease_lost', 'busy' );

	/** The most units a restore.get lists (push.next pages on). */
	const UNITS_PAGE = 1000;

	/**
	 * The operations, for Backups and hosting (a move's copy loaded into the new install on its own server), on the signed route ($env null: the site as WordPress gives it) or on
	 * restore.php ($env: the site as it loaded there).
	 */
	public static function register( Ops $ops, ?\Closure $env = null ): void {
		$own     = null === $env; // opened here for each operation, and closed after it
		$env   ??= static fn(): Env => Env::wordpress();
		$backups = array( 'backups', 'hosting' );
		// Each operation is its caller's: the owner it records and checks is the caller with its key ("hosting:key_…").
		$own_of = static fn( array $r ): string => (string) $r['caller'] . ':' . (string) $r['key'];
		$guard  = static fn( Env $e, array $r ) => self::hosting_may( $e, (string) $r['caller'] );
		$ops->add( 'restore.create', $backups, static fn( array $a, array $r ): array => self::with( $env, static fn( Env $e ): array => $guard( $e, $r ) ?? self::create( $e, $a, $own_of( $r ) ), $own ) );
		$ops->add( 'restore.get', $backups, static fn( array $a, array $r ): array => self::with( $env, static fn( Env $e ): array => $guard( $e, $r ) ?? self::get( $e, (string) $a['restore'], $own_of( $r ), (int) ( $a['units_from'] ?? 0 ) ), $own ) );
		$ops->add( 'restore.update', $backups, static fn( array $a, array $r ): array => self::with( $env, static fn( Env $e ): array => $guard( $e, $r ) ?? self::resolve( $e, $a, $own_of( $r ) ), $own ) );
		$ops->add( 'restore.apply', $backups, static fn( array $a, array $r ): array => self::with( $env, static fn( Env $e ): array => $guard( $e, $r ) ?? self::apply( $e, (string) $a['restore'], $own_of( $r ), isset( $r['by'] ) ? (string) $r['by'] : null ), $own ) );
	}

	/**
	 * Runs $fn with the site's Env (closed after, when $close). A failure no operation answers for itself is refused as
	 * failed, with why and no path; a lock held too long as busy.
	 */
	public static function with( \Closure $env, callable $fn, bool $close = false ) {
		try {
			$e = $env();
		} catch ( Refusal $r ) {
			throw $r;
		} catch ( \Throwable $t ) {
			throw new Refusal( 'failed', self::why( null, $t ) );
		}
		try {
			return Out::quietly( static fn() => $fn( $e ) );
		} catch ( Refusal $r ) {
			throw $r;
		} catch ( Failure $f ) {
			throw new Refusal( 'lock_timeout' === $f->kind ? 'busy' : 'failed', self::why( $e, $f ) );
		} catch ( \Throwable $t ) {
			throw new Refusal( 'failed', 'The restore failed unexpectedly: ' . self::why( $e, $t ) ); // never WordPress's critical-error page, nor a path
		} finally {
			if ( $close ) {
				$e->close();
			}
		}
	}

	/** The restore's folder in the private folder (release-<id>, as a release's), its real path. */
	public static function dir( Env $env, string $id, bool $make ): string {
		if ( ! preg_match( self::ID_RE, $id ) ) {
			throw new \InvalidArgumentException( 'Not a restore ID.' );
		}
		$base = $env->private_dir( $make );
		$dir  = "{$base}/release-{$id}";
		if ( $make ) {
			foreach ( array( $dir, "{$dir}/in" ) as $d ) {
				if ( ! is_dir( $d ) && ! @mkdir( $d, 0700, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					throw new Failure( 'write_failed', "The restore's folder couldn't be made." );
				}
			}
		}
		return $dir;
	}

	/**
	 * Hosting restores only into an install that is a move's new one: linked for hosting, and holding no other caller's
	 * key (a care site, or one Backups keeps, is never restored by hosting). Null when the caller may go on.
	 */
	public static function hosting_may( Env $env, string $caller ): ?array {
		if ( 'hosting' !== $caller ) {
			return null;
		}
		$link = $env->option_array( 'mw_link' ); // Link::OPTION, read without WordPress (restore.php may run bare)
		if ( ! is_array( $link ) || 'hosting' !== ( $link['for'] ?? null ) ) {
			throw new Refusal( 'not_allowed', 'Hosting restores only into a move\'s new install, linked for hosting.' );
		}
		foreach ( (array) $env->db->all( 'SELECT DISTINCT caller FROM `' . $env->prefix . 'mw_keys`' ) as $row ) {
			if ( 'hosting' !== (string) ( $row['caller'] ?? '' ) ) {
				throw new Refusal( 'not_allowed', 'Hosting restores only into a move\'s new install, which holds no other caller\'s key.' );
			}
		}
		return null;
	}

	/**
	 * The restore's record; otherwise unknown_restore. A restore is its caller's (Backups', or hosting's for a move): any
	 * of that caller's keys reads, applies and resumes it (a key rotated, another of its workers), and no other caller's.
	 * $owner is the caller and its key ("backups:key_…"), kept as owner_key; a record without a caller is Backups'.
	 */
	public static function mine( Store $store, string $id, string $owner ): array {
		$r = preg_match( self::ID_RE, $id ) ? $store->release( $id ) : null;
		$of = static fn( string $o ): string => str_contains( $o, ':' ) ? strstr( $o, ':', true ) : 'backups';
		if ( null === $r || 'restore' !== ( $r['kind'] ?? '' ) || $of( (string) $r['owner_key'] ) !== $of( $owner ) ) {
			throw new Refusal( 'unknown_restore', 'No such restore: it was never made here, or was removed.' );
		}
		return $r;
	}

	/* ------------------------------------------------------------------------------------------ operations */

	/** restore.create: a restore from its manifest's summary; the manifest comes by the push as unit 0. */
	public static function create( Env $env, array $args, string $key ): array {
		$id      = (string) $args['restore'];
		$summary = array( 'size' => (int) $args['summary']['size'], 'sha256' => (string) $args['summary']['sha256'] );
		$hash    = Pull::args_hash( array( 'kind' => 'restore', 'summary' => $summary ) );
		$store   = $env->store();
		$unit    = array( 'n' => 0, 'size' => $summary['size'], 'sha256' => $summary['sha256'] );
		$had     = $store->release( $id );
		if ( null === $had ) {
			self::dir( $env, $id, true );
			$token = bin2hex( random_bytes( 32 ) );
			$made  = $store->transaction( static function () use ( $store, $id, $key, $hash, $summary, $token, $unit ): bool {
				$added = $store->add( array(
					'release_id'    => $id,
					'owner_key'     => $key,
					'state'         => 'created',
					'kind'          => 'restore',
					'manifest_hash' => $hash,
					'summary'       => Out::json( $summary ),
					'units'         => Out::json( array( $unit ) ),
					'token_hash'    => hash( 'sha256', $token ),
					'created'       => gmdate( 'Y-m-d H:i:s' ),
				) );
				if ( $added ) {
					$store->add_units( $id, array( $unit ) );
				}
				return $added;
			} );
			if ( $made ) {
				return self::created( $env, $id, $token, $unit );
			}
			$had = $store->release( $id ); // the same request made it a moment ago
		}
		if ( null === $had || 'restore' !== ( $had['kind'] ?? '' ) ) {
			throw new Refusal( 'request_reused', 'This ID is already a release\'s.' );
		}
		if ( ! hash_equals( (string) $had['manifest_hash'], $hash ) ) {
			throw new Refusal( 'request_reused', 'This restore ID was already made with another manifest: a new manifest is a new restore.' );
		}
		if ( 'created' !== $had['state'] ) {
			return array( 'restore' => $id, 'state' => (string) $had['state'] );
		}
		$token = bin2hex( random_bytes( 32 ) );
		$store->set( $id, array( 'token_hash' => hash( 'sha256', $token ) ), array( 'created' ) );
		return self::created( $env, $id, $token, $unit );
	}

	private static function created( Env $env, string $id, string $token, array $unit ): array {
		return array( 'restore' => $id, 'state' => 'created', 'token' => $token, 'push_max' => Push::limit(), 'endpoint' => $env->endpoint(), 'units' => array( $unit ) );
	}

	/** restore.get. */
	public static function get( Env $env, string $id, string $key, int $units_from = 0 ): array {
		$store = $env->store();
		$r     = Lists::check( $env, $store, self::mine( $store, $id, $key ) );
		return self::report( $env, $store, $r, $units_from );
	}

	/** restore.apply (Run). */
	public static function apply( Env $env, string $id, string $key, ?string $by ): array {
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		ignore_user_abort( true ); // a caller that hangs up doesn't stop it part-way
		$store = $env->store();
		$was   = self::mine( $store, $id, $key );
		$r     = Lists::check( $env, $store, $was );
		if ( $r['state'] !== $was['state'] || in_array( $r['state'], array( 'restored', 'failed' ), true ) ) {
			return self::report( $env, $store, $r, null ); // its manifest or lists refused just now, or it ended already
		}
		if ( ! in_array( $r['state'], array( 'created', 'applying' ), true ) ) {
			throw new Refusal( 'restore_state', "The restore is {$r['state']}: only one made, or stopped part-way, is applied." );
		}
		if ( 'created' === $r['state'] && null === $r['checked'] ) {
			throw new Refusal( 'push_incomplete', "The restore's manifest and its roots' file lists (units 0, and 2 to 4) haven't all been pushed whole and checked yet: restore.get says how far each got." );
		}
		( new Run( $env, $store, $id, $by ) )->apply();
		return self::report( $env, $store, (array) $store->release( $id ), null );
	}

	/**
	 * restore.update: a restore stopped part-way ended, once a person has decided not to take it up again (resolution
	 * abandoned): recorded with the note and the step it had stopped at, its maintenance ended, no longer named, what
	 * was pushed for it removed, and the change mark moved on. The site may be part-restored: that's the person's call.
	 * Under the site's lease, briefly (busy while the restore's own process runs).
	 */
	public static function resolve( Env $env, array $args, string $key ): array {
		$store = $env->store();
		$id    = (string) $args['restore'];
		$r     = self::mine( $store, $id, $key );
		if ( 'applying' !== $r['state'] ) {
			throw new Refusal( 'restore_state', "Only a restore stopped part-way is ended: this one is {$r['state']}." );
		}
		$lease  = $env->lease();
		$holder = Lease::holder( $id );
		$lease->take( $holder, 'restore.update', 60, time() ); // busy while its own process runs
		try {
			$resolution = array( 'resolution' => (string) $args['resolution'] ) + ( isset( $args['note'] ) ? array( 'note' => (string) $args['note'] ) : array() ) + array( 'at' => gmdate( 'c' ) ) + ( in_array( (string) $r['step'], Run::STEPS, true ) ? array( 'step' => (string) $r['step'] ) : array() );
			if ( ! $store->set( $id, array( 'state' => 'abandoned', 'resolution' => Out::json( $resolution ), 'finished' => gmdate( 'Y-m-d H:i:s' ), 'holder' => null, 'pass_hash' => null, 'token_hash' => null ), array( 'applying' ) ) ) {
				throw new Refusal( 'restore_state', 'The restore changed meanwhile.' );
			}
			( new Run( $env, $store, $id, null ) )->abandon( $r ); // its working tables, or the swap finished, before maintenance ends
			\ManagedWord\Plugin\Update\Maintenance::remove( $id );
			$env->delete_option( self::ACTIVE, $id );
			$env->set_option( \ManagedWord\Plugin\Changes::OPTION, bin2hex( random_bytes( 8 ) ) );
			\ManagedWord\Plugin\Pull\PrivateDir::remove_tree( self::dir( $env, $id, false ) . '/in' );
		} finally {
			$lease->release( $holder );
		}
		return self::report( $env, $store, (array) $store->release( $id ), null );
	}

	/* ------------------------------------------------------------------------------------------ reading */

	/** A restore as restore.get answers it ($units_from null: without its units, as restore.apply answers). */
	public static function report( Env $env, Store $store, array $r, ?int $units_from ): array {
		$id  = (string) $r['release_id'];
		$out = array( 'restore' => $id, 'state' => (string) $r['state'], 'created' => gmdate( 'c', (int) strtotime( $r['created'] . ' UTC' ) ) );
		if ( null !== $r['finished'] ) {
			$out['finished'] = gmdate( 'c', (int) strtotime( $r['finished'] . ' UTC' ) );
		}
		if ( in_array( (string) $r['step'], Run::STEPS, true ) ) {
			$out['step'] = (string) $r['step'];
		}
		if ( null !== $r['code'] ) {
			$out += array( 'code' => (string) $r['code'], 'passes' => in_array( $r['code'], self::PASSES, true ) );
		}
		if ( null !== $r['why'] && '' !== $r['why'] ) {
			$out['why'] = substr( (string) $r['why'], 0, 1000 );
		}
		$refusals = null === $r['refusals'] ? array() : (array) json_decode( (string) $r['refusals'], true );
		if ( $refusals ) {
			$out['refusals'] = array_slice( $refusals, 0, Manifest::MAX_PROBLEMS );
		}
		$progress = json_decode( (string) ( $r['progress'] ?? '' ), true );
		if ( is_array( $progress ) && isset( $progress['root'], $progress['f'] ) ) {
			$out['progress'] = array( 'root' => (string) $progress['root'], 'line' => (int) $progress['f'] );
		}
		if ( null !== $r['outcome'] ) {
			$out['outcome'] = (string) $r['outcome'];
		}
		$resolution = json_decode( (string) ( $r['resolution'] ?? '' ), true );
		if ( is_array( $resolution ) ) {
			$out['resolution'] = $resolution;
		}
		$over = (array) ( json_decode( (string) ( $r['checks'] ?? '' ), true )['passed_over'] ?? ( is_array( $progress ) ? ( $progress['passed_over'] ?? array() ) : array() ) );
		if ( $over ) {
			$out['passed_over'] = array_values( $over );
		}
		foreach ( (array) json_decode( (string) ( $r['checks'] ?? '' ), true ) as $k => $v ) {
			if ( 'checks' === $k ) {
				$out['checks'] = (object) $v;
			} elseif ( 'failed_check' === $k && is_array( $v ) ) {
				$out['failed_check'] = $v;
			}
		}
		$first           = $store->units( $id, 0, 1 )[0] ?? null;
		$out['manifest'] = array( 'complete' => null !== $r['step'] || null !== $r['checked'] || ( null !== $first && 0 === $first['n'] && $first['complete'] ), 'checked' => null !== $r['checked'] || 'listing' === $r['step'] );
		if ( in_array( $r['state'], array( 'created', 'applying' ), true ) && null !== $units_from ) {
			$units = array();
			$page  = $store->units( $id, $units_from, self::UNITS_PAGE + 1 );
			foreach ( array_slice( $page, 0, self::UNITS_PAGE ) as $u ) {
				$units[] = array( 'n' => $u['n'] ) + ( null === $u['f'] ? array() : array( 'f' => $u['f'] ) ) + array( 'size' => $u['size'], 'have' => $u['have'], 'complete' => $u['complete'] );
			}
			$out['push'] = array( 'complete' => null !== $r['checked'] && 0 === $store->incomplete( $id ), 'units' => $units ) + ( count( $page ) > self::UNITS_PAGE ? array( 'next' => $units_from + self::UNITS_PAGE ) : array() );
		}
		$blocked = self::blocked( $env, $store );
		if ( null !== $blocked ) {
			$out['blocked_by'] = $blocked;
		}
		return $out;
	}

	/**
	 * The restore that blocks this site, when one does: ACTIVE names a restore still applying (it stopped part-way) and
	 * no process of its own holds the lease. Null while it's running.
	 *
	 * @return ?array{release: string, why: string}
	 */
	public static function blocked( Env $env, ?Store $store = null ): ?array {
		$id = $env->option( self::ACTIVE );
		if ( null === $id || ! preg_match( self::ID_RE, $id ) ) {
			return null;
		}
		$held = $env->lease()->held( time() );
		if ( null !== $held && str_starts_with( (string) $held['holder'], $id . ':' ) ) {
			return null; // it's running
		}
		$r = ( $store ?? $env->store() )->release( $id );
		if ( null === $r || 'applying' !== $r['state'] ) {
			return null;
		}
		$why = (string) ( $r['why'] ?? '' );
		return array( 'release' => $id, 'why' => '' !== $why ? substr( $why, 0, 900 ) : 'A restore stopped part-way: Backups sends restore.apply again to finish it.' );
	}

	/**
	 * For the plugin's other operations, where WordPress runs: refused as busy, the restore named (blocked_by), while
	 * one is applying or stopped part-way (read after the operation took the lease, so one started meanwhile is seen).
	 * $before runs first (giving the lease back).
	 */
	public static function refuse( string $op, ?callable $before = null ): void {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::ACTIVE ) );
		if ( ! is_string( $id ) || ! preg_match( self::ID_RE, $id ) ) {
			return;
		}
		$r = Releases::with( static fn( $db, Store $store ): ?array => $store->release( $id ) );
		if ( null === $r || 'applying' !== $r['state'] ) {
			return;
		}
		if ( null !== $before ) {
			$before();
		}
		$why = (string) ( $r['why'] ?? '' );
		throw new Refusal( 'busy', "A restore of the site from a backup is being applied, or stopped part-way, so {$op} waits until it has finished.", array( 'blocked_by' => array( 'release' => $id, 'why' => '' !== $why ? substr( $why, 0, 900 ) : 'A restore is being applied.' ) ) );
	}

	/** A failure's reason, without any of the site's or the plugin's absolute paths. */
	public static function why( ?Env $env, \Throwable $e ): string {
		$paths = array( 'plugin' => Env::plugin_dir() );
		if ( null !== $env ) {
			$paths += array( 'wordpress' => $env->abspath, 'content' => $env->content );
			try { // the database may be what failed: what can't be read now isn't named
				$paths['private'] = $env->private_dir();
				foreach ( $env->roots() as $role => $root ) {
					if ( is_string( $root ) ) {
						$paths[ "{$role} " ] = $root;
					}
				}
			} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			}
		} elseif ( defined( 'ABSPATH' ) ) {
			$paths['wordpress'] = ABSPATH;
		}
		return substr( trim( str_replace( ' >', '>', Out::scrub( $e->getMessage(), $paths ) ) ), 0, 900 );
	}
}
