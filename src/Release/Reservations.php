<?php
/**
 * reservation.create: live sets aside exactly the IDs a release's new rows need. The copy numbered its new rows from
 * marker blocks; Staging asks for a count per table, renumbers the copy into the ranges answered, and the apply refuses
 * an insert whose key is taken or outside its range.
 *
 * For each table (named without the prefix, with an AUTO_INCREMENT column), under LOCK TABLES … WRITE (so no insert
 * can take a number meanwhile): next = the larger of the table's counter (read from SHOW CREATE TABLE, which gives the
 * counter as it stands; information_schema's can be a cached figure) and MAX(column) + 1; the counter is moved to
 * next + count, and the range recorded in the same lock. The range is next to next + count - 1.
 *
 * Once per release: asking again answers the ranges already set aside and never moves a counter again; asking again
 * with other counts is refused (request_reused). A table missing from an earlier, interrupted reservation is set aside
 * then. preview answers the ranges a reservation would take now, and writes nothing (no lock, no lease, no record):
 * rows made on live afterwards may take those numbers. It takes the site's lease while it moves counters, so it never
 * runs beside an apply. A reservation belongs to the key that made it.
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\Sql;
use ManagedWord\Plugin\Refusal;

final class Reservations {

	public function __construct( private Db $db, private Store $store, private Rows $rows ) {}

	/** @return array<string, array{start: int, count: int}> */
	public function create( string $release, array $counters, string $key, bool $preview ): array {
		$had = $this->store->reservations( $release );
		foreach ( $had as $table => $r ) {
			if ( ! hash_equals( $r['owner'], $key ) ) {
				throw new Refusal( 'unknown_release', 'No such release: it was never made here, was removed, or is another key\'s.' );
			}
			if ( ! isset( $counters[ $table ] ) || (int) $counters[ $table ] !== $r['count'] ) {
				throw new Refusal( 'request_reused', 'IDs were already set aside for this release with other counts: a release reserves once.' );
			}
		}
		if ( ! $preview && null !== $this->store->release( $release ) && count( $had ) !== count( $counters ) ) {
			throw new Refusal( 'release_state', 'The release is already made: IDs are set aside before it is.' );
		}
		$tables = array();
		foreach ( $counters as $table => $count ) {
			$t = $this->rows->table( (string) $table );
			if ( null === $t || $t['own'] || null === $t['auto'] ) {
				throw new Refusal( 'bad_reservation', "This site has no table {$table} with a counter (an AUTO_INCREMENT column) a release can use." );
			}
			$tables[ $table ] = $t;
		}
		ksort( $tables, SORT_STRING );
		$out = array();
		foreach ( $tables as $table => $t ) {
			if ( isset( $had[ $table ] ) ) {
				$out[ $table ] = array( 'start' => $had[ $table ]['start'], 'count' => $had[ $table ]['count'] );
				continue;
			}
			$count = (int) $counters[ $table ];
			if ( $preview ) {
				$out[ $table ] = array( 'start' => $this->next( $t ), 'count' => $count );
				continue;
			}
			$list = Sql::name( $this->store->reservations_table() );
			$this->db->q( 'LOCK TABLES ' . Sql::name( $t['name'] ) . " WRITE, {$list} WRITE" );
			try {
				$start = $this->next( $t );
				$this->db->q( 'ALTER TABLE ' . Sql::name( $t['name'] ) . ' AUTO_INCREMENT = ' . ( $start + $count ) );
				if ( $this->counter( $t ) < $start + $count ) {
					throw new Failure( 'database', "The counter of {$t['short']} didn't move past the IDs set aside." );
				}
				$this->store->add_reservation( $release, (string) $table, $start, $count, $key );
			} finally {
				$this->db->q( 'UNLOCK TABLES' );
			}
			$out[ $table ] = array( 'start' => $start, 'count' => $count );
		}
		return $out;
	}

	/** The first ID no row has and the counter hasn't passed. */
	private function next( array $t ): int {
		$max = $this->db->one( 'SELECT MAX(' . Sql::name( $t['auto'] ) . ') FROM ' . Sql::name( $t['name'] ) );
		return max( $this->counter( $t ), null === $max ? 1 : (int) $max + 1 );
	}

	/** The table's AUTO_INCREMENT as it stands (1 when it has none yet). */
	private function counter( array $t ): int {
		$create = (string) ( $this->db->all( 'SHOW CREATE TABLE ' . Sql::name( $t['name'] ), MYSQLI_NUM )[0][1] ?? '' );
		return preg_match( '/\bAUTO_INCREMENT=(\d+)/', $create, $m ) ? (int) $m[1] : 1;
	}
}
