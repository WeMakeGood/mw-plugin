<?php
/**
 * Updates (the agreed design: Design/System.md, Managed Word Plugin): "Applies an update with the site briefly in
 * maintenance, so nothing is written meanwhile: it swaps code with a restore point, lets the update run its own
 * migration, checks the site, and rolls back to the restore point if it fails, before maintenance ends."
 *
 * An update travels as a release (Release\Releases): release.create with kind update (ID upd_), its items and its
 * extra checks; its manifest (code changes, and WordPress's own top-level files for a core item) pushed as unit 0 and
 * checked against its items (Release\Manifest); its files pushed like a release's; read with release.get. One
 * operation of its own, for Staging only:
 *   update.apply   applies it (Run), under the site's lease
 *
 * Staging fetches each update with the site's licences and tests it on the site's staging site first; the plugin holds
 * no rules about any plugin or theme.
 */

namespace ManagedWord\Plugin\Update;

use ManagedWord\Plugin\History\Journal;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Pause\Pause;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Release\Apply;
use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Rows;
use ManagedWord\Plugin\Release\Store;

final class Updates {

	public static function register( Ops $ops ): void {
		$ops->add( 'update.apply', array( 'staging' ), static fn( array $a, array $r ): array => self::apply( (string) $a['release'], (string) $r['key'], isset( $r['by'] ) ? (string) $r['by'] : null ) );
		Migrate::register();
	}

	/** @param ?string $by The person behind it (the request's by): its changes are theirs in the site's history. */
	public static function apply( string $id, string $key, ?string $by = null ): array {
		if ( ! \ManagedWord\Plugin\Schema::current() ) {
			throw new Refusal( 'busy', "The plugin's tables are being brought up to date: try again shortly." );
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		ignore_user_abort( true ); // a caller that hangs up doesn't stop it part-way
		return Releases::with( static function ( Db $db, Store $store, Rows $rows ) use ( $id, $key, $by ): array {
			$was = Releases::mine( $store, $id, $key );
			if ( 'update' !== ( $was['kind'] ?? 'release' ) ) {
				throw new Refusal( 'release_state', 'This is a release: release.apply applies it.' );
			}
			$r = Releases::check( $store, $rows, $was, $key );
			if ( $r['state'] !== $was['state'] || 'applied' === $r['state'] ) {
				return Releases::report( $store, $r ); // its manifest refused just now, or applied already
			}
			if ( in_array( $r['state'], array( 'applying', 'reversing' ), true ) ) {
				throw new Refusal( 'busy', "The update is {$r['state']}." );
			}
			if ( 'created' !== $r['state'] ) {
				throw new Refusal( 'release_state', "The update is {$r['state']}: only an update just made is applied." );
			}
			if ( null === $r['checked'] ) {
				throw new Refusal( 'push_incomplete', "The update's manifest (unit 0) hasn't been pushed whole yet." );
			}
			$dir    = Releases::dir( $id, false );
			$lease  = Lease::wordpress();
			$holder = Lease::holder( $id );
			$lease->take( $holder, 'update.apply', Apply::LEASE, time() ); // busy, while anything else holds it: before the preflight's trial tables
			try { // every way out before the update starts gives the lease back
				Pause::refuse( 'update.apply' ); // read after the lease was taken: a pause started meanwhile is seen
				\ManagedWord\Plugin\Restore\Restores::refuse( 'update.apply' ); // and a restore stopped part-way
				$other = get_option( Releases::ACTIVE );
				if ( is_string( $other ) && $other !== $id && preg_match( Releases::ID_RE, $other ) && in_array( $store->release( $other )['state'] ?? '', array( 'applying', 'reversing', 'held' ), true ) ) {
					$lease->release( $holder );
					$blocked = Releases::blocked_by( $store );
					throw new Refusal( 'busy', 'Another release or update stopped part-way here, and is reversed first (the next time the plugin runs).', null === $blocked ? array() : array( 'blocked_by' => $blocked ) );
				}
				if ( '' === Maintenance::current() ) {
					$lease->release( $holder );
					throw new Refusal( 'busy', 'The site is in maintenance by another tool (WordPress updating itself, perhaps): try again later.' );
				}
				$keep     = Releases::keeper( $lease, $holder ); // the lease kept through both, however long they take
				$problems = Releases::recheck( $store, $rows, $id, $key, Releases::items( $r ) ); // the site may have changed since
				$keep();
				$why      = $problems ? null : RestorePoint::preflight( $GLOBALS['wpdb']->prefix, $id, $keep ); // what a restore point couldn't bring back
				if ( null !== $why ) {
					$problems = array( array( 'why' => "The database: {$why}. A person handles it.", 'code' => 'not_covered' ) );
				}
				if ( $problems ) {
					$store->set( $id, array( 'state' => 'failed', 'code' => 'refused', 'why' => 'Nothing was changed: ' . substr( Releases::summary( $problems ), 0, 800 ), 'refusals' => Out::json( array_slice( $problems, 0, Manifest::MAX_PROBLEMS ) ), 'finished' => gmdate( 'Y-m-d H:i:s' ), 'token_hash' => null ), array( 'created' ) );
					PrivateDir::remove_tree( "{$dir}/in" );
					$lease->release( $holder );
					return Releases::report( $store, (array) $store->release( $id ) );
				}
				Releases::pushed_whole( $store, $id, $dir, $lease, $holder );
				do_action( 'mw_update_leased', $id );
				$prev = get_option( Releases::ACTIVE );
				update_option( Releases::ACTIVE, $id, true ); // before anything changes: a stop part-way is rolled back on the next run
				if ( ! $store->set( $id, array( 'state' => 'applying', 'holder' => $holder, 'by_person' => $by ), array( 'created' ) ) ) {
					if ( $prev !== $id ) {
						delete_option( Releases::ACTIVE );
					}
					$lease->release( $holder );
					throw new Refusal( 'busy', 'The update is being applied by another request.' );
				}
			} catch ( \Throwable $e ) {
				$lease->release( $holder );
				throw $e;
			}
			Journal::in_release( $id ); // what WordPress writes meanwhile (the after actions) is the update's
			( new Run( $id, $db, $store, $rows, $r, $lease, $holder ) )->apply();
			return Releases::report( $store, (array) $store->release( $id ) );
		} );
	}

	/**
	 * Recovery's part for an update that stopped part-way (its process died, or it lost the lease), claimed by Recovery
	 * as reversing under its own holder: rolled back as a failed update is. Returns its state then ('' when the
	 * rollback failed too, and is tried again on a later run).
	 */
	public static function recover( string $id, Db $db, Store $store, array $r, Lease $lease, string $holder ): string {
		global $wpdb;
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a restore takes as long as it takes
		ignore_user_abort( true ); // the visitor whose request it runs in may leave: the rollback doesn't stop part-way
		return ( new Run( $id, $db, $store, new Rows( $db, $wpdb->prefix ), $r, $lease, $holder ) )->recover();
	}
}
