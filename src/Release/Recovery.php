<?php
/**
 * A release that stopped part-way (its process died, a host's time limit cut it off, or it lost the site's lease) is
 * reversed the next time the plugin runs: the option mw_release_active still names it, and the lease is no longer held
 * by anything. Checked on every boot (the option is autoloaded, so the check costs nothing while no release is active);
 * the first request that finds it takes the lease, reverses what the release applied, change by change, leaving whatever
 * live changed since (Apply::reverse), marks it reversed (or partly_reversed) with why, and lets the option go. The
 * actions after a release run once WordPress has started (init).
 *
 * A recovery that fails keeps the option and keeps the lease until it runs out, so the next try comes a lease's length
 * later, not on every request meanwhile; the release's record says why.
 *
 * An update that stopped is rolled back as a failed update is (Update\Updates::recover: maintenance kept on, its code
 * put back, its database restored from its restore point, checked, maintenance off), and recorded reversed, stopped.
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Update\Updates;

final class Recovery {

	/**
	 * On boot: cheap unless a release is marked active. An update's rollback runs its checks as an administrator, which
	 * needs WordPress's pluggable functions, so it runs at plugins_loaded (first): every plugin's file has loaded by then
	 * but none of their hooks has run, and in a request maintenance lets through (Staging's polling), only this plugin.
	 */
	public static function boot(): void {
		$id = get_option( Releases::ACTIVE );
		if ( is_string( $id ) && '' !== $id ) {
			if ( str_starts_with( $id, 'upd_' ) && ! did_action( 'plugins_loaded' ) ) {
				add_action( 'plugins_loaded', static function () use ( $id ): void {
					if ( in_array( self::run(), array( 'reversed', 'partly_reversed' ), true ) ) {
						self::stop_here( $id ); // only when this request rolled it back
					}
					\ManagedWord\Plugin\Update\Maintenance::sweep(); // a finished update's marker went; its maintenance goes too
				}, PHP_INT_MIN ); // before any other plugin's plugins_loaded work
				return;
			}
			self::run();
		}
	}

	/**
	 * After this request rolled an update back: it had already loaded the plugins' files as they were before, the
	 * update's new code among them, so it goes no further. On the web it ends as maintenance would have answered it (503,
	 * Retry-After), and the next request runs the site as it is again; on the command line (WP-CLI included) it ends
	 * with an error, so the command is run again rather than taken as done.
	 */
	public static function stop_here( string $id ): void {
		$why = "Managed Word rolled back the update {$id}, which had stopped part-way, so this request goes no further: run it again.";
		if ( 'cli' === PHP_SAPI ) {
			if ( class_exists( '\\WP_CLI' ) ) {
				\WP_CLI::error( $why ); // exits 1
			}
			fwrite( STDERR, "Error: {$why}\n" );
			exit( 1 );
		}
		if ( ! headers_sent() ) {
			header( 'Retry-After: 60' );
		}
		wp_die( 'Briefly unavailable for scheduled maintenance. Check back in a minute.', 'Maintenance', array( 'response' => 503 ) );
	}

	/** Reverses the release marked active, when nothing holds the lease. Returns its state then, or '' when it did nothing. */
	public static function run(): string {
		global $wpdb;
		$id = get_option( Releases::ACTIVE );
		if ( ! is_string( $id ) || ! preg_match( Releases::ID_RE, $id ) ) {
			if ( false !== $id ) {
				delete_option( Releases::ACTIVE );
			}
			return '';
		}
		if ( \ManagedWord\Plugin\Pause\Pause::paused( true ) ) {
			return ''; // the site is paused (a move's final copy): it waits for the pause to end
		}
		$lease  = Lease::wordpress();
		$holder = Lease::holder( $id );
		if ( null !== $lease->held( time() ) ) {
			return ''; // the release itself still running, or other work: later
		}
		try {
			$lease->take( $holder, 'release.recover', Apply::LEASE, time() ); // its own name: the stopped one can't extend it
		} catch ( Refusal $busy ) {
			return '';
		}
		$db = null;
		try {
			$db    = Db::open();
			$store = new Store( $db, $wpdb->prefix );
			$r     = $store->release( $id );
			if ( null !== $r && 'held' === $r['state'] ) {
				$lease->release( $holder );
				return ''; // held for a person: left as it is, still named
			}
			if ( null === $r || ! in_array( $r['state'], array( 'applying', 'reversing' ), true ) ) {
				delete_option( Releases::ACTIVE ); // finished already (its process ended just after its record): nothing to do
				$lease->release( $holder );
				return '';
			}
			// Claimed first, under its own holder: the stopped process's last steps (its final record) can't land now.
			if ( ! $store->set( $id, array( 'state' => 'reversing', 'holder' => $holder ), array( (string) $r['state'] ), null === $r['holder'] ? null : (string) $r['holder'] ) ) {
				$lease->release( $holder );
				return '';
			}
			do_action( 'mw_release_recovering', $id );
			if ( 'update' === ( $r['kind'] ?? 'release' ) ) {
				return Out::quietly( static fn(): string => Updates::recover( $id, $db, $store, $r, $lease, $holder ) );
			}
			$private  = PrivateDir::path( false );
			$apply    = new Apply( $id, $db, $store, new Rows( $db, $wpdb->prefix ), Layout::current(), Releases::dir( $id, false ), '' === $private ? array() : array( $private ), $lease, $holder );
			$n        = Out::quietly( static fn() => $apply->reverse() );
			$state    = $n['changed_since'] ? 'partly_reversed' : 'reversed';
			$was      = 'applying' === $r['state'] ? 'The release stopped before it finished applying (its process ended, or it lost the site\'s lease)' : 'Reversing the release stopped part-way';
			$apply->tick( true ); // still its own lease as it writes the record
			if ( ! Releases::finish( $store, $id, 'reversing', array(
				'state' => $state,
				'code'  => 'stopped',
				'why'   => $was . '; what it had applied was reversed' . ( $n['changed_since'] ? ', but for changes live made since.' : '.' ),
			), $holder ) ) {
				return '';
			}
			PrivateDir::remove_tree( Releases::dir( $id, false ) . '/in' );
			Changes::raise();
			$after = Releases::after_actions( $r );
			if ( did_action( 'init' ) ) {
				After::run( $after );
			} else {
				add_action( 'init', static fn() => After::run( $after ), PHP_INT_MAX );
			}
			delete_option( Releases::ACTIVE );
			$lease->release( $holder );
			return $state;
		} catch ( \Throwable $e ) {
			// Kept active, and the lease kept until it runs out: the next try is a lease's length away.
			if ( null !== $db ) {
				try {
					// Only while it's still unfinished: a failure after its record (cleaning up) never overwrites its outcome.
					( new Store( $db, $wpdb->prefix ) )->set( $id, array( 'why' => 'Reversing the release after it stopped failed: ' . Releases::why( $e ) ), array( 'applying', 'reversing' ) );
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				}
			}
			return '';
		} finally {
			if ( null !== $db ) {
				$db->close();
			}
		}
	}
}
