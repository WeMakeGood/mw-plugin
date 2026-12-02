<?php
/**
 * A root's file units (n 5 to 7), read in f order a page at a time as its list is walked in the same order, so a walk
 * of hundreds of thousands of files never holds them all: whether file f's unit has been pushed whole.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Release\Store;

final class Units {

	const PAGE = 1000;

	/** @var array<int, array> this page's units, by f */
	private array $page = array();

	private int $last = -1;

	private bool $done = false;

	public function __construct( private Store $store, private string $id, private int $n ) {}

	/** Whether file f's unit is complete. f only ever goes up between calls. */
	public function complete( int $f ): bool {
		while ( ! $this->done && $f > $this->last ) {
			$this->page = array();
			foreach ( $this->store->units( $this->id, 0, self::PAGE, array( $this->n, $this->last ) ) as $u ) {
				if ( $u['n'] !== $this->n ) {
					$this->done = true;
					break;
				}
				$this->page[ (int) $u['f'] ] = $u;
				$this->last                  = (int) $u['f'];
			}
			if ( count( $this->page ) < self::PAGE ) {
				$this->done = true;
			}
		}
		return ! empty( $this->page[ $f ]['complete'] );
	}
}
