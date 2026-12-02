<?php
/**
 * One process's work on an update, under the site's lease (its own holder), in order:
 *
 *   1. its plan: every code folder and file it replaces checked against its expect, and planned (Release\Apply::rows,
 *      no rows): any that no longer matches refuses the update, and nothing changes;
 *   2. maintenance on (Maintenance), with a new pass; its SHA-256 kept on the record for the migration's requests;
 *   3. the checks, before anything changes (Checks): a site that doesn't pass them now can't show whether the update
 *      broke it, so nothing is changed (check_failed); they also prove the update's requests reach the site;
 *   4. the restore point (RestorePoint), the whole database, taken in maintenance;
 *   5. the swap: code folders, then WordPress's own top files, which load them (Release\Apply), each old one kept;
 *      PHP's compiled code reset; a rollback takes the top files out first;
 *   6. the migration (Migrate), in fresh requests;
 *   7. the checks again; then the after actions, the change mark raised, and the record written applied while
 *      maintenance is still on (only while the update is still this process's); then maintenance off. Once recorded
 *      applied, nothing rolls it back; if another process holds the update by then, this one leaves it, in maintenance,
 *      to that one.
 *
 * Its record says how far it got (step: maintenance, restore_point, swapping, migrating, checking), so a process that
 * stops is rolled back by Recovery from where it was. Any failure once maintenance is on rolls it back (rollback()):
 * maintenance kept on, every change reversed (code folders and files put back as they were, Release\Apply::reverse),
 * the database restored from the restore point when the code had been swapped, PHP's compiled code reset, the checks
 * run again (rollback_checks), the after actions run, maintenance off, outcome rolled_back. A rollback that fails keeps
 * the update active (Releases::ACTIVE) and the lease until it runs out, so Recovery tries again; maintenance then ends
 * by itself at most ten minutes after it was last renewed.
 *
 * The lease is kept through long work (the export, the restore, hashing, copying) as a release keeps it, and before each
 * request of the update's own it's extended for that request's whole time, with maintenance renewed with it; a lease
 * lost stops the work (lease_lost), and whatever holds the lease then finishes it.
 */

namespace ManagedWord\Plugin\Update;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\History\History;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Release\After;
use ManagedWord\Plugin\Release\Apply;
use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Files;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Rows;
use ManagedWord\Plugin\Release\Store;

final class Run {

	/**
	 * Steps after which the site's code has (perhaps) been swapped: a rollback restores the database too, but never once
	 * the record says restored (the restore point's tables went in, durably noted the moment they did): restoring it
	 * again would undo whatever was written since.
	 */
	const SWAPPED = array( 'swapping', 'migrating', 'checking', 'restored' );

	/** Seconds after the file's last change that WordPress still honours a .maintenance (wp_is_maintenance_mode()). */
	const MAINTENANCE_LIFE = 600;

	private Apply $apply;
	private Maintenance $maintenance;
	private RestorePoint $point;
	private string $dir;
	private string $pass = '';
	private ?array $admin = null;

	/** Whether this process is rolling the update back (maintenance is then kept only as far as it can be). */
	private bool $rolling = false;

	/** Whether the update has been recorded applied: once it is, nothing rolls it back. */
	private bool $applied = false;

	public function __construct(
		private string $id,
		private Db $db,
		private Store $store,
		Rows $rows,
		private array $r,
		private Lease $lease,
		private string $holder
	) {
		global $wpdb;
		$this->dir         = Releases::dir( $id, false );
		$this->apply       = new Apply( $id, $db, $store, $rows, Layout::current(), $this->dir, Releases::private(), $lease, $holder, true );
		$this->maintenance = new Maintenance( $id );
		$this->point       = new RestorePoint( $this->dir, $wpdb->prefix );
	}

	/** Keeps the lease and maintenance through long work. */
	public function tick(): void {
		$this->apply->tick();
		$this->maintenance->refresh();
	}

	/**
	 * In a rollback: the lease kept as ever (a lost lease still stops it), and maintenance renewed as far as it can be.
	 * Putting the site back matters more than keeping visitors out meanwhile, so a maintenance that can't be renewed
	 * (another tool's put in its place, WordPress's folder no longer writable) never stops a rollback or a restore.
	 */
	private function tick_rollback( bool $now = false ): void {
		$this->apply->tick( $now );
		try {
			$this->maintenance->refresh( $now );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		}
	}

	/** Before a request of the update's own that may take $timeout seconds: still the update's, and kept that long. */
	private function before( int $timeout ): void {
		$this->apply->tick( true );
		if ( ! $this->lease->extend( $this->holder, $timeout + 120, time() ) ) {
			throw new Failure( 'lease_lost', "The update lost the site's lease, so it stopped." );
		}
		if ( $this->rolling ) {
			$this->tick_rollback( true );
		} else {
			$this->maintenance->refresh( true );
		}
	}

	/** Sets fields of the record while it's still this process's. */
	private function set( array $fields, string $state = 'applying' ): void {
		if ( ! $this->store->set( $this->id, $fields, array( $state ), $this->holder ) ) {
			throw new Failure( 'lease_lost', 'Another process took the update over (Recovery), so this one stopped.' );
		}
	}

	private function checks( array $paths ): array {
		return Checks::run( $this->pass, $this->admin, $paths, fn( int $t ) => $this->before( $t ) );
	}

	/** Applies it (update.apply's process). The record says how it ended. */
	public function apply(): void {
		try {
			$problems = $this->apply->rows(); // the plan, every target checked: nothing changed yet
		} catch ( \Throwable $e ) {
			$problems = array( array( 'why' => Releases::why( $e ), 'code' => Failure::code( $e ) ) );
		}
		if ( $problems ) {
			$code = 1 === count( $problems ) && ! isset( $problems[0]['n'] ) ? $problems[0]['code'] : 'refused';
			if ( 'lease_lost' !== $code && Releases::finish( $this->store, $this->id, 'applying', array( 'state' => 'failed', 'code' => $code, 'why' => 'Nothing was changed: ' . substr( Releases::summary( $problems ), 0, 800 ), 'refusals' => Out::json( array_slice( $problems, 0, Manifest::MAX_PROBLEMS ) ) ), $this->holder ) ) {
				PrivateDir::remove_tree( "{$this->dir}/in" );
				Releases::done( $this->lease, $this->holder, $this->id );
			}
			return;
		}
		$paths = Releases::check_paths( $this->r );
		try {
			$this->pass = $this->maintenance->on();
		} catch ( \Throwable $e ) { // another tool's maintenance meanwhile, or WordPress's folder isn't writable
			$this->maintenance->off();
			if ( Releases::finish( $this->store, $this->id, 'applying', array( 'state' => 'failed', 'code' => 'busy' === ( $e->refused ?? '' ) ? 'lock_timeout' : Failure::code( $e ), 'why' => substr( 'Nothing was changed: ' . Releases::why( $e ), 0, 900 ) ), $this->holder ) ) {
				PrivateDir::remove_tree( "{$this->dir}/in" );
				Releases::done( $this->lease, $this->holder, $this->id );
			}
			return;
		}
		try {
			$this->set( array( 'pass_hash' => $this->maintenance->hash(), 'step' => 'maintenance' ) );
			do_action( 'mw_update_maintenance', $this->id );
			$this->admin = Loopback::admin();
			$before      = $this->checks( $paths );
			$this->end_admin(); // never in the restore point, so a rollback never brings a session back
			if ( null !== $before['failed'] ) {
				$this->maintenance->off();
				$f = $before['failed'];
				if ( Releases::finish( $this->store, $this->id, 'applying', array( 'state' => 'failed', 'code' => 'check_failed', 'why' => substr( "Nothing was changed: before the update, its check of {$f['check']} failed. {$f['why']}", 0, 900 ), 'pass_hash' => null, 'checks' => Out::json( array( 'checks' => $before['checks'], 'failed_check' => $f ) ) ), $this->holder ) ) {
					PrivateDir::remove_tree( "{$this->dir}/in" );
					Releases::done( $this->lease, $this->holder, $this->id );
				}
				return;
			}
			$largest = $this->point->take( $this->id, fn() => $this->tick() );
			$why     = RestorePoint::fits( $largest );
			if ( null !== $why ) {
				throw new Failure( 'not_covered', ucfirst( $why ) . '. A person handles it.' );
			}
			$this->set( array( 'step' => 'restore_point' ) );
			$this->admin = Loopback::admin();
			do_action( 'mw_update_restore_point', $this->id );
			$this->set( array( 'step' => 'swapping' ) );
			$this->apply->code(); // wp-admin and wp-includes (and plugins, themes) first:
			$this->apply->files(); // WordPress's own top files, which load them, last
			Files::opcache();
			do_action( 'mw_update_swapped', $this->id );
			$this->set( array( 'step' => 'migrating' ) );
			$failed = Migrate::run( (array) Releases::items( $this->r ), $this->pass, $this->admin, fn( int $t ) => $this->before( $t ) );
			if ( null !== $failed ) {
				$this->rollback( 'migration_failed', "The update's migration failed. {$failed[1]}", array( 'check' => 'migration', 'status' => $failed[0], 'why' => $failed[1] ), null );
				return;
			}
			$this->set( array( 'step' => 'checking' ) );
			do_action( 'mw_update_migrated', $this->id );
			$after = $this->checks( $paths );
			if ( null !== $after['failed'] ) {
				$f = $after['failed'];
				$this->rollback( 'check_failed', "After the update, its check of {$f['check']} failed. {$f['why']}", $f, $after['checks'] );
				return;
			}
			$this->apply->tick( true );
			$why = After::run( Releases::after_actions( $this->r ) );
			// Recorded applied, as this process's, while maintenance is still on: if another process holds the update
			// now (Recovery, after this one's lease ran out), it's that one's, still in maintenance, to finish or roll
			// back; this one touches nothing more.
			Changes::raise();
			do_action( 'mw_update_recording', $this->id );
			if ( ! Releases::finish( $this->store, $this->id, 'applying', array( 'state' => 'applied', 'outcome' => 'applied', 'pass_hash' => null, 'checks' => Out::json( array( 'checks' => $after['checks'] ) ) ) + ( '' === $why ? array() : array( 'why' => $why ) ), $this->holder ) ) {
				return;
			}
			$this->applied = true; // from here on nothing rolls it back: the site is live with it
			$this->point->remove();
			PrivateDir::remove_tree( "{$this->dir}/in" );
			Releases::done( $this->lease, $this->holder, $this->id );
			$this->maintenance->off();
			Releases::history( $this->store, $this->id, $this->store->release( $this->id )['by_person'] ?? null );
			do_action( 'mw_update_applied', $this->id );
		} catch ( \Throwable $e ) {
			if ( $this->rolling ) {
				return; // a rollback that has begun is never begun again: it recorded how it ended, or left it to Recovery
			}
			if ( $this->applied ) {
				try {
					$this->maintenance->off(); // ended anyway, or by WordPress's ten minutes and the sweep: nothing names it now
				} catch ( \Throwable $again ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				}
				return;
			}
			if ( 'lease_lost' !== Failure::code( $e ) ) {
				$this->rollback( Failure::code( $e ), Releases::why( $e ), null, null );
			} // else: another holds the lease now; touching anything more could race it, and it finishes the update
		} finally {
			$this->end_admin();
		}
	}

	/**
	 * Recovery's: rolls back an update that stopped, and returns its state ('' when the rollback failed). The database
	 * is restored only while the update's own maintenance is still in force: once WordPress no longer honours it,
	 * visitors may have written since, so an update whose code was swapped is left exactly as it's found and held for a
	 * person (state held, code maintenance_lapsed): it stays named (blocked_by), and nothing else is applied until a
	 * person has dealt with it.
	 */
	public function recover(): string {
		$step = (string) ( $this->store->release( $this->id )['step'] ?? '' );
		if ( in_array( $step, self::SWAPPED, true ) && ! self::in_force( $this->id ) ) {
			return $this->hold();
		}
		try {
			return $this->rollback( 'stopped', 'The update stopped before it finished (its process ended, or it lost the site\'s lease).', null, null, true );
		} finally {
			$this->end_admin();
		}
	}

	/** Whether this update's maintenance is in force now: our .maintenance, naming it, and not past WordPress's ten minutes. */
	public static function in_force( string $id ): bool {
		if ( Maintenance::current() !== $id ) {
			return false;
		}
		clearstatcache( true, Maintenance::path() );
		$at = @filemtime( Maintenance::path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false !== $at && time() - $at < self::MAINTENANCE_LIFE;
	}

	/** The update left as it's found, held for a person: recorded, its lapsed maintenance removed, the lease given up. */
	private function hold(): string {
		Changes::raise();
		$ok = Releases::finish( $this->store, $this->id, 'reversing', array(
			'state'     => 'held',
			'code'      => 'maintenance_lapsed',
			'why'       => "The update stopped part-way after its code was swapped, and its maintenance ended before it could be rolled back: visitors may have written since, so nothing was put back, and the site is as the update left it. A person handles it; no other release or update is applied until then.",
			'pass_hash' => null,
		), $this->holder );
		try {
			Maintenance::remove( $this->id ); // WordPress no longer honours it anyway
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		}
		$this->lease->release( $this->holder ); // still named active (Releases::ACTIVE): blocked_by says so
		return $ok ? 'held' : '';
	}

	/** The update's administrator session ended (Loopback::admin). */
	private function end_admin(): void {
		$admin       = $this->admin;
		$this->admin = null;
		Loopback::end( $admin );
	}

	/**
	 * Rolls the update back from wherever it got, and records how it ended. Returns the state written, or '' when the
	 * rollback failed (the update stays active for Recovery) or another process has the update now.
	 *
	 * @param ?array $failed The check, or migration, that failed.
	 * @param ?array $checks The checks' answers after the update, when they ran.
	 */
	private function rollback( string $code, string $why, ?array $failed, ?array $checks, bool $recovery = false ): string {
		$from    = $recovery ? 'reversing' : 'applying';
		$step    = (string) ( $this->store->release( $this->id )['step'] ?? '' );
		$swapped = in_array( $step, self::SWAPPED, true );
		$again   = null;
		$this->rolling = true;
		do_action( 'mw_update_rolling_back', $this->id );
		try {
			if ( '' === $this->pass ) {
				try {
					$this->pass = $this->maintenance->on(); // this process's own pass (Recovery's), and maintenance renewed
					$this->set( array( 'pass_hash' => $this->maintenance->hash() ), $from );
				} catch ( \Throwable $no ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
					// Another tool's maintenance is on (it keeps visitors out), or it can't be written: putting the site
					// back as it was matters more, and goes on.
				}
			} else {
				$this->tick_rollback( true );
			}
			$n = $this->apply->reverse(); // code folders and files back as they were (PHP's compiled code reset)
			if ( $swapped ) {
				if ( 'restored' !== $step ) {
					$this->point->restore( fn() => $this->tick_rollback(), function ( array $restored ) use ( $from ): void {
						// Noted the moment the tables are in, with what the restore had left to do, so a rollback after a
						// stop here finishes that (RestorePoint::repair) and never restores again.
						$this->set( array( 'step' => 'restored', 'restored_names' => Out::json( $restored ) ), $from );
						do_action( 'mw_update_restored', $this->id );
					} );
				} else {
					$this->tick_rollback( true );
					$this->point->repair( (array) json_decode( (string) ( $this->store->release( $this->id )['restored_names'] ?? '' ), true ) );
				}
				wp_cache_flush(); // what this process (and any object cache) held is from before the restore
			}
			Files::opcache();
			do_action( 'mw_update_reversed', $this->id );
			if ( $swapped ) {
				$this->end_admin(); // gone with the restore anyway
				$this->admin = Loopback::admin();
				$again       = $this->checks( Releases::check_paths( $this->r ) );
			}
			$this->apply->tick( true );
			After::run( Releases::after_actions( $this->r ) );
		} catch ( \Throwable $e ) {
			if ( 'lease_lost' !== Failure::code( $e ) ) {
				Changes::raise();
				$this->store->set( $this->id, array( 'code' => $code, 'why' => substr( "{$why} Rolling it back failed: " . Releases::why( $e ) . ' The next run tries again.', 0, 900 ) ), array( $from ), $this->holder );
			}
			return ''; // still active, and maintenance on until it runs out: Recovery finishes it
		}
		Changes::raise();
		$still = null === $again || null === $again['failed'] ? '' : " After the rollback, the check of {$again['failed']['check']} fails too: {$again['failed']['why']}";
		$what  = $swapped ? "{$why} The update was rolled back: its code swapped back and the database restored from the restore point.{$still}" : "Nothing was changed: {$why}";
		$state = $recovery ? ( $n['changed_since'] ? 'partly_reversed' : 'reversed' ) : 'failed';
		$done  = array_filter( array( 'checks' => $checks, 'rollback_checks' => $again['checks'] ?? null, 'failed_check' => $failed ), static fn( $v ) => null !== $v );
		// Its outcome recorded (as this process's only) while maintenance is still on; then maintenance off.
		try {
			do_action( 'mw_update_rollback_recording', $this->id );
			$ok = Releases::finish( $this->store, $this->id, $from, array(
				'state'     => $state,
				'code'      => $code,
				'why'       => substr( $what, 0, 900 ),
				'pass_hash' => null,
				'checks'    => $done ? Out::json( $done ) : null,
			) + ( $swapped ? array( 'outcome' => 'rolled_back' ) : array() ), $this->holder );
		} catch ( \Throwable $e ) {
			return ''; // not recorded: still active, and in maintenance, for Recovery to finish (its database restored already, it won't be again)
		}
		if ( ! $ok ) {
			return ''; // another process has the update now: it's that one's to finish
		}
		try {
			$this->point->remove();
			PrivateDir::remove_tree( "{$this->dir}/in" );
			Releases::done( $this->lease, $this->holder, $this->id );
			History::forget_release( $this->id ); // what it wrote (its migration's requests) is undone
			do_action( 'mw_update_rolled_back', $this->id );
		} finally {
			try {
				$this->maintenance->off();
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				// left to WordPress's ten minutes and the sweep: nothing names the update as running any more
			}
		}
		return $state;
	}
}
