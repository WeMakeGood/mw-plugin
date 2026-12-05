<?php
/**
 * An update's restore point: the whole database of the site as it was before the update's code went in, taken inside
 * maintenance (so nothing is written meanwhile and it's one moment), and put back if the update is rolled back.
 *
 * take(): the pull's own export (Pull\Export: one consistent snapshot, its dump format) of every table of this install
 * but the plugin's own (Release\Rows::own_table: its keys, pulls and releases, the update's own record among them, are
 * never put back), written as restore.sql.gz into the update's folder in the private folder. No fingerprints. It
 * answers the longest statement it wrote, which must fit the database's max_allowed_packet (fits()) to be loaded back.
 *
 * restore(): reads that dump back with Statements, a statement at a time, and runs only what the export writes: its
 * SET lines (each the export's own), CREATE TABLE for a table of this install that isn't the plugin's own (never
 * another install's sharing the database), and INSERT INTO a table this restore made. Nothing live is dropped while it
 * loads: each table is made beside the site's under a working name (mw_restoring_<tag>_<n>, the tag the update's own,
 * its foreign keys under
 * working names too, since a constraint's name is the database's to keep unique) and filled there; the dump's own DROP
 * TABLE lines are taken as where a table begins, never run. Once every table is whole, the plugin's own option rows (the
 * lease, the link, the change mark, the update running now, one-use values: Rows::OWN_OPTIONS) are copied from the live
 * options table into the loaded one, and every table is swapped in by one RENAME TABLE, the live ones moved aside
 * (mw_restored_<tag>_<n>) and then dropped; each foreign key gets its own name back. A table of this install the dump
 * doesn't hold (one the update's migration made) is dropped. A restore stopped part-way is simply run again: working
 * tables left from it are dropped first, and every step makes the same tables from the dump.
 *
 * preflight(): before an update puts the site in maintenance, each table's CREATE is tried under a working name exactly
 * as restore() would make it (and dropped), so a server that refuses one (sql_require_primary_key, MariaDB's
 * innodb_force_primary_key on a table without a key; a trigger, which DROP TABLE would lose and the dump doesn't hold)
 * refuses the update before anything changes.
 *
 * A restore (Restore\Run) loads a backup's dump the same way (backup(): the pull's database.sql.gz, which holds the
 * plugin's own tables too): each of the plugin's own tables in it (its keys' rows, the others as structure only) is
 * passed over whole, and live's kept, as its own options are; and live's home and siteurl are kept (a restore never
 * changes the site's address).
 *
 * Kept only while it can be used: a restore point is valid only until the site takes writes again, so it's removed
 * when the update ends (applied or rolled back). It holds the site's personal data; a backup of the site (Backups takes
 * one before every update) is what recovers it after that.
 */

namespace ManagedWord\Plugin\Update;

use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\Sql;
use ManagedWord\Plugin\Release\Rows;

final class RestorePoint {

	const FILE = 'restore.sql.gz';

	/** The SET lines the export writes at the top of a dump, and only these. */
	/** The SQL mode a restore point loads under (its dump says so): none of MySQL's strict or zero-date modes. */
	const MODE = 'NO_AUTO_VALUE_ON_ZERO';

	const SETS = array( 'SET NAMES utf8mb4', "SET TIME_ZONE='+00:00'", 'SET FOREIGN_KEY_CHECKS=0', 'SET UNIQUE_CHECKS=0', "SET SQL_MODE='" . self::MODE . "'" );

	/** The free disk a load keeps, in bytes: 1 GiB. */
	const DISK_RESERVE = 1073741824;

	/** Stops a load (before its swap: nothing changed) when the disk it loads on has less than $reserve free. */
	private function room( int $reserve ): void {
		$free = $reserve > 0 ? @disk_free_space( dirname( $this->path() ) ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $free && $free < $reserve ) {
			throw new Failure( 'disk_full', sprintf( 'Only %d bytes are free on the disk the copy loads on, under the %d kept: nothing was changed.', (int) $free, $reserve ) );
		}
	}

	/** Statements between calls to the tick, and seconds of wall time at most. */
	const TICK_EVERY   = 20;
	const TICK_SECONDS = 2;

	/** Seconds a RENAME or DROP waits for another connection's hold on a table. */
	const WAIT = 60;

	/** What a statement needs beyond its own bytes in a packet. */
	const PACKET_SPARE = 1024;

	/** @var ?string[] other installs' prefixes in this database */
	private ?array $others = null;

	/** This update's mark in its working tables' names, so a restore only ever clears its own. */
	private string $tag;

	/** A backup's dump (backup()) to load in place of a restore point, and so its plugin's own tables passed over. */
	private ?string $file = null;

	/** @param string $dir The update's folder (Releases::dir), or the restore's. */
	public function __construct( private string $dir, private string $prefix ) {
		$this->tag = self::tag( (string) preg_replace( '/^release-/', '', basename( $dir ) ) );
	}

	/** The restore whose swap this is: its marker is written into the loaded options table before the RENAME. */
	private string $marker = '';

	/** The option that says, from the moment of the swap, that a restore's tables went in (and what's left to repair). */
	const SWAPPED = 'mw_restore_swapped';

	/**
	 * A backup's dump, loaded by restore() as a restore point is, the plugin's own tables in it passed over. $restore
	 * names the restore: SWAPPED, written in the loaded options table just before the RENAME, makes the swap and its
	 * record one act (a crash between the two leaves the live options table saying it happened).
	 */
	public static function backup( string $dir, string $prefix, string $file, string $restore = '' ): self {
		$point         = new self( $dir, $prefix );
		$point->file   = $file;
		$point->marker = $restore;
		return $point;
	}

	/** An update's mark in its working tables' names. */
	public static function tag( string $id ): string {
		return substr( hash( 'sha256', $id ), 0, 6 );
	}

	public function path(): string {
		return $this->file ?? $this->dir . '/' . self::FILE;
	}

	/** Whether a restore point was taken whole (it's written beside, then renamed in). */
	public function exists(): bool {
		clearstatcache( true );
		return is_file( $this->path() ) && ! is_link( $this->path() );
	}

	public function remove(): void {
		foreach ( array( $this->path(), $this->path() . '.part' ) as $f ) {
			if ( is_file( $f ) ) {
				@unlink( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
	}

	/** Takes the restore point: the export, written beside and renamed in once whole. Returns its longest statement. */
	public function take( string $id, ?\Closure $tick = null ): int {
		$this->remove();
		$db = Export::connect();
		try {
			$report = ( new Export( $db, $this->prefix, array(), $tick, Rows::OWN_TABLES ) )->run( $this->path() . '.part', null, "Managed Word restore point for {$id}, " . gmdate( 'c' ) );
		} catch ( \Throwable $e ) {
			$this->remove();
			throw $e;
		} finally {
			$db->close();
		}
		if ( ! @rename( $this->path() . '.part', $this->path() ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$this->remove();
			throw new Failure( 'write_failed', "The restore point couldn't be kept." );
		}
		return (int) $report['largest'];
	}

	/** Why a statement this long can't be loaded back (the database's max_allowed_packet), or null. */
	public static function fits( int $largest ): ?string {
		$db = Export::connect();
		try {
			$res = $db->query( 'SELECT @@max_allowed_packet' );
			$max = false === $res ? 0 : (int) $res->fetch_row()[0];
		} finally {
			$db->close();
		}
		return $max > 0 && $largest + self::PACKET_SPARE > $max ? "the restore point holds a statement of {$largest} bytes, and the database takes at most {$max} (max_allowed_packet), so it couldn't be loaded back" : null;
	}

	/** Why this site's database can't have a restore point that brings it back exactly, or null (see the top). */
	public static function preflight( string $prefix, string $id, ?\Closure $tick = null ): ?string {
		$db = Export::connect();
		try {
			$res = $db->query( 'SELECT EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE LIKE \'' . $db->real_escape_string( addcslashes( $prefix, '\\%_' ) ) . '%\' LIMIT 1' );
			if ( false === $res ) {
				throw new Failure( 'database', "The site's triggers couldn't be read: " . $db->error );
			}
			$row = $res->fetch_row();
			$res->free();
			if ( null !== $row ) {
				return "the table {$row[0]} has a trigger, which a restore point doesn't keep";
			}
			// Each CREATE tried under the SQL mode the restore makes it under, not the server's own: MySQL 8's default
			// (NO_ZERO_DATE among it) refuses WordPress's own zero-date defaults, which the restore loads as they are.
			$db->query( "SET SESSION sql_mode = '" . self::MODE . "'" );
			$point = new self( "release-{$id}", $prefix );
			$point->clear( $db, true ); // run under the update's lease: any other working table is a stopped restore's
			$tag = self::tag( $id );
			$n   = 0;
			foreach ( array_keys( ( new Export( $db, $prefix ) )->tables() ) as $t ) {
				if ( ! $point->ours( $db, $t ) ) {
					continue;
				}
				if ( null !== $tick ) {
					$tick();
				}
				$res = $db->query( 'SHOW CREATE TABLE ' . Sql::name( $t ) );
				if ( false === $res ) {
					return "the table {$t} couldn't be read: {$db->error}";
				}
				$create = (string) $res->fetch_row()[1];
				$res->free();
				[ $sql ] = self::beside( $create, $t, $prefix . "mw_restoring_{$tag}_" . ++$n, "mwr" . bin2hex( random_bytes( 3 ) ) . "_{$n}" );
				$db->query( 'SET SESSION FOREIGN_KEY_CHECKS = 0' );
				$ok  = $db->query( $sql );
				$why = $db->error;
				$db->query( 'DROP TABLE IF EXISTS ' . Sql::name( $prefix . "mw_restoring_{$tag}_{$n}" ) );
				if ( ! $ok ) {
					return "the database won't make the table {$t} again as the restore point would ({$why})";
				}
			}
			return null;
		} finally {
			$db->close();
		}
	}

	/**
	 * A CREATE TABLE made for a working name: the table's name, and each named constraint's (foreign keys, and checks:
	 * MySQL 8 keeps both names unique across the database), replaced. Returns the statement and each constraint's own
	 * definition, by the working name it was given, to give back once swapped in.
	 *
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function beside( string $create, string $table, string $side, string $fk_tag ): array {
		$head = 'CREATE TABLE ' . Sql::name( $table ) . ' (';
		if ( ! str_starts_with( $create, $head ) ) {
			throw new Failure( 'internal', "The restore point makes a table it doesn't name ({$table})." );
		}
		$sql  = 'CREATE TABLE ' . Sql::name( $side ) . ' (' . substr( $create, strlen( $head ) );
		$keys = array();
		$k    = 0;
		$sql  = (string) preg_replace_callback( '/^(\s*)CONSTRAINT `((?:[^`]|``)+)` ((?:FOREIGN KEY|CHECK) .*?)(,?)$/m', static function ( array $m ) use ( &$keys, &$k, $fk_tag ): string {
			$name          = "{$fk_tag}_" . ++$k;
			$keys[ $name ] = 'CONSTRAINT `' . $m[2] . '` ' . $m[3];
			return "{$m[1]}CONSTRAINT `{$name}` {$m[3]}{$m[4]}";
		}, $sql );
		return array( $sql, $keys );
	}

	/**
	 * After a restore that stopped between its swap and the end (its step recorded restored): what the restore had left
	 * to do, done: each constraint still under its working name on the site's tables given its own name back (one
	 * missing added), this update's working and old tables cleared, and a table of this install the restore point
	 * doesn't hold (one the update made) dropped. Idempotent, and run only under the update's lease (as a rollback
	 * runs). The data isn't touched: the restore point is never loaded twice.
	 *
	 * @param array{names?: array<string, array<string, string>>, tables?: string[]} $restored As the swap recorded it.
	 */
	public function repair( array $restored ): void {
		$names = (array) ( $restored['names'] ?? array() );
		$made  = (array) ( $restored['tables'] ?? array() );
		$db = Export::connect();
		try {
			$q = static function ( string $sql ) use ( $db ): void {
				if ( false === $db->query( $sql ) ) {
					throw new Failure( 'database', 'Putting the restored tables\' constraint names back failed: ' . $db->error );
				}
			};
			$q( 'SET SESSION FOREIGN_KEY_CHECKS = 0' );
			$q( 'SET SESSION lock_wait_timeout = ' . self::WAIT );
			$res     = $db->query( 'SELECT VERSION()' );
			$version = false === $res ? '' : (string) $res->fetch_row()[0];
			foreach ( $names as $t => $defs ) {
				if ( ! $this->ours( $db, (string) $t ) ) {
					continue;
				}
				$res = $db->query( 'SHOW CREATE TABLE ' . Sql::name( (string) $t ) );
				if ( false === $res ) {
					continue; // gone since: nothing of it to name
				}
				$create = (string) $res->fetch_row()[1];
				foreach ( (array) $defs as $working => $own_def ) {
					if ( str_contains( $create, 'CONSTRAINT ' . Sql::name( (string) $working ) . ' ' ) ) {
						$q( self::drop_constraint( (string) $t, (string) $working, (string) $own_def, $version ) );
					}
					$own = preg_match( '/^CONSTRAINT (`(?:[^`]|``)+`) /', (string) $own_def, $m ) ? $m[1] : '';
					if ( '' !== $own && ! str_contains( $create, "CONSTRAINT {$own} " ) ) {
						$q( 'ALTER TABLE ' . Sql::name( (string) $t ) . ' ADD ' . $own_def );
					}
				}
			}
			$this->clear( $db, false ); // this update's working and old tables
			if ( $made ) {
				foreach ( array_keys( ( new Export( $db, $this->prefix ) )->tables() ) as $t ) {
					if ( ! in_array( $t, $made, true ) && $this->ours( $db, $t ) ) {
						$q( 'DROP TABLE IF EXISTS ' . Sql::name( $t ) ); // made since the restore point: by the update
					}
				}
			}
		} finally {
			$db->close();
		}
	}

	/**
	 * How a constraint given a working name is dropped, by what it is and the database it's on: a foreign key by DROP
	 * FOREIGN KEY; a check by DROP CHECK on MySQL 8.0.16 to 8.0.18 (DROP CONSTRAINT came in 8.0.19), and by DROP
	 * CONSTRAINT on MariaDB and later MySQL. $version is the server's own (SELECT VERSION()).
	 */
	public static function drop_constraint( string $table, string $working, string $definition, string $version ): string {
		if ( preg_match( '/^CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY /', $definition ) ) {
			$drop = 'DROP FOREIGN KEY';
		} elseif ( ! str_contains( strtolower( $version ), 'mariadb' ) && preg_match( '/^(\d+\.\d+\.\d+)/', $version, $m ) && version_compare( $m[1], '8.0.19', '<' ) ) {
			$drop = 'DROP CHECK';
		} else {
			$drop = 'DROP CONSTRAINT';
		}
		return 'ALTER TABLE ' . Sql::name( $table ) . " {$drop} " . Sql::name( $working );
	}

	/** Whether a table is this install's and not the plugin's own (nor another install's sharing the database). */
	private function ours( \mysqli $db, string $t ): bool {
		$this->others ??= ( new Export( $db, $this->prefix ) )->other_installs();
		if ( ! str_starts_with( $t, $this->prefix ) || strlen( $t ) > 64 || Rows::own_table( substr( $t, strlen( $this->prefix ) ) ) ) {
			return false;
		}
		foreach ( $this->others as $o ) {
			if ( str_starts_with( $t, $o ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * This update's working tables, dropped; and, with $stale (only ever under the site's lease, which no other update
	 * holds meanwhile), every other update's a restore or preflight stopped part-way left.
	 */
	private function clear( \mysqli $db, bool $stale, bool $moved_aside = true ): void {
		$res = $db->query( "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE '" . $db->real_escape_string( addcslashes( $this->prefix, '\\%_' ) ) . "mw\\\\_restor%'" );
		foreach ( false === $res ? array() : $res->fetch_all( MYSQLI_NUM ) as [ $t ] ) {
			$short = substr( (string) $t, strlen( $this->prefix ) );
			if ( preg_match( Export::RESTORING_RE, $short ) && ( $moved_aside || str_starts_with( $short, 'mw_restoring_' ) ) && ( $stale || preg_match( '/^mw_restor(ing|ed)_' . $this->tag . '_/', $short ) ) ) {
				$db->query( 'SET SESSION FOREIGN_KEY_CHECKS = 0' );
				if ( false === $db->query( 'DROP TABLE IF EXISTS ' . Sql::name( (string) $t ) ) ) {
					throw new Failure( 'database', 'A table a restore left part-way couldn\'t be dropped: ' . $db->error );
				}
			}
		}
	}

	/**
	 * This restore's or update's working tables dropped (a load that stopped part-way before its swap). Never the site's,
	 * and never a table the swap moved aside (mw_restored_*: live's own, which only the swap's own end drops).
	 */
	public function drop_working(): void {
		$db = Export::connect();
		try {
			$this->clear( $db, false, false );
		} finally {
			$db->close();
		}
	}

	/**
	 * Puts the database back as the restore point holds it.
	 *
	 * @return array{tables: int, statements: int, dropped: int}
	 */
	public function restore( ?\Closure $tick = null, ?\Closure $swapped = null ): array {
		if ( ! $this->exists() ) {
			throw new Failure( 'internal', 'The restore point is gone, so the database could not be put back.' );
		}
		$db = Export::connect();
		try {
			return $this->load( $db, $tick, $swapped );
		} catch ( \Throwable $e ) {
			if ( 'lease_lost' !== Failure::code( $e ) ) { // only while it still holds the lease: otherwise they're whoever holds it now's
				try {
					$this->clear( $db, false, false ); // this restore's working tables, never the site's nor those the swap moved aside (repair() ends them): its reason is the one that counts
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				}
			}
			throw $e;
		} finally {
			$db->close();
		}
	}

	/**
	 * How large the database a restore point of this site holds is (every table of this install but the plugin's own:
	 * data and indexes, as information_schema counts them). A rollback loads it beside the site's tables before the
	 * swap, so it needs about as much free space again; PHP can't see the database's free space to check it.
	 */
	public static function size( string $prefix ): int {
		$db = Export::connect();
		try {
			$point = new self( '', $prefix );
			$bytes = 0;
			$res   = $db->query( 'SELECT table_name, COALESCE(data_length, 0) + COALESCE(index_length, 0) FROM information_schema.tables WHERE table_schema = DATABASE()' );
			foreach ( false === $res ? array() : $res->fetch_all( MYSQLI_NUM ) as [ $t, $n ] ) {
				if ( $point->ours( $db, (string) $t ) ) {
					$bytes += (int) $n;
				}
			}
			return $bytes;
		} finally {
			$db->close();
		}
	}

	/**
	 * @param ?\Closure $swapped Called the moment the restore point's tables are in place (the RENAME done), with each
	 *                           table's constraints' own definitions by their working names, and the tables it made, for
	 *                           repair().
	 */
	private function load( \mysqli $db, ?\Closure $tick, ?\Closure $swapped = null ): array {
		$q = static function ( string $sql ) use ( $db ): void {
			if ( false === $db->query( $sql ) ) {
				throw new Failure( 'database', 'Putting the database back failed: ' . $db->error );
			}
		};
		$q( 'SET SESSION lock_wait_timeout = ' . self::WAIT );
		$this->clear( $db, true ); // a restore runs under its update's lease
		$before  = array_keys( ( new Export( $db, $this->prefix ) )->tables() );
		$options = $this->prefix . 'options';
		$tag     = $this->tag;
		$name    = static fn( string $quoted ): string => str_replace( '``', '`', $quoted );
		$side    = array(); // table => its working name
		$keys    = array(); // table => its foreign keys' own definitions, by working name
		$current = null;    // the table whose statements come now
		$passed  = null;    // a backup's table of the plugin's own, whose statements are passed over
		$n       = 0;
		$last    = microtime( true );
		// The room kept free on the site's disk as the copy loads beside its tables (the site and the database are on one
		// host here): below it, the load stops before the swap, with nothing changed.
		// Only a restore of a copy (a backup's, a move's) is stopped: an update's roll-back to its restore point never is.
		$reserve = null === $this->file ? 0 : ( function_exists( 'apply_filters' ) ? (int) apply_filters( 'mw_restore_disk_reserve', self::DISK_RESERVE ) : self::DISK_RESERVE );
		$this->room( $reserve );
		foreach ( Statements::read( $this->path() ) as $sql ) {
			// Every TICK_EVERY statements, and every TICK_SECONDS of wall time whatever they hold (a slow statement).
			if ( null !== $tick && ( 0 === ++$n % self::TICK_EVERY || microtime( true ) - $last >= self::TICK_SECONDS ) ) {
				$tick();
				$last = microtime( true );
				$this->room( $reserve );
			}
			if ( in_array( $sql, self::SETS, true ) ) {
				$q( $sql );
				continue;
			}
			if ( preg_match( '/^DROP TABLE IF EXISTS `((?:[^`]|``)+)`$/D', $sql, $m ) ) {
				$t      = $name( $m[1] );
				$passed = null;
				if ( null !== $this->file && str_starts_with( $t, $this->prefix ) && Rows::own_table( substr( $t, strlen( $this->prefix ) ) ) ) {
					$current = null;
					$passed  = $t; // the plugin's own: live's is kept
					continue;
				}
				if ( ! $this->ours( $db, $t ) || isset( $side[ $t ] ) ) {
					throw new Failure( 'internal', "The restore point names a table it can't put back ({$t})." );
				}
				$current = $t; // where the table begins: nothing live is dropped
				continue;
			}
			if ( preg_match( '/^(?:CREATE TABLE|INSERT INTO) `((?:[^`]|``)+)` \(/', $sql, $m ) && null !== $passed && $name( $m[1] ) === $passed ) {
				continue;
			}
			if ( preg_match( '/^CREATE TABLE `((?:[^`]|``)+)` \(/', $sql, $m ) ) {
				$t = $name( $m[1] );
				if ( $t !== $current || isset( $side[ $t ] ) ) {
					throw new Failure( 'internal', "The restore point makes a table out of order ({$t})." );
				}
				$side[ $t ] = $this->prefix . "mw_restoring_{$tag}_" . count( $side );
				[ $create, $keys[ $t ] ] = self::beside( $sql, $t, $side[ $t ], "mwr" . bin2hex( random_bytes( 3 ) ) . "_" . count( $side ) );
				$q( $create );
				continue;
			}
			if ( preg_match( '/^INSERT INTO `((?:[^`]|``)+)` \(/', $sql, $m ) ) {
				$t = $name( $m[1] );
				if ( $t !== $current || ! isset( $side[ $t ] ) ) {
					throw new Failure( 'internal', "The restore point fills a table it didn't make ({$t})." );
				}
				$q( 'INSERT INTO ' . Sql::name( $side[ $t ] ) . substr( $sql, strlen( $m[0] ) - 2 ) );
				continue;
			}
			throw new Failure( 'internal', 'The restore point holds a statement a restore point never has.' );
		}
		if ( ! isset( $side[ $options ] ) ) {
			throw new Failure( 'internal', 'The restore point has no options table, so nothing was put back.' );
		}
		if ( null !== $tick ) {
			$tick();
		}
		// Every table whole beside the site's. The plugin's own option rows as live holds them now, then one swap.
		$own = array();
		$res = $db->query( 'SELECT option_id, option_name FROM ' . Sql::name( $options ) . " WHERE option_name LIKE 'mw\\_%'" );
		if ( false === $res ) {
			throw new Failure( 'database', 'Putting the database back failed: ' . $db->error );
		}
		foreach ( $res->fetch_all( MYSQLI_NUM ) as [ $oid, $oname ] ) {
			if ( Rows::own_name( (string) $oname ) ) {
				$own[] = (int) $oid;
			}
		}
		$res->free();
		$loaded = Sql::name( $side[ $options ] );
		$res    = $db->query( "SELECT option_name FROM {$loaded} WHERE option_name LIKE 'mw\\_%'" );
		if ( false === $res ) {
			throw new Failure( 'database', 'Putting the database back failed: ' . $db->error );
		}
		foreach ( $res->fetch_all( MYSQLI_NUM ) as [ $oname ] ) {
			if ( Rows::own_name( (string) $oname ) ) {
				$q( "DELETE FROM {$loaded} WHERE option_name = '" . $db->real_escape_string( (string) $oname ) . "'" );
			}
		}
		$res->free();
		if ( $own ) {
			// Each keeps its option_id where the loaded table has it free (a restore point, a backup of this same site);
			// where a row of the copy holds it (a move's copy, from another install), it takes a new one.
			$res = $db->query( "SELECT option_id FROM {$loaded} WHERE option_id IN (" . implode( ',', $own ) . ')' );
			if ( false === $res ) {
				throw new Failure( 'database', 'Putting the database back failed: ' . $db->error );
			}
			$taken = array_map( 'intval', array_column( $res->fetch_all( MYSQLI_NUM ), 0 ) );
			$res->free();
			$free = array_values( array_diff( $own, $taken ) );
			if ( $free ) {
				$q( "INSERT INTO {$loaded} (option_id, option_name, option_value, autoload) SELECT option_id, option_name, option_value, autoload FROM " . Sql::name( $options ) . ' WHERE option_id IN (' . implode( ',', $free ) . ')' );
			}
			if ( $taken ) {
				$q( "INSERT INTO {$loaded} (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM " . Sql::name( $options ) . ' WHERE option_id IN (' . implode( ',', $taken ) . ')' );
			}
		}
		if ( null !== $this->file ) {
			// A restore never changes the site's address (a backup made at another one, or before a domain change): live's
			// home and siteurl are kept, so the link still matches and the site still answers at its address.
			// In the backup's own rows, updated in place (their option_id stays the backup's, so whatever is keyed by it,
			// a pull's fingerprints among them, stays stable); a row only when the backup has none.
			$live = Sql::name( $options );
			$q( "UPDATE {$loaded} AS b JOIN {$live} AS l ON l.option_name = b.option_name SET b.option_value = l.option_value WHERE b.option_name IN ('home', 'siteurl')" );
			$q( "INSERT INTO {$loaded} (option_name, option_value, autoload) SELECT l.option_name, l.option_value, l.autoload FROM {$live} AS l WHERE l.option_name IN ('home', 'siteurl') AND l.option_name NOT IN (SELECT option_name FROM (SELECT option_name FROM {$loaded} WHERE option_name IN ('home', 'siteurl')) AS had)" );
		}
		$pairs = array();
		$old   = array();
		$i     = 0;
		foreach ( $side as $t => $s ) {
			if ( in_array( $t, $before, true ) ) {
				$old[ $t ] = $this->prefix . "mw_restored_{$tag}_" . $i++;
				$pairs[]   = Sql::name( $t ) . ' TO ' . Sql::name( $old[ $t ] );
			}
			$pairs[] = Sql::name( $s ) . ' TO ' . Sql::name( $t );
		}
		$restored = array( 'names' => array_filter( $keys ), 'tables' => array_keys( $side ) );
		if ( null !== $tick ) {
			$tick( true ); // the lease renewed (forced) immediately before the marker and the RENAME
		}
		if ( '' !== $this->marker ) {
			$q( "INSERT INTO {$loaded} (option_name, option_value, autoload) VALUES ('" . self::SWAPPED . "', '" . $db->real_escape_string( (string) json_encode( array( 'restore' => $this->marker, 'restored' => $restored ) ) ) . "', 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)" );
		}
		$q( 'SET SESSION FOREIGN_KEY_CHECKS = 0' );
		$q( 'RENAME TABLE ' . implode( ', ', $pairs ) ); // every table at once
		if ( null !== $swapped ) {
			$swapped( $restored ); // the database is the restore point's now
		}
		foreach ( $old as $o ) {
			$q( 'DROP TABLE ' . Sql::name( $o ) );
		}
		$res     = $db->query( 'SELECT VERSION()' );
		$version = false === $res ? '' : (string) $res->fetch_row()[0];
		foreach ( $keys as $t => $defs ) { // each constraint its own name again (a foreign key pointing where the dump said)
			foreach ( $defs as $working => $own_def ) {
				$q( self::drop_constraint( $t, $working, $own_def, $version ) );
				$q( 'ALTER TABLE ' . Sql::name( $t ) . ' ADD ' . $own_def );
			}
		}
		$dropped = 0;
		foreach ( $before as $t ) {
			if ( ! isset( $side[ $t ] ) && $this->ours( $db, $t ) ) {
				$q( 'DROP TABLE IF EXISTS ' . Sql::name( $t ) ); // made since the restore point: by the update
				++$dropped;
			}
		}
		if ( null !== $tick ) {
			$tick();
		}
		return array( 'tables' => count( $side ), 'statements' => $n, 'dropped' => $dropped );
	}
}
