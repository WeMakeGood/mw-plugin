<?php
/**
 * What the history costs. Run inside WordPress, once with the plugin and once without it, with WordPress's own query
 * log on:
 *   wp eval-file tests/Measure/history.php --exec="define( 'SAVEQUERIES', true );"
 *   wp eval-file tests/Measure/history.php --exec="define( 'SAVEQUERIES', true );" --skip-plugins=managedword
 * Each case gives the medians, in milliseconds, of its whole time, the site's queries (how many, and their time, from
 * SAVEQUERIES), and with the plugin, the history's own parts: recording (Journal::record, and how many calls), the
 * query filter (Hooks::query) and writing (Journal::flush, on its own connection). The cases: a post save (one save a request: the history written at its end, as a request's
 * shutdown writes it), the same post saved again (joined to its entry) and a new post's first update (a new entry); a
 * write-heavy request (500 meta updates on one post, then written); and a read-heavy page (WP_Query and each post's
 * meta and terms, with the object cache emptied first, so every read is a query through $wpdb's query filter), and a
 * plain read loop (5000 SELECTs). Everything it makes is removed after.
 */

use ManagedWord\Plugin\History\Journal;

$on    = class_exists( Journal::class ) && has_filter( 'query', array( \ManagedWord\Plugin\History\Hooks::class, 'query' ) );
$flush = static function () use ( $on ): void {
	if ( $on ) {
		Journal::flush(); // what the request's end does
	}
};
$median = static function ( array $v ): float {
	sort( $v );
	return $v[ intdiv( count( $v ), 2 ) ];
};
$stats = static function ( array $runs ) use ( $median ): array {
	$ms  = array_column( $runs, 'ms' );
	$out = array( 'median' => round( $median( $ms ), 3 ), 'min' => round( min( $ms ), 3 ), 'max' => round( max( $ms ), 3 ), 'runs' => count( $ms ) );
	foreach ( array( 'queries', 'query_ms', 'record_ms', 'records', 'filter_ms', 'filtered', 'flush_ms' ) as $k ) {
		if ( isset( $runs[0][ $k ] ) ) {
			$out[ $k ] = round( $median( array_column( $runs, $k ) ), 3 );
		}
	}
	return $out;
};
$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 1 );
wp_set_current_user( $admin );
$made = array();
$time = static function ( callable $fn ) use ( $flush, $on ): array {
	global $wpdb;
	$wpdb->queries = array();
	if ( $on ) {
		Journal::profile( true );
	}
	$t = hrtime( true );
	$fn();
	$flush();
	$out = array( 'ms' => ( hrtime( true ) - $t ) / 1e6, 'queries' => count( (array) $wpdb->queries ), 'query_ms' => 1000 * array_sum( array_map( static fn( $q ) => (float) $q[1], (array) $wpdb->queries ) ) );
	if ( $on ) {
		$p    = Journal::profile( false );
		$out += array( 'record_ms' => $p['record'] / 1e6, 'records' => $p['records'], 'filter_ms' => $p['query'] / 1e6, 'filtered' => $p['queries'], 'flush_ms' => $p['flush'] / 1e6 );
	}
	return $out;
};

// Warm up: autoloads, the first query of each kind.
$made[] = $warm = wp_insert_post( array( 'post_title' => 'Warm', 'post_status' => 'publish' ) );
wp_update_post( array( 'ID' => $warm, 'post_title' => 'Warm 2' ) );
$flush();

$post   = $made[] = wp_insert_post( array( 'post_title' => 'Measure', 'post_status' => 'publish', 'post_content' => str_repeat( 'Lorem ipsum dolor sit amet. ', 40 ) ) );
$flush();
$same = array();
for ( $i = 0; $i < 40; $i++ ) {
	$same[] = $time( static fn() => wp_update_post( array( 'ID' => $post, 'post_title' => "Measure {$i}", 'post_content' => "Body {$i} " . str_repeat( 'Lorem ipsum. ', 40 ) ) ) );
}
$fresh = array();
$ids   = array();
for ( $i = 0; $i < 40; $i++ ) {
	$made[] = $ids[] = wp_insert_post( array( 'post_title' => "Fresh {$i}", 'post_status' => 'publish' ) );
}
$flush();
foreach ( $ids as $i => $id ) {
	$fresh[] = $time( static fn() => wp_update_post( array( 'ID' => $id, 'post_title' => "Fresh {$i} again" ) ) );
}

$meta = array();
for ( $r = 0; $r < 7; $r++ ) {
	$made[] = $p = wp_insert_post( array( 'post_title' => "Order {$r}", 'post_status' => 'publish' ) );
	$flush();
	$meta[] = $time( static function () use ( $p ): void {
		for ( $i = 1; $i <= 500; $i++ ) {
			update_post_meta( $p, "_field_{$i}", "value {$i}" );
		}
	} );
}

$page = array();
$q0   = 0;
for ( $r = 0; $r < 15; $r++ ) {
	wp_cache_flush();
	$q0     = get_num_queries();
	$page[] = $time( static function (): void {
		$q = new WP_Query( array( 'posts_per_page' => 20, 'post_status' => 'publish' ) );
		foreach ( $q->posts as $p ) {
			get_post_meta( $p->ID );
			get_the_terms( $p->ID, 'category' );
			get_permalink( $p );
		}
	} );
}

global $wpdb;
$reads = array();
for ( $r = 0; $r < 7; $r++ ) {
	$reads[] = $time( static function () use ( $wpdb ): void {
		for ( $i = 0; $i < 5000; $i++ ) {
			$wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'" );
		}
	} );
}

foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
$flush();
if ( $on ) {
	$wpdb->query( 'DELETE FROM ' . Journal::table() . " WHERE actor_type = 'cli'" );
}

echo wp_json_encode( array(
	'history'                    => $on,
	'post_save_same_post'        => $stats( $same ),
	'post_save_new_entry'        => $stats( $fresh ),
	'meta_500_one_request'       => $stats( $meta ),
	'read_page_20_posts'         => $stats( $page ),
	'read_5000_selects'          => $stats( $reads ),
), JSON_PRETTY_PRINT ) . "\n";
