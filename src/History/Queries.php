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
			if ( isset( $cols['option_name'] ) ) {
				$names = array( array( '=', $cols['option_name'] ) );
			} elseif ( null === ( $names = self::compared( $sql, 'option_name' ) ) ) {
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
			if ( $cols ) {
				$key = $cols['meta_key'] ?? null;
				$id  = $cols[ $col ] ?? null;
			} else {
				$plain = self::meta_where( $sql, $col );
				if ( null === $plain ) {
					return $whole;
				}
				[ $key, $id ] = $plain;
			}
			if ( null === $key ) {
				return $whole;
			}
			$part = Entry::part( 'meta:' . $key );
			return null !== $id && ctype_digit( $id ) && (int) $id > 0 ? array( "{$kind}:{$id}", $part ) : array( $whole[0], $part );
		}
		return $whole;
	}

	/** A column, perhaps quoted or named with its table. */
	private static function col( string $name ): string {
		return '(?:`?\w+`?\.)?`?' . preg_quote( $name, '/' ) . '`?';
	}

	/** A single-quoted literal (never a double-quoted one: it may be a name under ANSI_QUOTES). */
	const LIT = "'(?:[^'\\\\]|\\\\.)*'";

	/**
	 * The WHERE clause of an UPDATE or a DELETE, without a trailing LIMIT or semicolon; null for any other statement
	 * or one without a WHERE.
	 */
	private static function where( string $sql ): ?string {
		if ( ! preg_match( '/^\s*(?:UPDATE|DELETE)\b/i', $sql ) ) {
			return null; // an INSERT is read only as one row of values (columns()); an INSERT … SELECT not at all
		}
		$at = stripos( $sql, ' WHERE ' );
		if ( false === $at ) {
			return null;
		}
		return (string) preg_replace( '/\s+LIMIT\s+\d+\s*;?\s*$|\s*;\s*$/i', '', substr( $sql, $at + 7 ) );
	}

	/**
	 * The names a WHERE clause compares a column to, when it consists solely of such comparisons (= a literal, IN a
	 * list of literals, or LIKE a literal pattern) joined by OR: [ [ operator, value ] ]. Null for anything else: a
	 * subquery, another column, NOT, BETWEEN, a function, a double-quoted string, AND.
	 *
	 * @return ?array<int, array{0: string, 1: string}>
	 */
	public static function compared( string $sql, string $column ): ?array {
		$where = self::where( $sql );
		if ( null === $where ) {
			return null;
		}
		$c   = self::col( $column );
		$lit = self::LIT;
		$cmp = "{$c}\\s*=\\s*{$lit}|{$c}\\s+IN\\s*\\(\\s*{$lit}(?:\\s*,\\s*{$lit})*\\s*\\)|{$c}\\s+LIKE\\s+{$lit}";
		if ( ! preg_match( "/^\\s*(?:{$cmp})(?:\\s+OR\\s+(?:{$cmp}))*\\s*$/is", $where ) ) {
			return null;
		}
		$out = array();
		preg_match_all( "/{$c}\\s*(=|\\s+IN\\s*\\(|\\s+LIKE\\s+)((?:\\s*,?\\s*{$lit})+)/i", $where, $m, PREG_SET_ORDER );
		foreach ( $m as $x ) {
			$op = stripos( $x[1], 'LIKE' ) !== false ? 'LIKE' : '=';
			preg_match_all( "/{$lit}/", $x[2], $v );
			foreach ( $v[0] as $one ) {
				$out[] = array( $op, self::unquote( $one ) );
			}
		}
		return $out;
	}

	/**
	 * A meta table's WHERE clause, when it's solely its key compared to one literal, perhaps AND its object's ID to a
	 * number: [ key, ID or null ]. Null for anything else.
	 *
	 * @return ?array{0: string, 1: ?string}
	 */
	public static function meta_where( string $sql, string $id_col ): ?array {
		$where = self::where( $sql );
		if ( null === $where ) {
			return null;
		}
		$key = self::col( 'meta_key' ) . '\s*=\s*(' . self::LIT . ')';
		$id  = self::col( $id_col ) . "\\s*=\\s*'?(\\d+)'?";
		if ( preg_match( "/^\\s*{$key}\\s*$/is", $where, $m ) ) {
			return array( self::unquote( $m[1] ), null );
		}
		if ( preg_match( "/^\\s*{$id}\\s+AND\\s+{$key}\\s*$/is", $where, $m ) ) {
			return array( self::unquote( $m[2] ), $m[1] );
		}
		if ( preg_match( "/^\\s*{$key}\\s+AND\\s+{$id}\\s*$/is", $where, $m ) ) {
			return array( self::unquote( $m[1] ), $m[2] );
		}
		return null;
	}

	/** Whether an option name (or a LIKE pattern for names) is only WordPress's scratch: a transient, the cron, the rewrite rules. */
	private static function scratch( string $name, bool $like ): bool {
		$n = strtolower( $like ? str_replace( array( '\\_', '\\%' ), array( '_', '%' ), $name ) : $name );
		return str_starts_with( $n, '_transient_' ) || str_starts_with( $n, '_site_transient_' ) || ( ! $like && in_array( $n, array( 'cron', 'rewrite_rules' ), true ) );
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
