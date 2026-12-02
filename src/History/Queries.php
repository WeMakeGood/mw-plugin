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

	/** WordPress's meta tables => their object's kind, and the column naming it. */
	const META = array( 'postmeta' => array( 'post', 'post_id' ), 'usermeta' => array( 'user', 'user_id' ), 'termmeta' => array( 'term', 'term_id' ), 'commentmeta' => array( 'comment', 'comment_id' ) );

	/** A quoted value as SQL writes it, or a number. */
	const VALUE = "'(?:[^'\\\\]|\\\\.)*'|-?\\d+(?:\\.\\d+)?|NULL";

	/**
	 * What a direct write to one of WordPress's own tables (its name without the prefix) changed, when the statement
	 * names it plainly: [ entity, part ]. A meta table's row by its object and key (post:812, meta:_price), or by its key
	 * alone (table:postmeta, meta:_price); an option by its name; otherwise the table as a whole (table:<name>, no part).
	 * Null when it touches nothing the history records: options that are all transients, the cron or rewrite rules.
	 * Only the WHERE clause is read for an UPDATE or a DELETE, and an INSERT of one row; never a value beyond the names.
	 *
	 * @return ?array{0: string, 1: ?string}
	 */
	public static function named( string $sql, string $short ): ?array {
		$whole = array( Entity::fit( "table:{$short}" ), null );
		$cols  = self::columns( $sql );
		if ( 'options' === $short ) {
			$names = isset( $cols['option_name'] ) ? array( array( '=', $cols['option_name'] ) ) : self::compared( $sql, 'option_name' );
			if ( ! $names ) {
				return $whole;
			}
			$recorded = array_filter( $names, static fn( $n ) => ! self::scratch( $n[1], 'LIKE' === $n[0] ) );
			if ( ! $recorded ) {
				return null; // transients (and WordPress's cron and rewrite rules) only
			}
			return 1 === count( $names ) && '=' === $names[0][0] ? array( Entity::fit( 'option:' . $names[0][1] ), null ) : $whole;
		}
		if ( isset( self::META[ $short ] ) ) {
			[ $kind, $col ] = self::META[ $short ];
			$key            = isset( $cols['meta_key'] ) ? array( array( '=', $cols['meta_key'] ) ) : self::compared( $sql, 'meta_key' );
			$id             = isset( $cols[ $col ] ) ? array( array( '=', $cols[ $col ] ) ) : self::compared( $sql, $col );
			if ( 1 !== count( $key ) || '=' !== $key[0][0] ) {
				return $whole;
			}
			$part = Entry::part( 'meta:' . $key[0][1] );
			if ( 1 === count( $id ) && '=' === $id[0][0] && ctype_digit( $id[0][1] ) && (int) $id[0][1] > 0 ) {
				return array( "{$kind}:{$id[0][1]}", $part );
			}
			return array( $whole[0], $part );
		}
		return $whole;
	}

	/** Whether an option name (or a LIKE pattern for names) is only WordPress's scratch: a transient, the cron, the rewrite rules. */
	private static function scratch( string $name, bool $like ): bool {
		$n = strtolower( $like ? str_replace( array( '\\_', '\\%' ), array( '_', '%' ), $name ) : $name );
		return str_starts_with( $n, '_transient_' ) || str_starts_with( $n, '_site_transient_' ) || ( ! $like && in_array( $n, array( 'cron', 'rewrite_rules' ), true ) );
	}

	/**
	 * The values a column is compared to in a statement's WHERE clause (=, LIKE, IN): [ [ operator, value ] ], values
	 * unquoted. Empty when the WHERE clause doesn't name it.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function compared( string $sql, string $column ): array {
		$at = stripos( $sql, ' WHERE ' );
		if ( false === $at ) {
			return array();
		}
		$where = substr( $sql, $at );
		$out   = array();
		preg_match_all( '/`?\b' . preg_quote( $column, '/' ) . '`?\s*(=|LIKE)\s*(' . self::VALUE . ')/i', $where, $m, PREG_SET_ORDER );
		foreach ( $m as $x ) {
			$out[] = array( strtoupper( $x[1] ), self::unquote( $x[2] ) );
		}
		if ( preg_match_all( '/`?\b' . preg_quote( $column, '/' ) . '`?\s+IN\s*\(([^)]*)\)/i', $where, $in ) ) {
			foreach ( $in[1] as $list ) {
				preg_match_all( '/' . self::VALUE . '/', $list, $v );
				foreach ( $v[0] as $one ) {
					$out[] = array( '=', self::unquote( $one ) );
				}
			}
		}
		return $out;
	}

	/**
	 * An INSERT or REPLACE of one row: its columns and values (unquoted), as $wpdb->insert() writes it. Empty for
	 * anything else (several rows, a SELECT, a statement this can't read plainly).
	 *
	 * @return array<string, string>
	 */
	public static function columns( string $sql ): array {
		if ( ! preg_match( '/^\s*(?:INSERT|REPLACE)\b[^(]*\(\s*([^)]*)\)\s*VALUES\s*\((.*)\)\s*;?\s*$/is', $sql, $m ) ) {
			return array();
		}
		$names = array_map( static fn( $c ) => trim( $c, " `\t\n" ), explode( ',', $m[1] ) );
		preg_match_all( '/' . self::VALUE . '|\)\s*,\s*\(/', $m[2], $v );
		if ( in_array( true, array_map( static fn( $t ) => str_starts_with( $t, ')' ), $v[0] ), true ) || count( $v[0] ) !== count( $names ) ) {
			return array(); // more than one row, or values this can't read
		}
		return array_combine( $names, array_map( array( self::class, 'unquote' ), $v[0] ) );
	}

	private static function unquote( string $v ): string {
		return str_starts_with( $v, "'" ) ? stripcslashes( substr( $v, 1, -1 ) ) : $v;
	}
}
