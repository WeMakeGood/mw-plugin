<?php
/**
 * A release's records, on the release's own connection (Db), so they're written in the same transaction as the rows
 * they describe:
 * - {prefix}mw_release_list: one row per release: the key that made it, its state, its manifest and the units its
 *   files are pushed as, its push token's SHA-256, and why it failed;
 * - {prefix}mw_releases: one row per change (the agreed record): its kind (row, file, code), its target, what it found
 *   there (before) and what it left (after), and its state (planned, applied, reversed, changed_since);
 * - {prefix}mw_reservations: the IDs set aside for a release, one row per table;
 * - {prefix}mw_release_items: once its manifest is checked, the release's changes, one row each (a code change
 *   without its files), read back a batch at a time;
 * - {prefix}mw_release_units: what's pushed for it, one row per unit (0 the manifest; a put's file; each file of a
 *   code folder, with its path and mode), and how much of each has arrived.
 * Kept 90 days (Releases::cleanup), with the release's folder.
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\Pull\Out;

final class Store {

	public function __construct( private Db $db, private string $prefix ) {}

	public function list_table(): string {
		return $this->prefix . 'mw_release_list';
	}

	public function changes_table(): string {
		return $this->prefix . 'mw_releases';
	}

	public function reservations_table(): string {
		return $this->prefix . 'mw_reservations';
	}

	public function items_table(): string {
		return $this->prefix . 'mw_release_items';
	}

	public function units_table(): string {
		return $this->prefix . 'mw_release_units';
	}

	/** The most rows one INSERT carries, and about the most bytes. */
	const INSERT_ROWS  = 500;
	const INSERT_BYTES = 1048576;

	/** Inserts rows (each an array of SQL literals, in $cols order), several to a statement. */
	private function insert_many( string $table, array $cols, iterable $rows ): void {
		$head  = "INSERT INTO `{$table}` (" . implode( ',', $cols ) . ') VALUES ';
		$batch = array();
		$bytes = 0;
		foreach ( $rows as $r ) {
			$v      = '(' . implode( ',', $r ) . ')';
			$batch[] = $v;
			$bytes  += strlen( $v );
			if ( count( $batch ) >= self::INSERT_ROWS || $bytes >= self::INSERT_BYTES ) {
				$this->db->q( $head . implode( ',', $batch ) );
				$batch = array();
				$bytes = 0;
			}
		}
		if ( $batch ) {
			$this->db->q( $head . implode( ',', $batch ) );
		}
	}

	/** Runs $fn in one transaction on the release's connection: all of what it writes, or (when it throws) none. */
	public function transaction( callable $fn ) {
		$this->db->begin();
		try {
			$out = $fn();
			$this->db->commit();
			return $out;
		} catch ( \Throwable $e ) {
			$this->db->rollback();
			throw $e;
		}
	}

	/** A release's record read with its row held (SELECT … FOR UPDATE) until the transaction ends. */
	public function hold( string $id ): ?array {
		$r = $this->db->all( 'SELECT * FROM `' . $this->list_table() . '` WHERE release_id = ' . $this->db->str( $id ) . ' FOR UPDATE' );
		return $r[0] ?? null;
	}

	/** A checked manifest's changes, kept (a code change without its files: they're its units). @param iterable<array> $changes */
	public function add_items( string $id, iterable $changes ): void {
		$rows = ( function () use ( $id, $changes ) {
			foreach ( $changes as $c ) {
				unset( $c['files'] );
				yield array( $this->db->str( $id ), (int) $c['n'], $this->db->str( (string) $c['kind'] ), $this->db->str( Out::json( $c ) ) );
			}
		} )();
		$this->insert_many( $this->items_table(), array( 'release_id', 'n', 'kind', 'body' ), $rows );
	}

	/**
	 * A release's changes of one kind (or every kind), by n, a batch: after n = $at going up, or before it going down.
	 *
	 * @return array<int, array> n => the change, with its kind
	 */
	public function items( string $id, ?string $kind, int $at, int $limit, bool $down = false ): array {
		$out = array();
		$sql = 'SELECT n, kind, body FROM `' . $this->items_table() . '` WHERE release_id = ' . $this->db->str( $id )
			. ( null === $kind ? '' : ' AND kind = ' . $this->db->str( $kind ) )
			. ( $down ? " AND n < {$at} ORDER BY n DESC" : " AND n > {$at} ORDER BY n" ) . ' LIMIT ' . max( 1, $limit );
		foreach ( $this->db->all( $sql ) as $r ) {
			$out[ (int) $r['n'] ] = array( 'kind' => (string) $r['kind'] ) + (array) json_decode( (string) $r['body'], true );
		}
		return $out;
	}

	/** One change of a release's manifest, or null. */
	public function item( string $id, int $n ): ?array {
		return $this->items( $id, null, $n - 1, 1 )[ $n ] ?? null;
	}

	/** Adds a release's units: (n, f, size, sha256, path, mode), f -1 for a unit that's a whole change's. @param iterable<array> $units */
	public function add_units( string $id, iterable $units ): void {
		$rows = ( function () use ( $id, $units ) {
			foreach ( $units as $u ) {
				yield array( $this->db->str( $id ), (int) $u['n'], (int) ( $u['f'] ?? -1 ), (int) $u['size'], $this->db->str( (string) $u['sha256'] ), $this->db->str( isset( $u['path'] ) ? (string) $u['path'] : null ), $this->db->str( isset( $u['mode'] ) ? (string) $u['mode'] : null ) );
			}
		} )();
		$this->insert_many( $this->units_table(), array( 'release_id', 'n', 'f', 'size', 'sha256', 'path', 'mode' ), $rows );
	}

	/**
	 * A release's units in order (n, then f), a page: from the $offset-th, at most $limit, or after unit (n, f).
	 *
	 * @return array<int, array{n: int, f: ?int, size: int, sha256: string, path: ?string, mode: ?string, have: int, complete: bool}>
	 */
	public function units( string $id, int $offset, int $limit, ?array $after = null ): array {
		$where = 'release_id = ' . $this->db->str( $id );
		if ( null !== $after ) {
			$where .= ' AND (n > ' . (int) $after[0] . ' OR (n = ' . (int) $after[0] . ' AND f > ' . (int) $after[1] . '))';
		}
		$out = array();
		foreach ( $this->db->all( "SELECT * FROM `{$this->units_table()}` WHERE {$where} ORDER BY n, f LIMIT " . max( 1, $limit ) . ( null === $after ? ' OFFSET ' . max( 0, $offset ) : '' ) ) as $r ) {
			$out[] = array( 'n' => (int) $r['n'], 'f' => -1 === (int) $r['f'] ? null : (int) $r['f'], 'size' => (int) $r['size'], 'sha256' => (string) $r['sha256'], 'path' => $r['path'], 'mode' => $r['mode'], 'have' => (int) $r['have'], 'complete' => '1' === (string) $r['complete'] );
		}
		return $out;
	}

	/** A code change's files, in order: path, size, SHA-256, mode. @return array<int, array> */
	public function code_files( string $id, int $n ): array {
		$out = array();
		foreach ( $this->db->all( "SELECT f, path, size, sha256, mode FROM `{$this->units_table()}` WHERE release_id = " . $this->db->str( $id ) . " AND n = {$n} AND f >= 0 ORDER BY f" ) as $r ) {
			$out[ (int) $r['f'] ] = array( 'path' => (string) $r['path'], 'size' => (int) $r['size'], 'sha256' => (string) $r['sha256'], 'mode' => (string) $r['mode'] );
		}
		return $out;
	}

	/** How many of a release's units haven't all arrived. */
	public function incomplete( string $id ): int {
		return (int) $this->db->one( "SELECT COUNT(*) FROM `{$this->units_table()}` WHERE release_id = " . $this->db->str( $id ) . ' AND complete = 0' );
	}

	/**
	 * A release's planned changes of one kind, by n going down from below $below, a batch (for reversing them).
	 *
	 * @return array<int, array> n => as changes() gives them
	 */
	public function plan( string $id, string $kind, int $below, int $limit ): array {
		$out = array();
		foreach ( $this->db->all( 'SELECT * FROM `' . $this->changes_table() . '` WHERE release_id = ' . $this->db->str( $id ) . ' AND kind = ' . $this->db->str( $kind ) . " AND n < {$below} ORDER BY n DESC LIMIT " . max( 1, $limit ) ) as $r ) {
			$out[ (int) $r['n'] ] = array(
				'n'      => (int) $r['n'],
				'kind'   => (string) $r['kind'],
				'target' => (string) $r['target'],
				'before' => null === $r['before_value'] ? null : json_decode( (string) $r['before_value'], true ),
				'after'  => null === $r['after_value'] ? null : json_decode( (string) $r['after_value'], true ),
				'state'  => (string) $r['state'],
				'why'    => $r['why'],
			);
		}
		return $out;
	}

	/** @return ?array<string,?string> */
	public function release( string $id ): ?array {
		$r = $this->db->all( 'SELECT * FROM `' . $this->list_table() . '` WHERE release_id = ' . $this->db->str( $id ) );
		return $r[0] ?? null;
	}

	/** Adds a release's record; false when one with this ID is already there. */
	public function add( array $row ): bool {
		$cols = array();
		$vals = array();
		foreach ( $row as $c => $v ) {
			$cols[] = "`{$c}`";
			$vals[] = $this->db->str( null === $v ? null : (string) $v );
		}
		return 1 === $this->db->q( 'INSERT IGNORE INTO `' . $this->list_table() . '` (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ')' );
	}

	/**
	 * Sets fields of a release's record, only while it's in one of $states and held by $holder (when given); returns
	 * whether it changed.
	 */
	public function set( string $id, array $fields, ?array $states = null, ?string $holder = null ): bool {
		$set = array();
		foreach ( $fields as $c => $v ) {
			$set[] = "`{$c}` = " . $this->db->str( null === $v ? null : (string) $v );
		}
		$where = 'release_id = ' . $this->db->str( $id );
		if ( null !== $states ) {
			$where .= ' AND state IN (' . implode( ',', array_map( array( $this->db, 'str' ), $states ) ) . ')';
		}
		if ( null !== $holder ) {
			$where .= ' AND holder = ' . $this->db->str( $holder );
		}
		return 1 === $this->db->q( 'UPDATE `' . $this->list_table() . "` SET " . implode( ', ', $set ) . " WHERE {$where}" );
	}

	/** Adds to a release's counter column (one, or $by); returns it now. */
	public function bump( string $id, string $column, int $by = 1 ): int {
		$this->db->q( 'UPDATE `' . $this->list_table() . "` SET `{$column}` = GREATEST(0, CAST(`{$column}` AS SIGNED) + ({$by})) WHERE release_id = " . $this->db->str( $id ) );
		return (int) $this->db->one( "SELECT `{$column}` FROM `" . $this->list_table() . '` WHERE release_id = ' . $this->db->str( $id ) );
	}

	/**
	 * A release's changes, by n: all of them, or from n = $from on, at most $limit (a page, read as a page).
	 *
	 * @return array<int, array{n: int, kind: string, target: string, before: mixed, after: mixed, state: string, why: ?string}>
	 */
	public function changes( string $id, int $from = 0, ?int $limit = null ): array {
		$out = array();
		$sql = 'SELECT * FROM `' . $this->changes_table() . '` WHERE release_id = ' . $this->db->str( $id ) . ' AND n >= ' . max( 0, $from ) . ' ORDER BY n' . ( null === $limit ? '' : ' LIMIT ' . max( 1, $limit ) );
		foreach ( $this->db->all( $sql ) as $r ) {
			$out[ (int) $r['n'] ] = array(
				'n'      => (int) $r['n'],
				'kind'   => (string) $r['kind'],
				'target' => (string) $r['target'],
				'before' => null === $r['before_value'] ? null : json_decode( (string) $r['before_value'], true ),
				'after'  => null === $r['after_value'] ? null : json_decode( (string) $r['after_value'], true ),
				'state'  => (string) $r['state'],
				'why'    => $r['why'],
			);
		}
		return $out;
	}

	public function add_change( string $id, int $n, string $kind, string $target, $before, string $state ): void {
		$this->db->q( 'INSERT INTO `' . $this->changes_table() . '` (release_id, n, kind, target, before_value, state) VALUES ('
			. $this->db->str( $id ) . ', ' . $n . ', ' . $this->db->str( $kind ) . ', ' . $this->db->str( $target ) . ', ' . $this->db->str( Out::json( $before ) ) . ', ' . $this->db->str( $state ) . ')' );
	}

	/** Sets a change's state, and what it left (after) or why, when given. */
	public function mark( string $id, int $n, string $state, $after = false, ?string $why = null ): void {
		$set = array( 'state = ' . $this->db->str( $state ) );
		if ( false !== $after ) {
			$set[] = 'after_value = ' . $this->db->str( Out::json( $after ) );
		}
		if ( null !== $why ) {
			$set[] = 'why = ' . $this->db->str( substr( $why, 0, 900 ) );
		}
		$done = $this->db->q( 'UPDATE `' . $this->changes_table() . '` SET ' . implode( ', ', $set ) . ' WHERE release_id = ' . $this->db->str( $id ) . " AND n = {$n}" );
		unset( $done ); // 0 when nothing changed (the same state again): not an error
	}

	/** @return array<string, array{start: int, count: int, owner: string}> table (without prefix) => range */
	public function reservations( string $id ): array {
		$out = array();
		foreach ( $this->db->all( 'SELECT * FROM `' . $this->reservations_table() . '` WHERE release_id = ' . $this->db->str( $id ) . ' ORDER BY tbl' ) as $r ) {
			$out[ (string) $r['tbl'] ] = array( 'start' => (int) $r['start_id'], 'count' => (int) $r['count_ids'], 'owner' => (string) $r['owner_key'] );
		}
		return $out;
	}

	public function add_reservation( string $id, string $table, int $start, int $count, string $owner ): void {
		$this->db->q( 'INSERT INTO `' . $this->reservations_table() . '` (release_id, tbl, start_id, count_ids, owner_key, created) VALUES ('
			. $this->db->str( $id ) . ', ' . $this->db->str( $table ) . ", {$start}, {$count}, " . $this->db->str( $owner ) . ", UTC_TIMESTAMP())" );
	}

	/** A release's records removed (its folder is the caller's to remove). */
	public function remove( string $id ): void {
		foreach ( array( $this->changes_table(), $this->reservations_table(), $this->items_table(), $this->units_table(), $this->list_table() ) as $t ) {
			$this->db->q( "DELETE FROM `{$t}` WHERE release_id = " . $this->db->str( $id ) );
		}
	}

	/** Releases made before a time, and not applying or reversing now. @return string[] */
	public function older_than( string $when ): array {
		$ids = array();
		foreach ( $this->db->all( 'SELECT release_id FROM `' . $this->list_table() . '` WHERE created < ' . $this->db->str( $when ) . " AND state NOT IN ('applying', 'reversing', 'held')" ) as $r ) {
			$ids[] = (string) $r['release_id'];
		}
		// Reservations made for a release that was never created.
		foreach ( $this->db->all( 'SELECT DISTINCT release_id FROM `' . $this->reservations_table() . '` WHERE created < ' . $this->db->str( $when ) ) as $r ) {
			$ids[] = (string) $r['release_id'];
		}
		return array_values( array_unique( $ids ) );
	}
}
