<?php
/**
 * The export's SQL, apart from any connection, so it can be tested on its own: how a column is read, how a value is
 * written, and the keyset predicate that pages a table by its key.
 */

namespace ManagedWord\Plugin\Pull;

final class Sql {

	/** Column types written as 0x hex: binary strings and spatial values (as mysqldump --hex-blob does). */
	const BINARY_RE = '/^(tiny|medium|long)?blob\b|^(var)?binary\b|^(geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection|geomcollection)\b/i';

	/** Column types whose values are numbers, written unquoted when they compare (keyset bounds). */
	const NUMBER_RE = '/^(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real|bit|year)\b/i';

	public static function name( string $n ): string {
		return '`' . str_replace( '`', '``', $n ) . '`';
	}

	/** Whether a column is generated (VIRTUAL, STORED or PERSISTENT): its value is MySQL's to compute. */
	public static function generated( string $extra ): bool {
		return (bool) preg_match( '/\b(VIRTUAL|STORED|PERSISTENT)\b/i', $extra );
	}

	public static function bit( string $type ): bool {
		return (bool) preg_match( '/^bit\b/i', $type );
	}

	public static function binary( string $type ): bool {
		return (bool) preg_match( self::BINARY_RE, $type );
	}

	public static function float( string $type ): bool {
		return (bool) preg_match( '/^float\b/i', $type );
	}

	/**
	 * How a column is selected.
	 * - A BIT column read as stored comes as mysqli chooses (a decimal string from mysqlnd, bytes from
	 *   libmysqlclient), and either written in quotes loads as the bytes of that text; read as its number (col+0) and
	 *   written unquoted, it loads as the same bits.
	 * - A FLOAT column's text is rounded to 6 significant digits, which loads back as a different value; read as a
	 *   double (col+0e0: a DOUBLE literal makes the sum a double; CAST AS DOUBLE isn't in MySQL before 8.0.17), its text
	 *   has enough digits to load back as the same float.
	 */
	public static function select( string $col, string $type ): string {
		if ( self::bit( $type ) ) {
			return self::name( $col ) . '+0 AS ' . self::name( $col );
		}
		if ( self::float( $type ) ) {
			return self::name( $col ) . '+0e0 AS ' . self::name( $col );
		}
		return self::name( $col );
	}

	/**
	 * A value as an SQL literal: NULL; a BIT column's number unquoted; a binary column as 0x hex; otherwise a quoted,
	 * escaped string.
	 *
	 * @param callable $escape fn( string ): string, the connection's real_escape_string.
	 */
	public static function literal( ?string $v, string $type, callable $escape ): string {
		if ( null === $v ) {
			return 'NULL';
		}
		if ( self::bit( $type ) ) {
			if ( ! ctype_digit( $v ) ) {
				throw new \UnexpectedValueException( 'A BIT column came back as something other than a number.' );
			}
			return $v;
		}
		if ( self::binary( $type ) ) {
			return '' === $v ? "''" : '0x' . bin2hex( $v );
		}
		return "'" . $escape( $v ) . "'";
	}

	/** A key's value in a comparison: a number unquoted (so a BIGINT never compares as a double), else as literal(). */
	public static function bound( ?string $v, string $type, callable $escape ): string {
		if ( null !== $v && preg_match( self::NUMBER_RE, $type ) && preg_match( '/^-?\d+(\.\d+)?([eE][-+]?\d+)?$/', $v ) ) {
			return $v;
		}
		return self::literal( $v, $type, $escape );
	}

	/**
	 * The rows after $last in key order: for a key (a, b, c), a >= x AND (a > x OR (a = x AND (b > y OR (b = y AND
	 * c > z)))). The leading a >= x lets MySQL range-scan the key's index, which a row comparison (a, b) > (x, y)
	 * doesn't on every version.
	 *
	 * @param string[] $cols  The key's columns, in index order.
	 * @param string[] $bounds Each column's last value, already as a literal (bound()).
	 */
	public static function after( array $cols, array $bounds ): string {
		$n    = count( $cols );
		$expr = self::name( $cols[ $n - 1 ] ) . ' > ' . $bounds[ $n - 1 ];
		for ( $i = $n - 2; $i >= 0; $i-- ) {
			$c    = self::name( $cols[ $i ] );
			$expr = "{$c} > {$bounds[ $i ]} OR ({$c} = {$bounds[ $i ]} AND ({$expr}))";
		}
		return 1 === $n ? $expr : self::name( $cols[0] ) . " >= {$bounds[0]} AND ({$expr})";
	}

	public static function order( array $cols ): string {
		return implode( ', ', array_map( array( self::class, 'name' ), $cols ) );
	}

	/**
	 * The key to page a table by: its primary key, otherwise a unique key whose columns are all NOT NULL and none
	 * generated, approximate (FLOAT, DOUBLE: a bound written as text may not compare equal to the value read), an ENUM
	 * or SET (ORDER BY sorts them by member number, but a bound compares them as strings, so paging would skip rows) or
	 * cut to a prefix; null when it has none (it's then read whole, unbuffered).
	 *
	 * @param array<int, array{Key_name: string, Non_unique: int|string, Seq_in_index: int|string, Column_name: string, Sub_part: ?string}> $index SHOW INDEX rows.
	 * @param array<string, array{type: string, nullable: bool, generated: bool}> $columns
	 * @return ?string[]
	 */
	public static function key( array $index, array $columns ): ?array {
		$keys = array();
		foreach ( $index as $r ) {
			if ( '0' !== (string) $r['Non_unique'] ) {
				continue;
			}
			$keys[ $r['Key_name'] ][ (int) $r['Seq_in_index'] ] = $r;
		}
		uksort( $keys, static fn( $a, $b ) => ( 'PRIMARY' === $b ) <=> ( 'PRIMARY' === $a ) ?: strcmp( $a, $b ) );
		foreach ( $keys as $parts ) {
			ksort( $parts );
			$cols = array();
			foreach ( $parts as $r ) {
				$c = $columns[ $r['Column_name'] ] ?? null;
				if ( null === $c || $c['nullable'] || $c['generated'] || null !== $r['Sub_part'] || preg_match( '/^(float|double|real|enum|set)\\b/i', $c['type'] ) ) {
					continue 2;
				}
				$cols[] = (string) $r['Column_name'];
			}
			return $cols;
		}
		return null;
	}

	/**
	 * A row's fingerprint input: each stored column's value in column order, as the export reads it (BIT as its
	 * number), NULL as "N", any other value as its byte length, ":", then its bytes. Binary-safe and unambiguous.
	 *
	 * @param array<int, ?string> $values
	 */
	public static function serial( array $values ): string {
		$s = '';
		foreach ( $values as $v ) {
			$s .= null === $v ? 'N' : strlen( $v ) . ':' . $v;
		}
		return $s;
	}

	/** A row's key in fingerprints.json: the value for a one-column key, a JSON array of values for more; binary as 0x hex. */
	public static function row_key( array $values, array $types ): string {
		$vals = array();
		foreach ( $values as $i => $v ) {
			$vals[] = null !== $v && self::binary( $types[ $i ] ) ? '0x' . bin2hex( $v ) : $v;
		}
		return 1 === count( $vals ) ? (string) $vals[0] : (string) json_encode( $vals, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
