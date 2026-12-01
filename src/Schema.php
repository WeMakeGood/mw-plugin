<?php
/**
 * The plugin's own tables, made with dbDelta on activation and whenever the stored schema version is older than this
 * one (an upgrade by copying files runs no activation hook):
 * - {prefix}mw_keys: the public key of each piece allowed to call the site, with the operations it's allowed;
 * - {prefix}mw_pulls: each pull's record (the key that made it, its root, the site's change mark when it was made),
 *   read by stream.php under SHORTINIT to check a pull's token.
 */

namespace ManagedWord\Plugin;

final class Schema {

	const VERSION = 6;
	const OPTION  = 'mw_schema';

	/** Why the last upgrade didn't take, shown on the plugin's admin page; absent when the tables are as they should be. */
	const PROBLEM = 'mw_schema_problem';

	/** What each table must have once dbDelta has run: its columns, and its indexes (name => unique). */
	const EXPECTED = array(
		'keys'  => array(
			'columns' => array( 'key_id', 'caller', 'public_key', 'ops', 'added' ),
			'indexes' => array( 'PRIMARY' => true ),
		),
		'pulls' => array(
			'columns' => array( 'pull_id', 'owner_key', 'level', 'state', 'created', 'finished', 'token_hash', 'root', 'change_mark', 'files', 'not_consistent', 'why', 'code', 'request_key', 'request_hash' ),
			'indexes' => array( 'PRIMARY' => true, 'created' => false, 'request' => true ),
		),
	);

	public static function keys(): string {
		return $GLOBALS['wpdb']->prefix . 'mw_keys';
	}

	public static function pulls(): string {
		return $GLOBALS['wpdb']->prefix . 'mw_pulls';
	}

	/** Brings the tables up to this version, if they aren't already. */
	public static function upgrade(): void {
		if ( (int) get_option( self::OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		self::install();
	}

	/**
	 * Pulls made by an older version of the plugin are no longer served: their outputs may be in another format (a
	 * files.json before ctime, inode and device made every file look gone). On an upgrade, every pull that's running
	 * or ready is recorded as failed, stopped (which passes: the caller makes a new pull), and its outputs removed.
	 */
	public static function retire_pulls(): int {
		global $wpdb;
		$ids = (array) $wpdb->get_col( 'SELECT pull_id FROM ' . self::pulls() . " WHERE state IN ('running', 'ready')" ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $ids as $id ) {
			$wpdb->update( self::pulls(), array( 'state' => 'failed', 'code' => 'stopped', 'why' => 'The plugin was upgraded since this pull was made: make a new pull.', 'token_hash' => null, 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pull_id' => $id ) );
			if ( preg_match( Pull\Pull::ID_RE, (string) $id ) ) {
				$base = Pull\PrivateDir::path( false );
				if ( '' !== $base ) {
					Pull\Out::quietly( static fn() => Pull\PrivateDir::remove_tree( "{$base}/pull-{$id}" ) );
				}
			}
		}
		return count( $ids );
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		// dbDelta's own format: two spaces after PRIMARY KEY, one field per line.
		dbDelta( 'CREATE TABLE ' . self::keys() . " (
  key_id varchar(40) NOT NULL,
  caller varchar(20) NOT NULL,
  public_key varchar(64) NOT NULL,
  ops text NOT NULL,
  added datetime NOT NULL,
  PRIMARY KEY  (key_id)
) {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::pulls() . " (
  pull_id varchar(40) NOT NULL,
  owner_key varchar(40) NOT NULL DEFAULT '',
  level varchar(20) NOT NULL,
  state varchar(20) NOT NULL,
  created datetime NOT NULL,
  finished datetime NULL,
  token_hash char(64) NULL,
  root text NULL,
  change_mark varchar(32) NOT NULL DEFAULT '',
  files text NULL,
  not_consistent text NULL,
  why text NULL,
  code varchar(32) NULL,
  request_key varchar(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  request_hash char(64) NULL,
  PRIMARY KEY  (pull_id),
  KEY created (created),
  UNIQUE KEY request (owner_key,request_key)
) {$charset};" );
		// dbDelta changes a column's type, never its collation: a request key compares exactly (abc and ABC are two keys).
		$col = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM `' . self::pulls() . '` LIKE %s', 'request_key' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( is_array( $col ) && 'ascii_bin' !== $col['Collation'] ) {
			$wpdb->query( 'ALTER TABLE `' . self::pulls() . '` MODIFY request_key varchar(64) CHARACTER SET ascii COLLATE ascii_bin NULL' ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$problem = self::problem();
		if ( null !== $problem ) {
			// Not marked done: the next boot tries again, and the admin page says why meanwhile.
			update_option( self::PROBLEM, $problem, false );
			return;
		}
		delete_option( self::PROBLEM );
		$was = (int) get_option( self::OPTION, 0 );
		if ( $was > 0 && $was < self::VERSION ) {
			self::retire_pulls(); // an upgrade: not a first install, nor activating the same version again
		}
		update_option( self::OPTION, self::VERSION, true ); // autoloaded: read on every request by upgrade()
	}

	/**
	 * What the tables lack after dbDelta (a column, an index, or the table itself), or null when they're complete.
	 * dbDelta reports nothing when an ALTER fails (a missing privilege, a full disk), so this is checked, not assumed.
	 * The reason names the table and what's missing, never a path.
	 */
	public static function problem(): ?string {
		global $wpdb;
		foreach ( self::EXPECTED as $which => $want ) {
			$table = 'keys' === $which ? self::keys() : self::pulls();
			$have  = $wpdb->get_col( 'SHOW COLUMNS FROM `' . $table . '`', 0 ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $have ) {
				return "The table {$table} couldn't be made." . ( $wpdb->last_error ? " The database said: {$wpdb->last_error}" : '' );
			}
			$missing = array_diff( $want['columns'], $have );
			if ( $missing ) {
				return "The table {$table} lacks the column" . ( count( $missing ) > 1 ? 's ' : ' ' ) . implode( ', ', $missing ) . '.';
			}
			$indexes = array();
			foreach ( (array) $wpdb->get_results( 'SHOW INDEX FROM `' . $table . '`', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
				$indexes[ $r['Key_name'] ] = '0' === (string) $r['Non_unique'];
			}
			if ( 'pulls' === $which ) {
				$col = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM `' . $table . '` LIKE %s', 'request_key' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
				if ( ! is_array( $col ) || 'ascii_bin' !== $col['Collation'] ) {
					return "The table {$table}'s column request_key doesn't compare exactly (ascii_bin).";
				}
			}
			foreach ( $want['indexes'] as $name => $unique ) {
				if ( ! isset( $indexes[ $name ] ) || $indexes[ $name ] !== $unique ) {
					return "The table {$table} lacks its " . ( $unique ? 'unique ' : '' ) . "index {$name}.";
				}
			}
		}
		return null;
	}
}
