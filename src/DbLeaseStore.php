<?php
/**
 * The lease in the options table, on a connection of the plugin's own (Release\Db) rather than $wpdb: for restore.php,
 * which may run with no WordPress at all. The same row and the same statements as WordPressLeaseStore, the lease written
 * as the same JSON, so the two take and give it up against each other safely.
 */

namespace ManagedWord\Plugin;

use ManagedWord\Plugin\Release\Db;

final class DbLeaseStore implements LeaseStore {

	/** @param string $options The options table's name (its prefix and options). */
	public function __construct( private Db $db, private string $options ) {}

	public function read(): ?array {
		$raw = $this->db->one( "SELECT option_value FROM `{$this->options}` WHERE option_name = " . $this->db->str( Lease::OPTION ) );
		$v   = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $v ) ? $v : null;
	}

	public function add( array $lease ): bool {
		return 1 === $this->db->q( "INSERT IGNORE INTO `{$this->options}` (option_name, option_value, autoload) VALUES (" . $this->db->str( Lease::OPTION ) . ', ' . $this->db->str( (string) json_encode( $lease ) ) . ", 'off')" );
	}

	public function replace( array $old, array $new ): bool {
		return 1 === $this->db->q( "UPDATE `{$this->options}` SET option_value = " . $this->db->str( (string) json_encode( $new ) ) . ' WHERE option_name = ' . $this->db->str( Lease::OPTION ) . ' AND option_value = ' . $this->db->str( (string) json_encode( $old ) ) );
	}

	public function remove( array $old ): bool {
		return 1 === $this->db->q( "DELETE FROM `{$this->options}` WHERE option_name = " . $this->db->str( Lease::OPTION ) . ' AND option_value = ' . $this->db->str( (string) json_encode( $old ) ) );
	}
}
