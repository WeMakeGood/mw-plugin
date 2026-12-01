<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\LeaseStore;
use ManagedWord\Plugin\Refusal;
use PHPUnit\Framework\TestCase;

final class MemoryLeaseStore implements LeaseStore {
	public ?array $row = null;
	public function read(): ?array { return $this->row; }
	public function add( array $lease ): bool { if ( null !== $this->row ) { return false; } $this->row = $lease; return true; }
	// As MySQL reports it: an UPDATE that changes nothing affects no row.
	public function replace( array $old, array $new ): bool { if ( $this->row !== $old || $old === $new ) { return false; } $this->row = $new; return true; }
	public function remove( array $old ): bool { if ( $this->row !== $old ) { return false; } $this->row = null; return true; }
}

final class LeaseTest extends TestCase {

	public function test_one_holder_at_a_time_and_a_lease_expires(): void {
		$store = new MemoryLeaseStore();
		$lease = new Lease( $store );
		$lease->take( 'rel_1', 'release.apply', 600, 1000 );
		try {
			$lease->take( 'bkp_1', 'pull.create', 600, 1001 );
			$this->fail( 'A second holder took the lease.' );
		} catch ( Refusal $r ) {
			$this->assertSame( 'busy', $r->refused );
		}
		$lease->take( 'rel_1', 'release.apply', 600, 1000 ); // taken again in the same second: still held, not busy
		$lease->take( 'rel_1', 'release.apply', 600, 1200 ); // the holder extends it
		$this->assertSame( 1800, $lease->held( 1200 )['until'] );
		$lease->take( 'bkp_1', 'pull.create', 600, 1801 ); // expired: another may take it
		$this->assertSame( 'bkp_1', $lease->held( 1801 )['holder'] );
		$lease->release( 'rel_1' ); // not the holder now: nothing happens
		$this->assertSame( 'bkp_1', $lease->held( 1801 )['holder'] );
		$lease->release( 'bkp_1' );
		$this->assertNull( $lease->held( 1801 ) );
	}

	public function test_a_lease_is_extended_only_while_its_holder_still_has_it(): void {
		$lease = new Lease( new MemoryLeaseStore() );
		$this->assertFalse( $lease->extend( 'pull_1', 300, 1000 ), 'nothing held' );
		$lease->take( 'pull_1', 'pull.create', 300, 1000 );
		$this->assertTrue( $lease->extend( 'pull_1', 300, 1000 ), 'the same second' );
		$this->assertTrue( $lease->extend( 'pull_1', 300, 1100 ) );
		$this->assertSame( 1400, $lease->held( 1100 )['until'] );
		$this->assertFalse( $lease->extend( 'rel_1', 300, 1100 ), 'not its holder' );
		$this->assertFalse( $lease->extend( 'pull_1', 300, 1400 ), 'expired: never taken back' );
		$this->assertNull( $lease->held( 1400 ) );
	}

	/** The review's interleavings: each process works under its own holder (Lease::holder), never the release's ID. */
	public function test_two_processes_on_one_release_are_two_holders(): void {
		$store   = new MemoryLeaseStore();
		$lease   = new Lease( $store );
		$apply   = Lease::holder( 'rel_X' );
		$recover = Lease::holder( 'rel_X' );
		$this->assertNotSame( $apply, $recover );
		$this->assertMatchesRegularExpression( '/^rel_X:[0-9a-f]{16}$/', $apply );
		$lease->take( $apply, 'release.apply', 300, 1000 );
		$this->assertNull( $lease->held( 1301 ), 'one long step, no extension: run out' );
		$lease->take( $recover, 'release.recover', 300, 1301 );
		$this->assertFalse( $lease->extend( $apply, 300, 1306 ), 'the apply can never extend Recovery\'s lease as its own' );
		$lease->release( $recover );

		$first  = Lease::holder( 'rel_X' );
		$second = Lease::holder( 'rel_X' );
		$lease->take( $first, 'release.apply', 300, 2000 );
		try {
			$lease->take( $second, 'release.apply', 300, 2001 );
			$this->fail( 'A second apply of the same release took the lease.' );
		} catch ( Refusal $r ) {
			$this->assertSame( 'busy', $r->refused );
		}
		$lease->release( $second );
		$this->assertSame( $first, $lease->held( 2001 )['holder'], 'the loser\'s release drops nothing' );
	}

	/** While pushed files are hashed before an apply: the lease is extended every 5 s at most, and a lost one stops it. */
	public function test_a_long_check_keeps_its_lease_every_few_seconds_and_stops_when_it_is_lost(): void {
		$store  = new MemoryLeaseStore();
		$lease  = new Lease( $store );
		$holder = Lease::holder( 'rel_X' );
		$now    = 1000;
		$lease->take( $holder, 'release.apply', 300, $now );
		$keep = \ManagedWord\Plugin\Release\Releases::keeper( $lease, $holder, static function () use ( &$now ): int {
			return $now;
		} );
		$now = 1003;
		$keep();
		$this->assertSame( 1300, $lease->held( $now )['until'], 'not extended within 5 s' );
		$now = 1006;
		$keep();
		$this->assertSame( 1306, $lease->held( $now )['until'], 'extended once 5 s have passed' );
		$now = 1400;
		$lease->take( Lease::holder( 'rel_Y' ), 'release.apply', 300, $now ); // it ran out, and another took it
		try {
			$keep();
			$this->fail( 'A check went on without its lease.' );
		} catch ( Refusal $r ) {
			$this->assertSame( 'busy', $r->refused );
		}
	}
}
