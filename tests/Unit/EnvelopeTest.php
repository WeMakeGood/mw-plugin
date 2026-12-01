<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Request\Envelope;
use PHPUnit\Framework\TestCase;

final class EnvelopeTest extends TestCase {

	const SITE = 'site_01JDX4A9R2T6Y8B3N5C7D1E0FG';
	const NOW  = 1764583200;

	private array $pair;
	private array $keys = array();
	private array $seen = array();
	private bool $moved = false;
	private Ops $ops;

	protected function setUp(): void {
		$this->pair = $this->pair();
		$this->ops  = new Ops();
		$noop       = static fn() => array();
		$this->ops->add( 'site.link', array( 'care', 'hosting' ), $noop );
		$this->ops->add( 'site.get', array( 'care', 'staging', 'hosting' ), $noop );
		$this->ops->add( 'restore.create', array( 'backups' ), $noop );
		$this->ops->add( 'key.create', array( 'care', 'hosting' ), $noop );
		$this->keys = array( 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX' => $this->key( 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', 'staging', array( 'site.get', 'restore.create' ) ) );
	}

	private function pair(): array {
		$kp = sodium_crypto_sign_keypair();
		return array( 'secret' => sodium_crypto_sign_secretkey( $kp ), 'public' => base64_encode( sodium_crypto_sign_publickey( $kp ) ) );
	}

	private function key( string $id, string $caller, array $ops, ?array $pair = null ): array {
		return array( 'key' => $id, 'caller' => $caller, 'public' => ( $pair ?? $this->pair )['public'], 'ops' => $ops );
	}

	private function envelope( ?string $site = self::SITE ): Envelope {
		return new Envelope(
			fn( string $id ) => $this->keys[ $id ] ?? null,
			$site,
			$this->ops,
			new Contracts( dirname( __DIR__, 2 ) . '/contracts' ),
			function ( string $nonce, int $now ): bool {
				if ( isset( $this->seen[ $nonce ] ) ) { return false; }
				$this->seen[ $nonce ] = true;
				return true;
			},
			fn( string $op ) => $this->moved
		);
	}

	private function body( array $over = array() ): string {
		return (string) json_encode( $over + array( 'site' => self::SITE, 'op' => 'site.get', 'args' => new \stdClass(), 'at' => self::NOW, 'nonce' => bin2hex( random_bytes( 16 ) ) ) );
	}

	private function sign( string $body, ?array $pair = null ): string {
		return base64_encode( sodium_crypto_sign_detached( $body, ( $pair ?? $this->pair )['secret'] ) );
	}

	private function verify( string $body, string $key = 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', ?string $sig = null, ?string $site = self::SITE ): array {
		return $this->envelope( $site )->verify( $body, $key, $sig ?? $this->sign( $body ), self::NOW );
	}

	private function refused( array $r ): string {
		$this->assertFalse( $r[0] );
		return $r[1]['refused'];
	}

	public function test_a_good_request_passes_with_its_caller(): void {
		[ $ok, $req ] = $this->verify( $this->body() );
		$this->assertTrue( $ok );
		$this->assertSame( 'staging', $req['caller'] );
		$this->assertSame( 'site.get', $req['op'] );
	}

	public function test_each_refusal(): void {
		$this->assertSame( 'unknown_key', $this->refused( $this->verify( $this->body(), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WY' ) ) );
		$big = str_repeat( ' ', Envelope::MAX_BODY + 1 );
		$this->assertSame( 'too_large', $this->refused( $this->verify( $big ) ) );
		$other = $this->pair();
		$b     = $this->body();
		$this->assertSame( 'bad_signature', $this->refused( $this->verify( $b, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', $this->sign( $b, $other ) ) ) );
		$this->assertSame( 'malformed', $this->refused( $this->verify( '[1,2]' ) ) );
		$this->assertSame( 'unknown_op', $this->refused( $this->verify( $this->body( array( 'op' => 'site.delete' ) ) ) ) );
		$this->assertSame( 'not_allowed', $this->refused( $this->verify( $this->body( array( 'op' => 'key.create', 'args' => array( 'keys' => array() ) ) ) ) ) );
		$this->assertSame( 'malformed', $this->refused( $this->verify( $this->body( array( 'nonce' => 'short' ) ) ) ) );
		$this->assertSame( 'wrong_site', $this->refused( $this->verify( $this->body( array( 'site' => 'site_01JDX4A9R2T6Y8B3N5C7D1E0FH' ) ) ) ) );
		$this->assertSame( 'not_linked', $this->refused( $this->verify( $this->body(), site: null ) ) );
		$this->assertSame( 'stale', $this->refused( $this->verify( $this->body( array( 'at' => self::NOW - 121 ) ) ) ) );
		$b = $this->body();
		$this->assertTrue( $this->verify( $b )[0] );
		$this->assertSame( 'replayed', $this->refused( $this->verify( $b ) ) );
		$this->moved = true;
		$this->assertSame( 'moved', $this->refused( $this->verify( $this->body() ) ) );
		$this->moved = false;
		$this->assertSame( 'malformed', $this->refused( $this->verify( $this->body( array( 'args' => array( 'extra' => 1 ) ) ) ) ) );
		$this->assertTrue( Envelope::passes( 'stale' ) && Envelope::passes( 'replayed' ) && Envelope::passes( 'busy' ) );
		$this->assertFalse( Envelope::passes( 'bad_signature' ) );
	}

	/** Each check comes before the next: a request failing two checks is refused by the earlier one. */
	public function test_the_checks_run_in_the_agreed_order(): void {
		$other = $this->pair();
		$big   = str_repeat( ' ', Envelope::MAX_BODY + 1 );
		// key known before size
		$this->assertSame( 'unknown_key', $this->refused( $this->verify( $big, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WY' ) ) );
		// size before signature
		$this->assertSame( 'too_large', $this->refused( $this->verify( $big, sig: $this->sign( $big, $other ) ) ) );
		// signature before JSON: an unsigned body that isn't JSON is never parsed
		$this->assertSame( 'bad_signature', $this->refused( $this->verify( '{not json', sig: $this->sign( '{not json', $other ) ) ) );
		// signature before the operation
		$b = $this->body( array( 'op' => 'site.delete' ) );
		$this->assertSame( 'bad_signature', $this->refused( $this->verify( $b, sig: $this->sign( $b, $other ) ) ) );
		// the operation allowed before the envelope's contract
		$this->assertSame( 'not_allowed', $this->refused( $this->verify( $this->body( array( 'op' => 'key.create', 'nonce' => 'short' ) ) ) ) );
		// the envelope's contract before the site
		$this->assertSame( 'malformed', $this->refused( $this->verify( $this->body( array( 'nonce' => 'short', 'site' => 'site_01JDX4A9R2T6Y8B3N5C7D1E0FH' ) ) ) ) );
		// the site before time
		$this->assertSame( 'wrong_site', $this->refused( $this->verify( $this->body( array( 'site' => 'site_01JDX4A9R2T6Y8B3N5C7D1E0FH', 'at' => 1 ) ) ) ) );
		// time before the one-use value: a stale request doesn't use up its nonce
		$b = $this->body( array( 'at' => self::NOW - 121 ) );
		$this->assertSame( 'stale', $this->refused( $this->verify( $b ) ) );
		$this->assertSame( array(), $this->seen );
		// the one-use value before moved
		$b = $this->body();
		$this->verify( $b );
		$this->moved = true;
		$this->assertSame( 'replayed', $this->refused( $this->verify( $b ) ) );
		// moved before the arguments' contract
		$this->assertSame( 'moved', $this->refused( $this->verify( $this->body( array( 'args' => array( 'extra' => 1 ) ) ) ) ) );
	}

	public function test_an_unknown_key_with_a_body_that_isnt_site_link_is_unknown_without_reading_further(): void {
		$this->assertSame( 'unknown_key', $this->refused( $this->verify( '{not json', 'key_01JDX7K2M4N6P8Q0R2S4T6V8WY' ) ) );
		$this->assertSame( 'unknown_key', $this->refused( $this->verify( $this->body(), 'key_01JDX7K2M4N6P8Q0R2S4T6V8WY' ) ) );
	}

	public function test_a_key_is_never_allowed_an_operation_its_caller_cant_have(): void {
		$this->keys['key_01JDX7K2M4N6P8Q0R2S4T6V8WX'] = $this->key( 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', 'staging', array( 'site.get', 'restore.create' ) );
		$this->assertSame( 'not_allowed', $this->refused( $this->verify( $this->body( array( 'op' => 'restore.create' ) ) ) ) );
	}

	public function test_site_link_is_signed_by_the_key_it_brings_and_only_by_a_linking_caller(): void {
		$care = $this->pair();
		$args = array( 'code' => '7K2M-4N6P', 'for' => 'care', 'keys' => array( $this->key( 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', 'care', array( 'site.link', 'site.get' ), $care ) ) );
		$b    = $this->body( array( 'op' => 'site.link', 'args' => $args ) );
		[ $ok, $req ] = $this->envelope( null )->verify( $b, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', $this->sign( $b, $care ), self::NOW );
		$this->assertTrue( $ok );
		$this->assertSame( 'care', $req['caller'] );
		$this->assertSame( 'bad_signature', $this->refused( $this->envelope( null )->verify( $b, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', $this->sign( $b ), self::NOW ) ) );
		$args['keys'][0]['caller'] = 'staging';
		$b = $this->body( array( 'op' => 'site.link', 'args' => $args ) );
		$this->assertSame( 'unknown_key', $this->refused( $this->envelope( null )->verify( $b, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', $this->sign( $b, $care ), self::NOW ) ) );
	}

	public function test_a_held_key_relinks_only_when_it_brings_itself_unchanged(): void {
		$this->keys['key_01JDX7K2M4N6P8Q0R2S4T6V8WZ'] = $this->key( 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', 'care', array( 'site.link', 'site.get' ) );
		$same = array( 'code' => '7K2M-4N6P', 'for' => 'care', 'keys' => array( $this->keys['key_01JDX7K2M4N6P8Q0R2S4T6V8WZ'] ) );
		$b    = $this->body( array( 'op' => 'site.link', 'args' => $same ) );
		$this->assertTrue( $this->verify( $b, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ' )[0] );
		$swapped                     = $same;
		$swapped['keys'][0]['public'] = $this->pair()['public'];
		$b = $this->body( array( 'op' => 'site.link', 'args' => $swapped ) );
		$this->assertSame( 'bad_signature', $this->refused( $this->verify( $b, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ' ) ) );
	}
}
