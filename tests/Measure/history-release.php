<?php
/**
 * Recording a large release in the site's history, within a site's memory: run under PHP's limit of a small host,
 *   php -d memory_limit=128M "$(command -v wp)" eval-file tests/Measure/history-release.php [changes] [per post]
 * It writes a release's change records straight into the plugin's tables (postmeta rows over posts, 48 to a post unless told how many, with
 * values as a release keeps them; or, given a third argument, round that many posts again and again), records them as History::record_release does once a release is applied, and prints
 * JSON: the changes, the entries made, the seconds it took, and PHP's peak memory against its limit. Everything it
 * wrote is removed after. Exits non-zero if the entries aren't all there.
 */

use ManagedWord\Plugin\History\History;
use ManagedWord\Plugin\History\Journal;
use ManagedWord\Plugin\Ids;
use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Store;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php'; // the plugin's classes, whether or not it's active here

global $wpdb;
$changes = max( 1, (int) ( $args[0] ?? 63360 ) );
$per     = max( 1, min( 50, (int) ( $args[1] ?? 48 ) ) ); // changes to one post's meta: the rest are other posts'
$id      = Ids::make( 'rel' );
$db      = Db::open();
$store   = new Store( $db, $wpdb->prefix );
$table   = $store->changes_table();
$value   = str_repeat( 'v', 200 );
$posts   = intdiv( $changes + $per - 1, $per );
$cycle   = (int) ( $args[2] ?? 0 ); // when given: the changes go round this many posts, again and again
try {
	$db->q( 'INSERT INTO `' . $store->list_table() . '` (release_id, owner_key, state, manifest, manifest_hash, units, created, finished) VALUES (' . $db->str( $id ) . ", 'key_measure', 'applied', '', '" . str_repeat( '0', 64 ) . "', '[]', UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
	$rows = array();
	for ( $n = 1; $n <= $changes; $n++ ) {
		$post   = 1000000 + ( $cycle > 0 ? ( $n - 1 ) % $cycle : intdiv( $n - 1, $per ) );
		$key    = 'field_' . ( $cycle > 0 ? intdiv( $n - 1, $cycle ) % 50 : ( $n - 1 ) % $per );
		$vals   = array( 'meta_id' => (string) ( 5000000 + $n ), 'post_id' => (string) $post, 'meta_key' => $key );
		$before = wp_json_encode( array( 'fingerprint' => str_repeat( 'a', 32 ), 'values' => $vals + array( 'meta_value' => "old {$value}" ) ) );
		$after  = wp_json_encode( array( 'fingerprint' => str_repeat( 'b', 32 ), 'values' => $vals + array( 'meta_value' => "new {$value}" ) ) );
		$rows[] = '(' . $db->str( $id ) . ", {$n}, 'row', " . $db->str( 'postmeta:' . ( 5000000 + $n ) ) . ', ' . $db->str( $before ) . ', ' . $db->str( $after ) . ", 'applied')";
		if ( count( $rows ) >= 500 ) {
			$db->q( "INSERT INTO `{$table}` (release_id, n, kind, target, before_value, after_value, state) VALUES " . implode( ',', $rows ) );
			$rows = array();
		}
	}
	if ( $rows ) {
		$db->q( "INSERT INTO `{$table}` (release_id, n, kind, target, before_value, after_value, state) VALUES " . implode( ',', $rows ) );
	}
	unset( $rows );
	if ( function_exists( 'memory_reset_peak_usage' ) ) {
		memory_reset_peak_usage(); // what recording takes, not the setting up
	}
	$base = memory_get_usage();
	$t    = microtime( true );
	History::record_release( $store, $id, 'run_01JDX9C4M4N6P8Q0R2S4T6V8WX' );
	$secs    = microtime( true ) - $t;
	$entries = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . Journal::table() . '` WHERE release_id = %s', $id ) );
	$counted = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(count) FROM `' . Journal::table() . '` WHERE release_id = %s', $id ) );
	$posts   = $cycle > 0 ? min( $cycle, $changes ) : $posts;
	$out     = array( 'changes' => $changes, 'posts' => $posts, 'entries' => $entries, 'writes_counted' => $counted, 'seconds' => round( $secs, 1 ), 'memory_at_start_mb' => round( $base / 1048576, 1 ), 'peak_mb' => round( memory_get_peak_usage() / 1048576, 1 ), 'memory_limit' => ini_get( 'memory_limit' ) );
} finally {
	$db->q( "DELETE FROM `{$table}` WHERE release_id = " . $db->str( $id ) );
	$db->q( 'DELETE FROM `' . $store->list_table() . '` WHERE release_id = ' . $db->str( $id ) );
	$db->close();
	$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . Journal::table() . '` WHERE release_id = %s', $id ) );
}
echo wp_json_encode( $out ) . "\n";
exit( $entries === $posts && $counted === $changes ? 0 : 1 );
