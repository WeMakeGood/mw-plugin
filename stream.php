<?php
/**
 * The stream endpoint, reached directly: POST {plugin}/stream.php with the pull's token in X-MW-Token and a
 * stream.request body (src/Stream/Stream.php says what it answers). A request without a well-formed token is refused
 * before WordPress is touched; otherwise only WordPress's database layer loads (SHORTINIT): no plugins, no theme.
 * Its classes are loaded by path, not through Composer's autoloader.
 */

require_once __DIR__ . '/src/Stream/Stream.php';
require_once __DIR__ . '/src/Pull/Out.php'; // needs nothing of WordPress: the refusals below use it before it loads

use ManagedWord\Plugin\Stream\Stream;

$mw_stream = Stream::http();
$mw_token  = (string) ( $_SERVER['HTTP_X_MW_TOKEN'] ?? '' ); // phpcs:ignore WordPress.Security
if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
	$mw_stream->refuse( 400, 'malformed', 'POST only.' );
	exit;
}
if ( ! preg_match( Stream::TOKEN_RE, $mw_token ) ) {
	$mw_stream->refuse( 403, 'bad_token', 'No pull has this token.' );
	exit;
}

define( 'SHORTINIT', true );
$mw_load = Stream::find_wp_load( __DIR__ );
if ( null === $mw_load ) {
	$mw_stream->unavailable( "WordPress's loader was not found." );
	exit;
}
require $mw_load;
if ( ! function_exists( 'get_option' ) || ! isset( $GLOBALS['wpdb'] ) ) {
	$mw_stream->unavailable( "WordPress's database layer did not load." );
	exit;
}
require_once __DIR__ . '/src/Schema.php';
require_once __DIR__ . '/src/Changes.php';
require_once __DIR__ . '/src/Pull/FileList.php';
require_once __DIR__ . '/src/Pull/FilesIndex.php';
require_once __DIR__ . '/src/Pull/Layout.php';
require_once __DIR__ . '/src/Pull/PrivateDir.php';
require_once __DIR__ . '/src/Pull/Pull.php';

$mw_stream->serve( (string) file_get_contents( 'php://input' ), $mw_token );
exit;
