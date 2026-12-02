<?php
/**
 * Pausing the site for a move's final copy (the agreed design: Design/System.md, Managed Word Plugin: "pause and resume
 * the site for a move's final copy (hosting)"; the move's flow: "At a time the customer chooses, the plugin pauses the
 * old site, and the final copy is taken and checked. If anything fails, the old site is resumed."). Two operations, for
 * hosting only:
 *   site.pause   {until, reason?}: the site paused until now + until seconds (60 to 86400), or a pause on now moved
 *                to end then, longer or shorter (when it began is kept)
 *   site.pause   {moved: true}: once the move has succeeded and the domain points at the new host, the old site
 *                paused for good: no end (Maintenance::FOREVER), so it stays closed with nothing renewing it, and a
 *                later site.pause never shortens it; site.get says moved
 *   site.resume  the pause ended now (a moved site's too, while its keys exist); a site that isn't paused answers
 *                its state
 * Hosting renews an ordinary pause while it waits for the domain to switch, then makes it moved and revokes the old
 * site's keys (key.delete), after which nothing can resume it.
 *
 * The pause is one option, OPTION (JSON: until, since, reason), autoloaded ('yes': WordPress 6.5 loads only that; 6.6
 * and later load it too), so every request knows it without a query;
 * what must not race (starting one, ending one) reads and writes it in the database itself. It never travels in a pull.
 *
 * While paused:
 * - visitors get a 503 with Retry-After from the update's own maintenance gate (Update\Maintenance::pause()): only the
 *   plugin's signed route, stream.php and its fallback get through, so the destination's final pull and site.get still
 *   work. Its time is set so WordPress honours it until the pause's end exactly and not a second after, with nothing
 *   renewing it; a request that runs the plugin while paused puts it back if something removed it;
 * - scheduled tasks don't run (nor while a restore is applying or stopped part-way: held_why()): wp-cron.php is behind the gate, requests let through never spawn it (the gate's
 *   DISABLE_WP_CRON), no event is ever ready (pre_get_ready_cron_jobs, which wp cron event run --due-now and other
 *   runners ask), and WP-CLI's wp cron event run is refused outright;
 * - Action Scheduler doesn't run (no batch allowed, no async request, wp action-scheduler run refused);
 * - release.apply, update.apply and reservation.create are refused as busy, the pause named (refuse()); pulls run, and
 *   take the site's lease as usual. The pause itself never holds the lease: it refuses to start while a release, an
 *   update, a recovery or a reservation holds it, while a release or update that stopped part-way is still named
 *   (held, or still to be put back: refused with blocked_by), or while an update's or another tool's maintenance is on.
 *   Recovery waits while the site is paused, and runs once it resumes or the pause runs out.
 * Starting a pause and taking the lease for a change race safely: each writes its own record first and reads the
 *   other's after (the pause its option, then the lease; a release or update the lease, then the option), so at least
 *   one of them sees the other and gives way.
 *
 * A pause that runs out ends itself on the next request or cron run that loads the plugin, exactly as site.resume does:
 * the maintenance file removed (WordPress already ignores it). Mail isn't held: it writes nothing to the copy, and mail
 * held on the old site would be stranded there once the move succeeds. Only
 * the request that removes the option (a conditional DELETE) ends it, so two never both do. The history records the
 * pause and its end (entity site, actions pause and resume), as the request's person or Managed Word.
 */

namespace ManagedWord\Plugin\Pause;

use ManagedWord\Plugin\History\Entry;
use ManagedWord\Plugin\History\Journal;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Store;
use ManagedWord\Plugin\Schema;
use ManagedWord\Plugin\Update\Maintenance;

final class Pause {

	const OPTION = 'mw_pause';

	/** The longest and shortest pause, in seconds. */
	const MIN = 60;
	const MAX = 86400;

	/** The lease's holders that never keep a pause from starting: pulls (a move's final pull runs while it's paused). */
	const LETS_PAUSE = array( 'pull.create' );

	public static function register( Ops $ops ): void {
		$ops->add( 'site.pause', array( 'hosting' ), static fn( array $a, array $r ): array => self::pause( ! empty( $a['moved'] ) ? null : (int) $a['until'], isset( $a['reason'] ) ? (string) $a['reason'] : null, isset( $r['by'] ) ? (string) $r['by'] : null ) );
		$ops->add( 'site.resume', array( 'hosting' ), static fn( array $a, array $r ): array => self::resume( isset( $r['by'] ) ? (string) $r['by'] : null ) );
		add_filter( 'pre_get_ready_cron_jobs', static fn( $pre ) => null !== self::held_why() ? array() : $pre, PHP_INT_MAX );
		add_filter( 'action_scheduler_queue_runner_concurrent_batches', static fn( $n ) => null !== self::held_why() ? 0 : $n, PHP_INT_MAX );
		add_filter( 'action_scheduler_allow_async_request_runner', static fn( $ok ) => null !== self::held_why() ? false : $ok, PHP_INT_MAX );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			foreach ( array( 'cron event run', 'action-scheduler run' ) as $command ) {
				\WP_CLI::add_hook( "before_invoke:{$command}", static function () use ( $command ): void {
					$why = self::held_why( true );
					if ( null !== $why ) {
						\WP_CLI::error( "{$why}, so {$command} doesn't run." );
					}
				} );
			}
		}
		self::boot();
	}

	/* ------------------------------------------------------------------------------------------ state */

	/**
	 * The pause as stored, whether or not it has run out: [ until, since, reason, moved, json (the stored value) ], or
	 * null. A moved site's pause ends at Maintenance::FOREVER. $fresh reads the database itself; otherwise WordPress's
	 * autoloaded options, with no query.
	 *
	 * @return ?array{until: int, since: int, reason: ?string, moved: bool, json: string}
	 */
	public static function stored( bool $fresh = false ): ?array {
		global $wpdb;
		if ( $fresh ) {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		} else {
			$all = function_exists( 'wp_load_alloptions' ) ? wp_load_alloptions() : array();
			$raw = $all[ self::OPTION ] ?? null;
		}
		$v = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $v ) || ! is_int( $v['until'] ?? null ) || ! is_int( $v['since'] ?? null ) ) {
			return null;
		}
		return array( 'until' => $v['until'], 'since' => $v['since'], 'reason' => isset( $v['reason'] ) ? (string) $v['reason'] : null, 'moved' => true === ( $v['moved'] ?? null ), 'json' => (string) $raw );
	}

	/**
	 * The pause on now (not yet run out), or null.
	 *
	 * @return ?array{until: int, since: int, reason: ?string, json: string}
	 */
	public static function state( bool $fresh = false ): ?array {
		$s = self::stored( $fresh );
		return null !== $s && $s['until'] > time() ? $s : null;
	}

	public static function paused( bool $fresh = false ): bool {
		return null !== self::state( $fresh );
	}

	/**
	 * Why the site is held, so no scheduled task or queued action runs, or null: paused, or a restore applying or stopped
	 * part-way (Restore\Restores::ACTIVE names it: its database and files are the backup's, or on their way to it, and
	 * nothing may write meanwhile). Both are autoloaded, so asking costs nothing; $fresh reads the database itself.
	 */
	public static function held_why( bool $fresh = false ): ?string {
		$now = self::state( $fresh );
		if ( null !== $now ) {
			return 'The site is paused ' . self::how_long( $now );
		}
		global $wpdb;
		$restore = $fresh ? $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", \ManagedWord\Plugin\Restore\Restores::ACTIVE ) ) : get_option( \ManagedWord\Plugin\Restore\Restores::ACTIVE );
		return is_string( $restore ) && preg_match( \ManagedWord\Plugin\Restore\Restores::ID_RE, $restore ) ? "The site is being restored from a backup ({$restore})" : null;
	}

	/** @return array<string, mixed> The pause as the contracts give it: until, or moved for a moved site's; since, reason. */
	public static function describe( array $s ): array {
		return ( $s['moved'] ? array( 'moved' => true ) : array( 'until' => gmdate( 'Y-m-d\TH:i:s\Z', $s['until'] ) ) ) + array( 'since' => gmdate( 'Y-m-d\TH:i:s\Z', $s['since'] ) ) + ( null === $s['reason'] ? array() : array( 'reason' => $s['reason'] ) );
	}

	/** How long the pause lasts, in words. */
	private static function how_long( array $s ): string {
		return $s['moved'] ? 'for good (the site has moved)' : 'until ' . gmdate( 'H:i:s', $s['until'] ) . ' UTC';
	}

	/** site.get's part: the pause on now, if any, and the work still running. */
	public static function report(): array {
		$s = self::state();
		return null === $s ? array() : array( 'paused' => self::describe( $s ), 'running' => self::running(), 'settle' => self::settle() );
	}

	/**
	 * The longest, in seconds, a web request can still be running from before the pause: the largest of PHP's
	 * max_execution_time, Action Scheduler's time limit (where it's installed) and WordPress's cron lock; null when PHP
	 * sets no limit. Work started from the command line (a system cron's wp cron event run, WP-CLI) can't be seen here:
	 * the caller waits at least this, and never less than 300 seconds, before the final copy.
	 */
	public static function settle(): ?int {
		$php = (int) ini_get( 'max_execution_time' );
		if ( $php <= 0 ) {
			return null;
		}
		$all = array( $php, defined( 'WP_CRON_LOCK_TIMEOUT' ) ? (int) WP_CRON_LOCK_TIMEOUT : 60 );
		if ( class_exists( 'ActionScheduler' ) || function_exists( 'as_schedule_single_action' ) ) {
			$all[] = (int) apply_filters( 'action_scheduler_queue_runner_time_limit', 30 );
		}
		return max( 0, ...$all );
	}

	/**
	 * Work that began before the pause and may still be writing, so hosting waits until none is before the final pull:
	 * WordPress's scheduled tasks (its doing_cron lock, as stored now, honoured as WordPress honours it for
	 * WP_CRON_LOCK_TIMEOUT), and Action Scheduler's actions in progress.
	 *
	 * @return array{cron: bool, queue: int}
	 */
	public static function running(): array {
		global $wpdb;
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( 'doing_cron', 'transient' );
			$lock = get_transient( 'doing_cron' );
		} else {
			$lock = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_doing_cron' ) );
		}
		$limit = defined( 'WP_CRON_LOCK_TIMEOUT' ) ? (int) WP_CRON_LOCK_TIMEOUT : 60;
		$cron  = is_numeric( $lock ) && (float) $lock > 0 && (float) $lock + $limit > microtime( true );
		$table = $wpdb->prefix . 'actionscheduler_actions';
		$queue = 0;
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			$queue = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE status = 'in-progress'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return array( 'cron' => $cron, 'queue' => $queue );
	}

	/**
	 * Refuses an operation as busy while the site is paused, the pause named (read from the database itself: called
	 * after the operation has taken the lease, so a pause started meanwhile is seen). $before runs first (giving the
	 * lease back).
	 */
	public static function refuse( string $op, ?callable $before = null ): void {
		$s = self::state( true );
		if ( null === $s ) {
			return;
		}
		if ( null !== $before ) {
			$before();
		}
		throw new Refusal( 'busy', 'The site is paused' . ( null === $s['reason'] ? '' : " for a {$s['reason']}" ) . ' ' . self::how_long( $s ) . ", so {$op} waits.", array( 'paused' => self::describe( $s ) ) );
	}

	/* ------------------------------------------------------------------------------------------ operations */

	/**
	 * site.pause: pauses the site until now + $seconds, or moves the end of the pause on now; with $seconds null (moved),
	 * pauses it for good, as a site that has moved stays. A moved site's pause is never shortened by another site.pause.
	 */
	public static function pause( ?int $seconds, ?string $reason, ?string $by ): array {
		if ( ! Schema::current() ) {
			throw new Refusal( 'busy', "The plugin's tables are being brought up to date: try again shortly." );
		}
		$moved   = null === $seconds;
		$seconds = $moved ? 0 : max( self::MIN, min( self::MAX, $seconds ) );
		self::end_if_over(); // a pause that ran out and wasn't ended yet ends first, as it would have
		$was = self::state( true );
		if ( null !== $was && $was['moved'] ) {
			return self::answer(); // moved: it stays as it is
		}
		if ( null === $was ) {
			self::lease_free();
			self::none_stopped();
			\ManagedWord\Plugin\Restore\Restores::refuse( 'site.pause' ); // a restore stopped part-way: its maintenance is on, and it's finished first
		}
		$cur = Maintenance::current();
		if ( '' === $cur || ( null !== $cur && Maintenance::PAUSE !== $cur ) ) {
			throw new Refusal( 'busy', '' === $cur ? 'The site is in maintenance by another tool (WordPress updating itself, perhaps): try again later.' : 'An update is being applied to the site: try again once it has finished.' );
		}
		$now  = time();
		$want = array( 'until' => $moved ? Maintenance::FOREVER : $now + $seconds, 'since' => null === $was ? $now : $was['since'] ) + ( null !== ( $reason ?? $was['reason'] ?? null ) ? array( 'reason' => $reason ?? $was['reason'] ) : array() ) + ( $moved ? array( 'moved' => true ) : array() );
		$json = (string) wp_json_encode( $want );
		self::write( $json, null === $was ? null : $was['json'] );
		do_action( 'mw_pause_written' ); // for tests: the window in which a release or update could take the lease
		if ( null === $was ) {
			try {
				self::lease_free(); // read after the pause was written, before any maintenance file is touched
			} catch ( Refusal $e ) {
				self::unwrite( $json ); // a release or update took the lease meanwhile: it goes on, and its files are its own
				throw $e;
			}
		}
		try {
			Maintenance::pause( $want['until'] );
		} catch ( \Throwable $e ) {
			if ( null === $was ) {
				self::unwrite( $json );
				try {
					Maintenance::remove( Maintenance::PAUSE );
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- sweep() removes it once no pause names it
				}
			} else {
				try {
					self::write( $was['json'], $json ); // the end it had, which its file still says
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- boot() puts the file right by the pause stored
				}
			}
			throw $e instanceof Refusal ? $e : new Refusal( 'failed', self::why( $e ) );
		}
		self::record( 'pause', self::who( $by ), $moved ? array( 'moved' ) : array() );
		return self::answer();
	}

	/** site.resume: ends the pause now. */
	public static function resume( ?string $by ): array {
		$resumed = false;
		for ( $i = 0; $i < 3; $i++ ) {
			$s = self::stored( true );
			if ( null === $s ) {
				break;
			}
			if ( self::end( $s, self::who( $by ), $s['until'] > time() ? 'resume' : 'expired' ) ) {
				$resumed = $s['until'] > time();
				break;
			}
		}
		try {
			if ( Maintenance::PAUSE === Maintenance::current() && null === self::stored( true ) ) {
				Maintenance::remove( Maintenance::PAUSE ); // ended, but its maintenance couldn't be removed then: again now
			}
		} catch ( \Throwable $e ) {
			throw new Refusal( 'failed', 'The pause has ended, but ' . lcfirst( self::why( $e ) ) );
		}
		return array( 'resumed' => $resumed );
	}

	/** site.pause's answer: the pause on now, and the work still running. */
	private static function answer(): array {
		$s = self::state( true );
		return ( null === $s ? array() : array( 'paused' => self::describe( $s ) ) ) + array( 'running' => self::running(), 'settle' => self::settle() );
	}

	/* ------------------------------------------------------------------------------------------ the work */

	/**
	 * On every run of the plugin: a pause that has run out is ended, and while one is on, its maintenance is put back
	 * if something removed it, or its time set right if it no longer says the pause's end (a file restored or copied, a
	 * time that couldn't be set). Only a request the gate lets through, or WP-CLI, gets here while it's in force.
	 */
	public static function boot(): void {
		$s = self::stored();
		if ( null === $s ) {
			return;
		}
		if ( $s['until'] <= time() ) {
			self::end_if_over();
			return;
		}
		$cur = Maintenance::current();
		if ( null === $cur || ( Maintenance::PAUSE === $cur && Maintenance::pause_ends() !== $s['until'] ) ) {
			$s = self::state( true ); // as the database holds it now: another request may have ended or moved it since this one loaded
			if ( null === $s || Maintenance::pause_ends() === $s['until'] ) {
				return;
			}
			try {
				Maintenance::pause( $s['until'] );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- tried again by the next request
			}
		}
	}

	/** A pause that has run out, ended as site.resume ends one (by Managed Word). */
	public static function end_if_over(): void {
		$s = self::stored( true );
		if ( null !== $s && $s['until'] <= time() ) {
			self::end( $s, array( 'managedword', '', '', '' ), 'expired' );
		}
	}

	/**
	 * Ends the pause read ($s): the option removed only if it's still that pause (so of two at once only one ends it),
	 * then its maintenance, then the history told. False when it had changed (extended, or ended by another).
	 */
	private static function end( array $s, array $who, string $how ): bool {
		global $wpdb;
		$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION, $s['json'] ) );
		self::forget();
		if ( false === $n ) {
			throw new Refusal( 'failed', "The pause couldn't be ended: the database refused." );
		}
		if ( 1 !== (int) $n ) {
			return false;
		}
		self::record( 'resume', $who );
		try {
			Maintenance::remove( Maintenance::PAUSE );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- resume() and sweep() try again; WordPress ignores it once the pause's end has passed
			if ( 'resume' === $how ) {
				throw new Refusal( 'failed', 'The pause has ended, but ' . lcfirst( self::why( $e ) ) );
			}
		}
		return true;
	}

	/** Refuses as busy while anything but a pull holds the site's lease (a release, an update, a recovery, a reservation). */
	private static function lease_free(): void {
		$held = Lease::wordpress()->held( time() );
		if ( null !== $held && ! in_array( (string) $held['op'], self::LETS_PAUSE, true ) ) {
			throw new Refusal( 'busy', "The site is busy with {$held['op']} until " . gmdate( 'H:i:s', (int) $held['until'] ) . ' UTC, so it can\'t be paused yet.' );
		}
	}

	/**
	 * Refuses as busy, the release named (blocked_by), while a release or update that stopped part-way is still named
	 * (Releases::ACTIVE): held for a person, or still to be put back. Recovery doesn't run while the site is paused, so
	 * a pause now would leave it waiting.
	 */
	private static function none_stopped(): void {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Releases::ACTIVE ) );
		if ( ! is_string( $id ) || ! preg_match( Releases::ID_RE, $id ) ) {
			return;
		}
		$r = Releases::with( static fn( Db $db, Store $store ): ?array => $store->release( $id ) );
		if ( null === $r || ! in_array( $r['state'], array( 'applying', 'reversing', 'held' ), true ) ) {
			return;
		}
		$why = (string) ( $r['why'] ?? '' );
		throw new Refusal( 'busy', ( str_starts_with( $id, 'upd_' ) ? 'An update' : 'A release' ) . " stopped part-way here and is {$r['state']}: the site can't be paused until it's dealt with.", array( 'blocked_by' => array( 'release' => $id, 'why' => '' !== $why ? substr( $why, 0, 900 ) : 'It stopped part-way, and is reversed the next time the plugin runs.' ) ) );
	}

	/** Writes the pause, checked: replacing $was (the stored value read) when there's one. */
	private static function write( string $json, ?string $was ): void {
		global $wpdb;
		$n = null === $was
			? $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'yes'", self::OPTION, $json ) )
			: $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $json, self::OPTION, $was ) );
		self::forget();
		if ( false === $n || ( self::stored( true )['json'] ?? null ) !== $json ) { // as written (an UPDATE to the same value changes no row)
			throw new Refusal( null === $was ? 'failed' : 'busy', null === $was ? "The pause couldn't be recorded: the database refused." : 'The pause was changed by another request at the same moment: try again.' );
		}
	}

	/** Removes a pause just written, if it's still that one. */
	private static function unwrite( string $json ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION, $json ) );
		self::forget();
	}

	/** WordPress's cached options forgotten, so this request reads the pause as it's stored now. */
	private static function forget(): void {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Who an operation's change is: the request's person (or the agent's run), else Managed Word. */
	private static function who( ?string $by ): array {
		[ $type, $actor ] = Entry::ours( $by );
		return array( $type, $actor, '', '' );
	}

	/** The pause or its end in the site's history (entity site). */
	private static function record( string $action, array $who, array $parts = array() ): void {
		try {
			Journal::record( 'site', $action, $parts, 'plugin:managedword', $who );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the history's problem is never the pause's
		}
	}

	/** A failure's reason, without a path. */
	private static function why( \Throwable $e ): string {
		return $e instanceof Failure || $e instanceof Refusal ? $e->getMessage() : 'Something went wrong while pausing or resuming the site.';
	}
}
