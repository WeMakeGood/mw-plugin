<?php
/** The lease in the options table, written with conditional SQL so two requests can't both take it. */

namespace ManagedWord\Plugin;

final class WordPressLeaseStore implements LeaseStore {

	public function read(): ?array {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Lease::OPTION ) );
		$v   = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $v ) ? $v : null;
	}

	public function add( array $lease ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
			Lease::OPTION, (string) wp_json_encode( $lease )
		) );
	}

	public function replace( array $old, array $new ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
			(string) wp_json_encode( $new ), Lease::OPTION, (string) wp_json_encode( $old )
		) );
	}

	public function remove( array $old ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
			Lease::OPTION, (string) wp_json_encode( $old )
		) );
	}
}
