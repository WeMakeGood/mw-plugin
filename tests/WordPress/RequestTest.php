<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Keys;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Refusal;

final class RequestTest extends \WP_UnitTestCase {

	const SITE = 'site_01JDX4A9R2T6Y8B3N5C7D1E0FG';

	private function pair(): array {
		$kp = sodium_crypto_sign_keypair();
		return array( 'secret' => sodium_crypto_sign_secretkey( $kp ), 'public' => base64_encode( sodium_crypto_sign_publickey( $kp ) ) );
	}

	private function send( string $op, array $args, string $key, string $secret, ?string $site = self::SITE, ?int $at = null, ?string $nonce = null ): \WP_REST_Response {
		$body = (string) wp_json_encode( array_filter( array( 'site' => $site, 'op' => $op, 'args' => (object) $args, 'at' => $at ?? time(), 'nonce' => $nonce ?? bin2hex( random_bytes( 16 ) ) ), static fn( $v ) => null !== $v ) );
		$req  = new \WP_REST_Request( 'POST', '/managedword/v1/request' );
		$req->set_body( $body );
		$req->set_header( 'x-mw-key', $key );
		$req->set_header( 'x-mw-signature', base64_encode( sodium_crypto_sign_detached( $body, $secret ) ) );
		return rest_do_request( $req );
	}

	public function test_linking_by_code_then_a_caller_works_within_its_keys(): void {
		$care    = $this->pair();
		$staging = $this->pair();
		$code    = Link::new_code( time() );
		$keys    = array(
			array( 'key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', 'caller' => 'care', 'public' => $care['public'], 'ops' => array( 'site.link', 'key.create', 'key.delete', 'site.get' ) ),
			array( 'key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', 'caller' => 'staging', 'public' => $staging['public'], 'ops' => array( 'site.get', 'restore.create' ) ),
		);
		$before = $this->send( 'site.get', array(), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', $staging['secret'] );
		$this->assertSame( 403, $before->get_status() );

		$bad = $this->send( 'site.link', array( 'code' => 'AAAA-AAAA', 'for' => 'care', 'keys' => $keys ), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', $care['secret'] );
		$this->assertSame( 'bad_code', $bad->get_data()['refused'] );

		$linked = $this->send( 'site.link', array( 'code' => $code, 'for' => 'care', 'keys' => $keys ), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', $care['secret'] );
		$this->assertSame( 200, $linked->get_status(), (string) wp_json_encode( $linked->get_data() ) );
		$this->assertSame( self::SITE, Link::site() );
		$this->assertSame( array( 'site.get' ), Keys::get( 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX' )['ops'], 'staging may never be allowed restore.create' );

		$report = $this->send( 'site.get', array(), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', $staging['secret'] );
		$this->assertSame( 200, $report->get_status() );
		$data = json_decode( (string) wp_json_encode( $report->get_data() ), true );
		$this->assertSame( self::SITE, $data['result']['site'] );
		$this->assertFalse( $data['result']['home_changed'] );

		$nonce = bin2hex( random_bytes( 16 ) );
		$this->assertSame( 200, $this->send( 'site.get', array(), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', $staging['secret'], nonce: $nonce )->get_status() );
		$again = $this->send( 'site.get', array(), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', $staging['secret'], nonce: $nonce );
		$this->assertSame( 'replayed', $again->get_data()['refused'] );
		$this->assertTrue( $again->get_data()['passes'] );

		$self = $this->send( 'key.delete', array( 'keys' => array( 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ' ) ), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', $care['secret'] );
		$this->assertSame( 'not_allowed', $self->get_data()['refused'] );
		$gone = $this->send( 'key.delete', array( 'keys' => array( 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX' ) ), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', $care['secret'] );
		$this->assertSame( 200, $gone->get_status() );
		$this->assertSame( 'unknown_key', $this->send( 'site.get', array(), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', $staging['secret'] )->get_data()['refused'] );
	}

	public function test_the_lease_in_the_database_is_held_by_one_holder_until_it_expires(): void {
		$a = Lease::wordpress();
		$b = Lease::wordpress();
		$a->take( 'rel_1', 'release.apply', 600, 1000 );
		try {
			$b->take( 'bkp_1', 'pull.create', 600, 1001 );
			$this->fail( 'A second holder took the lease.' );
		} catch ( Refusal $r ) {
			$this->assertSame( 'busy', $r->refused );
		}
		$b->take( 'bkp_1', 'pull.create', 600, 1601 );
		$this->assertSame( 'bkp_1', $a->held( 1601 )['holder'] );
		$a->release( 'rel_1' );
		$this->assertSame( 'bkp_1', $b->held( 1601 )['holder'] );
		$b->release( 'bkp_1' );
		$this->assertNull( $a->held( 1601 ) );
	}
}
