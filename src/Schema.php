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

	const VERSION = 4;
	const OPTION  = 'mw_schema';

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
  request_key varchar(64) NULL,
  PRIMARY KEY  (pull_id),
  KEY created (created),
  UNIQUE KEY request (owner_key,request_key)
) {$charset};" );
		update_option( self::OPTION, self::VERSION, true ); // autoloaded: read on every request by upgrade()
	}
}
