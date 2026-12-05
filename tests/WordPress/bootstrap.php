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
// The database as our servers run it: MySQL 8's default sql_mode, set by bin/db-mode after wp-env starts.
$mode = (string) $GLOBALS['wpdb']->get_var( 'SELECT @@GLOBAL.sql_mode' );
if ( ! in_array( 'NO_ZERO_DATE', explode( ',', $mode ), true ) || ! in_array( 'STRICT_TRANS_TABLES', explode( ',', $mode ), true ) ) {
	fwrite( STDERR, "wp-env's database runs sql_mode '{$mode}', not MySQL 8's default: run bin/db-mode (bin/check-wordpress does).\n" );
	exit( 1 );
}
