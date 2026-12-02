<?php
/**
 * The database export, written in PHP (sites on other hosts give us no mysqldump), on its own connection so its one
 * long transaction never touches WordPress's ($wpdb keeps working for the lease and the pull's record meanwhile).
 *
 * One consistent snapshot: REPEATABLE READ and START TRANSACTION WITH CONSISTENT SNAPSHOT, then every table's rows
 * and every row's fingerprint read inside it, so the dump and fingerprints.json describe the same moment. Tables that
 * aren't InnoDB aren't part of a snapshot and are listed in not_consistent.
 *
 * database.sql.gz (gzip level 6): per table DROP TABLE IF EXISTS and its CREATE TABLE, then multi-row INSERTs of at
 * most PAGE rows and about STATEMENT bytes each (so a loader's max_allowed_packet holds them). Generated columns are
 * left out of the INSERTs (MySQL refuses a value for one, ERROR 3105, and computes it again); BIT columns are read as
 * col+0 and written unquoted; binary and spatial columns as 0x hex.
 *
 * Each table is paged by its key (Sql::key): WHERE the rows come after the last one read, ORDER BY the key, LIMIT
 * PAGE, so each page costs the same however deep into the table it is (OFFSET reads and throws away every row before
 * it). A table with no usable key has no order to page by, and OFFSET without one can skip or repeat rows, so it is
 * read in one unbuffered query and streamed row by row: constant memory in PHP, one pass on the server.
 *
 * fingerprints.json: for every table with a key, each row's fingerprint as exported (Sql::serial, hashed with
 * xxh128), keyed by the row's key. A copy loaded from the dump, fingerprinted by the same rule, gives the same file.
 *
 * What a staging pull leaves out (leave_out, from the caller): a table's rows (it comes as structure only), and a
 * column's values (every row carries the value the column takes when nothing is given: its default, NULL when it's
 * nullable with none, or for a NOT NULL column with none, the type's implicit default; read once from a probe row).
 *
 * An update's restore point (Update\RestorePoint) is this dump of every table but the plugin's own ($skip: not
 * written at all), without fingerprints.
 */

namespace ManagedWord\Plugin\Pull;

final class Export {

	/** Rows per SELECT and at most per INSERT. */
	const PAGE = 500;

	/** An INSERT is ended once it passes this many bytes. */
	const STATEMENT = 1048576;

	/** The fingerprint hash: fast, built into PHP 8.1+, 128 bits. It detects change; it isn't a security check. */
	const HASH = 'xxh128';

	/**
	 * The plugin's own rows that never travel: the lease, used one-use values, a waiting link code, where its private
	 * folder is, the site's change mark (Changes), the release applying now (Release\Releases::ACTIVE), the restore
	 * applying now (Restore\Restores::ACTIVE), and the site's pause (Pause\Pause): a copy is never paused by the pull
	 * it's made from.
	 */
	const OWN_OPTIONS = '/^(mw_lease|mw_link_code|mw_private_dir|mw_change|mw_release_active|mw_restore_active|mw_restore_swapped|mw_pause|mw_nonce_.*)$/';

	/**
	 * The plugin's own tables whose rows never travel (a pull's records, a release's, the site's history, and the
	 * working tables of an update's restore): each comes as structure only.
	 */
	const OWN_TABLES = array( 'mw_pulls', 'mw_release_list', 'mw_releases', 'mw_reservations', 'mw_release_items', 'mw_release_units', 'mw_journal' );

	/** An update's restore at work: the tables it loads beside the site's, and those it swaps out. Never exported. */
	const RESTORING_RE = '/^mw_restor(ing|ed)_[0-9a-f]+_\d+$/';

	/**
	 * @param array{tables?: string[], columns?: array<string,string[]>} $leave_out Table names without the prefix.
	 * @param ?\Closure $tick Called after every page (every PAGE rows of a keyless table), so a long export can keep
	 *                        its lease; the caller decides how often that actually does anything.
	 * @param string[] $skip  Tables (without the prefix) not written at all: neither structure nor rows.
	 */
	public function __construct(
		private \mysqli $db,
		private string $prefix,
		private array $leave_out = array(),
		private ?\Closure $tick = null,
		private array $skip = array()
	) {}

	/**
	 * A connection of its own to WordPress's database. Without WordPress (restore.php's fallback, which defines the DB_
	 * constants itself from wp-config.php's literals) DB_HOST is read as wpdb reads it (host()).
	 */
	public static function connect(): \mysqli {
		global $wpdb;
		mysqli_report( MYSQLI_REPORT_OFF );
		$parsed                        = isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'parse_db_host' ) ? $wpdb->parse_db_host( DB_HOST ) : self::host( DB_HOST );
		[ $host, $port, $socket, $v6 ] = is_array( $parsed ) ? $parsed : array( DB_HOST, null, null, false );
		if ( $v6 && extension_loaded( 'mysqlnd' ) ) {
			$host = "[{$host}]";
		}
		$db = mysqli_init();
		$ok = @$db->real_connect( $host, DB_USER, DB_PASSWORD, DB_NAME, $port ? (int) $port : null, $socket ?: null, defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $ok ) {
			throw new Failure( 'database', 'The export could not open its own database connection: ' . mysqli_connect_error() );
		}
		self::prepare( $db );
		return $db;
	}

	/**
	 * DB_HOST as wpdb::parse_db_host reads it: [ host, port, socket, whether it's IPv6 ], or false when it can't be read.
	 *
	 * @return array{0: string, 1: ?int, 2: ?string, 3: bool}|false
	 */
	public static function host( string $host ) {
		$socket = null;
		$v6     = false;
		$at     = strpos( $host, ':/' );
		if ( false !== $at ) {
			$socket = substr( $host, $at + 1 );
			$host   = substr( $host, 0, $at );
		}
		if ( substr_count( $host, ':' ) > 1 ) {
			$pattern = '#^(?:\[)?(?P<host>[0-9a-fA-F:]+)(?:\]:(?P<port>[\d]+))?#';
			$v6      = true;
		} else {
			$pattern = '#^(?P<host>[^:/]*)(?::(?P<port>[\d]+))?#';
		}
		if ( 1 !== preg_match( $pattern, $host, $m ) ) {
			return false;
		}
		return array( ! empty( $m['host'] ) ? $m['host'] : '', ! empty( $m['port'] ) ? abs( (int) $m['port'] ) : null, $socket, $v6 );
	}

	/** utf8mb4 and UTC, as the dump says to load it. */
	public static function prepare( \mysqli $db ): void {
		$db->set_charset( 'utf8mb4' );
		$db->query( "SET time_zone = '+00:00'" );
	}

	/* ------------------------------------------------------------------------------------- the tables */

	/** @return array<string,string> This install's base tables, by name, with their engine, in name order. */
	public function tables(): array {
		$others = $this->other_installs();
		$out    = array();
		foreach ( $this->all( "SELECT table_name AS t, engine AS e FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'" ) as $r ) {
			$t = (string) $r['t'];
			if ( ! str_starts_with( $t, $this->prefix ) ) {
				continue;
			}
			foreach ( $others as $o ) {
				if ( str_starts_with( $t, $o ) ) {
					continue 2; // another install whose prefix begins with ours (wp_ and wp_shop_)
				}
			}
			$out[ $t ] = (string) $r['e'];
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/** @return string[] The prefixes of other WordPress installs in the same database: each has options, posts and users. */
	public function other_installs(): array {
		$names = array_column( $this->all( 'SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()' ), 't' );
		$have  = array_flip( $names );
		$out   = array();
		foreach ( $names as $n ) {
			if ( str_ends_with( $n, 'options' ) ) {
				$p = substr( $n, 0, -strlen( 'options' ) );
				if ( $p !== $this->prefix && isset( $have[ "{$p}posts" ], $have[ "{$p}users" ] ) ) {
					$out[] = $p;
				}
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/** @return array<string, array{type: string, nullable: bool, generated: bool}> In the table's column order. */
	public function columns( string $table ): array {
		$out = array();
		foreach ( $this->all( 'SHOW COLUMNS FROM ' . Sql::name( $table ) ) as $c ) {
			$out[ (string) $c['Field'] ] = array( 'type' => (string) $c['Type'], 'nullable' => 'YES' === $c['Null'], 'generated' => Sql::generated( (string) $c['Extra'] ) );
		}
		return $out;
	}

	/** @return ?string[] */
	public function key( string $table, array $columns ): ?array {
		return Sql::key( $this->all( 'SHOW INDEX FROM ' . Sql::name( $table ) ), $columns );
	}

	/** @return string[] Columns in any primary or unique key: these can't be left out, or the copy's rows would collide. */
	public function unique_columns( string $table ): array {
		$out = array();
		foreach ( $this->all( 'SHOW INDEX FROM ' . Sql::name( $table ) ) as $r ) {
			if ( '0' === (string) $r['Non_unique'] ) {
				$out[ (string) $r['Column_name'] ] = true;
			}
		}
		return array_keys( $out );
	}

	/** Why leave_out can't be done here (a table or column the site doesn't have, or a key column), or null. */
	public function check_leave_out(): ?string {
		$tables = $this->tables();
		foreach ( (array) ( $this->leave_out['tables'] ?? array() ) as $name ) {
			if ( ! isset( $tables[ $this->prefix . $name ] ) ) {
				return "This site has no table {$this->prefix}{$name}.";
			}
		}
		foreach ( (array) ( $this->leave_out['columns'] ?? array() ) as $name => $cols ) {
			$t = $this->prefix . $name;
			if ( ! isset( $tables[ $t ] ) ) {
				return "This site has no table {$t}.";
			}
			$have   = $this->columns( $t );
			$unique = $this->unique_columns( $t );
			foreach ( (array) $cols as $c ) {
				if ( ! isset( $have[ $c ] ) ) {
					return "The table {$t} has no column {$c}.";
				}
				if ( $have[ $c ]['generated'] ) {
					return "{$t}.{$c} is a generated column: it is never exported, so it can't be left out.";
				}
				if ( in_array( $c, $unique, true ) ) {
					return "{$t}.{$c} is part of a primary or unique key, so leaving it out would make the copy's rows collide.";
				}
			}
		}
		return null;
	}

	/**
	 * Each left-out column's stand-in value, as the export reads it: taken from a probe row inserted with nothing given
	 * into an empty temporary copy of the table, with no SQL mode, so MySQL itself decides it: the column's default
	 * (an expression default, CURRENT_TIMESTAMP, evaluated once now), NULL when nullable with no default, or the type's
	 * implicit default (0, '', an ENUM's first member, a zero date) for NOT NULL with none. Read before the snapshot:
	 * a temporary table inside it would be outside the snapshot's view anyway.
	 *
	 * @return array<string, array<string, ?string>> table => column => value
	 */
	public function stand_ins(): array {
		$out = array();
		if ( empty( $this->leave_out['columns'] ) ) {
			return $out;
		}
		$mode = (string) $this->one( 'SELECT @@SESSION.sql_mode' );
		$this->q( "SET SESSION sql_mode = ''" );
		try {
			foreach ( (array) $this->leave_out['columns'] as $name => $cols ) {
				$t     = $this->prefix . $name;
				$probe = Sql::name( 'mw_probe_' . substr( md5( $t ), 0, 12 ) );
				$have  = $this->columns( $t );
				$this->q( "DROP TEMPORARY TABLE IF EXISTS {$probe}" );
				$this->q( "CREATE TEMPORARY TABLE {$probe} LIKE " . Sql::name( $t ) );
				try {
					$this->q( "INSERT INTO {$probe} () VALUES ()" );
					$sel = implode( ', ', array_map( static fn( $c ) => Sql::select( $c, $have[ $c ]['type'] ), (array) $cols ) );
					$row = $this->all( "SELECT {$sel} FROM {$probe}" )[0];
					foreach ( (array) $cols as $c ) {
						$out[ $t ][ $c ] = null === $row[ $c ] ? null : (string) $row[ $c ];
					}
				} finally {
					$this->q( "DROP TEMPORARY TABLE IF EXISTS {$probe}" );
				}
			}
		} finally {
			$this->q( "SET SESSION sql_mode = '" . $this->db->real_escape_string( $mode ) . "'" );
		}
		return $out;
	}

	/* ------------------------------------------------------------------------------------- the export */

	/**
	 * Writes the dump (when $sql_gz isn't null) and fingerprints.json (when $fingerprints isn't), inside one snapshot.
	 *
	 * largest: the longest statement written, in bytes.
	 *
	 * @return array{tables: array<string, array<string,mixed>>, not_consistent: string[], not_fingerprinted: string[], left_out: string[], largest: int}
	 */
	public function run( ?string $sql_gz, ?string $fingerprints, string $heading = '' ): array {
		$stand_ins = $this->stand_ins();
		$gz        = null;
		$fp        = null === $fingerprints ? null : Out::open( $fingerprints );
		$report    = array( 'tables' => array(), 'not_consistent' => array(), 'not_fingerprinted' => array(), 'left_out' => $this->other_installs(), 'largest' => 0 );
		$this->q( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		$this->q( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' );
		try {
			if ( null !== $sql_gz ) {
				$gz = new Gzip( $sql_gz, 'database.sql.gz' );
				$gz->write( ( '' !== $heading ? "-- {$heading}\n" : '' ) . "SET NAMES utf8mb4;\nSET TIME_ZONE='+00:00';\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n" );
			}
			self::put( $fp, '{"format":"mw-fingerprints-1","hash":"' . self::HASH . '","tables":{' );
			$first = true;
			foreach ( $this->tables() as $table => $engine ) {
				$short = substr( $table, strlen( $this->prefix ) );
				if ( in_array( $short, $this->skip, true ) || preg_match( self::RESTORING_RE, $short ) ) {
					continue;
				}
				if ( 'InnoDB' !== $engine ) {
					$report['not_consistent'][] = $table;
				}
				try {
					$report['tables'][ $table ] = $this->table( $table, $gz, $fp, $first, $stand_ins[ $table ] ?? array(), $report['not_fingerprinted'], $report['largest'] );
				} catch ( \RuntimeException $e ) {
					throw new Failure( Failure::code( $e ), "Exporting {$table}: " . $e->getMessage(), $e );
				}
			}
			self::put( $fp, '},"not_fingerprinted":' . Out::json( $report['not_fingerprinted'] ) . "}\n" );
		} catch ( \Throwable $e ) {
			$this->db->query( 'ROLLBACK' );
			if ( null !== $fp ) {
				@fclose( $fp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			if ( null !== $gz ) {
				$gz->abandon();
			}
			throw $e;
		}
		$this->db->query( 'COMMIT' );
		if ( null !== $fp ) {
			Out::close( $fp, 'fingerprints.json' );
		}
		if ( null !== $gz ) {
			$gz->close();
		}
		return $report;
	}

	/** One table: its structure, then its rows; its fingerprints as it goes. */
	private function table( string $table, ?Gzip $gz, $fp, bool &$first, array $stand_ins, array &$not_fingerprinted, int &$largest = 0 ): array {
		$name    = substr( $table, strlen( $this->prefix ) );
		$columns = $this->columns( $table );
		$key     = $this->key( $table, $columns );
		$only    = in_array( $name, (array) ( $this->leave_out['tables'] ?? array() ), true ) || in_array( $name, self::OWN_TABLES, true );
		if ( null !== $gz ) {
			$create  = $this->all( 'SHOW CREATE TABLE ' . Sql::name( $table ), MYSQLI_NUM )[0][1];
			$largest = max( $largest, strlen( $create ) );
			$gz->write( "\nDROP TABLE IF EXISTS " . Sql::name( $table ) . ";\n{$create};\n" );
		}
		$report = array( 'rows' => 0 ) + ( $only ? array( 'structure_only' => true ) : array() ) + ( $stand_ins ? array( 'columns_left_out' => array_keys( $stand_ins ) ) : array() );
		if ( null === $key ) {
			$not_fingerprinted[] = $table;
		} else {
			self::put( $fp, ( $first ? '' : ',' ) . Out::json( $table ) . ':{"key":' . Out::json( $key ) . ',"rows":{' );
			$first = false;
		}
		if ( ! $only ) {
			$stored = array_filter( $columns, static fn( $c ) => ! $c['generated'] );
			$names  = array_keys( $stored );
			$types  = array_column( $stored, 'type' );
			$select = implode( ', ', array_map( static fn( $c ) => Sql::select( $c, $stored[ $c ]['type'] ), $names ) );
			$out    = new Inserts( $gz, $table, $names, $types, $this->db );
			$skip   = $this->prefix . 'options' === $table ? array_search( 'option_name', $names, true ) : false;
			$subs   = array();
			foreach ( $stand_ins as $c => $v ) {
				$subs[ array_search( $c, $names, true ) ] = $v;
			}
			$fp_rows = 0;
			$each    = function ( array $r ) use ( $out, $skip, $subs, $key, $names, $types, $fp, &$fp_rows, &$report ): void {
				if ( false !== $skip && preg_match( self::OWN_OPTIONS, (string) $r[ $skip ] ) ) {
					return;
				}
				$k = null;
				if ( null !== $key ) {
					$kv = array();
					$kt = array();
					foreach ( $key as $c ) {
						$i    = array_search( $c, $names, true );
						$kv[] = $r[ $i ];
						$kt[] = $types[ $i ];
					}
					$k = Sql::row_key( $kv, $kt );
				}
				foreach ( $subs as $i => $v ) {
					$r[ $i ] = $v;
				}
				$out->add( $r );
				++$report['rows'];
				if ( null !== $k && null !== $fp ) {
					Out::write( $fp, ( $fp_rows++ ? ',' : '' ) . Out::json( $k ) . ':"' . hash( self::HASH, Sql::serial( $r ) ) . '"', 'fingerprints.json' );
				}
			};
			if ( null !== $key ) {
				$this->paged( $table, $select, $names, $types, $key, $each );
			} else {
				$this->whole( $table, $select, $each );
			}
			$out->flush();
			$largest = max( $largest, $out->largest );
		}
		if ( null !== $key ) {
			self::put( $fp, '}}' );
		}
		return $report;
	}

	/** Writes to fingerprints.json, when it's being written. @param ?resource $fp */
	private static function put( $fp, string $data ): void {
		if ( null !== $fp ) {
			Out::write( $fp, $data, 'fingerprints.json' );
		}
	}

	/** Pages by key: each page starts after the last row of the one before. */
	private function paged( string $table, string $select, array $names, array $types, array $key, callable $each ): void {
		$escape = fn( string $v ): string => $this->db->real_escape_string( $v );
		$where  = '';
		$pos    = array_map( static fn( $c ) => array_search( $c, $names, true ), $key );
		do {
			$rows = $this->all( "SELECT {$select} FROM " . Sql::name( $table ) . "{$where} ORDER BY " . Sql::order( $key ) . ' LIMIT ' . self::PAGE, MYSQLI_NUM );
			foreach ( $rows as $r ) {
				$each( $r );
			}
			if ( $rows ) {
				$last   = end( $rows );
				$bounds = array_map( static fn( $i ) => Sql::bound( $last[ $i ], $types[ $i ], $escape ), $pos );
				$where  = ' WHERE ' . Sql::after( $key, $bounds );
			}
			$this->tick();
		} while ( count( $rows ) === self::PAGE );
	}

	/** A table with no key: one unbuffered read, streamed. */
	private function whole( string $table, string $select, callable $each ): void {
		$res = $this->db->query( "SELECT {$select} FROM " . Sql::name( $table ), MYSQLI_USE_RESULT );
		if ( false === $res ) {
			throw new Failure( 'database', "Reading {$table}: " . $this->db->error );
		}
		$n = 0;
		while ( null !== ( $r = $res->fetch_row() ) && false !== $r ) {
			$each( $r );
			if ( 0 === ++$n % self::PAGE ) {
				$this->tick();
			}
		}
		// A read cut off part-way (KILL QUERY, a statement time limit, a lost connection) ends the loop like the last
		// row does: only the connection's error tells them apart.
		$errno = $this->db->errno;
		$error = $this->db->error;
		$res->free();
		if ( 0 !== $errno ) {
			throw new Failure( 'read_cut_off', "Reading {$table} stopped part-way: {$error}" );
		}
	}

	public function tick(): void {
		if ( null !== $this->tick ) {
			( $this->tick )();
		}
	}

	/* ------------------------------------------------------------------------------------- queries */

	private function q( string $sql ): void {
		if ( false === $this->db->query( $sql ) ) {
			throw new Failure( 'database', 'The export\'s query failed: ' . $this->db->error );
		}
	}

	private function all( string $sql, int $mode = MYSQLI_ASSOC ): array {
		$res = $this->db->query( $sql );
		if ( false === $res ) {
			throw new Failure( 'database', 'The export\'s query failed: ' . $this->db->error );
		}
		$rows = $res->fetch_all( $mode );
		$res->free();
		if ( 0 !== $this->db->errno ) {
			throw new Failure( 'database', 'The export\'s read failed: ' . $this->db->error );
		}
		return $rows;
	}

	private function one( string $sql ) {
		$r = $this->all( $sql, MYSQLI_NUM );
		return $r[0][0] ?? null;
	}
}
