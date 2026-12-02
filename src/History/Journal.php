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
 * Writes are gathered in the request (at most CAP entries; writes past that are counted, and the count recorded) and
 * written when it ends, on the history's own database connection (flush()). A write that fails is never the site's
 * failure, and is never printed: the history's last problem is kept (PROBLEM) and shown on its screen.
 */

namespace ManagedWord\Plugin\History;

use ManagedWord\Plugin\Ids;
use ManagedWord\Plugin\Plugin;
use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Releases;

final class Journal {

	const TABLE   = 'mw_journal';
	const PROBLEM = 'mw_history_problem';

	const FRAMES = 40;

	/** The most entries a request holds: writes to anything more are only counted. */
	const CAP = 2000;

	/** @var array<string, array<string,mixed>> what this request has written, not yet in the table */
	private static array $buffer = array();

	/** Writes this request couldn't hold (CAP), counted. */
	/** @var array<string, int> writes this request couldn't hold (CAP), counted by the table they went to */
	private static array $dropped = array();

	/** While the history writes itself, nothing it does is recorded. */
	private static bool $writing = false;

	private static bool $registered = false;

	/** Whether flush has registered itself once more, for writes made by later shutdown functions. */
	private static bool $again = false;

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
		self::$context = array( 'by' => $by, 'release' => $release );
	}

	/** The release or update the changes from here on are made in (the request's person kept). */
	public static function in_release( ?string $release ): void {
		self::$context = array( 'by' => self::$context['by'] ?? null, 'release' => $release );
	}

	public static function done(): void {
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

	/**
	 * The plugin, theme or must-use plugin a file belongs to (plugin:<slug>, theme:<slug>, mu-plugin:<name>), managedword
	 * for this plugin's own, or null for anything else.
	 */
	public static function source_of( string $file ): ?string {
		self::$dirs ??= self::dirs();
		[ $own, $plugins, $mu, $themes ] = self::$dirs;
		foreach ( $own as $d ) {
			if ( str_starts_with( $file, $d ) ) {
				return 'managedword';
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
		return null;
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
	 * A write to a thing: recorded in this request's entries, to be written when it ends. At most CAP entries are held:
	 * a write to anything new past that is counted (dropped) instead, and the count written with the rest.
	 *
	 * @param string[] $parts What in it was written (column names, meta:<key>, terms:<taxonomy>, file:<path>).
	 * @param ?array{0: string, 1: string, 2: string, 3: string} $who [ actor_type, actor, login, release ], when the
	 *                                                              caller knows it already
	 */
	public static function record( string $entity, string $action, array $parts = array(), ?string $source = null, ?array $who = null ): void {
		if ( self::$writing ) {
			return;
		}
		if ( self::$profiling ) {
			$t0 = hrtime( true );
			try {
				self::$profiling = false;
				self::record( $entity, $action, $parts, $source, $who );
			} finally {
				self::$profiling = true;
				self::$profile['record'] += hrtime( true ) - $t0;
				++self::$profile['records'];
			}
			return;
		}
		$now = Entry::now();
		if ( null !== $who ) {
			[ $type, $actor, $login, $release ] = $who;
			$uid                                = -1;
		} else {
			[ $type, $uid, $actor, $release ] = self::facts();
			$login                            = '';
		}
		$source         ??= self::source();
		$entity           = Entity::fit( $entity );
		$key              = "{$entity}\0{$type}\0" . ( $uid ?? '?' ) . "\0{$actor}\0{$source}\0{$release}\0" . ( in_array( $action, Entry::OWN, true ) ? $action : '' );
		[ $parts, $more ] = Entry::parts( array(), 0, $parts );
		$entry            = array( 'first_at' => $now, 'at' => $now, 'count' => 1, 'parts' => $parts, 'more' => $more, 'action' => $action );
		if ( isset( self::$buffer[ $key ] ) && Entry::joins( self::$buffer[ $key ]['first_at'], $now ) ) {
			self::$buffer[ $key ] = Entry::merge( self::$buffer[ $key ], $entry );
			return;
		}
		if ( count( self::$buffer ) >= self::CAP ) {
			$table                   = self::table_of( $entity );
			self::$dropped[ $table ] = ( self::$dropped[ $table ] ?? 0 ) + 1; // memory is bounded: what can't be held is counted
			return;
		}
		if ( isset( self::$buffer[ $key ] ) ) {
			self::$buffer[ $key . "\0" . count( self::$buffer ) ] = self::$buffer[ $key ]; // its ten minutes are over: kept as it is
		}
		self::$buffer[ $key ] = $entry + array( 'entity' => $entity, 'actor_type' => $type, 'uid' => $uid, 'actor' => $actor, 'login' => $login, 'source' => $source, 'release' => $release );
		if ( ! self::$registered ) {
			self::$registered = true;
			register_shutdown_function( array( self::class, 'flush' ) ); // after WordPress's own shutdown: its writes too
		}
	}

	/**
	 * This request's entries written, when it ends (and when a test or a reader in the same request asks), through
	 * WordPress's own connection used raw, or the history's own (writer()), never printing an error. Writes by automatic actors (visitor, cron, queue, rest, cli) are one atomic upsert each, joined to the
	 * entry of their ten-minute window (upsert_key) with no read and no row held; a person's, the agent's and Managed
	 * Word's are joined exactly to the entry they continue (join()), found by one lookup for all of them.
	 */
	public static function flush(): void {
		if ( self::$writing || ( ! self::$buffer && ! self::$dropped ) ) {
			return;
		}
		if ( self::$profiling ) {
			$t0 = hrtime( true );
			try {
				self::$profiling = false;
				self::flush();
			} finally {
				self::$profiling = true;
				self::$profile['flush'] += hrtime( true ) - $t0;
			}
			return;
		}
		if ( self::$registered && ! self::$again ) {
			// Once more at the very end: what shutdown functions registered after the first record write is caught too.
			self::$again = true;
			register_shutdown_function( array( self::class, 'flush' ) );
		}
		if ( ! \ManagedWord\Plugin\Schema::current() ) {
			self::forget(); // the tables are behind this code: nothing is written into them until they're brought up to date
			return;
		}
		self::$writing = true;
		$db            = null;
		$own           = false;
		try {
			$buffer        = self::$buffer;
			$dropped       = self::$dropped;
			self::$buffer  = array();
			self::$dropped = array();
			$entries       = array();
			foreach ( $buffer as $e ) {
				if ( -1 !== $e['uid'] ) {
					[ $e['actor_type'], $e['actor'], $e['login'] ] = self::resolve( $e['actor_type'], $e['uid'], $e['actor'] );
				}
				foreach ( array( 'entity', 'login', 'source' ) as $k ) {
					$e[ $k ] = self::storable( (string) $e[ $k ] );
				}
				$key = self::key( $e );
				if ( isset( $entries[ $key ] ) && Entry::joins( $entries[ $key ]['first_at'], $e['at'] ) ) {
					$entries[ $key ] = Entry::merge( $entries[ $key ], $e );
				} else {
					$entries[ isset( $entries[ $key ] ) ? $key . "\0" . count( $entries ) : $key ] = $e;
				}
			}
			if ( $dropped ) {
				// A marker for each table written past the cap: something changed there, no one knows which rows.
				[ $type, $uid, $actor, $release ] = self::facts();
				[ $type, $actor, $login ]         = self::resolve( $type, $uid, $actor );
				$now                              = Entry::now();
				foreach ( $dropped as $table => $n ) {
					$entries[] = array( 'entity' => '' === $table ? 'history' : Entity::fit( "table:{$table}" ), 'action' => 'update', 'parts' => array( 'dropped' ), 'more' => 0, 'count' => $n, 'first_at' => $now, 'at' => $now, 'actor_type' => $type, 'actor' => $actor, 'login' => $login, 'source' => 'plugin:managedword', 'release' => $release );
				}
			}
			[ $db, $own ] = self::writer();
			$exact = array();
			$auto  = array();
			foreach ( $entries as $e ) {
				if ( in_array( $e['actor_type'], Entry::EXACT, true ) ) {
					$exact[] = $e;
				} else {
					$auto[] = $e;
				}
			}
			// A person's, the agent's and Managed Word's first, each part on its own: one failing never loses the other.
			$failed = null;
			foreach ( array( 'exact' => $exact, 'upsert' => $auto ) as $how => $list ) {
				try {
					'exact' === $how ? self::exact( $db, $list ) : self::upsert( $db, $list );
				} catch ( \Throwable $e ) {
					$failed ??= $e;
				}
			}
			if ( null !== $failed ) {
				throw $failed;
			}
		} catch ( \Throwable $e ) {
			self::problem( "The site's history couldn't be written: " . $e->getMessage(), $db );
		} finally {
			if ( null !== $db ) {
				$own ? $db->close() : self::restore( $db );
			}
			self::$writing = false;
		}
	}

	/**
	 * What the entries are written through: WordPress's own connection when it's provably safe (site()), used raw
	 * (never closed, unseen by its query filter and its query log, its session put back as it was): it's open already,
	 * and a request's end has nothing of the site's left to do on it. Otherwise (a transaction open on it, a db.php
	 * drop-in that
	 * makes $wpdb something else, a handle gone) the history's own connection, made once.
	 *
	 * @return array{0: Db, 1: bool} [ the connection, whether it's the history's own (closed after) ]
	 */
	private static function writer(): array {
		$site = self::site();
		return null !== $site ? array( $site, false ) : array( self::db(), true );
	}

	/** @var ?array{0: string, 1: string} the site connection's lock waits before the history set its own */
	private static ?array $waits = null;

	/**
	 * WordPress's own connection, raw, when it's provably safe to use: $wpdb exactly wpdb; its handle answers (a SELECT,
	 * not just an ID); autocommit on; no transaction open on it, however it was opened ($wpdb, mysqli's own begin, a
	 * savepoint, XA, COMMIT AND CHAIN), found by SET TRANSACTION READ WRITE, which the server refuses (1568) while one
	 * is open and which needs no privilege (it only sets the next transaction's mode, READ WRITE, the default anyway);
	 * its connection utf8mb4. Its lock waits are set short for the history's statements, and put back after
	 * (restore()). Null otherwise.
	 */
	private static function site(): ?Db {
		global $wpdb;
		if ( ! is_object( $wpdb ) || 'wpdb' !== get_class( $wpdb ) || ! ( ( $wpdb->dbh ?? null ) instanceof \mysqli ) ) {
			return null;
		}
		try {
			$r = $wpdb->dbh->query( 'SELECT @@autocommit, @@character_set_connection, @@innodb_lock_wait_timeout, @@lock_wait_timeout' );
			if ( ! $r instanceof \mysqli_result ) {
				return null;
			}
			[ $auto, $charset, $innodb, $meta ] = $r->fetch_row();
			$r->free();
			if ( '1' !== (string) $auto || 'utf8mb4' !== (string) $charset ) {
				return null;
			}
			if ( true !== $wpdb->dbh->query( 'SET TRANSACTION READ WRITE' ) ) {
				return null; // a transaction is open on it (1568), or it refused: the history's own connection
			}
			$db = new Db( $wpdb->dbh );
			$db->q( 'SET SESSION innodb_lock_wait_timeout = 5, lock_wait_timeout = 5' );
			self::$waits = array( (string) (int) $innodb, (string) (int) $meta );
			return $db;
		} catch ( \Throwable $e ) {
			return null; // closed, or refusing
		}
	}

	/** The site connection's lock waits put back as they were. */
	private static function restore( Db $db ): void {
		if ( null !== self::$waits ) {
			try {
				$db->q( 'SET SESSION innodb_lock_wait_timeout = ' . self::$waits[0] . ', lock_wait_timeout = ' . self::$waits[1] );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			}
			self::$waits = null;
		}
	}

	/** Seconds the history's own connection waits to connect: a request's end isn't held up for long. */
	const CONNECT = 2;

	/**
	 * The history's own connection (reads, releases, drift; writes when WordPress's can't be used): one attempt, a
	 * short connect timeout, WordPress's own character set (so a name goes in and comes out as the string WordPress
	 * holds, on a latin1 install too), and one statement for the session (UTC, strict, short lock waits).
	 */
	public static function db(): Db {
		global $wpdb;
		mysqli_report( MYSQLI_REPORT_OFF );
		$parsed                        = $wpdb->parse_db_host( DB_HOST );
		[ $host, $port, $socket, $v6 ] = is_array( $parsed ) ? $parsed : array( DB_HOST, null, null, false );
		if ( $v6 && extension_loaded( 'mysqlnd' ) ) {
			$host = "[{$host}]";
		}
		$c = mysqli_init();
		$c->options( MYSQLI_OPT_CONNECT_TIMEOUT, self::CONNECT );
		if ( ! @$c->real_connect( $host, DB_USER, DB_PASSWORD, DB_NAME, $port ? (int) $port : null, $socket ?: null, defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new \ManagedWord\Plugin\Pull\Failure( 'database', "The history's own database connection couldn't be opened: " . mysqli_connect_error() );
		}
		$c->set_charset( self::wp_charset() ); // WordPress's own: names pass as the strings WordPress holds
		$db = new Db( $c );
		$db->q( "SET SESSION time_zone = '+00:00', sql_mode = '" . Db::MODE . "', innodb_lock_wait_timeout = 5, lock_wait_timeout = 5" );
		return $db;
	}

	/** @var ?string the history table's character set (found once) */
	private static ?string $charset = null;

	/** @var ?string WordPress's connection's character set (found once) */
	private static ?string $wp_charset = null;

	/** The character set WordPress's connection uses: its own setting, or the server's default when it sets none. */
	public static function wp_charset(): string {
		global $wpdb;
		if ( null === self::$wp_charset ) {
			$cs = strtolower( (string) ( $wpdb->charset ?? '' ) );
			if ( '' === $cs && ( $wpdb->dbh ?? null ) instanceof \mysqli ) {
				$r  = $wpdb->dbh->query( 'SELECT @@character_set_connection' );
				$cs = $r instanceof \mysqli_result ? strtolower( (string) ( $r->fetch_row()[0] ?? '' ) ) : '';
			}
			self::$wp_charset = '' === $cs ? 'utf8mb4' : $cs;
		}
		return self::$wp_charset;
	}

	/**
	 * A string read from WordPress's tables on a utf8mb4 connection (a release's values, drift.get's), as WordPress
	 * itself holds it: on a latin1 install, the bytes its latin1 connection gives (MySQL's latin1 is Windows-1252).
	 */
	public static function as_wordpress( string $s ): string {
		return 'latin1' === self::wp_charset() ? (string) mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' ) : $s;
	}

	/**
	 * A name as the history's table can store it, through the history's connections (WordPress's character set). A
	 * name is the string WordPress holds; where the table's character set is utf8mb4, or the same as the connection's
	 * (a latin1 install: bytes in, the same bytes out), it's kept as it is. Otherwise (a utf8 table, or a latin1 table
	 * behind a utf8mb4 connection) the characters the table has no room for are replaced by ?, and ~ and the first 8 hex
	 * digits of the whole name's SHA-256 added, so two names that differ only there stay two. Every write, lookup and
	 * filter passes names through it. (Parts are JSON, which escapes all but ASCII: they always fit.)
	 */
	public static function storable( string $name ): string {
		global $wpdb;
		if ( null === self::$charset ) {
			self::$charset = 'utf8mb4' === strtolower( (string) ( $wpdb->charset ?? '' ) ) ? 'utf8mb4' : strtolower( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT character_set_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s', self::table(), 'entity' ) ) );
		}
		if ( 'utf8mb4' === self::$charset || '' === self::$charset || self::$charset === self::wp_charset() ) {
			return $name;
		}
		$kept = 'latin1' === self::$charset
			? (string) mb_convert_encoding( (string) mb_convert_encoding( $name, 'Windows-1252', 'UTF-8' ), 'UTF-8', 'Windows-1252' )
			: (string) preg_replace( '/[\x{10000}-\x{10FFFF}]/u', '?', $name );
		return $kept === $name ? $name : Entity::fit( mb_substr( $kept, 0, Entity::LENGTH - 9 ) . '~' . substr( hash( 'sha256', $name ), 0, 8 ) );
	}

	/** What makes two entries one: the thing, who, which code, the release, and an action never merged. */
	private static function key( array $e ): string {
		return "{$e['entity']}\0{$e['actor_type']}\0{$e['actor']}\0{$e['source']}\0{$e['release']}\0" . ( in_array( $e['action'], Entry::OWN, true ) ? $e['action'] : '' );
	}

	/** Whether parts name a column of the object (or none at all): what drift.get matches an object's own row by. */
	public static function cols( array $parts ): int {
		if ( ! $parts ) {
			return 1;
		}
		foreach ( $parts as $p ) {
			if ( ! str_contains( (string) $p, ':' ) ) {
				return 1;
			}
		}
		return 0;
	}

	/** The columns an entry is written with. */
	const COLUMNS = 'entry, upsert_key, first_at, `at`, kind, entity, parts, cols, parts_more, count, action, actor_type, actor, login, source, release_id';

	/** An entry's values, as a row of a multi-row INSERT. */
	private static function values( Db $db, array $e, ?string $upsert ): string {
		$v = array(
			$db->str( Ids::make( 'hist', (int) floor( Entry::seconds( (string) $e['first_at'] ) * 1000 ) ) ),
			$db->str( $upsert ),
			$db->str( (string) $e['first_at'] ),
			$db->str( (string) $e['at'] ),
			$db->str( Entity::kind( (string) $e['entity'] ) ),
			$db->str( (string) $e['entity'] ),
			$db->str( (string) wp_json_encode( array_values( $e['parts'] ) ) ),
			(string) self::cols( $e['parts'] ),
			(string) (int) $e['more'],
			(string) (int) $e['count'],
			$db->str( (string) $e['action'] ),
			$db->str( (string) $e['actor_type'] ),
			$db->str( (string) $e['actor'] ),
			$db->str( (string) $e['login'] ),
			$db->str( (string) $e['source'] ),
			$db->str( (string) $e['release'] ),
		);
		return '(' . implode( ',', $v ) . ')';
	}

	/** Rows written a statement at a time. */
	const ROWS = 500;

	/**
	 * Automatic actors' entries: each upserted into the entry of its fixed ten-minute window, by one atomic statement
	 * (a batch of them a statement): its count added, its latest write moved on, its action merged; its parts are the
	 * first writer's (later parts in the same window aren't added, only counted in parts_more, and cols is 1 if any
	 * writer wrote a column: approximate, never under-reported, for automatic writes only).
	 */
	public static function upsert( Db $db, array $entries ): void {
		$t     = self::table();
		$keyed = array();
		foreach ( $entries as $e ) {
			$k           = self::upsert_key( $e );
			$keyed[ $k ] = isset( $keyed[ $k ] ) ? Entry::merge( $keyed[ $k ], $e ) : $e; // one key, one row: merged, never overwritten
		}
		ksort( $keyed, SORT_STRING ); // every request takes the rows' locks in one order: no deadlock between two
		foreach ( array_chunk( $keyed, self::ROWS, true ) as $chunk ) {
			$rows = array();
			foreach ( $chunk as $key => $e ) {
				$rows[] = self::values( $db, $e, (string) $key );
			}
			$sql = "INSERT INTO `{$t}` (" . self::COLUMNS . ') VALUES ' . implode( ',', $rows )
				. ' ON DUPLICATE KEY UPDATE first_at = LEAST(first_at, VALUES(first_at)), `at` = GREATEST(`at`, VALUES(`at`)), count = count + VALUES(count),'
				// Parts other than the first writer's aren't kept, but counted (each of a set that differs, perhaps again).
				. " parts_more = parts_more + IF(VALUES(parts) = parts, 0, VALUES(parts_more) + IF(VALUES(parts) = '[]', 0, (LENGTH(VALUES(parts)) - LENGTH(REPLACE(VALUES(parts), '\",\"', ''))) DIV 3 + 1)),"
				. " cols = GREATEST(cols, VALUES(cols)), action = IF(VALUES(action) = 'update' AND action = 'insert', 'insert', VALUES(action))";
			self::again( static fn() => $db->q( $sql ) ); // each statement atomic: tried again alone
		}
	}

	/** An automatic actor's entry's key: its thing, who, code, release, never-merged action and fixed ten-minute window. */
	public static function upsert_key( array $e ): string {
		return md5( self::key( $e ) . "\0" . (int) floor( Entry::seconds( (string) $e['first_at'] ) / Entry::WINDOW ) );
	}

	/** Runs one statement, and once more when the database gave up on a lock (a deadlock, a wait too long). */
	private static function again( callable $write ) {
		try {
			return $write();
		} catch ( \ManagedWord\Plugin\Pull\Failure $e ) {
			if ( 'lock_timeout' !== $e->kind ) {
				throw $e;
			}
			return $write();
		}
	}

	/**
	 * A person's, the agent's and Managed Word's entries: the entries they may continue found by one lookup, each joined
	 * exactly (join()), the rest inserted a batch at a time.
	 */
	private static function exact( Db $db, array $entries ): void {
		if ( ! $entries ) {
			return;
		}
		$t      = self::table();
		$since  = min( array_map( static fn( $e ) => Entry::seconds( (string) $e['first_at'] ), $entries ) ) - Entry::WINDOW;
		$names  = array_unique( array_map( static fn( $e ) => $db->str( (string) $e['entity'] ), $entries ) );
		$found  = array();
		foreach ( array_chunk( $names, self::ROWS ) as $chunk ) {
			foreach ( $db->all( "SELECT id, entity, actor_type, actor, source, release_id, first_at, `at`, count, parts, parts_more, action FROM `{$t}` WHERE entity IN (" . implode( ',', $chunk ) . ') AND upsert_key IS NULL AND first_at >= ' . $db->str( Entry::now( $since ) ) . ' ORDER BY id DESC' ) as $r ) {
				$key = self::key( array( 'entity' => $r['entity'], 'actor_type' => $r['actor_type'], 'actor' => $r['actor'], 'source' => $r['source'], 'release' => $r['release_id'], 'action' => $r['action'] ) );
				$found[ $key ] ??= $r; // the newest of each
			}
		}
		$new = array();
		foreach ( $entries as $e ) {
			$was = $found[ self::key( $e ) ] ?? null;
			if ( null !== $was && Entry::joins( (string) $was['first_at'], (string) $e['at'] ) ) {
				self::join( $db, $e, $was );
			} else {
				$new[] = self::values( $db, $e, null );
			}
		}
		foreach ( array_chunk( $new, self::ROWS ) as $chunk ) {
			$sql = "INSERT INTO `{$t}` (" . self::COLUMNS . ') VALUES ' . implode( ',', $chunk );
			self::again( static fn() => $db->q( $sql ) );
		}
	}

	/** How many times a join is tried again when another request joined the same entry meanwhile. */
	const RETRIES = 3;

	/**
	 * A write joined to its entry, as one atomic merge: the entry is written only if it's still as it was read (its
	 * count, which every join raises); when another request joined it meanwhile, it's read again and merged again, so
	 * neither request's parts are lost. After RETRIES, it's written whatever it holds: a part may then be lost, never
	 * the write.
	 */
	private static function join( Db $db, array $e, array $was ): void {
		$t = self::table();
		for ( $try = 0; ; $try++ ) {
			$parts  = json_decode( (string) $was['parts'], true );
			$merged = Entry::merge( array( 'first_at' => (string) $was['first_at'], 'at' => (string) $was['at'], 'count' => (int) $was['count'], 'parts' => is_array( $parts ) ? $parts : array(), 'more' => (int) $was['parts_more'], 'action' => (string) $was['action'] ), $e );
			$last   = $try >= self::RETRIES;
			do_action( 'mw_history_joining', (int) $was['id'] ); // (tests: another request joining it meanwhile)
			$done   = self::again( static fn() => $db->q( "UPDATE `{$t}` SET `at` = GREATEST(`at`, " . $db->str( (string) $e['at'] ) . '), count = count + ' . (int) $e['count'] . ', parts = ' . $db->str( (string) wp_json_encode( $merged['parts'] ) ) . ', cols = ' . self::cols( $merged['parts'] ) . ', parts_more = ' . (int) $merged['more'] . ', action = ' . $db->str( $merged['action'] ) . ' WHERE id = ' . (int) $was['id'] . ( $last ? '' : ' AND count = ' . (int) $was['count'] ) ) );
			if ( $done > 0 || $last ) {
				return;
			}
			$again = $db->all( "SELECT id, first_at, `at`, count, parts, parts_more, action FROM `{$t}` WHERE id = " . (int) $was['id'] );
			if ( ! $again ) {
				return; // pruned meanwhile
			}
			$was = $again[0];
		}
	}

	/**
	 * Why the history couldn't be written, kept once a request for its screen (never a path: the database's words),
	 * written on the connection the history has, or WordPress's own when it's safe, or the history's own (one attempt),
	 * never printed. $first
	 * puts one before any other this request (something given up).
	 */
	public static function problem( string $why, ?Db $db = null, bool $first = false ): void {
		if ( self::$problem && ! $first ) {
			return;
		}
		self::$problem = true;
		global $wpdb;
		$value = serialize( array( 'why' => mb_substr( $why, 0, 500 ), 'at' => gmdate( 'c' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- as WordPress stores an option
		$site = null;
		$own  = null;
		try {
			// The connection at hand; or WordPress's when it's safe; or the history's own, one attempt.
			$on = $db ?? ( $site = self::site() ) ?? ( $own = self::db() );
			$on->q( "INSERT INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (" . $on->str( self::PROBLEM ) . ', ' . $on->str( $value ) . ", 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)" );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			// the database can't be reached at all: nothing more the history can do
		} finally {
			if ( null !== $site ) {
				self::restore( $site );
			}
			if ( null !== $own ) {
				$own->close();
			}
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::PROBLEM, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/** Measuring (tests/Measure/history.php): the time spent recording and writing, in nanoseconds. */
	private static bool $profiling = false;

	/** @var array<string, int> */
	private static array $profile = array( 'record' => 0, 'records' => 0, 'flush' => 0, 'query' => 0, 'queries' => 0 );

	/** Starts measuring, or (false) stops; returns what was measured. */
	public static function profile( bool $on ): array {
		$was             = self::$profile;
		self::$profiling = $on;
		self::$profile   = array( 'record' => 0, 'records' => 0, 'flush' => 0, 'query' => 0, 'queries' => 0 );
		return $was;
	}

	public static function profiling(): bool {
		return self::$profiling;
	}

	/** Measuring: the query filter's time, added by Hooks::query. */
	public static function profiled( int $ns ): void {
		if ( self::$profiling ) {
			self::$profile['query'] += $ns;
			++self::$profile['queries'];
		}
	}

	/** How many entries this request holds, not yet written. */
	public static function held(): int {
		return count( self::$buffer );
	}

	/** Whether this request is writing the history itself (its own queries aren't the site's). */
	public static function writing(): bool {
		return self::$writing;
	}

	/** This request's entries not yet written, dropped (tests; a request whose changes were all rolled back). */
	public static function forget(): void {
		self::$buffer     = array();
		self::$dropped    = array();
		self::$charset    = null;
		self::$wp_charset = null;
	}

	/** The table a thing's writes go to (without the prefix), or '' when it isn't one (code, files, WordPress itself). */
	private static function table_of( string $entity ): string {
		$kind = Entity::kind( $entity );
		if ( 'table' === $kind ) {
			return substr( $entity, 6 );
		}
		return array( 'post' => 'posts', 'user' => 'users', 'term' => 'terms', 'comment' => 'comments', 'link' => 'links', 'option' => 'options' )[ $kind ] ?? '';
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
