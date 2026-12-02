<?php
/**
 * A restore whose process died before its database was swapped in (killed, a host's time limit) is ended the next time
 * the plugin runs: ACTIVE still names it, its step is before the swap, its lease has run out, and its process's database
 * connection is gone (alive()). The swap marker is read again under the lease: present, it's the after-swap path. Nothing on the site
 * changed (the dump loads beside the site's tables), so it's recorded failed (stopped), its working tables dropped, its
 * maintenance ended and the marker let go. Checked on every boot (the marker is autoloaded, so the check costs nothing
 * while no restore is named). A restore stopped after the swap is left as it is, applying and named, for restore.apply
 * (or restore.update) to finish: there's no going back from it.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Update\Maintenance;
use ManagedWord\Plugin\Update\RestorePoint;

final class Recovery {

	public static function boot(): void {
		$id = get_option( Restores::ACTIVE );
		if ( ! is_string( $id ) || ! preg_match( Restores::ID_RE, $id ) ) {
			return;
		}
		try {
			$env = Env::wordpress();
		} catch ( \Throwable $e ) {
			return; // the next run tries again
		}
		try {
			\ManagedWord\Plugin\Pull\Out::quietly( static fn() => self::run( $env, $id ) );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the next run tries again
		} finally {
			$env->close();
		}
	}

	/**
	 * Whether the restore's own process may still be working, though its lease has lapsed (one statement can outlast
	 * it): its database connection (connection_id, recorded when it began) still in information_schema.PROCESSLIST,
	 * which shows this user's own connections. Where that can't be read (or no connection was recorded), it's taken as
	 * alive until its lease lapsed more than twice the lease's length ago.
	 */
	private static function alive( Env $env, array $r, ?array $lease ): bool {
		$connection = (int) ( $r['connection_id'] ?? 0 );
		if ( $connection > 0 ) {
			try {
				return (int) $env->db->one( 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $connection ) > 0;
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- can't be read: by the lease alone
			}
		}
		return null !== $lease && (int) $lease['until'] + 2 * Run::LEASE > time();
	}

	/** Ends it, when it's one to end; returns whether it did. */
	public static function run( Env $env, string $id ): bool {
		$store = $env->store();
		$r     = $store->release( $id );
		if ( null === $r || 'applying' !== $r['state'] || in_array( (string) $r['step'], Run::SWAPPED, true ) ) {
			return false;
		}
		$was    = ( new \ManagedWord\Plugin\DbLeaseStore( $env->db, $env->options() ) )->read(); // how long ago it lapsed
		$lease  = $env->lease();
		$holder = Lease::holder( $id );
		try {
			$lease->take( $holder, 'restore.recover', 60, time() ); // busy while its own process (or anything else) holds it
		} catch ( \Throwable $busy ) {
			return false;
		}
		try {
			$r = $store->release( $id ); // as it is now, under the lease
			if ( null === $r || 'applying' !== $r['state'] || in_array( (string) $r['step'], Run::SWAPPED, true ) || self::alive( $env, $r, $was ) ) {
				return false;
			}
			$marked = json_decode( (string) $env->option( RestorePoint::SWAPPED ), true );
			if ( is_array( $marked ) && ( $marked['restore'] ?? null ) === $id ) {
				// Its tables went in before it stopped: no going back. Recorded as swapped, for restore.apply to finish.
				$store->set( $id, array( 'step' => 'swapped', 'restored_names' => (string) json_encode( $marked['restored'] ?? array() ) ), array( 'applying' ) );
				return false;
			}
			RestorePoint::backup( Restores::dir( $env, $id, false ), $env->prefix, '' )->drop_working();
			$store->set( $id, array( 'state' => 'failed', 'code' => 'stopped', 'why' => 'Nothing was changed: the restore stopped before its database was swapped in (its process ended), so it was ended. Make a new restore to try again.', 'finished' => gmdate( 'Y-m-d H:i:s' ), 'holder' => null, 'pass_hash' => null, 'token_hash' => null ), array( 'applying' ) );
			Maintenance::remove( $id );
			$env->delete_option( Restores::ACTIVE, $id );
			return true;
		} finally {
			$lease->release( $holder );
		}
	}
}
