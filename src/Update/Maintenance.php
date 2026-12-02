<?php
/**
 * The site in maintenance while an update is applied, with WordPress's own .maintenance file in its folder (ABSPATH),
 * so nothing is written meanwhile: every request but those let through is answered 503 by WordPress itself, before any
 * plugin or theme loads (wp_maintenance()).
 *
 * Bounded by WordPress itself: it ignores a .maintenance whose $upgrading is ten minutes old. Ours takes $upgrading
 * from its own modification time, which the plugin moves on as the update works (refresh() touches it), so maintenance
 * ends by itself ten minutes after the update last did, whatever becomes of its process. The plugin also removes it
 * when the update ends, rolled back or not; Recovery ends it for an update that stopped; and sweep() (on every run of
 * the plugin, and daily) removes one of ours that no running update names. $upgrading is a float: WordPress lets a
 * request through a .maintenance whose $upgrading is an integer to anyone who sends it and its MD5 (the fatal-error
 * scrape), which a float turns off.
 *
 * Its code is the same for every update (only its first comment names the update), and what changes is read when a
 * request runs it: the pass's SHA-256 from .mw-maintenance beside it, the time from the file's own. So a copy PHP
 * compiled earlier (OPcache, in another process or another pool that this one's reset doesn't reach) still works.
 *
 * Let through, and nothing else:
 * - requests carrying the update's pass (X-MW-Pass): the update's own migration and checks. The pass is new for each
 *   update (and for each process that works on it); only its SHA-256 is written, compared with hash_equals; it never
 *   travels in a URL. They load the site whole.
 * - the plugin's stream.php (it defines MW_PLUGIN_STREAM before WordPress loads; it runs under SHORTINIT, so no plugin
 *   or theme loads), and POSTs to the plugin's REST routes, /managedword/v1/request and /stream, only through core's own
 *   index.php (the running script's real path is ABSPATH's index.php: never wp-login.php, xmlrpc.php, admin-ajax.php or
 *   any other entry with ?rest_route= added), by ?rest_route= or the site's REST path; and once WordPress has parsed the
 *   request, one it doesn't take as REST to those two routes is answered 503 after all. So Staging's polling and the
 *   stream still work. (A layout with its index.php outside WordPress's folder, as Bedrock's, isn't let through: its
 *   polling waits for maintenance to end.) WordPress itself lets wp-activate.php and wp-admin/upgrade.php through any
 *   .maintenance (wp_installing()); that's WordPress's own, and accepted: neither runs plugins. These load WordPress with no plugin but this one and no
 *   theme, so code swapped in but not yet migrated never runs, and never runs its own upgrade, outside the update's own
 *   requests (the lists of plugins and the theme are the site's own again once they've loaded, so site.get still
 *   answers truly). They're signed or carry a token, like always; anything else that reaches the route is refused.
 * For both, WordPress's maintenance check lets the request through once (wp_maintenance(), the first check), and says
 * maintenance is on to everything that asks after, so WordPress's fatal-error handler stands down (it does in
 * maintenance) and no recovery-mode email goes to the site's owner while an update is checked. Nor do they run WordPress's
 * cron (DISABLE_WP_CRON) or look for wordpress.org's updates on admin_init: an update's own requests make no side
 * trips. MW_MAINTENANCE says which: pass, stream, ours or closed.
 *
 * Another .maintenance (WordPress's own updater, another tool) is left alone: the update is refused as busy.
 *
 * A pause (Pause\Pause: a move's final copy) is this same gate, its first comment naming pause, with no pass (nothing
 * gets through by one) and its time set to LIFE seconds before the pause ends (pause()): WordPress then honours it until
 * exactly then, and ignores it after, with nothing renewing it, however long the pause (WordPress counts a time still
 * ahead as recent). Only the plugin's own routes, stream.php and its fallback get through, so the final pull and
 * site.get still work. An update is refused while a pause's maintenance is on, and a pause while an update's is.
 *
 * A restore (Restore\Run) is this same gate too, its first comment naming the restore, with its own pass (its checks).
 * It's written without WordPress where restore.php runs without it (place() gives the gate the REST path and the
 * plugin's name WordPress would). Until the restore's database is swapped in it lapses like an update's; from then on
 * there's no going back, so forever() sets its time as a moved site's pause does: WordPress honours it until the
 * restore ends it, however long that takes, and sweep() leaves it while the restore is still named
 * (Restore\Restores::ACTIVE).
 */

namespace ManagedWord\Plugin\Update;

use ManagedWord\Plugin\Plugin;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Release\Releases;

final class Maintenance {

	const FILE   = '.maintenance';
	const PASS   = '.mw-maintenance';
	const MARK   = '// Managed Word maintenance: ';
	const HEADER = 'X-MW-Pass';

	/** How often the file's time is moved on, at most. */
	const REFRESH = 60;

	/** Seconds after the file's time that WordPress still honours a .maintenance (wp_is_maintenance_mode()). */
	const LIFE = 600;

	/**
	 * A moved site's pause (Pause\Pause, moved): its end, so that the file's time is 2038-01-19T03:14:07Z, the latest
	 * every filesystem holds. WordPress honours a .maintenance whose time is still ahead, so it stays in force with
	 * nothing renewing it, until site.resume removes it.
	 */
	const FOREVER = 2147483647 + self::LIFE;

	/** What a pause's .maintenance names, in place of an update. */
	const PAUSE = 'pause';

	private string $hash = '';
	private int $at      = 0;

	/** Held on for good (forever()): refresh() no longer moves its time. */
	private bool $held = false;

	/** The gate's REST path and the plugin's name, where WordPress isn't there to give them (place()). */
	private static ?string $rest   = null;
	private static ?string $plugin = null;

	/** What code() needs from WordPress, given where WordPress isn't loaded: its REST path, and the plugin's basename. */
	public static function place( string $rest, string $plugin ): void {
		self::$rest   = $rest;
		self::$plugin = $plugin;
	}

	public function __construct( private string $id ) {}

	public static function path(): string {
		return ABSPATH . self::FILE;
	}

	private static function pass_path(): string {
		return ABSPATH . self::PASS;
	}

	/** The update a .maintenance of ours names (or PAUSE, a pause's), '' for one that isn't ours, or null when there's none. */
	public static function current(): ?string {
		clearstatcache( true, self::path() );
		if ( ! is_file( self::path() ) ) {
			return null;
		}
		$head = (string) @file_get_contents( self::path(), false, null, 0, 200 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return preg_match( '#^<\?php\n' . preg_quote( self::MARK, '#' ) . '((?:upd|rst)_[0-7][0-9A-HJKMNP-TV-Z]{25}|' . self::PAUSE . ')\n#', $head, $m ) ? $m[1] : '';
	}

	/** Puts the site in maintenance with a new pass, and returns the pass. */
	public function on(): string {
		$cur = self::current();
		if ( '' === $cur ) {
			throw new Refusal( 'busy', 'The site is in maintenance by another tool (WordPress updating itself, perhaps): try again later.' );
		}
		if ( self::PAUSE === $cur ) {
			throw new Refusal( 'busy', 'The site is paused: try again once it has resumed.' );
		}
		$pass       = bin2hex( random_bytes( 32 ) );
		$this->hash = hash( 'sha256', $pass );
		self::put( self::pass_path(), $this->hash . "\n" ); // the pass first: the gate never opens to an old one
		self::put( self::path(), self::code( $this->id ) );
		$this->at = time();
		return $pass;
	}

	/** The pass's SHA-256, as the update's record keeps it. */
	public function hash(): string {
		return $this->hash;
	}

	/** Moves WordPress's ten minutes on (at most every REFRESH seconds, unless $now). */
	public function refresh( bool $now = false ): void {
		if ( '' === $this->hash || $this->held || ( ! $now && time() - $this->at < self::REFRESH ) ) {
			return;
		}
		$cur = self::current();
		if ( '' === $cur ) {
			throw new Failure( 'internal', "The update's maintenance was replaced by another tool's." );
		}
		if ( $cur !== $this->id || trim( (string) @file_get_contents( self::pass_path() ) ) !== $this->hash ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			self::put( self::pass_path(), $this->hash . "\n" ); // something removed it meanwhile: the update still needs it
			self::put( self::path(), self::code( $this->id ) );
		} elseif ( ! @touch( self::path() ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "The site's maintenance couldn't be renewed." );
		}
		$this->at = time();
	}

	/**
	 * Keeps this maintenance on until it's ended (off()), however long that takes: its time set as a moved site's pause
	 * sets it (FOREVER), and refresh() no longer moves it. Put back first if something removed it.
	 */
	public function forever(): void {
		if ( '' === $this->hash ) {
			throw new Failure( 'internal', 'Maintenance is held on only once it is on.' );
		}
		if ( self::current() !== $this->id ) {
			self::put( self::pass_path(), $this->hash . "\n" );
			self::put( self::path(), self::code( $this->id ) );
		}
		clearstatcache( true, self::path() );
		if ( ! @touch( self::path(), self::FOREVER - self::LIFE ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "The site's maintenance couldn't be kept on." );
		}
		clearstatcache( true, self::path() );
		$this->held = true;
	}

	/**
	 * Puts the site in maintenance for a pause that ends at $until (Unix seconds), or moves the end of the one on now:
	 * its time set LIFE seconds before $until, so WordPress honours it until then and not a second after. No pass: the
	 * update's pass file is removed first, so nothing gets through by one. Refused as busy while another tool's or an
	 * update's maintenance is on.
	 */
	public static function pause( int $until ): void {
		$cur = self::current();
		if ( '' === $cur ) {
			throw new Refusal( 'busy', 'The site is in maintenance by another tool (WordPress updating itself, perhaps): try again later.' );
		}
		if ( null !== $cur && self::PAUSE !== $cur ) {
			throw new Refusal( 'busy', 'An update is being applied to the site: try again once it has finished.' );
		}
		if ( ! @unlink( self::pass_path() ) && is_file( self::pass_path() ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "The site's maintenance couldn't be prepared for the pause." );
		}
		if ( null === $cur ) {
			self::put( self::path(), self::code( self::PAUSE ) );
		}
		clearstatcache( true, self::path() );
		$set = (bool) apply_filters( 'mw_pause_touch', true ) && @touch( self::path(), $until - self::LIFE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the filter: tests, a time that can't be set
		clearstatcache( true, self::path() );
		if ( ! $set || @filemtime( self::path() ) !== $until - self::LIFE ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( null === $cur ) {
				@unlink( self::path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- never a pause's maintenance without its end
			}
			throw new Failure( 'write_failed', "The site's maintenance couldn't be set to end with the pause." );
		}
		clearstatcache( true, self::path() );
	}

	/** When a pause's maintenance ends (its time plus LIFE), or null when none is on. */
	public static function pause_ends(): ?int {
		if ( self::PAUSE !== self::current() ) {
			return null;
		}
		$t = @filemtime( self::path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false === $t ? null : $t + self::LIFE;
	}

	/** Ends maintenance: the files removed, if they're this update's. */
	public function off(): void {
		$this->hash = '';
		$this->held = false;
		self::remove( $this->id );
	}

	/**
	 * Removes a .maintenance of ours naming this update (or any of ours, for ''), and the update's pass: only when the
	 * maintenance removed (or none left) is an update's, never for a pause's, so a pause given up can't take an update's
	 * pass with it.
	 */
	public static function remove( string $id ): void {
		$now = self::current();
		if ( null !== $now && '' !== $now && ( '' === $id || $now === $id ) ) {
			if ( ! @unlink( self::path() ) && is_file( self::path() ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				throw new Failure( 'write_failed', "The site's maintenance couldn't be ended." );
			}
			if ( function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( self::path(), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		if ( self::PAUSE !== $id && ( null === $now || ( self::PAUSE !== $now && '' !== $now && ( '' === $id || $now === $id ) ) ) ) {
			@unlink( self::pass_path() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the update's own, with its maintenance
		}
	}

	/**
	 * A .maintenance of ours that no update running now names is removed: maintenance is never left on. An update that
	 * stopped (still named by Releases::ACTIVE) is left to Recovery, which ends it. A pause's is removed when no pause is
	 * on (Pause\Pause::state(), as the database holds it now).
	 */
	public static function sweep(): void {
		$now = self::current(); // one stat, on every run
		if ( null === $now || '' === $now ) {
			return;
		}
		if ( self::PAUSE === $now ) {
			if ( null === \ManagedWord\Plugin\Pause\Pause::state( true ) ) {
				self::remove( self::PAUSE );
			}
			return;
		}
		global $wpdb; // as the database holds it now, never a cache: another process may have started the update
		$active = str_starts_with( $now, 'rst_' ) ? \ManagedWord\Plugin\Restore\Restores::ACTIVE : Releases::ACTIVE; // a restore's is kept while the restore is named
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $active ) ) !== $now ) {
			self::remove( $now );
		}
	}

	/** The .maintenance: the same code for every update, its first comment naming this one. */
	private static function code( string $id ): string {
		$rest   = self::$rest ?? untrailingslashit( (string) wp_parse_url( home_url( '/' . rest_get_url_prefix() ), PHP_URL_PATH ) );
		$plugin = self::$plugin ?? plugin_basename( Plugin::dir() . '/managedword.php' );
		return "<?php\n" . self::MARK . "{$id}\n"
			. "// WordPress ends this maintenance itself ten minutes after the file's time: an update moves it on as it works, a pause sets it ten minutes before the pause ends. The plugin removes it when the update or the pause ends.\n"
			. "\$upgrading = (float) @filemtime( __FILE__ );\n"
			. "if ( ! defined( 'MW_MAINTENANCE' ) ) {\n"
			. "\t\$mw_post  = 'POST' === ( \$_SERVER['REQUEST_METHOD'] ?? '' );\n"
			. "\t\$mw_route = \$_POST['rest_route'] ?? \$_GET['rest_route'] ?? null;\n"
			. "\tif ( null === \$mw_route ) {\n"
			. "\t\t\$mw_path  = rtrim( (string) parse_url( (string) ( \$_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );\n"
			. "\t\t\$mw_route = str_starts_with( \$mw_path, " . var_export( $rest . '/', true ) . " ) ? substr( \$mw_path, " . strlen( $rest ) . " ) : '';\n"
			. "\t}\n"
			. "\t\$mw_pass = \$_SERVER['HTTP_X_MW_PASS'] ?? '';\n"
			. "\t\$mw_hash = trim( (string) @file_get_contents( __DIR__ . '/" . self::PASS . "' ) );\n"
			. "\t\$mw_index = realpath( (string) ( \$_SERVER['SCRIPT_FILENAME'] ?? '' ) ) === realpath( __DIR__ . '/index.php' ); // core's front door, nothing else\n"
			. "\tdefine( 'MW_MAINTENANCE', is_string( \$mw_pass ) && '' !== \$mw_pass && 64 === strlen( \$mw_hash ) && hash_equals( \$mw_hash, hash( 'sha256', \$mw_pass ) ) ? 'pass'\n"
			. "\t\t: ( defined( 'MW_PLUGIN_STREAM' ) ? 'stream' : ( \$mw_post && \$mw_index && is_string( \$mw_route ) && in_array( rtrim( \$mw_route, '/' ), array( '/managedword/v1/request', '/managedword/v1/stream' ), true ) ? 'ours' : 'closed' ) ) );\n"
			. "\tif ( 'closed' !== MW_MAINTENANCE ) {\n"
			. "\t\tdefined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true ); // no cron runs from a request let through\n"
			. "\t\tadd_action( 'admin_init', static function () { // nor are wordpress.org's updates looked for\n"
			. "\t\t\tforeach ( array( '_maybe_update_core', '_maybe_update_plugins', '_maybe_update_themes' ) as \$f ) {\n"
			. "\t\t\t\tremove_action( 'admin_init', \$f );\n"
			. "\t\t\t}\n"
			. "\t\t}, PHP_INT_MIN );\n"
			. "\t\tadd_filter( 'enable_maintenance_mode', static function ( \$on ) { // let through once (wp_maintenance()); on for everything after\n"
			. "\t\t\tstatic \$first = true;\n"
			. "\t\t\t\$was   = \$first;\n"
			. "\t\t\t\$first = false;\n"
			. "\t\t\treturn \$was ? false : \$on;\n"
			. "\t\t} );\n"
			. "\t}\n"
			. "\tif ( 'pass' === MW_MAINTENANCE ) {\n"
			. "\t\tdefined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // the update's own requests: never a cached page, nor one kept\n"
			. "\t}\n"
			. "\tif ( 'ours' === MW_MAINTENANCE ) { // only if WordPress, having parsed it, takes it as REST to one of the routes\n"
			. "\t\tadd_action( 'parse_request', static function ( \$wp ) {\n"
			. "\t\t\tif ( ! in_array( rtrim( (string) ( \$wp->query_vars['rest_route'] ?? '' ), '/' ), array( '/managedword/v1/request', '/managedword/v1/stream' ), true ) ) {\n"
			. "\t\t\t\theader( 'Retry-After: 600' );\n"
			. "\t\t\t\twp_die( 'Briefly unavailable for scheduled maintenance. Check back in a minute.', 'Maintenance', 503 );\n"
			. "\t\t\t}\n"
			. "\t\t}, PHP_INT_MIN );\n"
			. "\t}\n"
			. "\tif ( 'ours' === MW_MAINTENANCE ) { // this plugin alone and no theme loaded; then the site's own lists again\n"
			. "\t\t\$mw_plugins = static fn( \$p ) => array_values( array_intersect( (array) \$p, array( " . var_export( $plugin, true ) . " ) ) );\n"
			. "\t\t\$mw_network = static fn( \$p ) => array_intersect_key( (array) \$p, array( " . var_export( $plugin, true ) . " => 1 ) );\n"
			. "\t\t\$mw_theme   = static fn() => 'mw-maintenance-no-theme';\n"
			. "\t\tadd_filter( 'option_active_plugins', \$mw_plugins );\n"
			. "\t\tadd_filter( 'site_option_active_sitewide_plugins', \$mw_network );\n"
			. "\t\tadd_filter( 'template', \$mw_theme );\n"
			. "\t\tadd_filter( 'stylesheet', \$mw_theme );\n"
			. "\t\tadd_action( 'plugins_loaded', static function () use ( \$mw_plugins, \$mw_network ) {\n"
			. "\t\t\tremove_filter( 'option_active_plugins', \$mw_plugins );\n"
			. "\t\t\tremove_filter( 'site_option_active_sitewide_plugins', \$mw_network );\n"
			. "\t\t}, PHP_INT_MIN );\n"
			. "\t\tadd_action( 'after_setup_theme', static function () use ( \$mw_theme ) {\n"
			. "\t\t\tremove_filter( 'template', \$mw_theme );\n"
			. "\t\t\tremove_filter( 'stylesheet', \$mw_theme );\n"
			. "\t\t}, PHP_INT_MIN );\n"
			. "\t\tunset( \$mw_plugins, \$mw_network, \$mw_theme );\n"
			. "\t}\n"
			. "\tunset( \$mw_post, \$mw_route, \$mw_path, \$mw_pass, \$mw_hash, \$mw_index );\n"
			. "}\n";
	}

	/** Writes a file in WordPress's folder whole: beside it under a hidden name, then renamed in. */
	private static function put( string $path, string $bytes ): void {
		$tmp = ABSPATH . '.mw-maintenance-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		$fh  = @fopen( $tmp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- x: made new, never through a link
		$ok  = false !== $fh && strlen( $bytes ) === @fwrite( $fh, $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ok  = false !== $fh && @fclose( $fh ) && $ok; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $ok || ! @chmod( $tmp, 0644 ) || ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "The site couldn't be put in maintenance (WordPress's folder isn't writable)." );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
}
