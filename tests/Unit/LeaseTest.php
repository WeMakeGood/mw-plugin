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
}
