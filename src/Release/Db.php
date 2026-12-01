<?php
/**
 * The release's own database connection (Export::connect: utf8mb4 and UTC, as the pull reads), so rows are read and
 * fingerprinted exactly as the pull fingerprinted them, and the release's transaction is never mixed with whatever
 * WordPress's connection is doing (another plugin's open transaction, a query filter that rewrites SQL, wpdb's text
 * checks that would change a binary value). Writes use the SQL mode the dump loads with, NO_AUTO_VALUE_ON_ZERO, made
 * strict, so a value that doesn't fit is refused rather than silently changed.
 *
 * Every query is checked: a failure throws a Failure naming what failed, never a path. A lock wait that timed out or
 * a deadlock is lock_timeout, which passes with time; a duplicate in a unique key is key_taken.
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\Failure;

final class Db {

	const MODE = 'NO_AUTO_VALUE_ON_ZERO,STRICT_ALL_TABLES';

	/** Seconds a statement waits for a lock another holds. */
	const WAIT = 20;

	public function __construct( public \mysqli $db ) {}

	public static function open(): self {
		$self = new self( Export::connect() );
		$self->q( "SET SESSION sql_mode = '" . self::MODE . "'" );
		$self->q( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		// Waits short, so a release finding a row or a table held by something slow is refused as lock_timeout (which
		// passes) rather than hanging: a row lock (InnoDB's), and a table's metadata lock (a reservation's ALTER).
		$self->q( 'SET SESSION innodb_lock_wait_timeout = ' . self::WAIT );
		$self->q( 'SET SESSION lock_wait_timeout = ' . self::WAIT );
		return $self;
	}

	public function close(): void {
		@$this->db->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	public function escape( string $v ): string {
		return $this->db->real_escape_string( $v );
	}

	/** A quoted string literal. */
	public function str( ?string $v ): string {
		return null === $v ? 'NULL' : "'" . $this->escape( $v ) . "'";
	}

	/** Runs a statement; returns the rows it changed. */
	public function q( string $sql ): int {
		if ( false === $this->db->query( $sql ) ) {
			throw self::failure( $this->db );
		}
		return (int) $this->db->affected_rows;
	}

	/** @return array<int, array> */
	public function all( string $sql, int $mode = MYSQLI_ASSOC ): array {
		$res = $this->db->query( $sql );
		if ( false === $res ) {
			throw self::failure( $this->db );
		}
		$rows = true === $res ? array() : $res->fetch_all( $mode );
		if ( true !== $res ) {
			$res->free();
		}
		if ( 0 !== $this->db->errno ) {
			throw self::failure( $this->db );
		}
		return $rows;
	}

	public function one( string $sql ) {
		$r = $this->all( $sql, MYSQLI_NUM );
		return $r[0][0] ?? null;
	}

	public function begin(): void {
		$this->q( 'START TRANSACTION' );
	}

	public function commit(): void {
		$this->q( 'COMMIT' );
	}

	public function rollback(): void {
		@$this->db->query( 'ROLLBACK' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	private static function failure( \mysqli $db ): Failure {
		// 1205 lock wait timeout, 1213 deadlock: something else held a row the release needs; trying again can pass.
		if ( in_array( (int) $db->errno, array( 1205, 1213 ), true ) ) {
			return new Failure( 'lock_timeout', 'A row the release needs was held by another write for too long: ' . $db->error );
		}
		// 1062 a duplicate entry: a row with the same value in a unique key is already there.
		if ( 1062 === (int) $db->errno ) {
			return new Failure( 'key_taken', 'A row with the same unique key is already there: ' . $db->error );
		}
		return new Failure( 'database', 'The database refused a query: ' . $db->error );
	}
}
