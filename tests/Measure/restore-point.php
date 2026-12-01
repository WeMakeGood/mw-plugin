<?php
/**
 * How long an update's restore point takes, and how much memory, on a database of some size: 200,000 postmeta rows
 * added to wp-env's site, the restore point taken and restored, each timed, with PHP's peak memory, under the memory
 * limit a small site has (128M; WP-CLI lifts PHP's, so it's set here). Not part of the plugin.
 *
 *   npx wp-env run cli wp eval-file wp-content/plugins/managedword/tests/Measure/restore-point.php [rows]
 */

use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Update\RestorePoint;

ini_set( 'memory_limit', '128M' ); // phpcs:ignore WordPress.PHP.IniSet
global $wpdb;
$rows = (int) ( $args[0] ?? 200000 );
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE 'mw\\_measure\\_%'" );
$wpdb->suppress_errors( true );
$wpdb->query( 'SET SESSION cte_max_recursion_depth = 10000000' ); // MySQL's; MariaDB's is max_recursive_iterations
$wpdb->query( 'SET SESSION max_recursive_iterations = 10000000' );
$wpdb->suppress_errors( false );
$made = $wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$rows}) SELECT 1 + i % 500, CONCAT('mw_measure_', i % 50), CONCAT(MD5(i), ' it''s; \"quoted\"\\n', REPEAT('x', i % 400)) FROM n" );
if ( $rows !== (int) $made ) {
	WP_CLI::error( "Only {$made} rows were added: " . $wpdb->last_error );
}
$wpdb->query( "ANALYZE TABLE {$wpdb->postmeta}" );
$size = static fn(): string => (string) $wpdb->get_var( 'SELECT ROUND(SUM(data_length + index_length) / 1048576, 1) FROM information_schema.tables WHERE table_schema = DATABASE()' );
$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" );
printf( "PHP %s, memory_limit %s; postmeta rows: %d; database: %s MiB\n", PHP_VERSION, ini_get( 'memory_limit' ), $count, $size() );

$id    = 'upd_01JDX8E6K7M2Q8R4T6V0W2X4YZ';
$point = new RestorePoint( Releases::dir( $id, true ), $wpdb->prefix );
$ticks = 0;
$tick  = static function () use ( &$ticks ): void {
	++$ticks;
};
gc_collect_cycles();
memory_reset_peak_usage();
$base = memory_get_usage();
$t0   = microtime( true );
$point->take( $id, $tick );
printf( "take:    %.1f s, dump %.1f MiB gzipped, peak memory %.1f MiB above the start (%.1f MiB in all), %d ticks\n", microtime( true ) - $t0, filesize( $point->path() ) / 1048576, ( memory_get_peak_usage() - $base ) / 1048576, memory_get_peak_usage() / 1048576, $ticks );

$checksum = (string) $wpdb->get_var( "CHECKSUM TABLE {$wpdb->postmeta} EXTENDED", 1 );
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = 'mw_measure_7'" ); // something to put back
gc_collect_cycles();
memory_reset_peak_usage();
$base  = memory_get_usage();
$ticks = 0;
$t0    = microtime( true );
$done  = $point->restore( $tick );
wp_cache_flush();
printf( "restore: %.1f s, %d statements into %d tables, peak memory %.1f MiB above the start (%.1f MiB in all), %d ticks\n", microtime( true ) - $t0, $done['statements'], $done['tables'], ( memory_get_peak_usage() - $base ) / 1048576, memory_get_peak_usage() / 1048576, $ticks );
printf( "postmeta as at the restore point: %s\n", $checksum === (string) $wpdb->get_var( "CHECKSUM TABLE {$wpdb->postmeta} EXTENDED", 1 ) ? 'yes' : 'NO' );

$point->remove();
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE 'mw\\_measure\\_%'" );
