<?php
/**
 * A release's records, on the release's own connection (Db), so they're written in the same transaction as the rows
 * they describe:
 * - {prefix}mw_release_list: one row per release: the key that made it, its state, its manifest and the units its
 *   files are pushed as, its push token's SHA-256, and why it failed;
 * - {prefix}mw_releases: one row per change (the agreed record): its kind (row, file, code), its target, what it found
 *   there (before) and what it left (after), and its state (planned, applied, reversed, changed_since);
 * - {prefix}mw_reservations: the IDs set aside for a release, one row per table.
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
		foreach ( array( $this->changes_table(), $this->reservations_table(), $this->list_table() ) as $t ) {
			$this->db->q( "DELETE FROM `{$t}` WHERE release_id = " . $this->db->str( $id ) );
		}
	}

	/** Releases made before a time, and not applying or reversing now. @return string[] */
	public function older_than( string $when ): array {
		$ids = array();
		foreach ( $this->db->all( 'SELECT release_id FROM `' . $this->list_table() . '` WHERE created < ' . $this->db->str( $when ) . " AND state NOT IN ('applying', 'reversing')" ) as $r ) {
			$ids[] = (string) $r['release_id'];
		}
		// Reservations made for a release that was never created.
		foreach ( $this->db->all( 'SELECT DISTINCT release_id FROM `' . $this->reservations_table() . '` WHERE created < ' . $this->db->str( $when ) ) as $r ) {
			$ids[] = (string) $r['release_id'];
		}
		return array_values( array_unique( $ids ) );
	}
}
