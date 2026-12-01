<?php
/**
 * The update's migration: what WordPress and the code it updated run after an update, run on purpose once the new code
 * is in place, each step in a fresh request (Loopback) so it's the new code that runs, with the update's pass through
 * maintenance:
 *
 *   core      for a core item: WordPress's own database upgrade, as WordPress's updater runs it after it puts its new
 *             files in (update_core() posts to wp-admin/upgrade.php?step=upgrade_db): wp_upgrade(), with no plugin
 *             loaded. Then the database's db_version must be the new code's $wp_db_version.
 *   complete  wp-admin/admin-post.php as an administrator, which loads every plugin and the theme and runs plugins_loaded,
 *             init and admin_init (where plugins check their stored version and upgrade: WooCommerce on init, Yoast on
 *             plugins_loaded, most on admin_init), then fires upgrader_process_complete as WordPress's upgraders do
 *             after an update, once per kind: plugins with their plugin files (Plugin_Upgrader, bulk), themes with
 *             their slugs (Theme_Upgrader, bulk), core (Core_Upgrader); with the plugin and theme caches cleaned first,
 *             as the upgraders do. What WordPress hooks there to phone wordpress.org (update checks, translations) is
 *             left out: it fetches, it doesn't migrate.
 *   load      admin-post.php again as an administrator: a fresh load of plugins_loaded, init and admin_init after
 *             upgrader_process_complete, for code that only notes an update there and upgrades on its next load.
 *
 * Each step must answer 200 with its own answer and no fatal error. The plugin holds no rules of its own about any
 * plugin (that's the Sync Library's, which Staging uses on the staging site, where the update was tested first).
 */

namespace ManagedWord\Plugin\Update;

use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Store;

final class Migrate {

	const ACTION  = 'mw_update_migrate';
	const TIMEOUT = 240;

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Runs the steps in order. Returns null, or the step that failed: [ status, why ].
	 *
	 * @param array<int, array{kind: string, slug: string}> $items
	 * @param \Closure $before fn( int $timeout ): void, before each request (the lease and maintenance kept for it).
	 * @return ?array{0: int, 1: string}
	 */
	public static function run( array $items, string $pass, ?array $admin, \Closure $before ): ?array {
		if ( null === $admin ) {
			return array( 0, 'The site has no administrator, so its migration could not run as one.' );
		}
		if ( in_array( 'core', array_column( $items, 'kind' ), true ) ) {
			$before( self::TIMEOUT );
			[ $status, $body, $none ] = Loopback::send( 'POST', admin_url( 'upgrade.php?step=upgrade_db' ), $pass, array(), array(), self::TIMEOUT );
			if ( 200 !== $status || Loopback::fatal( $body ) ) {
				return array( $status, "WordPress's database upgrade " . ( 0 === $status ? "gave {$none}." : "answered {$status}" . ( Loopback::fatal( $body ) ? ", with PHP's fatal error in it." : '.' ) ) );
			}
			$want = self::db_version();
			$have = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", 'db_version' ) );
			if ( null === $want || $want !== $have ) {
				return array( $status, "WordPress's database upgrade didn't finish: the database is at version {$have}, and the new code wants " . ( $want ?? 'a version it doesn\'t say' ) . '.' );
			}
		}
		foreach ( array( 'complete', 'load' ) as $step ) {
			$before( self::TIMEOUT );
			[ $status, $body, $none ] = Loopback::send( 'POST', admin_url( 'admin-post.php' ), $pass, array( 'Cookie' => $admin[2] ), array( 'action' => self::ACTION, 'step' => $step ), self::TIMEOUT );
			$fatal = Loopback::fatal( $body );
			if ( 200 !== $status || $fatal || ! str_contains( $body, '"mw_migrate":"' . $step . '"' ) ) {
				return array( $status, "The migration's {$step} step " . ( 0 === $status ? "gave {$none}." : "answered {$status}" . ( $fatal ? ", with PHP's fatal error in it." : ( 200 === $status ? ' without finishing.' : '.' ) ) ) );
			}
		}
		return null;
	}

	/** The database version the code now in wp-includes wants (read from its file: this request runs the old one). */
	public static function db_version(): ?int {
		$v = (string) @file_get_contents( ABSPATH . WPINC . '/version.php' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return preg_match( '/^\$wp_db_version\s*=\s*(\d+)\s*;/m', $v, $m ) ? (int) $m[1] : null;
	}

	/**
	 * The migration's request, in the loopback (admin-post.php, as an administrator): only with the update's pass let
	 * through maintenance, for the update applying now and at its migration, with that pass.
	 */
	public static function handle(): void {
		$step = sanitize_key( (string) ( $_POST['step'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- the update's pass is the permission
		$pass = (string) ( $_SERVER['HTTP_X_MW_PASS'] ?? '' );
		$id   = get_option( Releases::ACTIVE );
		if ( ! defined( 'MW_MAINTENANCE' ) || 'pass' !== MW_MAINTENANCE || ! in_array( $step, array( 'complete', 'load' ), true ) || ! current_user_can( 'manage_options' ) || ! is_string( $id ) || ! str_starts_with( $id, 'upd_' ) ) {
			wp_die( '', 403 );
		}
		global $wpdb;
		$db = Db::open();
		try {
			$r = ( new Store( $db, $wpdb->prefix ) )->release( $id );
		} finally {
			$db->close();
		}
		if ( null === $r || 'update' !== $r['kind'] || 'applying' !== $r['state'] || 'migrating' !== $r['step'] || ! is_string( $r['pass_hash'] ) || ! hash_equals( $r['pass_hash'], hash( 'sha256', $pass ) ) ) {
			wp_die( '', 403 );
		}
		if ( 'complete' === $step ) {
			self::complete( (array) ( json_decode( (string) $r['items'], true )['items'] ?? array() ) );
		}
		wp_send_json( array( 'mw_migrate' => $step ) );
	}

	/** upgrader_process_complete, once per kind the update holds, as WordPress's upgraders fire it. */
	private static function complete( array $items ): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		// What WordPress hooks there that fetches from wordpress.org rather than migrating anything.
		remove_action( 'upgrader_process_complete', array( 'Language_Pack_Upgrader', 'async_upgrade' ), 20 );
		remove_action( 'upgrader_process_complete', 'wp_version_check', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_plugins', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_themes', 10 );
		$by = array();
		foreach ( $items as $i ) {
			$by[ (string) $i['kind'] ][] = (string) $i['slug'];
		}
		if ( isset( $by['core'] ) ) {
			do_action( 'upgrader_process_complete', new \Core_Upgrader( new \Automatic_Upgrader_Skin() ), array( 'action' => 'update', 'type' => 'core' ) );
		}
		if ( isset( $by['plugin'] ) ) {
			wp_clean_plugins_cache( true );
			$files = array();
			foreach ( $by['plugin'] as $slug ) {
				foreach ( array_keys( get_plugins( '/' . $slug ) ) as $file ) {
					$files[] = $slug . '/' . $file;
				}
			}
			do_action( 'upgrader_process_complete', new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() ), array( 'action' => 'update', 'type' => 'plugin', 'bulk' => true, 'plugins' => $files ) );
		}
		if ( isset( $by['theme'] ) ) {
			wp_clean_themes_cache( true );
			do_action( 'upgrader_process_complete', new \Theme_Upgrader( new \Automatic_Upgrader_Skin() ), array( 'action' => 'update', 'type' => 'theme', 'bulk' => true, 'themes' => $by['theme'] ) );
		}
	}
}
