<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Link;

/** Signed requests through the plugin's route, as a caller sends them. */
trait Signing {

	protected static string $site = 'site_01JDX4A9R2T6Y8B3N5C7D1E0FG';

	/** @var array<string, array{key: string, secret: string, public: string}> caller => key */
	protected array $callers = array();

	protected function pair(): array {
		$kp = sodium_crypto_sign_keypair();
		return array( 'secret' => sodium_crypto_sign_secretkey( $kp ), 'public' => base64_encode( sodium_crypto_sign_publickey( $kp ) ) );
	}

	protected function send( string $op, array $args, string $key, string $secret, ?string $site = null, ?int $at = null, ?string $nonce = null, ?string $by = null ): \WP_REST_Response {
		$body = (string) wp_json_encode( array_filter( array( 'site' => $site ?? self::$site, 'op' => $op, 'args' => (object) $args, 'at' => $at ?? time(), 'nonce' => $nonce ?? bin2hex( random_bytes( 16 ) ), 'by' => $by ), static fn( $v ) => null !== $v ) );
		$req  = new \WP_REST_Request( 'POST', '/managedword/v1/request' );
		$req->set_body( $body );
		$req->set_header( 'x-mw-key', $key );
		$req->set_header( 'x-mw-signature', base64_encode( sodium_crypto_sign_detached( $body, $secret ) ) );
		return rest_do_request( $req );
	}

	/** Links the site for care, with keys for care and the pull's three callers. */
	protected function link(): void {
		$ids  = array( 'care' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', 'staging' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', 'backups' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV', 'hosting' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WT' );
		$ops  = array( 'care' => array( 'site.link', 'key.create', 'key.delete', 'site.get', 'history.list' ), 'staging' => array( 'site.get', 'pull.create', 'pull.get', 'pull.delete', 'drift.get', 'reservation.create', 'release.create', 'release.get', 'release.apply', 'update.apply', 'release.update' ), 'backups' => array( 'pull.create', 'pull.get', 'pull.delete', 'restore.create' ), 'hosting' => array( 'site.link', 'pull.create', 'pull.get', 'pull.delete' ) );
		$keys = array();
		foreach ( $ids as $caller => $id ) {
			$this->callers[ $caller ] = array( 'key' => $id ) + $this->pair();
			$keys[] = array( 'key' => $id, 'caller' => $caller, 'public' => $this->callers[ $caller ]['public'], 'ops' => $ops[ $caller ] );
		}
		$r = $this->send( 'site.link', array( 'code' => Link::new_code( time() ), 'for' => 'care', 'keys' => $keys ), $ids['care'], $this->callers['care']['secret'] );
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
	}

	/** Calls an operation as a caller; returns [status, data as arrays]. */
	protected function call( string $caller, string $op, array $args ): array {
		$r = $this->send( $op, $args, $this->callers[ $caller ]['key'], $this->callers[ $caller ]['secret'] );
		return array( $r->get_status(), json_decode( (string) wp_json_encode( $r->get_data() ), true ) );
	}
}
