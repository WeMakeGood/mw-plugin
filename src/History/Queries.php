<?php
/**
 * Writes to plugins' own tables, seen through $wpdb's query filter: a write (INSERT, REPLACE, UPDATE, DELETE) or a
 * change of structure (CREATE, ALTER, DROP, TRUNCATE, RENAME) to a table of this install that no hook records (not
 * WordPress's own, not the plugin's own, not a temporary one) is recorded as a whole table (table:<name without the
 * prefix>), never its query or its values. A read costs one look at the query's first letter; a write, one regex.
 * Writes made outside $wpdb (another connection, as a release's own) aren't seen here.
 */

namespace ManagedWord\Plugin\History;

final class Queries {

	/** The first letters of the statements that write: INSERT, REPLACE/RENAME, UPDATE, DELETE/DROP, CREATE, ALTER, TRUNCATE. */
	const FIRST = array( 'I' => true, 'i' => true, 'R' => true, 'r' => true, 'U' => true, 'u' => true, 'D' => true, 'd' => true, 'C' => true, 'c' => true, 'A' => true, 'a' => true, 'T' => true, 't' => true );

	/** A write's verb and its (first) table, a database's name before it allowed. */
	const RE = '/^\s*(?:(INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?|(UPDATE)\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*|(DELETE)\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*FROM\s+|(TRUNCATE)\s+(?:TABLE\s+)?|(CREATE|ALTER|DROP|RENAME)\s+(?:(TEMPORARY)\s+|IGNORE\s+)?TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?)(?:`?[A-Za-z0-9_$]+`?\.)?`?([A-Za-z0-9_$]+)`?/i';

	const ACTIONS = array( 'INSERT' => 'insert', 'REPLACE' => 'insert', 'UPDATE' => 'update', 'DELETE' => 'delete', 'TRUNCATE' => 'delete', 'CREATE' => 'ddl', 'ALTER' => 'ddl', 'DROP' => 'ddl', 'RENAME' => 'ddl' );

	/**
	 * A query's write, or null for anything else: [ action, the table's full name ]. A temporary table's is null.
	 *
	 * @return ?array{0: string, 1: string}
	 */
	public static function parse( string $sql ): ?array {
		$start = ltrim( substr( $sql, 0, 32 ) );
		if ( '' === $start || ! isset( self::FIRST[ $start[0] ] ) ) {
			return null;
		}
		if ( ! preg_match( self::RE, $sql, $m ) ) {
			return null;
		}
		if ( '' !== ( $m[6] ?? '' ) ) {
			return null; // CREATE or DROP TEMPORARY TABLE: scratch, gone with the connection
		}
		$verb = strtoupper( $m[1] ?: ( $m[2] ?: ( $m[3] ?: ( $m[4] ?: $m[5] ) ) ) );
		return array( self::ACTIONS[ $verb ], $m[7] );
	}

	/**
	 * The table a write records, without the prefix, or null when the write isn't recorded here: another install's
	 * table, one a hook records, or one of the plugin's own.
	 *
	 * @param array<string, true> $skip Full names of tables never recorded here.
	 */
	public static function table( string $name, string $prefix, array $skip ): ?string {
		if ( isset( $skip[ $name ] ) || '' === $prefix || ! str_starts_with( $name, $prefix ) || strlen( $name ) === strlen( $prefix ) ) {
			return null;
		}
		$short = substr( $name, strlen( $prefix ) );
		return str_starts_with( $short, 'mw_' ) && \ManagedWord\Plugin\Release\Rows::own_table( $short ) ? null : $short;
	}
}
