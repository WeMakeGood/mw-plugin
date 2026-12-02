<?php
/**
 * Rows as a release names them: a table (without the site's prefix) and a key as fingerprints.json writes it (the
 * value for a one-column key, a JSON array of the values for more; a binary value as 0x and hex). The table's key is
 * found by the pull's own rule (Sql::key), and a row's fingerprint is the pull's (Export: each stored column, in column
 * order, read as the export reads it, Sql::serial, xxh128), so a fingerprint read here compares with fingerprints.json.
 *
 * Values travel as the dump writes them, one JSON string per column, or null: a binary or spatial column as 0x and hex,
 * a BIT column as its decimal number, anything else as its text. Generated columns are MySQL's to compute: they are
 * never read into values, and never written.
 *
 * Holds no rules about what a row means. It refuses only what is the plugin's own: its tables, and the options it keeps
 * for itself (the lease, its link, its folder, the change mark, its schema, the release in progress, the history's last
 * problem, one-use values).
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\Sql;

final class Rows {

	/** The plugin's own tables, never changed by a release. */
	const OWN_TABLES = array( 'mw_keys', 'mw_pulls', 'mw_releases', 'mw_release_list', 'mw_reservations', 'mw_release_items', 'mw_release_units', 'mw_journal' );

	/** Whether a table (without the prefix) is the plugin's own: one of OWN_TABLES, or an update's restore at work. */
	public static function own_table( string $short ): bool {
		return in_array( $short, self::OWN_TABLES, true ) || (bool) preg_match( Export::RESTORING_RE, $short );
	}

	/** The plugin's own options, never changed by a release. */
	const OWN_OPTIONS = '/^(mw_lease|mw_link|mw_link_code|mw_private_dir|mw_change|mw_schema|mw_schema_problem|mw_release_active|mw_restore_active|mw_restore_swapped|mw_history_problem|mw_pause|mw_nonce_.*)$/';

	/** @var array<string, ?array> table name without prefix => its description, or null when it can't be a release's */
	private array $tables = array();

	/** @var ?array<string,string> this install's tables => engine */
	private ?array $all = null;

	public function __construct( private Db $db, private string $prefix ) {}

	public function prefix(): string {
		return $this->prefix;
	}

	/**
	 * A table as a release uses it, or null when this install has no such table.
	 *
	 * @return ?array{name: string, short: string, engine: string, columns: array<string, array{type: string, nullable: bool, generated: bool}>, key: ?string[], auto: ?string, own: bool, cascades: ?string}
	 */
	public function table( string $short ): ?array {
		if ( array_key_exists( $short, $this->tables ) ) {
			return $this->tables[ $short ];
		}
		$export = new Export( $this->db->db, $this->prefix );
		$this->all ??= $export->tables();
		$name = $this->prefix . $short;
		if ( ! preg_match( '/^[A-Za-z0-9_$]{1,64}$/', $short ) || ! isset( $this->all[ $name ] ) ) {
			return $this->tables[ $short ] = null;
		}
		$columns = $export->columns( $name );
		$auto    = null;
		foreach ( $this->db->all( 'SHOW COLUMNS FROM ' . Sql::name( $name ) ) as $c ) {
			if ( str_contains( strtolower( (string) $c['Extra'] ), 'auto_increment' ) ) {
				$auto = (string) $c['Field'];
			}
		}
		return $this->tables[ $short ] = array(
			'name'    => $name,
			'short'   => $short,
			'engine'  => (string) $this->all[ $name ],
			'columns' => $columns,
			'key'     => $export->key( $name, $columns ),
			'auto'     => $auto,
			'own'      => self::own_table( $short ),
			'cascades' => $this->cascades( $name ),
		);
	}

	/**
	 * Why a change to a table's rows would reach further than the rows a release names, or null: a trigger on it, or a
	 * foreign key, it as parent or as child, that cascades or sets NULL on delete or update. A release checks and
	 * reverses only the rows it names, so such a table is left to a person.
	 */
	private function cascades( string $name ): ?string {
		$t        = $this->db->str( $name );
		$triggers = (int) $this->db->one( "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = {$t}" );
		if ( $triggers > 0 ) {
			return 'it has a trigger';
		}
		$keys = $this->db->all( "SELECT TABLE_NAME AS child, REFERENCED_TABLE_NAME AS parent FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND ( TABLE_NAME = {$t} OR REFERENCED_TABLE_NAME = {$t} ) AND ( DELETE_RULE IN ('CASCADE', 'SET NULL', 'SET DEFAULT') OR UPDATE_RULE IN ('CASCADE', 'SET NULL', 'SET DEFAULT') )" );
		if ( $keys ) {
			return $name === $keys[0]['child'] ? "a foreign key on it cascades from {$keys[0]['parent']}" : "a foreign key cascades from it into {$keys[0]['child']}";
		}
		return null;
	}

	/* --------------------------------------------------------------------------------------- the codec */

	/**
	 * A key's values, in the key's column order, as bytes; null when the key isn't one for these columns.
	 *
	 * @param string[] $cols
	 * @param array<string, array{type: string}> $columns
	 * @return ?array<int, string>
	 */
	public static function key_values( string $key, array $cols, array $columns ): ?array {
		if ( 1 === count( $cols ) ) {
			$vals = array( $key );
		} else {
			try {
				$vals = json_decode( $key, true, 4, JSON_THROW_ON_ERROR );
			} catch ( \JsonException $e ) {
				return null;
			}
			if ( ! is_array( $vals ) || ! array_is_list( $vals ) || count( $vals ) !== count( $cols ) ) {
				return null;
			}
		}
		$out = array();
		foreach ( $cols as $i => $c ) {
			$v = $vals[ $i ];
			if ( ! is_string( $v ) ) {
				return null; // a key column is NOT NULL, and fingerprints.json writes every value as text
			}
			$v = self::decode( $v, $columns[ $c ]['type'] );
			if ( null === $v || ( preg_match( Sql::NUMBER_RE, $columns[ $c ]['type'] ) && ! preg_match( '/^-?\d+(\.\d+)?$/', $v ) ) ) {
				return null; // a number's key that isn't a number would compare as some other number
			}
			$out[] = $v;
		}
		return $out;
	}

	/** A value from a release's JSON as the bytes it stands for; null when it isn't a value of this type. */
	public static function decode( string $v, string $type ): ?string {
		if ( Sql::binary( $type ) ) {
			if ( '' === $v ) {
				return '';
			}
			if ( ! preg_match( '/^0x([0-9a-fA-F]{2})*$/', $v ) ) {
				return null;
			}
			return (string) hex2bin( substr( $v, 2 ) );
		}
		if ( Sql::bit( $type ) && ! ctype_digit( $v ) ) {
			return null;
		}
		return $v;
	}

	/** A value read from the database as a release's JSON carries it. */
	public static function encode( ?string $v, string $type ): ?string {
		if ( null === $v ) {
			return null;
		}
		return Sql::binary( $type ) ? '0x' . bin2hex( $v ) : $v;
	}

	/** A row's fingerprint, as the pull's: its stored columns' values in column order. @param array<int, ?string> $values */
	public static function fingerprint( array $values ): string {
		return hash( Export::HASH, Sql::serial( $values ) );
	}

	/* --------------------------------------------------------------------------------------- reading and locking */

	/** The WHERE clause that finds a row by its key's values. */
	public function where( array $t, array $key_values ): string {
		$parts = array();
		foreach ( $t['key'] as $i => $c ) {
			$type    = $t['columns'][ $c ]['type'];
			$parts[] = Sql::name( $c ) . ' = ' . Sql::bound( $key_values[ $i ], $type, array( $this->db, 'escape' ) );
		}
		return implode( ' AND ', $parts );
	}

	/**
	 * The row a key names, as stored now: [ fingerprint, values by column (as the release's JSON carries them) ], or
	 * null when there's none. With $lock, read with SELECT … FOR UPDATE inside the caller's transaction: the row (or,
	 * when there's none, the gap where it would go) is held until the transaction ends, so a write on live waits for the
	 * release and lands after it instead of being lost under it. A row whose key only compares equal (another case, under
	 * the column's collation) isn't the row named, and counts as none.
	 *
	 * @return ?array{0: string, 1: array<string, ?string>}
	 */
	public function read( array $t, string $key, bool $lock ): ?array {
		$kv = self::key_values( $key, $t['key'], $t['columns'] );
		if ( null === $kv ) {
			throw new Failure( 'internal', "Not a key of {$t['short']}." );
		}
		$stored = array_filter( $t['columns'], static fn( $c ) => ! $c['generated'] );
		$names  = array_keys( $stored );
		$select = implode( ', ', array_map( static fn( $c ) => Sql::select( $c, $stored[ $c ]['type'] ), $names ) );
		$rows   = $this->db->all( "SELECT {$select} FROM " . Sql::name( $t['name'] ) . ' WHERE ' . $this->where( $t, $kv ) . ( $lock ? ' FOR UPDATE' : '' ), MYSQLI_NUM );
		foreach ( $rows as $r ) {
			$kvals = array();
			$ktype = array();
			foreach ( $t['key'] as $c ) {
				$i       = array_search( $c, $names, true );
				$kvals[] = $r[ $i ];
				$ktype[] = $stored[ $c ]['type'];
			}
			if ( Sql::row_key( $kvals, $ktype ) !== $key ) {
				continue;
			}
			$values = array();
			foreach ( $names as $i => $c ) {
				$values[ $c ] = self::encode( null === $r[ $i ] ? null : (string) $r[ $i ], $stored[ $c ]['type'] );
			}
			return array( self::fingerprint( array_map( static fn( $v ) => null === $v ? null : (string) $v, $r ) ), $values );
		}
		return null;
	}

	/** Whether a row is one of the plugin's own options (by its option_name, before or after). */
	public function own_option( array $t, ?array $values ): bool {
		return $this->prefix . 'options' === $t['name'] && null !== $values && isset( $values['option_name'] ) && self::own_name( (string) $values['option_name'] );
	}

	/**
	 * Whether an option name is one of the plugin's own, compared as option_name compares: its collation ignores case
	 * and trailing spaces, so MW_LINK and "mw_link " are the same row as mw_link.
	 */
	public static function own_name( string $name ): bool {
		return (bool) preg_match( self::OWN_OPTIONS, rtrim( strtolower( $name ), ' ' ) );
	}

	/* --------------------------------------------------------------------------------------- writing */

	/** Inserts a row with these values (columns not given take their defaults). */
	public function insert( array $t, array $values ): void {
		$cols = array();
		$vals = array();
		foreach ( $values as $c => $v ) {
			$cols[] = Sql::name( (string) $c );
			$vals[] = $this->literal( $t, (string) $c, $v );
		}
		$this->db->q( 'INSERT INTO ' . Sql::name( $t['name'] ) . ' (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ')' );
	}

	/** Sets these columns of the row a key names (a key column keeps its value: the row is named by it). */
	public function update( array $t, string $key, array $values ): void {
		$set = array();
		foreach ( $values as $c => $v ) {
			if ( in_array( $c, $t['key'], true ) ) {
				continue; // a key column keeps its value: the row is named by it
			}
			$set[] = Sql::name( (string) $c ) . ' = ' . $this->literal( $t, (string) $c, $v );
		}
		if ( $set ) {
			$this->db->q( 'UPDATE ' . Sql::name( $t['name'] ) . ' SET ' . implode( ', ', $set ) . ' WHERE ' . $this->where( $t, (array) self::key_values( $key, $t['key'], $t['columns'] ) ) . ' LIMIT 1' );
		}
	}

	public function delete( array $t, string $key ): void {
		$this->db->q( 'DELETE FROM ' . Sql::name( $t['name'] ) . ' WHERE ' . $this->where( $t, (array) self::key_values( $key, $t['key'], $t['columns'] ) ) . ' LIMIT 1' );
	}

	private function literal( array $t, string $col, ?string $v ): string {
		$type = $t['columns'][ $col ]['type'];
		if ( null === $v ) {
			return 'NULL';
		}
		$bytes = self::decode( $v, $type );
		if ( null === $bytes ) {
			throw new Failure( 'internal', "Not a value of {$t['short']}.{$col}." );
		}
		return Sql::literal( $bytes, $type, array( $this->db, 'escape' ) );
	}
}
