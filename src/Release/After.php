<?php
/**
 * What WordPress does after a release's rows and files are in, from a fixed set the plugin knows (a caller names an
 * action, never code):
 *   recount_terms     recounts terms: the term_taxonomy IDs named, or every term when none are
 *   flush_cache       empties the object cache (always done: the release wrote the database directly)
 *   flush_rewrite     drops the stored rewrite rules, so the next request rebuilds them with everything it registers
 *   delete_transients deletes the transients named (and their site-wide forms)
 * Each runs again after a release is reversed: they recompute, so running one twice does no harm. One that fails is
 * reported, and leaves the release as it is.
 */

namespace ManagedWord\Plugin\Release;

final class After {

	const ACTIONS = array( 'recount_terms', 'flush_cache', 'flush_rewrite', 'delete_transients' );

	/**
	 * Runs a release's actions, flush_cache always last. Returns why any failed ('' when none did).
	 *
	 * @param array<int, array{action: string, term_taxonomy_ids?: int[], names?: string[]}> $after
	 */
	public static function run( array $after ): string {
		$failed = array();
		foreach ( $after as $a ) {
			try {
				self::one( $a );
			} catch ( \Throwable $e ) {
				$failed[] = $a['action'];
			}
		}
		self::one( array( 'action' => 'flush_cache' ) );
		return $failed ? 'These actions after the release failed: ' . implode( ', ', $failed ) . '.' : '';
	}

	private static function one( array $a ): void {
		global $wpdb;
		switch ( $a['action'] ) {
			case 'recount_terms':
				wp_cache_flush(); // counted from the rows as they are now, not as cached
				$ids  = array_map( 'intval', (array) ( $a['term_taxonomy_ids'] ?? array() ) );
				$rows = $ids
					? $wpdb->get_results( 'SELECT term_taxonomy_id, taxonomy FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id IN (' . implode( ',', $ids ) . ')', ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL
					: $wpdb->get_results( 'SELECT term_taxonomy_id, taxonomy FROM ' . $wpdb->term_taxonomy, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
				$by = array();
				foreach ( (array) $rows as $r ) {
					$by[ (string) $r['taxonomy'] ][] = (int) $r['term_taxonomy_id'];
				}
				foreach ( $by as $tax => $tts ) {
					wp_update_term_count_now( $tts, $tax );
				}
				break;
			case 'flush_cache':
				wp_cache_flush();
				break;
			case 'flush_rewrite':
				delete_option( 'rewrite_rules' );
				break;
			case 'delete_transients':
				foreach ( (array) ( $a['names'] ?? array() ) as $name ) {
					delete_transient( (string) $name );
					delete_site_transient( (string) $name );
				}
				break;
		}
	}
}
