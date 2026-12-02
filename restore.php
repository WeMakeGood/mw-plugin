<?php
/**
 * The restore endpoint, reached directly, so a site that won't start can still be recovered (src/Restore/Endpoint.php
 * says what it answers): POST {plugin}/restore.php with a signed request from Backups (X-MW-Key, X-MW-Signature:
 * restore.create, restore.get, restore.apply) or a push of a restore's units (X-MW-Token, a body beginning
 * "MWSTREAM 1"). A request without well-formed headers is refused before WordPress is touched. Then only WordPress's
 * database layer loads (SHORTINIT): no plugins, no theme; and if even that fails, nothing of WordPress (the database's
 * settings read from wp-config.php's literals). Its classes come from the plugin's own Composer autoloader, which
 * needs nothing of WordPress.
 */

require_once __DIR__ . '/vendor/autoload.php';

use ManagedWord\Plugin\Restore\Endpoint;
use ManagedWord\Plugin\Stream\Stream;

$mw_endpoint = new Endpoint( __DIR__ );
if ( ! $mw_endpoint->admit() ) {
	exit;
}
$mw_load = Stream::find_wp_load( __DIR__ );
if ( null === $mw_load ) {
	$mw_endpoint->unavailable( '' ); // no WordPress here: nothing more is said before a signature is checked
	exit;
}
$mw_abspath = dirname( $mw_load ) . '/';
define( 'SHORTINIT', true );
define( 'MW_PLUGIN_STREAM', true ); // let through maintenance (Update\Maintenance): no plugin or theme loads here
$mw_endpoint->loading( true, $mw_abspath ); // a fatal error or an exit while WordPress loads is answered without it
try {
	require $mw_load; // at the top level, as WordPress expects to be loaded
	$mw_loaded = function_exists( 'get_option' ) && isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
} catch ( \Throwable $mw_e ) {
	$mw_loaded = false;
}
$mw_endpoint->loading( false );
$mw_endpoint->serve( $mw_abspath, ! $mw_loaded );
exit;
