<?php
/**
 * The site's history, as it's written: every change on the site, who made it and which code, kept 90 days in
 * {prefix}mw_journal (Schema), one row per entry (Entry: writes by the same actor and source to the same thing within
 * ten minutes are one entry). What changed is recorded, never its values: the only personal data kept is the login of
 * the site's own user who made a change.
 *
 * Who (actor()), checked in this order:
 * - a change made through Managed Word: during a signed request (Request\Router), a release or an update applying, or
 *   an update's own requests (its pass through maintenance): who the request's by names (Entry::ours: a person, their
 *   person ID; the agent, its run's ID), or managedword when it names no one (a scheduled update); with the release's
 *   or update's ID;
 * - queue: Action Scheduler running an action; cron: WordPress's scheduled tasks; cli: WP-CLI;
 * - person: someone signed in to the site (their user ID and login, never their email);
 * - rest: the REST API or XML-RPC with no one signed in; visitor: anyone else.
 * The site's user, when there is one, is recorded with any kind but Managed Word's.
 *
 * Which code (source()): the innermost plugin, theme or must-use plugin on the call stack, from a backtrace of at most
 * FRAMES frames without arguments, taken only for a write that is recorded; wordpress when there's none. This plugin's
 * own frames are passed over.
 *
 * Writes are gathered in the request (at most BUFFER entries, none older than AGE seconds) and written when it ends,
 * each joined to its entry in the table when one of the same actor, source and thing began within the window. A write
 * that fails is never the site's failure: the history's last problem is kept (PROBLEM) and shown on its screen.
 */

namespace ManagedWord\Plugin\History;

use ManagedWord\Plugin\Ids;
use ManagedWord\Plugin\Plugin;
use ManagedWord\Plugin\Release\Releases;

final class Journal {

	const TABLE   = 'mw_journal';
	const PROBLEM = 'mw_history_problem';

	const FRAMES = 40;
	const BUFFER = 100;
	const AGE    = 30.0;

	/** @var array<string, array<string,mixed>> what this request has written, not yet in the table */
	private static array $buffer = array();

	private static ?float $oldest = null;

	/** While the history writes itself, nothing it does is recorded. */
	private static bool $writing = false;

	private static bool $registered = false;

	/** @var ?array{by: ?string, release: ?string} a change made through Managed Word, while one is */
	private static ?array $context = null;

	/** @var ?array{by: ?string, release: ?string}|false an update's own request, found once (false: it isn't one) */
	private static $update = null;

	/** How deep Action Scheduler is in running actions. */
	private static int $queue = 0;

	/** @var ?array{0: string[], 1: string[], 2: string[], 3: string[]} own, plugins, mu-plugins, themes folders */
	private static ?array $dirs = null;

	private static bool $problem = false;

	public static function table(): string {
		return $GLOBALS['wpdb']->prefix . self::TABLE;
	}

	/** Action Scheduler's actions and its runner's batches, counted in and out: what's written meanwhile is the queue's. */
	public static function register(): void {
		add_action( 'action_scheduler_before_execute', static function (): void {
			++self::$queue;
		}, 0 );
		$out = static function (): void {
			self::$queue = max( 0, self::$queue - 1 );
		};
		add_action( 'action_scheduler_after_execute', $out, PHP_INT_MAX );
		add_action( 'action_scheduler_failed_execution', $out, PHP_INT_MAX );
		// The queue runner's batch: what it writes between actions (claims, logs, clean-up) is the queue's too.
		add_action( 'action_scheduler_before_process_queue', static function (): void {
			++self::$queue;
		}, 0 );
		add_action( 'action_scheduler_after_process_queue', $out, PHP_INT_MAX );
	}

	/* ------------------------------------------------------------------------------------------ who */

	/**
	 * From here on, until done(), changes are made through Managed Word: by whoever the request's by names (or no one),
	 * in a release or update when one is named.
	 */
	public static function through( ?string $by, ?string $release = null ): void {
		self::flush(); // what came before is someone else's
		self::$context = array( 'by' => $by, 'release' => $release );
	}

	/** The release or update the changes from here on are made in (the request's person kept). */
	public static function in_release( ?string $release ): void {
		self::flush();
		self::$context = array( 'by' => self::$context['by'] ?? null, 'release' => $release );
	}

	public static function done(): void {
		self::flush();
		self::$context = null;
	}

	/**
	 * What's known of who's making a write now, without asking WordPress anything that could sign someone in:
	 * [ kind, the site's user (null while WordPress hasn't settled who it is), actor, release ]. The kind is final for
	 * Managed Word's own (person, agent, managedword), queue, cron and cli; web becomes person, rest or visitor once the
	 * user is known (resolve(), when the entries are written).
	 *
	 * @return array{0: string, 1: ?int, 2: string, 3: string}
	 */
	public static function facts(): array {
		$ours = self::$context ?? self::update();
		if ( null !== $ours ) {
			[ $type, $actor ] = Entry::ours( $ours['by'] ?? null );
			return array( $type, 0, $actor, (string) ( $ours['release'] ?? '' ) );
		}
		$user = $GLOBALS['current_user'] ?? null; // set once WordPress has settled who's signed in; reading it asks nothing
		$uid  = $user instanceof \WP_User ? (int) $user->ID : null;
		if ( self::$queue > 0 ) {
			return array( 'queue', $uid, '', '' );
		}
		if ( function_exists( 'wp_doing_cron' ) ? wp_doing_cron() : defined( 'DOING_CRON' ) ) {
			return array( 'cron', $uid, '', '' );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return array( 'cli', $uid, '', '' );
		}
		return array( 'web', $uid, '', '' );
	}

	/**
	 * An entry's who, decided when it's written: the user WordPress settled on (asked now only if it hadn't when the
	 * write was made, and never while it's working out who's signed in), their login, and the kind for a web request.
	 *
	 * @return array{0: string, 1: string, 2: string} [ actor_type, actor, login ]
	 */
	private static function resolve( string $kind, ?int $uid, string $actor ): array {
		if ( in_array( $kind, array( 'person', 'agent', 'managedword' ), true ) ) {
			return array( $kind, $actor, '' ); // Managed Word's own (facts() gives web, never person, for the site's users)
		}
		$uid ??= self::user_now();
		$user  = $uid > 0 ? get_userdata( $uid ) : false;
		$login = $user ? self::login( (string) $user->user_login ) : '';
		$who   = $uid > 0 ? "user:{$uid}" : '';
		if ( 'web' === $kind ) {
			$kind = $uid > 0 ? 'person' : ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ? 'rest' : 'visitor' );
		}
		return array( $kind, $who, $login );
	}

	/** The site's user now, when it's safe to ask: never while WordPress is working out who it is, nor before plugins load. */
	private static function user_now(): int {
		if ( ! function_exists( 'wp_get_current_user' ) || ! did_action( 'plugins_loaded' ) || doing_filter( 'determine_current_user' ) ) {
			return 0;
		}
		return (int) wp_get_current_user()->ID;
	}

	/** A login as the history keeps it: never an email address (some sites' logins are), which is kept empty. */
	public static function login( string $login ): string {
		return is_email( $login ) ? '' : mb_substr( $login, 0, 60 );
	}

	/**
	 * An update's own request (its migration, its checks): its pass let through maintenance (Update\Maintenance defines
	 * MW_MAINTENANCE pass only for the update's own pass): the update applying now, and the person behind it.
	 */
	private static function update(): ?array {
		if ( null === self::$update ) {
			self::$update = false;
			if ( defined( 'MW_MAINTENANCE' ) && 'pass' === MW_MAINTENANCE ) {
				global $wpdb;
				$id = get_option( Releases::ACTIVE );
				if ( is_string( $id ) && preg_match( Releases::ID_RE, $id ) ) {
					$by           = $wpdb->get_var( $wpdb->prepare( 'SELECT by_person FROM `' . $wpdb->prefix . 'mw_release_list` WHERE release_id = %s', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
					self::$update = array( 'by' => is_string( $by ) && '' !== $by ? $by : null, 'release' => $id );
				}
			}
		}
		return false === self::$update ? null : self::$update;
	}

	/** Which code is writing: the innermost plugin, theme or must-use plugin on the stack, or wordpress. */
	public static function source(): string {
		self::$dirs ??= self::dirs();
		[ $own, $plugins, $mu, $themes ] = self::$dirs;
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, self::FRAMES ) as $f ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( ! isset( $f['file'] ) ) {
				continue;
			}
			$file = str_replace( '\\', '/', (string) $f['file'] );
			foreach ( $own as $d ) {
				if ( str_starts_with( $file, $d ) ) {
					continue 2;
				}
			}
			foreach ( array( 'plugin' => $plugins, 'mu-plugin' => $mu, 'theme' => $themes ) as $kind => $roots ) {
				foreach ( $roots as $d ) {
					if ( str_starts_with( $file, $d ) ) {
						$name = explode( '/', substr( $file, strlen( $d ) ), 2 )[0];
						return Entity::fit( $kind . ':' . ( 'theme' === $kind ? $name : preg_replace( '/\.php$/', '', $name ) ) );
					}
				}
			}
		}
		return 'wordpress';
	}

	/** @return array{0: string[], 1: string[], 2: string[], 3: string[]} each folder as given and as it really is, with a trailing slash */
	private static function dirs(): array {
		$both = static function ( string $d ): array {
			if ( '' === $d ) {
				return array();
			}
			$d    = rtrim( str_replace( '\\', '/', $d ), '/' );
			$real = realpath( $d );
			$out  = array( $d . '/' );
			if ( false !== $real && str_replace( '\\', '/', $real ) !== $d ) {
				$out[] = rtrim( str_replace( '\\', '/', $real ), '/' ) . '/';
			}
			return $out;
		};
		return array(
			$both( Plugin::dir() ),
			$both( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' ),
			$both( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '' ),
			$both( function_exists( 'get_theme_root' ) ? (string) get_theme_root() : ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/themes' : '' ) ),
		);
	}

	/* ------------------------------------------------------------------------------------------ writing */

	/**
	 * A write to a thing: recorded in this request's entries, to be written when it ends.
	 *
	 * @param string[] $parts What in it was written (column names, meta:<key>, terms:<taxonomy>, file:<path>).
	 * @param ?array{0: string, 1: string, 2: string, 3: string} $who actor(), when the caller knows it already
	 */
	public static function record( string $entity, string $action, array $parts = array(), ?string $source = null, ?array $who = null ): void {
		if ( self::$writing ) {
			return;
		}
		$t                        = microtime( true );
		$now                      = Entry::now( $t );
		if ( null !== $who ) {
			[ $type, $actor, $login, $release ] = $who; // decided already (a release's own changes)
			$uid                                = -1;
		} else {
			[ $type, $uid, $actor, $release ] = self::facts();
			$login                            = '';
		}
		$source                 ??= self::source();
		$entity                   = Entity::fit( $entity );
		$key                      = "{$entity}\0{$type}\0" . ( $uid ?? '?' ) . "\0{$actor}\0{$source}\0{$release}\0" . ( in_array( $action, Entry::OWN, true ) ? $action : '' );
		[ $parts, $more ]         = Entry::parts( array(), 0, $parts );
		$entry                    = array( 'first_at' => $now, 'at' => $now, 'count' => 1, 'parts' => $parts, 'more' => $more, 'action' => $action );
		if ( isset( self::$buffer[ $key ] ) && Entry::joins( self::$buffer[ $key ]['first_at'], $now ) ) {
			self::$buffer[ $key ] = Entry::merge( self::$buffer[ $key ], $entry );
		} else {
			if ( isset( self::$buffer[ $key ] ) ) {
				self::flush(); // its ten minutes are over: written, and a new one begun
			}
			self::$buffer[ $key ] = $entry + array( 'entity' => $entity, 'actor_type' => $type, 'uid' => $uid, 'actor' => $actor, 'login' => $login, 'source' => $source, 'release' => $release );
			self::$oldest       ??= $t;
		}
		if ( ! self::$registered ) {
			self::$registered = true;
			register_shutdown_function( array( self::class, 'flush' ) ); // after WordPress's own shutdown: its writes too
		}
		if ( count( self::$buffer ) >= self::BUFFER || $t - (float) self::$oldest > self::AGE ) {
			self::flush();
		}
	}

	/** This request's entries written to the table. */
	public static function flush(): void {
		if ( self::$writing || ! self::$buffer ) {
			return;
		}
		self::$writing = true;
		try {
			$buffer       = self::$buffer;
			self::$buffer = array();
			self::$oldest = null;
			// Who each is, decided now; entries that turn out to be the same actor's are one.
			$entries = array();
			foreach ( $buffer as $e ) {
				if ( -1 !== $e['uid'] ) {
					[ $e['actor_type'], $e['actor'], $e['login'] ] = self::resolve( $e['actor_type'], $e['uid'], $e['actor'] );
				}
				$key = "{$e['entity']}\0{$e['actor_type']}\0{$e['actor']}\0{$e['source']}\0{$e['release']}\0" . ( in_array( $e['action'], Entry::OWN, true ) ? $e['action'] : '' );
				if ( isset( $entries[ $key ] ) && Entry::joins( $entries[ $key ]['first_at'], $e['at'] ) ) {
					$entries[ $key ] = Entry::merge( $entries[ $key ], $e );
				} else {
					$entries[ isset( $entries[ $key ] ) ? $key . "\0" . count( $entries ) : $key ] = $e;
				}
			}
			foreach ( $entries as $e ) {
				self::write( $e );
			}
		} finally {
			self::$writing = false;
		}
	}

	/** One entry written: joined to the entry it continues, or inserted. */
	private static function write( array $e ): void {
		global $wpdb;
		$t     = self::table();
		$since = Entry::now( Entry::seconds( (string) $e['at'] ) - Entry::WINDOW );
		$own   = in_array( $e['action'], Entry::OWN, true ) ? $wpdb->prepare( 'action = %s', $e['action'] ) : "action NOT IN ('" . implode( "','", Entry::OWN ) . "')";
		// An object made in this request (a post, a user…: an ID never used before) has no entry to join: not looked for.
		$new   = 'insert' === $e['action'] && in_array( Entity::kind( (string) $e['entity'] ), array( 'post', 'user', 'term', 'comment', 'link' ), true );
		$was   = $new ? null : $wpdb->get_row( $wpdb->prepare( "SELECT id, first_at, `at`, count, parts, parts_more, action FROM `{$t}` WHERE entity = %s AND actor_type = %s AND actor = %s AND source = %s AND release_id = %s AND first_at >= %s AND {$own} ORDER BY id DESC LIMIT 1", $e['entity'], $e['actor_type'], $e['actor'], $e['source'], $e['release'], $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $new && '' !== $wpdb->last_error ) {
			self::problem( "The site's history couldn't be read: {$wpdb->last_error}" );
			return;
		}
		if ( is_array( $was ) && Entry::joins( (string) $was['first_at'], (string) $e['at'] ) ) {
			$done = self::join( $e, $was );
		} else {
			$done = $wpdb->insert( $t, array(
				'entry'      => Ids::make( 'hist', (int) floor( Entry::seconds( (string) $e['first_at'] ) * 1000 ) ),
				'first_at'   => $e['first_at'],
				'at'         => $e['at'],
				'kind'       => Entity::kind( (string) $e['entity'] ),
				'entity'     => $e['entity'],
				'parts'      => (string) wp_json_encode( $e['parts'] ),
				'parts_more' => $e['more'],
				'count'      => $e['count'],
				'action'     => $e['action'],
				'actor_type' => $e['actor_type'],
				'actor'      => $e['actor'],
				'login'      => $e['login'],
				'source'     => $e['source'],
				'release_id' => $e['release'],
			) );
		}
		if ( false === $done ) {
			self::problem( "The site's history couldn't be written: {$wpdb->last_error}" );
		}
	}

	/** How many times a join is tried again when another request joined the same entry meanwhile. */
	const RETRIES = 3;

	/**
	 * A write joined to its entry, as one atomic merge: the entry is written only if it's still as it was read (its
	 * count, which every join raises); when another request joined it meanwhile, it's read again (a locking read, so
	 * it's the latest) and merged again, so neither request's parts are lost. A request that flushes inside a
	 * transaction of its own code on MariaDB with innodb_snapshot_isolation (11.6 and later) gets an error instead of
	 * no row changed: that join is lost, and recorded as the history's problem. Returns what the last statement
	 * returned (false when the database refused it).
	 *
	 * @return int|bool
	 */
	private static function join( array $e, array $was ) {
		global $wpdb;
		$t = self::table();
		for ( $try = 0; ; $try++ ) {
			$parts  = json_decode( (string) $was['parts'], true );
			$merged = Entry::merge( array( 'first_at' => (string) $was['first_at'], 'at' => (string) $was['at'], 'count' => (int) $was['count'], 'parts' => is_array( $parts ) ? $parts : array(), 'more' => (int) $was['parts_more'], 'action' => (string) $was['action'] ), $e );
			$last   = $try >= self::RETRIES; // after that, written whatever it holds: a part may then be lost, never the write
			$done   = $wpdb->query( $wpdb->prepare( "UPDATE `{$t}` SET `at` = GREATEST(`at`, %s), count = count + %d, parts = %s, parts_more = %d, action = %s WHERE id = %d" . ( $last ? '' : ' AND count = %d' ), array_merge( array( $e['at'], $e['count'], (string) wp_json_encode( $merged['parts'] ), $merged['more'], $merged['action'], (int) $was['id'] ), $last ? array() : array( (int) $was['count'] ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( false === $done || $done > 0 || $last ) {
				return $done;
			}
			$again = $wpdb->get_row( $wpdb->prepare( "SELECT id, first_at, `at`, count, parts, parts_more, action FROM `{$t}` WHERE id = %d FOR UPDATE", (int) $was['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! is_array( $again ) ) {
				return false; // pruned meanwhile
			}
			$was = $again;
		}
	}

	/** Why the history couldn't be written, kept once a request for its screen (never a path: the database's words). */
	public static function problem( string $why ): void {
		if ( self::$problem ) {
			return;
		}
		self::$problem = true;
		update_option( self::PROBLEM, array( 'why' => mb_substr( $why, 0, 500 ), 'at' => gmdate( 'c' ) ), false );
	}

	/** Whether this request is writing the history itself (its own queries aren't the site's). */
	public static function writing(): bool {
		return self::$writing;
	}

	/** This request's entries not yet written, dropped (tests; a request whose changes were all rolled back). */
	public static function forget(): void {
		self::$buffer = array();
		self::$oldest = null;
	}

	/** Forgets what was found about the request (tests: one process plays several requests). */
	public static function reset(): void {
		self::forget();
		self::$context = null;
		self::$update  = null;
		self::$queue   = 0;
		self::$problem = false;
	}
}
