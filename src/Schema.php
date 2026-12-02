<?php
/**
 * The plugin's own tables, made with dbDelta on activation and whenever the stored schema version is older than this
 * one (an upgrade by copying files runs no activation hook):
 * - {prefix}mw_keys: the public key of each piece allowed to call the site, with the operations it's allowed;
 * - {prefix}mw_pulls: each pull's record (the key that made it, its root, the site's change mark when it was made),
 *   read by stream.php under SHORTINIT to check a pull's token;
 * - {prefix}mw_release_list, {prefix}mw_releases, {prefix}mw_reservations: releases, one row each; their changes, one
 *   row per change; and the IDs set aside for them (Release\Store). InnoDB, always: a release's plan and its rows are
 *   written in one transaction. An update is a release of kind update: its items and checks, how far it got (step),
 *   its pass's SHA-256 while it's in maintenance, its outcome and its checks' answers are kept on its row; and the
 *   person behind a release or an update (by_person, from the request that applied it) and when its changes were
 *   recorded in the site's history (history_recorded);
 * - {prefix}mw_journal: the site's history (History\Journal), one row per entry;
 * - {prefix}mw_mail: the site's mail held while it's paused (Pause\Mail), one row per message, sent when the pause ends.
 */

namespace ManagedWord\Plugin;

final class Schema {

	const VERSION = 22;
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
		'release_list' => array(
			'columns' => array( 'release_id', 'owner_key', 'state', 'manifest', 'manifest_hash', 'units', 'token_hash', 'created', 'finished', 'why', 'code', 'refusals', 'holder', 'read_token_hash', 'read_token_until', 'summary', 'checked', 'after_actions', 'kind', 'items', 'step', 'pass_hash', 'outcome', 'checks', 'resolution', 'restored_names', 'by_person', 'history_recorded', 'history_tries' ),
			'indexes' => array( 'PRIMARY' => true, 'created' => false ),
		),
		'releases' => array(
			'columns' => array( 'release_id', 'n', 'kind', 'target', 'before_value', 'after_value', 'state', 'why' ),
			'indexes' => array( 'PRIMARY' => true ),
		),
		'release_items' => array(
			'columns' => array( 'release_id', 'n', 'kind', 'body' ),
			'indexes' => array( 'PRIMARY' => true, 'kind' => false ),
		),
		'release_units' => array(
			'columns' => array( 'release_id', 'n', 'f', 'size', 'sha256', 'path', 'mode', 'have', 'complete' ),
			'indexes' => array( 'PRIMARY' => true ),
		),
		'reservations' => array(
			'columns' => array( 'release_id', 'tbl', 'start_id', 'count_ids', 'owner_key', 'created' ),
			'indexes' => array( 'PRIMARY' => true, 'created' => false ),
		),
		'journal' => array(
			'columns' => array( 'id', 'entry', 'upsert_key', 'first_at', 'at', 'kind', 'entity', 'parts', 'cols', 'parts_more', 'count', 'action', 'actor_type', 'actor', 'login', 'source', 'release_id' ),
			'indexes' => array( 'PRIMARY' => true, 'entry' => true, 'upsert_key' => true, 'first_at' => false, 'entity' => false, 'kind' => false, 'release_id' => false, 'actor_type' => false, 'source' => false, 'login' => false ),
		),
		'mail' => array(
			'columns' => array( 'id', 'held', 'size', 'message', 'claimed' ),
			'indexes' => array( 'PRIMARY' => true ),
		),
	);

	/** The tables that must be InnoDB. */
	const TRANSACTIONAL = array( 'release_list', 'releases', 'reservations', 'release_items', 'release_units', 'journal' );

	public static function keys(): string {
		return $GLOBALS['wpdb']->prefix . 'mw_keys';
	}

	public static function pulls(): string {
		return $GLOBALS['wpdb']->prefix . 'mw_pulls';
	}

	/** One of the plugin's tables by its name in EXPECTED. */
	public static function table( string $which ): string {
		return $GLOBALS['wpdb']->prefix . 'mw_' . $which;
	}

	/**
	 * Whether the stored tables are this code's version. While they're behind (an upgrade not yet done, or done by
	 * another request now), the history doesn't write and releases and updates answer busy.
	 */
	public static function current(): bool {
		return (int) get_option( self::OPTION, 0 ) >= self::VERSION;
	}

	/** Brings the tables up to this version, if they aren't already. */
	public static function upgrade(): void {
		if ( (int) get_option( self::OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		// One request at a time: the others go on as they are rather than repeating its ALTERs (they wait on its locks).
		global $wpdb;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock() ) ) ) {
			return;
		}
		try {
			$now = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
			if ( $now < self::VERSION ) { // read again, past any cache: the one that held the lock may have finished
				self::install();
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock() ) );
		}
	}

	/** The database lock an upgrade of this install's tables holds. */
	public static function lock(): string {
		return substr( 'mw_schema_' . DB_NAME . '_' . $GLOBALS['wpdb']->prefix, 0, 64 );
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
		dbDelta( 'CREATE TABLE ' . self::table( 'release_list' ) . " (
  release_id varchar(40) NOT NULL,
  owner_key varchar(40) NOT NULL,
  state varchar(20) NOT NULL,
  manifest longtext NULL,
  manifest_hash char(64) NOT NULL,
  units longtext NOT NULL,
  token_hash char(64) NULL,
  created datetime NOT NULL,
  finished datetime NULL,
  why text NULL,
  code varchar(32) NULL,
  refusals longtext NULL,
  holder varchar(80) NULL,
  read_token_hash char(64) NULL,
  read_token_until datetime NULL,
  summary text NULL,
  checked datetime NULL,
  after_actions text NULL,
  kind varchar(8) NOT NULL DEFAULT 'release',
  items text NULL,
  step varchar(20) NULL,
  pass_hash char(64) NULL,
  outcome varchar(20) NULL,
  checks text NULL,
  resolution text NULL,
  restored_names longtext NULL,
  by_person varchar(40) NULL,
  history_recorded datetime NULL,
  history_tries tinyint unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (release_id),
  KEY created (created)
) ENGINE=InnoDB {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'releases' ) . " (
  release_id varchar(40) NOT NULL,
  n int unsigned NOT NULL,
  kind varchar(8) NOT NULL,
  target text NOT NULL,
  before_value longtext NULL,
  after_value longtext NULL,
  state varchar(20) NOT NULL,
  why text NULL,
  PRIMARY KEY  (release_id,n)
) ENGINE=InnoDB {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'release_items' ) . " (
  release_id varchar(40) NOT NULL,
  n int unsigned NOT NULL,
  kind varchar(8) NOT NULL,
  body longtext NOT NULL,
  PRIMARY KEY  (release_id,n),
  KEY kind (release_id,kind,n)
) ENGINE=InnoDB {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'release_units' ) . " (
  release_id varchar(40) NOT NULL,
  n int unsigned NOT NULL,
  f int NOT NULL,
  size bigint unsigned NOT NULL,
  sha256 char(64) NOT NULL,
  path text NULL,
  mode char(4) NULL,
  have bigint unsigned NOT NULL DEFAULT 0,
  complete tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY  (release_id,n,f)
) ENGINE=InnoDB {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'reservations' ) . " (
  release_id varchar(40) NOT NULL,
  tbl varchar(64) NOT NULL,
  start_id bigint unsigned NOT NULL,
  count_ids int unsigned NOT NULL,
  owner_key varchar(40) NOT NULL,
  created datetime NOT NULL,
  PRIMARY KEY  (release_id,tbl),
  KEY created (created)
) ENGINE=InnoDB {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'journal' ) . " (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  entry varchar(40) NOT NULL,
  upsert_key char(32) NULL,
  first_at datetime(6) NOT NULL,
  at datetime(6) NOT NULL,
  kind varchar(20) NOT NULL,
  entity varchar(191) NOT NULL,
  parts text NOT NULL,
  cols tinyint NOT NULL DEFAULT 1,
  parts_more int unsigned NOT NULL DEFAULT 0,
  count int unsigned NOT NULL DEFAULT 1,
  action varchar(12) NOT NULL,
  actor_type varchar(12) NOT NULL,
  actor varchar(64) NOT NULL DEFAULT '',
  login varchar(60) NOT NULL DEFAULT '',
  source varchar(191) NOT NULL DEFAULT '',
  release_id varchar(40) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY entry (entry),
  UNIQUE KEY upsert_key (upsert_key),
  KEY first_at (first_at),
  KEY entity (entity,id),
  KEY kind (kind,id),
  KEY release_id (release_id,id),
  KEY actor_type (actor_type,id),
  KEY source (source,id),
  KEY login (login,id)
) ENGINE=InnoDB {$charset};" );
		dbDelta( 'CREATE TABLE ' . self::table( 'mail' ) . " (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  held datetime NOT NULL,
  size int unsigned NOT NULL,
  message longtext CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  claimed datetime NULL,
  PRIMARY KEY  (id)
) {$charset};" );
		// dbDelta never changes an engine: a history table made otherwise (an older version, a host's default) is moved.
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', self::table( 'journal' ) ) );
		if ( is_string( $engine ) && 'InnoDB' !== $engine ) {
			$wpdb->query( 'ALTER TABLE `' . self::table( 'journal' ) . '` ENGINE=InnoDB' ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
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
			$table = self::table( $which );
			$have  = $wpdb->get_col( 'SHOW COLUMNS FROM `' . $table . '`', 0 ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $have ) {
				return "The table {$table} couldn't be made." . ( $wpdb->last_error ? " The database said: {$wpdb->last_error}" : '' );
			}
			if ( in_array( $which, self::TRANSACTIONAL, true ) ) {
				$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $table ) );
				if ( 'InnoDB' !== $engine ) {
					return "The table {$table} isn't InnoDB, so a release can't be applied in one transaction.";
				}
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
