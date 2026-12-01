<?php
// WordPress's own test suite, inside wp-env (bin/check-wordpress): loads this plugin's main file.
$root  = dirname( __DIR__, 2 );
$tests = getenv( 'WP_TESTS_DIR' );
if ( ! $tests || ! is_dir( $tests ) ) {
	fwrite( STDERR, "WP_TESTS_DIR isn't set: run these through bin/check-wordpress, inside wp-env.\n" );
	exit( 1 );
}
require $root . '/vendor/autoload.php';
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $root . '/vendor/yoast/phpunit-polyfills' );
require $tests . '/includes/functions.php';
tests_add_filter( 'muplugins_loaded', static function () use ( $root ) {
	require $root . '/managedword.php';
} );
require $tests . '/includes/bootstrap.php';
