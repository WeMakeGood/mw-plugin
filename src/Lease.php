<?php
/**
 * One change at a time. Applying, reversing, updating, restoring, pausing and snapshotting each take the site's lease;
 * nothing else that changes or copies the site runs meanwhile. A lease names its holder and expires, so a caller that
 * dies doesn't leave the site locked; one that finds it held is refused as busy, which passes with time.
 *
 * Taking it is atomic: the lease is one options row, added only if absent, or replaced only if it still holds the
 * expired value that was read (compare and set).
 */

namespace ManagedWord\Plugin;

final class Lease {

	const OPTION = 'mw_lease';

	public function __construct( private LeaseStore $store ) {}

	public static function wordpress(): self {
		return new self( new WordPressLeaseStore() );
	}

	/** Takes the lease for a holder, or throws busy. Taking it again as the same holder extends it. */
	public function take( string $holder, string $op, int $seconds, int $now ): void {
		$want = array( 'holder' => $holder, 'op' => $op, 'until' => $now + $seconds );
		for ( $i = 0; $i < 3; $i++ ) {
			$held = $this->store->read();
			if ( null === $held ) {
				if ( $this->store->add( $want ) ) {
					return;
				}
				continue;
			}
			if ( $held == $want ) { // phpcs:ignore Universal.Operators.StrictComparisons -- taken again in the same second: already held as wanted (an UPDATE that changes nothing reports no row)
				return;
			}
			if ( $held['holder'] !== $holder && (int) $held['until'] > $now ) {
				throw new Refusal( 'busy', "The site is busy with {$held['op']} until " . gmdate( 'H:i:s', (int) $held['until'] ) . ' UTC.' );
			}
			if ( $this->store->replace( $held, $want ) ) {
				return;
			}
		}
		throw new Refusal( 'busy', 'The site is busy.' );
	}

	/** Gives the lease up, if this holder still has it. */
	public function release( string $holder ): void {
		$held = $this->store->read();
		if ( null !== $held && $held['holder'] === $holder ) {
			$this->store->remove( $held );
		}
	}

	/** @return ?array{holder: string, op: string, until: int} */
	public function held( int $now ): ?array {
		$held = $this->store->read();
		return null !== $held && (int) $held['until'] > $now ? $held : null;
	}
}
