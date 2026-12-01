<?php
/**
 * An update's restore point: the whole database of the site as it was before the update's code went in, taken inside
 * maintenance (so nothing is written meanwhile and it's one moment), and put back if the update is rolled back.
 *
 * take(): the pull's own export (Pull\Export: one consistent snapshot, its dump format) of every table of this install
 * but the plugin's own (Release\Rows::OWN_TABLES: its keys, pulls and releases, the update's own record among them, are
 * never put back), written as restore.sql.gz into the update's folder in the private folder. No fingerprints.
 *
 * restore(): reads that dump back with Statements, a statement at a time, and runs only what the export writes: its
 * SET lines (each the export's own), DROP TABLE IF EXISTS and CREATE TABLE for a table of this install that isn't the
 * plugin's own (never another install's sharing the database), and INSERT INTO a table this restore made. So each table
 * is dropped and made again from the dump, with foreign key checks off, as mysqldump's output is loaded. A table of this
 * install the dump doesn't hold (one the update's migration made) is dropped. The options table is loaded beside it
 * (mw_restoring) and swapped in by one RENAME TABLE, with the plugin's own rows (the lease, the link, the change mark,
 * the update running now, one-use values: Rows::OWN_OPTIONS) copied from the live table just before, so the lease is
 * never absent or old. A restore stopped part-way is simply run again: every step makes the same table from the dump.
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

	/** Where the options table is loaded before it's swapped in, and where the one it replaces goes. */
	const LOADING = 'mw_restoring';
	const OLD     = 'mw_restored';

	/** The SET lines the export writes at the top of a dump, and only these. */
	const SETS = array( 'SET NAMES utf8mb4', "SET TIME_ZONE='+00:00'", 'SET FOREIGN_KEY_CHECKS=0', 'SET UNIQUE_CHECKS=0', "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'" );

	/** Statements between calls to the tick. */
	const TICK_EVERY = 20;

	/** Seconds a DROP or RENAME waits for another connection's hold on a table. */
	const WAIT = 60;

	/** @param string $dir The update's folder (Releases::dir). */
	public function __construct( private string $dir, private string $prefix ) {}

	public function path(): string {
		return $this->dir . '/' . self::FILE;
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

	/**
	 * Why this site's database can't have a restore point that brings it back exactly, or null: a trigger on one of its
	 * tables (DROP TABLE drops it, and the dump doesn't hold it).
	 */
	public static function uncovered( \mysqli $db, string $prefix ): ?string {
		$res = $db->query( 'SELECT EVENT_OBJECT_TABLE AS t FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE LIKE \'' . $db->real_escape_string( addcslashes( $prefix, '\\%_' ) ) . '%\' LIMIT 1' );
		if ( false === $res ) {
			throw new Failure( 'database', "The site's triggers couldn't be read: " . $db->error );
		}
		$row = $res->fetch_row();
		$res->free();
		return null === $row ? null : "the table {$row[0]} has a trigger, which a restore point doesn't keep";
	}

	/** Takes the restore point: the export, written beside and renamed in once whole. */
	public function take( string $id, ?\Closure $tick = null ): void {
		$this->remove();
		$db = Export::connect();
		try {
			( new Export( $db, $this->prefix, array(), $tick, Rows::OWN_TABLES ) )->run( $this->path() . '.part', null, "Managed Word restore point for {$id}, " . gmdate( 'c' ) );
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
	}

	/**
	 * Puts the database back as the restore point holds it.
	 *
	 * @return array{tables: int, statements: int, dropped: int}
	 */
	public function restore( ?\Closure $tick = null ): array {
		if ( ! $this->exists() ) {
			throw new Failure( 'internal', 'The restore point is gone, so the database could not be put back.' );
		}
		$db = Export::connect();
		try {
			return $this->load( $db, $tick );
		} finally {
			$db->close();
		}
	}

	private function load( \mysqli $db, ?\Closure $tick ): array {
		$q = static function ( string $sql ) use ( $db ): void {
			if ( false === $db->query( $sql ) ) {
				throw new Failure( 'database', 'Putting the database back failed: ' . $db->error );
			}
		};
		$q( 'SET SESSION lock_wait_timeout = ' . self::WAIT );
		$export  = new Export( $db, $this->prefix );
		$before  = array_keys( $export->tables() );
		$others  = $export->other_installs();
		$options = $this->prefix . 'options';
		$loading = $this->prefix . self::LOADING;
		$old     = $this->prefix . self::OLD;
		$q( 'DROP TABLE IF EXISTS ' . Sql::name( $loading ) . ', ' . Sql::name( $old ) ); // a restore stopped part-way
		$ours = function ( string $t ) use ( $others ): bool {
			if ( ! str_starts_with( $t, $this->prefix ) || strlen( $t ) > 64 || in_array( substr( $t, strlen( $this->prefix ) ), Rows::OWN_TABLES, true ) ) {
				return false;
			}
			foreach ( $others as $o ) {
				if ( str_starts_with( $t, $o ) ) {
					return false;
				}
			}
			return true;
		};
		$name    = static fn( string $quoted ): string => str_replace( '``', '`', $quoted );
		$made    = array(); // tables made again from the dump
		$current = null;    // the table whose statements come now
		$n       = 0;
		$swap    = function () use ( $q, $db, $options, $loading, $old ): void {
			// The plugin's own rows as live holds them now, then the loaded table swapped in, in one statement.
			$keep = array();
			$res  = $db->query( 'SELECT option_id, option_name FROM ' . Sql::name( $options ) . " WHERE option_name LIKE 'mw\\_%'" );
			if ( false === $res ) {
				throw new Failure( 'database', 'Putting the database back failed: ' . $db->error );
			}
			foreach ( $res->fetch_all( MYSQLI_NUM ) as [ $oid, $oname ] ) {
				if ( Rows::own_name( (string) $oname ) ) {
					$keep[] = (int) $oid;
				}
			}
			$res->free();
			$res = $db->query( 'SELECT option_name FROM ' . Sql::name( $loading ) . " WHERE option_name LIKE 'mw\\_%'" );
			if ( false === $res ) {
				throw new Failure( 'database', 'Putting the database back failed: ' . $db->error );
			}
			foreach ( $res->fetch_all( MYSQLI_NUM ) as [ $oname ] ) {
				if ( Rows::own_name( (string) $oname ) ) {
					$q( 'DELETE FROM ' . Sql::name( $loading ) . " WHERE option_name = '" . $db->real_escape_string( (string) $oname ) . "'" );
				}
			}
			$res->free();
			if ( $keep ) {
				$cols = '(option_id, option_name, option_value, autoload)';
				$q( 'INSERT INTO ' . Sql::name( $loading ) . " {$cols} SELECT option_id, option_name, option_value, autoload FROM " . Sql::name( $options ) . ' WHERE option_id IN (' . implode( ',', $keep ) . ')' );
			}
			$q( 'RENAME TABLE ' . Sql::name( $options ) . ' TO ' . Sql::name( $old ) . ', ' . Sql::name( $loading ) . ' TO ' . Sql::name( $options ) );
			$q( 'DROP TABLE ' . Sql::name( $old ) );
		};
		foreach ( Statements::read( $this->path() ) as $sql ) {
			if ( 0 === ++$n % self::TICK_EVERY && null !== $tick ) {
				$tick();
			}
			if ( in_array( $sql, self::SETS, true ) ) {
				$q( $sql );
				continue;
			}
			if ( preg_match( '/^DROP TABLE IF EXISTS `((?:[^`]|``)+)`$/D', $sql, $m ) ) {
				if ( $options === $current ) {
					$swap();
				}
				$t = $name( $m[1] );
				if ( ! $ours( $t ) || isset( $made[ $t ] ) ) {
					throw new Failure( 'internal', "The restore point names a table it can't put back ({$t})." );
				}
				$current = $t;
				if ( $options !== $t ) {
					$q( 'DROP TABLE IF EXISTS ' . Sql::name( $t ) );
				}
				continue;
			}
			if ( preg_match( '/^CREATE TABLE `((?:[^`]|``)+)` \(/', $sql, $m ) ) {
				$t = $name( $m[1] );
				if ( $t !== $current || isset( $made[ $t ] ) ) {
					throw new Failure( 'internal', "The restore point makes a table out of order ({$t})." );
				}
				$q( $options === $t ? 'CREATE TABLE ' . Sql::name( $loading ) . substr( $sql, strlen( $m[0] ) - 2 ) : $sql );
				$made[ $t ] = true;
				continue;
			}
			if ( preg_match( '/^INSERT INTO `((?:[^`]|``)+)` \(/', $sql, $m ) ) {
				$t = $name( $m[1] );
				if ( $t !== $current || ! isset( $made[ $t ] ) ) {
					throw new Failure( 'internal', "The restore point fills a table it didn't make ({$t})." );
				}
				$q( $options === $t ? 'INSERT INTO ' . Sql::name( $loading ) . substr( $sql, strlen( $m[0] ) - 2 ) : $sql );
				continue;
			}
			throw new Failure( 'internal', 'The restore point holds a statement a restore point never has.' );
		}
		if ( $options === $current ) {
			$swap();
		}
		if ( ! isset( $made[ $options ] ) ) {
			throw new Failure( 'internal', 'The restore point has no options table, so nothing more was put back.' );
		}
		$dropped = 0;
		foreach ( $before as $t ) {
			if ( ! isset( $made[ $t ] ) && $ours( $t ) && $t !== $loading && $t !== $old ) {
				$q( 'DROP TABLE IF EXISTS ' . Sql::name( $t ) ); // made since the restore point: by the update
				++$dropped;
			}
		}
		if ( null !== $tick ) {
			$tick();
		}
		return array( 'tables' => count( $made ), 'statements' => $n, 'dropped' => $dropped );
	}
}
