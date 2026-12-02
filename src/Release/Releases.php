<?php
/**
 * Releases: Staging's changes, rebased onto live as it is now, applied to live (the agreed design: Design/System.md,
 * Managed Word Plugin, and the agreed structures). Five operations, for Staging only:
 *   drift.get           what live holds now for the rows, files and own code a rebase needs (Drift)
 *   reservation.create  the IDs a release's new rows need, set aside (Reservations)
 *   release.create      a release and its manifest (Manifest), kept, with a token to push its files (Push)
 *   release.get         its state, each change's with what it found and left, why it failed or was refused, how far
 *                       its push got; and, asked, a token to read what it kept through the stream
 *   release.apply       applies it (Apply), under the site's lease
 *   release.update      ends the hold on a held update, once a person has dealt with the site (resolve())
 *
 * Undoing a release once it's live is a new release (Chris, 2026-12-01): Staging builds it from what the plugin kept
 * (release.get's before and after, the kept files through the stream), rebases it onto live and has it approved like
 * any other. The plugin reverses a release itself only when its own apply fails after the commit, or stops part-way
 * (Recovery), change by change (Apply::reverse).
 *
 * A release's ID (rel_ and a UUIDv7) is Staging's. release.create with the same ID and the same manifest answers the
 * release already made (with a new push token, the one before stopping); another manifest under that ID is refused as
 * request_reused. A release belongs to the key that made it: any other is answered as for a release that isn't there.
 *
 * The apply takes the site's lease, so nothing else changes the site meanwhile, and marks the site's change mark
 * (Changes) when it changed anything, so a pull made before it is never streamed after it. While a release applies or
 * reverses, the option mw_release_active names it; a release that stops part-way is reversed the next time the plugin
 * runs (Recovery).
 *
 * Records are kept 90 days, with the release's folder (what was pushed, and what each change replaced), then removed by
 * a daily cron, except while a release applies or reverses. A release never applied has what was pushed for it removed
 * after 7 days, and can no longer be applied (failed, expired).
 *
 * An update is a release of kind update (ID upd_): made, pushed, checked, kept and read the same way, with its items
 * (what it updates) and checks (more of the site's paths to check after it) on its record; applied by update.apply
 * (Update\Updates), never release.apply, as a release never is by update.apply.
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\History\History;
use ManagedWord\Plugin\History\Journal;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Pause\Pause;
use ManagedWord\Plugin\Plugin;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Stream\Push;
use ManagedWord\Plugin\Update\Maintenance;
use ManagedWord\Plugin\Update\RestorePoint;

final class Releases {

	/** A release's ID, or an update's (upd_): Staging's. */
	const ID_RE = '/^(rel|upd)_[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

	/**
	 * Any record kept in the release tables, a restore's (rst_: Backups', Restore\Restores) too: each has its folder
	 * and is cleaned up alike. Only releases and updates (ID_RE) are ever reached by a release's operations.
	 */
	const DIR_RE = '/^(rel|upd|rst)_[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

	/** The option naming the release applying or reversing now. */
	const ACTIVE = 'mw_release_active';

	const CRON = 'mw_release_cleanup';

	const KEEP_DAYS   = 90;
	const UNUSED_DAYS = 7;

	/** Failures that pass with time; anything else needs a rebase or a person. */
	const PASSES = array( 'lock_timeout', 'stopped', 'lease_lost' );

	public static function register( Ops $ops ): void {
		$staging = array( 'staging' );
		$ops->add( 'drift.get', $staging, static fn( array $a, array $r ): array => self::drift( $a ) );
		$ops->add( 'reservation.create', $staging, static fn( array $a, array $r ): array => self::reserve( $a, (string) $r['key'] ) );
		$ops->add( 'release.create', $staging, static fn( array $a, array $r ): array => self::create( $a, (string) $r['key'] ) );
		$ops->add( 'release.get', $staging, static fn( array $a, array $r ): array => self::get( (string) $a['release'], (string) $r['key'], (int) ( $a['from'] ?? 0 ), ! empty( $a['read_token'] ), (int) ( $a['units_from'] ?? 0 ) ) );
		$ops->add( 'release.apply', $staging, static fn( array $a, array $r ): array => self::apply( (string) $a['release'], (string) $r['key'], isset( $r['by'] ) ? (string) $r['by'] : null ) );
		$ops->add( 'release.update', $staging, static fn( array $a, array $r ): array => self::resolve( $a, (string) $r['key'] ) );
		add_action( self::CRON, array( self::class, 'cleanup' ) );
		add_action( 'init', static function (): void {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
			}
		} );
	}

	/* ------------------------------------------------------------------------------------------ the parts */

	/** @return array{0: Db, 1: Store, 2: Rows} */
	private static function open(): array {
		global $wpdb;
		$db = Db::open();
		return array( $db, new Store( $db, $wpdb->prefix ), new Rows( $db, $wpdb->prefix ) );
	}

	/** The release's folder in the private folder, its real path; its ID is checked before it names a path. */
	public static function dir( string $id, bool $make ): string {
		if ( ! preg_match( self::DIR_RE, $id ) ) {
			throw new \InvalidArgumentException( 'Not a release ID.' );
		}
		$base = PrivateDir::path( $make );
		$base = '' === $base ? '' : ( realpath( $base ) ?: $base );
		$dir  = "{$base}/release-{$id}";
		if ( $make ) {
			foreach ( array( $dir, "{$dir}/in", "{$dir}/kept" ) as $d ) {
				if ( ! is_dir( $d ) && ! @mkdir( $d, 0700, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					throw new Failure( 'write_failed', "The release's folder couldn't be made." );
				}
			}
		}
		return $dir;
	}

	/** @return string[] */
	public static function private(): array {
		$p = PrivateDir::path( false );
		return '' === $p ? array() : array( $p );
	}

	/** The release's record when it's this key's; otherwise, as when there's none, unknown_release. */
	public static function mine( Store $store, string $id, string $key ): array {
		$r = preg_match( self::ID_RE, $id ) ? $store->release( $id ) : null;
		if ( null === $r || ! hash_equals( (string) $r['owner_key'], $key ) ) {
			throw new Refusal( 'unknown_release', 'No such release: it was never made here, was removed, or is another key\'s.' );
		}
		return $r;
	}

	/**
	 * Runs $fn with the release's connection open, closing it after. A failure no operation answers for itself (the
	 * database refusing, a folder that can't be made) is refused as failed, with why and no path; a lock held too long
	 * as busy, which passes.
	 */
	public static function with( callable $fn ) {
		try {
			[ $db, $store, $rows ] = self::open();
		} catch ( Failure $e ) {
			throw new Refusal( 'failed', self::why( $e ) );
		}
		try {
			return Out::quietly( static fn() => $fn( $db, $store, $rows ) );
		} catch ( Failure $e ) {
			throw new Refusal( 'lock_timeout' === $e->kind ? 'busy' : 'failed', self::why( $e ) );
		} finally {
			$db->close();
		}
	}

	/* ------------------------------------------------------------------------------------------ operations */

	public static function drift( array $args ): array {
		return self::with( static fn( Db $db, Store $store, Rows $rows ): array => ( new Drift( $db, $rows ) )->get( $args, Layout::current(), self::private() ) );
	}

	public static function reserve( array $args, string $key ): array {
		$id      = (string) $args['release'];
		$preview = ! empty( $args['preview'] );
		return self::with( static function ( Db $db, Store $store, Rows $rows ) use ( $id, $args, $key, $preview ): array {
			$reservations = new Reservations( $db, $store, $rows );
			if ( $preview ) {
				return (array) $reservations->create( $id, (array) $args['counters'], $key, true );
			}
			$r = $store->release( $id );
			if ( null !== $r && in_array( $r['state'], array( 'applying', 'reversing' ), true ) ) {
				throw new Refusal( 'busy', "The release is {$r['state']}." ); // and its lease is left alone
			}
			$lease  = Lease::wordpress();
			$holder = Lease::holder( $id );
			$lease->take( $holder, 'reservation.create', 60, time() ); // busy, while anything else changes the site
			try {
				Pause::refuse( 'reservation.create' ); // the lease is given back below
				\ManagedWord\Plugin\Restore\Restores::refuse( 'reservation.create' );
				return (array) $reservations->create( $id, (array) $args['counters'], $key, false );
			} finally {
				$lease->release( $holder );
			}
		} );
	}

	/** The largest manifest taken: it's read whole once it's all there, so its size is bounded. */
	const MANIFEST_MAX = 33554432;

	/**
	 * The largest manifest this site reads whole: MANIFEST_MAX, a sixteenth of PHP's memory_limit, and an eighth of the
	 * memory still free ($used: what the request holds already). Checking one takes about seven and a half times its
	 * size at most (measured: 59 MiB for an 8 MiB manifest of 63,360 code files, the heaviest shape per byte).
	 */
	public static function manifest_limit( ?string $memory = null, ?int $used = null ): int {
		$room = Push::bytes( $memory ?? (string) ini_get( 'memory_limit' ) );
		if ( $room <= 0 ) {
			return self::MANIFEST_MAX;
		}
		$free = $room - ( $used ?? memory_get_usage() );
		return max( 0, min( self::MANIFEST_MAX, intdiv( $room, 16 ), intdiv( $free, 8 ) ) );
	}

	/**
	 * release.create: a release from its manifest's summary. The manifest itself comes by the push as unit 0, and is
	 * checked once it's all there (check()).
	 */
	public static function create( array $args, string $key ): array {
		$id      = (string) $args['release'];
		$summary = (array) $args['summary'];
		$update  = 'update' === ( $args['kind'] ?? 'release' );
		if ( $update !== str_starts_with( $id, 'upd_' ) ) {
			throw new Refusal( 'release_state', "An update's ID is upd_, and a release's rel_." ); // the contract says so too
		}
		// An update's items and checks are part of what it is: the same ID with other items is another update.
		$items = $update ? array( 'items' => array_values( (array) $args['items'] ), 'checks' => array_values( (array) ( $args['checks'] ?? array() ) ) ) : null;
		$hash  = Pull::args_hash( $update ? array( 'summary' => $summary, 'kind' => 'update' ) + $items : $summary );
		return self::with( static function ( Db $db, Store $store, Rows $rows ) use ( $id, $summary, $hash, $key, $items ): array {
			$had = $store->release( $id );
			if ( null === $had ) {
				self::dir( $id, true );
				$token = bin2hex( random_bytes( 32 ) );
				$made  = $store->transaction( static function () use ( $store, $id, $key, $hash, $summary, $token, $items ): bool { // the record and unit 0 together
					$added = $store->add( array(
						'release_id'    => $id,
						'owner_key'     => $key,
						'state'         => 'created',
						'manifest_hash' => $hash,
						'summary'       => Out::json( $summary ),
						'units'         => Out::json( array( self::manifest_unit( $summary ) ) ),
						'token_hash'    => hash( 'sha256', $token ),
						'created'       => gmdate( 'Y-m-d H:i:s' ),
					) + ( null === $items ? array() : array( 'kind' => 'update', 'items' => Out::json( $items ) ) ) );
					if ( $added ) {
						$store->add_units( $id, array( self::manifest_unit( $summary ) ) );
					}
					return $added;
				} );
				if ( $made ) {
					return self::created( $id, $token, $summary );
				}
				$had = $store->release( $id ); // the same request made it a moment ago
			}
			if ( null === $had || ! hash_equals( (string) $had['owner_key'], $key ) ) {
				throw new Refusal( 'request_reused', 'This release ID is already another key\'s.' );
			}
			if ( ! hash_equals( (string) $had['manifest_hash'], $hash ) ) {
				throw new Refusal( 'request_reused', 'This release ID was already made with another manifest: a new manifest is a new release.' );
			}
			if ( 'created' !== $had['state'] ) {
				return array( 'release' => $id, 'state' => (string) $had['state'] );
			}
			$first = $store->units( $id, 0, 1 )[0] ?? null;
			if ( null === $first || 0 !== $first['n'] ) {
				$store->add_units( $id, array( self::manifest_unit( $summary ) ) ); // repaired: a create stopped part-way
			}
			$token = bin2hex( random_bytes( 32 ) );
			$store->set( $id, array( 'token_hash' => hash( 'sha256', $token ) ), array( 'created' ) );
			return self::created( $id, $token, $summary );
		} );
	}

	/** Unit 0: the manifest, as its summary gives it. */
	private static function manifest_unit( array $summary ): array {
		return array( 'n' => 0, 'size' => (int) $summary['size'], 'sha256' => (string) $summary['sha256'] );
	}

	/**
	 * Checks a created release's manifest once it's all there (unit 0 complete): its size within MANIFEST_MAX (and an
	 * eighth of PHP's memory), read whole and decoded (its SHA-256 was checked as it was pushed); the manifest's
	 * contract; the counts its summary gave; and every change against this site (Manifest::problems). Then it's kept as
	 * the release's manifest.json and its files' units are listed; otherwise the release fails, each problem named.
	 * Returns the release's record as it is then.
	 */
	public static function check( Store $store, Rows $rows, array $r, string $key ): array {
		$id = (string) $r['release_id'];
		if ( 'created' !== $r['state'] || null !== $r['checked'] ) {
			return $r;
		}
		$dir     = self::dir( $id, false );
		$summary = (array) json_decode( (string) $r['summary'], true );
		if ( ! Push::progress( "{$dir}/in", '0' )[1] ) {
			return $r;
		}
		$fail = static function ( array $problems ) use ( $store, $id, $dir ): array {
			$store->set( $id, array( 'state' => 'failed', 'code' => $problems[0]['code'], 'why' => 'Nothing was changed: ' . substr( self::summary( $problems ), 0, 800 ), 'refusals' => Out::json( array_slice( $problems, 0, Manifest::MAX_PROBLEMS ) ), 'finished' => gmdate( 'Y-m-d H:i:s' ), 'token_hash' => null ), array( 'created' ) );
			PrivateDir::remove_tree( "{$dir}/in" );
			return (array) $store->release( $id );
		};
		// A check runs where it's first asked for (release.get, release.apply), outside the lease: it changes nothing on
		// the site, and what it writes is one transaction, so a stop leaves nothing. It isn't cut short meanwhile.
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		ignore_user_abort( true );
		$bad  = static fn( string $why ): array => array( array( 'why' => "The manifest: {$why}", 'code' => 'bad_manifest' ) );
		$size = (int) @filesize( "{$dir}/in/0" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $size > self::manifest_limit( null, 0 ) ) {
			return $fail( $bad( 'it is larger than this site can read whole (' . self::manifest_limit( null, 0 ) . ' bytes).' ) );
		}
		if ( $size > self::manifest_limit() ) {
			// Within what the site can read, but not with what this request holds already: another request will do.
			throw new Refusal( 'busy', "This request hasn't the memory to check the release's manifest now: try again." );
		}
		// One decoded copy at a time: as objects for its contract, then as arrays for the work.
		try {
			$json = (string) file_get_contents( "{$dir}/in/0" );
			$obj  = json_decode( $json, false, 32, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return $fail( $bad( "it isn't JSON." ) );
		}
		$fit = is_object( $obj ) ? \ManagedWord\Plugin\Contracts::get()->check( 'files/release-manifest', $obj ) : array( 'ok' => false, 'errors' => 'not an object' );
		unset( $obj );
		if ( ! $fit['ok'] ) {
			return $fail( $bad( "it doesn't meet files/release-manifest: " . substr( $fit['errors'], 0, 500 ) ) );
		}
		$manifest = json_decode( $json, true, 32 );
		unset( $json );
		foreach ( array( 'rows', 'files', 'code' ) as $kind ) {
			$has = count( (array) ( $manifest[ $kind ] ?? array() ) );
			if ( $has !== (int) $summary[ $kind ] ) {
				return $fail( $bad( "it holds {$has} {$kind} changes, and its summary said {$summary[ $kind ]}." ) );
			}
		}
		$problems = self::problems( $manifest, $store, $rows, $id, $key, false, self::items( $r ) );
		if ( $problems ) {
			return $fail( $problems );
		}
		// Kept in tables from here: its changes, and its units with their paths and modes, written in batches, all in one
		// transaction with its record held: a check stopped part-way leaves nothing, and a second check at once waits for
		// the first and finds it done. Nothing after the check reads the whole manifest, or every unit, again.
		$after = Out::json( (array) ( $manifest['after'] ?? array() ) );
		$store->transaction( static function () use ( $store, $id, &$manifest, $after ): void {
		$held = $store->hold( $id );
		if ( null === $held || 'created' !== $held['state'] || null !== $held['checked'] ) {
			return; // another check finished it meanwhile, or it's no longer one to check
		}
		$store->add_items( $id, ( static function () use ( &$manifest ) {
			foreach ( array( 'rows' => 'row', 'files' => 'file', 'code' => 'code' ) as $list => $kind ) {
				foreach ( (array) ( $manifest[ $list ] ?? array() ) as $c ) {
					yield array( 'kind' => $kind ) + $c;
				}
			}
		} )() );
		$store->add_units( $id, ( static function () use ( &$manifest ) {
			foreach ( (array) ( $manifest['files'] ?? array() ) as $c ) {
				if ( 'put' === $c['op'] ) {
					yield array( 'n' => $c['n'], 'size' => $c['size'], 'sha256' => $c['sha256'] );
				}
			}
			foreach ( (array) ( $manifest['code'] ?? array() ) as $c ) {
				foreach ( array_values( (array) ( $c['files'] ?? array() ) ) as $f => $file ) {
					yield array( 'n' => $c['n'], 'f' => $f ) + $file;
				}
			}
		} )() );
		$store->set( $id, array( 'after_actions' => $after, 'checked' => gmdate( 'Y-m-d H:i:s' ) ), array( 'created' ) );
		} );
		unset( $manifest, $problems );
		return (array) $store->release( $id );
	}

	/** The WordPress actions to run after a release (its manifest's after), as kept when it was checked. */
	public static function after_actions( array $r ): array {
		return (array) json_decode( (string) ( $r['after_actions'] ?? '[]' ), true );
	}

	/** An update's items as its record keeps them; null for a release. @return ?array<int, array{kind: string, slug: string, from: string, to: string}> */
	public static function items( array $r ): ?array {
		return 'update' === ( $r['kind'] ?? 'release' ) ? (array) ( json_decode( (string) $r['items'], true )['items'] ?? array() ) : null;
	}

	/** An update's extra check paths, as its record keeps them. @return string[] */
	public static function check_paths( array $r ): array {
		return array_values( array_map( 'strval', (array) ( json_decode( (string) ( $r['items'] ?? '' ), true )['checks'] ?? array() ) ) );
	}

	/**
	 * Checks a checked release's changes against the site as it is now, a batch at a time (each batch as a manifest of
	 * its own: what spans batches, two changes to one target, was checked with the whole manifest).
	 */
	public static function recheck( Store $store, Rows $rows, string $id, string $key, ?array $items = null ): array {
		$at = -1;
		do {
			$batch = $store->items( $id, null, $at, Apply::BATCH );
			$m     = array();
			foreach ( $batch as $n => $c ) {
				$at                                                   = $n;
				$m[ array( 'row' => 'rows', 'file' => 'files', 'code' => 'code' )[ $c['kind'] ] ][] = array_diff_key( $c, array( 'kind' => 1 ) );
			}
			$problems = $m ? self::problems( $m, $store, $rows, $id, $key, true, $items ) : array();
			if ( $problems ) {
				return $problems;
			}
		} while ( count( $batch ) === Apply::BATCH );
		return array();
	}

	/** Every problem a manifest has against this site as it is now (Manifest::problems): at create, and again at apply. */
	private static function problems( array $manifest, Store $store, Rows $rows, string $id, string $key, bool $again = false, ?array $items = null ): array {
		$reserved = array_map( static fn( $r ) => array( 'start' => $r['start'], 'count' => $r['count'] ), array_filter( $store->reservations( $id ), static fn( $r ) => hash_equals( $r['owner'], $key ) ) );
		$plan     = Layout::plan( Layout::current(), self::private()[0] ?? '' )['manifest'];
		return Manifest::problems( $manifest, \Closure::fromCallable( array( $rows, 'table' ) ), $reserved, $plan, self::guard() + ( $again ? array( 'again' => true ) : array() ) + ( null === $items ? array() : array( 'update' => $items ) ) );
	}

	/**
	 * What this site keeps out of any release: the plugin's own folder and its private folder; and the folders whose
	 * direct children may be code changes (the plugins, themes and mu-plugins folders, where they really are), each as
	 * "root:path".
	 *
	 * @return array{own: string[], code_parents: string[]}
	 */
	public static function guard(): array {
		$roots   = Layout::current();
		$parents = array( 'content:plugins', 'content:themes', 'content:mu-plugins' );
		$dirs    = array( WP_PLUGIN_DIR, defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '' );
		foreach ( (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) as $d ) {
			$dirs[] = (string) $d;
		}
		foreach ( $dirs as $d ) {
			$spec = '' === $d ? '' : self::spec( $d, $roots );
			if ( '' !== $spec ) {
				$parents[] = $spec;
			}
		}
		$plugins = array_values( array_filter( array( self::spec( WP_PLUGIN_DIR, $roots ) ) ) ) ?: array( 'content:plugins' );
		$themes  = array();
		foreach ( (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) as $d ) {
			$themes[] = self::spec( (string) $d, $roots );
		}
		$themes = array_values( array_unique( array_filter( $themes ) ) ) ?: array( 'content:themes' );
		$own    = array( self::spec( Plugin::dir(), $roots ) );
		foreach ( self::private() as $p ) {
			$own[] = self::spec( $p, $roots );
		}
		static $blind = null; // looked at once per request
		if ( null === $blind ) {
			$blind = array();
			foreach ( $roots as $role => $root ) {
				$blind[ $role ] = is_string( $root ) && Files::case_blind( $root );
			}
		}
		return array( 'own' => array_values( array_filter( array_unique( $own ) ) ), 'code_parents' => array_values( array_unique( $parents ) ), 'case_blind' => $blind, 'plugin_parents' => $plugins, 'theme_parents' => $themes );
	}

	/** A folder as "root:path" under the innermost root that holds it, or '' when none does. */
	public static function spec( string $dir, array $roots ): string {
		$real = realpath( $dir );
		if ( false === $real ) {
			return '';
		}
		$best = '';
		$spec = '';
		foreach ( $roots as $role => $root ) {
			if ( is_string( $root ) && $real !== $root && str_starts_with( $real . '/', $root . '/' ) && strlen( $root ) > strlen( $best ) ) {
				$best = $root;
				$spec = $role . ':' . substr( $real, strlen( $root ) + 1 );
			}
		}
		return $spec;
	}

	private static function created( string $id, string $token, array $summary ): array {
		return array(
			'release'  => $id,
			'state'    => 'created',
			'token'    => $token,
			'push_max' => Push::limit(),
			'stream'   => Pull::stream_urls(),
			'units'    => array( self::manifest_unit( $summary ) ),
		);
	}

	/** At most a few problems, in one reason (a refusal's why holds 1000 characters). */
	public static function summary( array $problems ): string {
		$out = '';
		foreach ( $problems as $i => $p ) {
			$next = ( '' === $out ? '' : ' ' ) . $p['why'];
			if ( strlen( $out . $next ) > 900 ) {
				return $out . ' And ' . ( count( $problems ) - $i ) . ' more.';
			}
			$out .= $next;
		}
		return $out;
	}

	/** The most of a release.get answer's changes, in bytes of JSON, before it pages (next says where to go on from). */
	const PAGE_BYTES = 1048576;

	/** How long a token to read a release's kept files lasts; release.get renews it. */
	const READ_TOKEN_LIFE = 3600;

	/** The most units a release.get answer lists (push.next pages on). */
	const UNITS_PAGE = 1000;

	/** How many changes are read from the database at a time. */
	const BATCH = 200;

	/** States in which a release has kept what it replaced, so its kept files can be read. */
	const KEPT_STATES = array( 'applied', 'failed', 'reversed', 'partly_reversed' );

	public static function get( string $id, string $key, int $from = 0, bool $read = false, int $units_from = 0 ): array {
		return self::with( static function ( Db $db, Store $store, Rows $rows ) use ( $id, $key, $from, $read, $units_from ): array {
			$r   = self::check( $store, $rows, self::mine( $store, $id, $key ), $key );
			$out = self::report( $store, $r, $from, $units_from );
			$blocked = self::blocked_by( $store );
			if ( null !== $blocked ) {
				$out['blocked_by'] = $blocked;
			}
			if ( $read && in_array( $r['state'], self::KEPT_STATES, true ) ) {
				$token = bin2hex( random_bytes( 32 ) ); // replaces any before it, for an hour
				$store->set( $id, array( 'read_token_hash' => hash( 'sha256', $token ), 'read_token_until' => gmdate( 'Y-m-d H:i:s', time() + self::READ_TOKEN_LIFE ) ) );
				$out['read_token'] = $token;
				$out['stream']     = Pull::stream_urls(); // where to read them: the site's stored scheme, as pull.get gives
			}
			return $out;
		} );
	}

	/**
	 * What a change found (before) and left (after), as release.get gives them: a row's fingerprint and stored values;
	 * a file's size, SHA-256 and mode, and whether the plugin kept the file it replaced (readable through the stream);
	 * a code folder's own-code hash, and whether the folder it replaced is kept; or absent. Never a path.
	 */
	private static function values( string $id, array $c, $v, bool $before ): ?array {
		if ( ! is_array( $v ) ) {
			return null;
		}
		if ( isset( $v['absent'] ) ) {
			return array( 'absent' => true );
		}
		$dir = self::dir( $id, false );
		if ( 'row' === $c['kind'] ) {
			return array( 'fingerprint' => (string) $v['fingerprint'], 'values' => (object) (array) $v['values'] );
		}
		$made = $before ? array() : array( 'made' => array_values( array_map( 'strval', (array) ( $v['made'] ?? array() ) ) ) ); // the folders it made, outermost first
		if ( 'file' === $c['kind'] ) {
			if ( isset( $v['folder'] ) ) {
				return array( 'folder' => true ); // an empty folder, which an rmdir removed
			}
			return array( 'size' => (int) $v['size'], 'sha256' => (string) $v['sha256'], 'mode' => (string) ( $v['mode'] ?? '0644' ) ) + ( $before ? array( 'kept' => is_file( "{$dir}/kept/{$c['n']}" ) ) : $made );
		}
		if ( 'absent' === ( $v['hash'] ?? '' ) ) {
			return array( 'absent' => true );
		}
		return array( 'hash' => (string) $v['hash'] ) + ( $before ? array( 'kept' => is_dir( "{$dir}/kept/{$c['n']}" ) || null !== self::beside( $id, $c ) ) : $made );
	}

	/** The folder a code change kept beside its place (on another device than the private folder), when it's there. */
	private static function beside( string $id, array $c ): ?string {
		$name = is_array( $c['after'] ) ? (string) ( $c['after']['kept'] ?? '' ) : '';
		if ( ! str_starts_with( $name, '.mw-old-' . Files::tag( $id, (int) $c['n'] ) ) ) {
			return null;
		}
		[ $role, $path ] = explode( ':', (string) $c['target'], 2 ) + array( '', '' );
		$root            = Layout::current()[ $role ] ?? null;
		$dir             = is_string( $root ) && Manifest::path_ok( $path ) ? dirname( "{$root}/{$path}" ) . '/' . basename( $name ) : '';
		return '' !== $dir && is_dir( $dir ) && ! is_link( $dir ) ? $dir : null;
	}

	/**
	 * A release as release.get answers it. With $from (release.get), each change from n = $from on carries what it found
	 * and left, a page at a time (next: the n to ask from for the rest); without (an apply's answer), states only.
	 */
	public static function report( Store $store, array $r, ?int $from = null, int $units_from = 0 ): array {
		$id  = (string) $r['release_id'];
		$out = array( 'release' => $id, 'state' => (string) $r['state'], 'kind' => (string) ( $r['kind'] ?? 'release' ), 'created' => gmdate( 'c', (int) strtotime( $r['created'] . ' UTC' ) ) );
		if ( null !== ( $items = self::items( $r ) ) ) {
			$out['items'] = $items;
			if ( 'created' === $r['state'] ) {
				$out['database_bytes'] = RestorePoint::size( $GLOBALS['wpdb']->prefix ); // so Staging can warn: a rollback needs as much again
			}
			$resolution = json_decode( (string) ( $r['resolution'] ?? '' ), true );
			if ( is_array( $resolution ) ) {
				$out['resolution'] = $resolution;
			}
			if ( null !== ( $r['outcome'] ?? null ) ) {
				$out['outcome'] = (string) $r['outcome'];
			}
			foreach ( (array) json_decode( (string) ( $r['checks'] ?? '' ), true ) as $k => $v ) {
				if ( in_array( $k, array( 'checks', 'rollback_checks' ), true ) ) {
					$out[ $k ] = (object) $v;
				} elseif ( 'failed_check' === $k && is_array( $v ) ) {
					$out[ $k ] = $v;
				}
			}
		}
		if ( null !== $r['finished'] ) {
			$out['finished'] = gmdate( 'c', (int) strtotime( $r['finished'] . ' UTC' ) );
		}
		if ( null !== $r['code'] ) {
			$out += array( 'code' => (string) $r['code'], 'passes' => in_array( $r['code'], self::PASSES, true ) );
		}
		if ( null !== $r['why'] && '' !== $r['why'] ) {
			$out['why'] = (string) $r['why'];
		}
		$refusals = null === $r['refusals'] ? array() : (array) json_decode( (string) $r['refusals'], true );
		if ( $refusals ) {
			$out['refusals'] = $refusals;
		}
		$out['changes'] = array();
		$bytes          = 0;
		$at             = $from ?? 0;
		do {
			$batch = $store->changes( $id, $at, self::BATCH ); // read a batch at a time, never the whole list
			foreach ( $batch as $c ) {
				$at    = $c['n'] + 1;
				$entry = array( 'n' => $c['n'], 'kind' => $c['kind'], 'target' => $c['target'], 'state' => $c['state'] ) + ( null === $c['why'] ? array() : array( 'why' => (string) $c['why'] ) );
				if ( null !== $from ) {
					$entry += array_filter( array( 'before' => self::values( $id, $c, $c['before'], true ), 'after' => self::values( $id, $c, $c['after'], false ) ), static fn( $v ) => null !== $v );
					$bytes += strlen( Out::json( $entry ) );
					if ( $out['changes'] && $bytes > self::PAGE_BYTES ) {
						$out['next'] = $c['n'];
						break 2;
					}
				}
				$out['changes'][] = $entry;
			}
		} while ( count( $batch ) === self::BATCH );
		$first           = $store->units( $id, 0, 1 )[0] ?? null;
		$out['manifest'] = array( 'complete' => null !== $r['checked'] || ( null !== $first && 0 === $first['n'] && $first['complete'] ), 'checked' => null !== $r['checked'] );
		if ( 'created' === $r['state'] ) {
			$units = array();
			$page  = $store->units( $id, $units_from, self::UNITS_PAGE + 1 ); // read as a page: never every unit
			foreach ( array_slice( $page, 0, self::UNITS_PAGE ) as $u ) {
				$units[] = array( 'n' => $u['n'] ) + ( null === $u['f'] ? array() : array( 'f' => $u['f'] ) ) + array( 'size' => $u['size'], 'have' => $u['have'], 'complete' => $u['complete'] );
			}
			$out['push'] = array( 'complete' => null !== $r['checked'] && 0 === $store->incomplete( $id ), 'units' => $units ) + ( count( $page ) > self::UNITS_PAGE ? array( 'next' => $units_from + self::UNITS_PAGE ) : array() );
		}
		return $out;
	}

	/** @param ?string $by The person behind it (the request's by): its changes are theirs in the site's history. */
	public static function apply( string $id, string $key, ?string $by = null ): array {
		if ( ! \ManagedWord\Plugin\Schema::current() ) {
			throw new Refusal( 'busy', "The plugin's tables are being brought up to date: try again shortly." );
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		ignore_user_abort( true ); // a caller that hangs up doesn't stop it part-way
		return self::with( static function ( Db $db, Store $store, Rows $rows ) use ( $id, $key, $by ): array {
			$was = self::mine( $store, $id, $key );
			if ( 'update' === ( $was['kind'] ?? 'release' ) ) {
				throw new Refusal( 'release_state', 'This is an update: update.apply applies it.' );
			}
			$r   = self::check( $store, $rows, $was, $key );
			if ( $r['state'] !== $was['state'] ) {
				return self::report( $store, $r ); // its manifest was checked just now, and refused
			}
			if ( 'applied' === $r['state'] ) {
				return self::report( $store, $r ); // applied already: a retry is told so
			}
			if ( in_array( $r['state'], array( 'applying', 'reversing' ), true ) ) {
				throw new Refusal( 'busy', "The release is {$r['state']}." );
			}
			if ( 'created' !== $r['state'] ) {
				throw new Refusal( 'release_state', "The release is {$r['state']}: only a release just made is applied." );
			}
			if ( null === $r['checked'] ) {
				throw new Refusal( 'push_incomplete', "The release's manifest (unit 0) hasn't been pushed whole yet." );
			}
			$dir      = self::dir( $id, false );
			$problems = self::recheck( $store, $rows, $id, $key ); // the site may have changed since it was made
			if ( $problems ) {
				$store->set( $id, array( 'state' => 'failed', 'code' => 'refused', 'why' => 'Nothing was changed: ' . substr( self::summary( $problems ), 0, 800 ), 'refusals' => Out::json( array_slice( $problems, 0, Manifest::MAX_PROBLEMS ) ), 'finished' => gmdate( 'Y-m-d H:i:s' ), 'token_hash' => null ), array( 'created' ) );
				PrivateDir::remove_tree( "{$dir}/in" );
				return self::report( $store, (array) $store->release( $id ) );
			}
			$lease  = Lease::wordpress();
			$holder = Lease::holder( $id );
			$lease->take( $holder, 'release.apply', Apply::LEASE, time() ); // busy, while anything else holds it; before the long checks
			Pause::refuse( 'release.apply', static fn() => $lease->release( $holder ) ); // read after the lease was taken: a pause started meanwhile is seen
			\ManagedWord\Plugin\Restore\Restores::refuse( 'release.apply', static fn() => $lease->release( $holder ) ); // and a restore stopped part-way
			$other = get_option( self::ACTIVE );
			if ( is_string( $other ) && $other !== $id && preg_match( self::ID_RE, $other ) && in_array( $store->release( $other )['state'] ?? '', array( 'applying', 'reversing', 'held' ), true ) ) {
				$lease->release( $holder );
				$blocked = self::blocked_by( $store );
				throw new Refusal( 'busy', 'Another release stopped part-way here, and is reversed first (the next time the plugin runs).', null === $blocked ? array() : array( 'blocked_by' => $blocked ) );
			}
			self::pushed_whole( $store, $id, $dir, $lease, $holder );
			do_action( 'mw_release_leased', $id );
			$was = get_option( self::ACTIVE );
			update_option( self::ACTIVE, $id, true ); // before anything changes: a stop part-way is reversed on the next run
			if ( ! $store->set( $id, array( 'state' => 'applying', 'holder' => $holder, 'by_person' => $by ), array( 'created' ) ) ) {
				if ( $was !== $id ) {
					delete_option( self::ACTIVE );
				}
				$lease->release( $holder );
				throw new Refusal( 'busy', 'The release is being applied by another request.' );
			}
			Journal::in_release( $id ); // what WordPress writes meanwhile (the after actions) is the release's
			$apply = new Apply( $id, $db, $store, $rows, Layout::current(), $dir, self::private(), $lease, $holder );
			try {
				$problems = $apply->rows();
			} catch ( \Throwable $e ) {
				// Before the commit: rolled back, so nothing changed.
				$problems = array( array( 'why' => self::why( $e ), 'code' => Failure::code( $e ) ) );
			}
			if ( $problems ) {
				$code = 1 === count( $problems ) && ! isset( $problems[0]['n'] ) ? $problems[0]['code'] : 'refused';
				if ( 'lease_lost' === $code ) {
					return self::report( $store, (array) $store->release( $id ) ); // another has it now: nothing more of ours
				}
				if ( self::finish( $store, $id, 'applying', array( 'state' => 'failed', 'code' => $code, 'why' => 'Nothing was changed: ' . substr( self::summary( $problems ), 0, 800 ), 'refusals' => Out::json( array_slice( $problems, 0, Manifest::MAX_PROBLEMS ) ) ), $holder ) ) {
					PrivateDir::remove_tree( "{$dir}/in" ); // a refused push leaves nothing on the site
					self::done( $lease, $holder, $id );
				}
				return self::report( $store, (array) $store->release( $id ) );
			}
			try {
				do_action( 'mw_release_committed', $id ); // the rows are in; the files and code come next
				$apply->files();
				$apply->code();
				$apply->tick( true );
			} catch ( \Throwable $e ) {
				return self::failed_after_commit( $e, $apply, $store, $lease, $holder, $id, self::after_actions( $r ) );
			}
			$why = After::run( self::after_actions( $r ) );
			Changes::raise();
			if ( self::finish( $store, $id, 'applying', array( 'state' => 'applied' ) + ( '' === $why ? array() : array( 'why' => $why ) ), $holder ) ) {
				PrivateDir::remove_tree( "{$dir}/in" );
				self::done( $lease, $holder, $id );
				self::history( $store, $id, $by );
			}
			return self::report( $store, (array) $store->release( $id ) );
		} );
	}

	/**
	 * A release or update applied, recorded in the site's history change by change. Never the release's failure: a
	 * history that can't be written says so on its own screen.
	 */
	public static function history( Store $store, string $id, ?string $by ): void {
		try {
			History::record_release( $store, $id, $by );
		} catch ( \Throwable $e ) {
			Journal::problem( "A release's changes couldn't be recorded in the site's history: " . self::why( $e ) );
		}
	}

	/**
	 * release.update: a held update (stopped part-way after its code was swapped, its maintenance lapsed, nothing put
	 * back) resolved once a person has dealt with the site: how (accepted, rolled_back_by_hand) and their note recorded,
	 * state resolved (its code kept), its restore point removed, no longer named (Releases::ACTIVE, blocked_by), and the
	 * change mark moved on. Under the site's lease, briefly. Refused for anything not held.
	 */
	public static function resolve( array $args, string $key ): array {
		$id = (string) $args['release'];
		return self::with( static function ( Db $db, Store $store ) use ( $id, $args, $key ): array {
			$r = self::mine( $store, $id, $key );
			if ( 'held' !== $r['state'] ) {
				throw new Refusal( 'release_state', "Only a held update is resolved: this one is {$r['state']}." );
			}
			$lease  = Lease::wordpress();
			$holder = Lease::holder( $id );
			$lease->take( $holder, 'release.update', 60, time() );
			try {
				$resolution = array( 'resolution' => (string) $args['resolution'] ) + ( isset( $args['note'] ) ? array( 'note' => (string) $args['note'] ) : array() ) + array( 'at' => gmdate( 'c' ) );
				if ( ! $store->set( $id, array( 'state' => 'resolved', 'resolution' => Out::json( $resolution ) ), array( 'held' ) ) ) {
					throw new Refusal( 'release_state', 'The update was resolved meanwhile.' );
				}
				( new RestorePoint( self::dir( $id, false ), $GLOBALS['wpdb']->prefix ) )->remove();
				if ( get_option( self::ACTIVE ) === $id ) {
					delete_option( self::ACTIVE );
				}
				Changes::raise();
			} finally {
				$lease->release( $holder );
			}
			return self::report( $store, (array) $store->release( $id ) );
		} );
	}

	/**
	 * Checks, under the lease, that every unit but the manifest was pushed whole: complete, its size, its SHA-256 read
	 * again. Otherwise the lease is given up and the release refused as push_incomplete.
	 */
	public static function pushed_whole( Store $store, string $id, string $dir, Lease $lease, string $holder ): void {
		$keep  = self::keeper( $lease, $holder );
		$after = array( 0, -1 ); // every unit but the manifest, a batch at a time from its table
		do {
			$batch = $store->units( $id, 0, Apply::BATCH, $after );
			foreach ( $batch as $u ) {
				$after = array( $u['n'], $u['f'] ?? -1 );
				$name  = Manifest::unit_name( $u['n'], $u['f'] );
				[ $have, $complete ] = Push::progress( "{$dir}/in", $name );
				$whole = $complete && $have === $u['size'] && hash_equals( $u['sha256'], (string) ( Files::sum( "{$dir}/in/{$name}", null, $keep ) ?? array( '' ) )[0] );
				if ( ! $whole ) {
					$lease->release( $holder );
					throw new Refusal( 'push_incomplete', "Not every file of the release has been pushed whole (change {$u['n']}'s, first): release.get says how far each got." );
				}
			}
		} while ( count( $batch ) === Apply::BATCH );
	}

	/** A failure after the commit: everything applied is reversed, change by change; a lost lease leaves that to Recovery. */
	private static function failed_after_commit( \Throwable $e, Apply $apply, Store $store, Lease $lease, string $holder, string $id, array $after ): array {
		$code = Failure::code( $e );
		if ( 'lease_lost' === $code ) {
			// Another may hold the lease now: touching anything more could race it. The next run reverses it (Recovery),
			// or has already; the record is the one that did the work's to write.
			return self::report( $store, (array) $store->release( $id ) );
		}
		$why = self::why( $e );
		try {
			$n    = $apply->reverse();
			$why .= ' What it had applied was reversed' . ( $n['changed_since'] ? ', but for changes live made since.' : '.' );
		} catch ( \Throwable $again ) {
			Changes::raise();
			if ( 'lease_lost' !== Failure::code( $again ) ) {
				$why .= ' Reversing it failed too: ' . self::why( $again ) . ' The next run tries again.';
				$store->set( $id, array( 'code' => $code, 'why' => substr( $why, 0, 900 ) ), array( 'applying' ), $holder );
			}
			return self::report( $store, (array) $store->release( $id ) ); // still marked active, so Recovery finishes it
		}
		After::run( $after );
		Changes::raise();
		if ( self::finish( $store, $id, 'applying', array( 'state' => 'failed', 'code' => $code, 'why' => substr( $why, 0, 900 ) ), $holder ) ) {
			PrivateDir::remove_tree( self::dir( $id, false ) . '/in' );
			self::done( $lease, $holder, $id );
		}
		return self::report( $store, (array) $store->release( $id ) );
	}

	/**
	 * A release's last state written, only while it's still in the state this process set (applying, reversing) and
	 * still this process's (its holder): one that another took over (Recovery, after this one's lease ran out, claims
	 * it as reversing under its own holder) keeps the record that one writes. Returns whether it was written.
	 */
	public static function finish( Store $store, string $id, string $from, array $fields, string $holder ): bool {
		return $store->set( $id, $fields + array( 'finished' => gmdate( 'Y-m-d H:i:s' ), 'token_hash' => null, 'holder' => null ), array( $from ), $holder );
	}

	/**
	 * Keeps a lease through a long check before anything changes (hashing what was pushed): extends it at most every 5
	 * seconds, and refuses as busy (it passes) once it can't, so the check never goes on, nor marks the release active,
	 * without the lease.
	 */
	public static function keeper( Lease $lease, string $holder, ?\Closure $clock = null ): \Closure {
		$clock ??= static fn(): int => time();
		$last    = $clock();
		return static function () use ( $lease, $holder, $clock, &$last ): void {
			$now = $clock();
			if ( $now - $last < 5 ) {
				return;
			}
			$last = $now;
			if ( ! $lease->extend( $holder, Apply::LEASE, $now ) ) {
				throw new Refusal( 'busy', "The release lost the site's lease while what was pushed for it was checked: try again." );
			}
		};
	}

	/**
	 * The release that blocks this site, when one does: mw_release_active names a release that stopped part-way (still
	 * applying or reversing, its lease run out), waiting for Recovery, which may have failed (why says; no path). Our
	 * team is alerted through it: site.get, release.get and a busy refusal carry it, and the plugin's admin page shows it.
	 *
	 * @return ?array{release: string, why: string}
	 */
	public static function blocked_by( ?Store $store = null ): ?array {
		$id = get_option( self::ACTIVE );
		if ( ! is_string( $id ) || ! preg_match( self::ID_RE, $id ) ) {
			return null;
		}
		$held = Lease::wordpress()->held( time() );
		if ( null !== $held && str_starts_with( (string) $held['holder'], $id . ':' ) && 'release.recover' !== $held['op'] ) {
			return null; // it's running
		}
		if ( null === $store ) {
			return self::with( static fn( Db $db, Store $s ): ?array => self::blocked_by( $s ) );
		}
		$r = $store->release( $id );
		if ( null === $r || ! in_array( $r['state'], array( 'applying', 'reversing', 'held' ), true ) ) {
			return null;
		}
		$why = (string) ( $r['why'] ?? '' );
		return array( 'release' => $id, 'why' => '' !== $why ? substr( $why, 0, 900 ) : 'It stopped part-way, and is reversed the next time the plugin runs.' );
	}

	/** The release is no longer active; this process's lease is given up. */
	public static function done( Lease $lease, string $holder, string $id ): void {
		if ( get_option( self::ACTIVE ) === $id ) {
			delete_option( self::ACTIVE );
		}
		$lease->release( $holder );
	}

	/** A failure's reason, without any of the site's or the plugin's paths. */
	public static function why( \Throwable $e ): string {
		$paths = array( 'private' => PrivateDir::path( false ), 'wordpress' => ABSPATH, 'content' => WP_CONTENT_DIR );
		if ( function_exists( 'wp_upload_dir' ) ) {
			$paths['uploads'] = (string) ( wp_upload_dir( null, false )['basedir'] ?? '' );
		}
		foreach ( $paths as $label => $path ) {
			$real = '' === $path ? false : realpath( $path );
			if ( false !== $real && $real !== rtrim( $path, '/' ) ) {
				$paths[ "{$label} " ] = $real;
			}
		}
		return substr( trim( str_replace( ' >', '>', Out::scrub( $e->getMessage(), $paths ) ) ), 0, 900 );
	}

	/* ------------------------------------------------------------------------------------------ keeping */

	/** Old code folders a release kept beside their place (on another device than the private folder), removed. */
	private static function remove_beside( Store $store, string $id ): void {
		$roots = Layout::current();
		foreach ( $store->changes( $id ) as $c ) {
			$name = is_array( $c['after'] ) ? (string) ( $c['after']['kept'] ?? '' ) : '';
			if ( 'code' !== $c['kind'] || 'applied' !== $c['state'] || ! preg_match( '/^\.mw-old-' . preg_quote( $id, '/' ) . '-\d+-[0-9a-f]+$/', $name ) ) {
				continue;
			}
			[ $role, $path ] = explode( ':', $c['target'], 2 ) + array( '', '' );
			$root            = $roots[ $role ] ?? null;
			if ( is_string( $root ) && Manifest::path_ok( $path ) ) {
				PrivateDir::remove_tree( dirname( "{$root}/{$path}" ) . "/{$name}" );
			}
		}
	}

	/** Releases older than KEEP_DAYS removed with their folders; never-applied ones lose their pushed files after UNUSED_DAYS. */
	public static function cleanup( int $keep = self::KEEP_DAYS * DAY_IN_SECONDS, int $unused = self::UNUSED_DAYS * DAY_IN_SECONDS ): int {
		return (int) self::with( static function ( Db $db, Store $store ) use ( $keep, $unused ): int {
			$n = 0;
			foreach ( $store->older_than( gmdate( 'Y-m-d H:i:s', time() - $keep ) ) as $id ) {
				$r = $store->release( $id );
				if ( preg_match( self::DIR_RE, $id ) && ! in_array( $r['state'] ?? '', array( 'applying', 'reversing', 'held' ), true ) ) {
					self::remove_beside( $store, $id );
					$store->remove( $id );
					PrivateDir::remove_tree( self::dir( $id, false ) );
					++$n;
				}
			}
			foreach ( $db->all( 'SELECT release_id FROM `' . $store->list_table() . "` WHERE state = 'created' AND created < " . $db->str( gmdate( 'Y-m-d H:i:s', time() - $unused ) ) ) as $r ) {
				$id = (string) $r['release_id'];
				if ( preg_match( self::DIR_RE, $id ) && $store->set( $id, array( 'state' => 'failed', 'code' => 'expired', 'why' => 'It was never applied, so what was pushed for it was removed.', 'token_hash' => null, 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'created' ) ) ) {
					PrivateDir::remove_tree( self::dir( $id, false ) . '/in' );
				}
			}
			// An update's restore point is kept only while it's applying or rolling back: once it has ended, it's gone.
			foreach ( $db->all( 'SELECT release_id FROM `' . $store->list_table() . "` WHERE kind = 'update' AND state NOT IN ('applying', 'reversing', 'held')" ) as $r ) { // a held update's is kept for the person
				$id = (string) $r['release_id'];
				if ( preg_match( self::ID_RE, $id ) ) {
					( new RestorePoint( self::dir( $id, false ), $GLOBALS['wpdb']->prefix ) )->remove();
				}
			}
			Maintenance::sweep();
			return $n;
		} );
	}
}
