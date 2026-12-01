<?php
/**
 * A signed request (roles/live/request): the checks, in order, before any operation runs. It reaches WordPress only
 * through what it's given, so each refusal can be tested on its own.
 *
 * Each caller (care, Staging, Backups, hosting) signs the raw body with its own Ed25519 key, named in X-MW-Key. The
 * plugin holds only public keys, so a copy of the site's database can check a request but never make one. Each key
 * is allowed only its own operations. The first request, site.link, is proven by the one-time code the owner entered,
 * and signed by the key it brings. Refusals say which check failed and never echo the body back.
 */

namespace ManagedWord\Plugin\Request;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Ops;

final class Envelope {

	/** How far a request's time may be from ours, either way. */
	const WINDOW = 120;

	/** The largest body accepted. */
	const MAX_BODY = 1048576;

	/**
	 * @param \Closure $key      fn( string $key_id ): ?array, the stored key {key, caller, public, ops}, or null.
	 * @param ?string  $site     The site's ID this plugin is linked to, or null before it's linked.
	 * @param \Closure $remember fn( string $nonce, int $now ): bool, false when the nonce was seen before.
	 * @param \Closure $moved    fn( string $op ): bool, true when a moved site refuses the operation.
	 */
	public function __construct(
		private \Closure $key,
		private ?string $site,
		private Ops $ops,
		private Contracts $contracts,
		private \Closure $remember,
		private \Closure $moved
	) {}

	/**
	 * @return array{0: bool, 1: array<string,mixed>} [ true, the request with its caller ] or [ false, the refusal ].
	 */
	public function verify( string $body, string $key_id, string $signature, int $now ): array {
		if ( strlen( $body ) > self::MAX_BODY ) {
			return self::no( 'too_large', 'The request is larger than ' . self::MAX_BODY . ' bytes.' );
		}
		// Contracts are checked against the body decoded as objects, so an empty {} stays an object; the handlers get arrays.
		$obj = json_decode( $body );
		$req = json_decode( $body, true );
		if ( ! is_object( $obj ) || ! is_array( $req ) ) {
			return self::no( 'malformed', 'The request is not a JSON object.' );
		}
		$op = is_string( $req['op'] ?? null ) ? $req['op'] : '';
		if ( ! $this->ops->has( $op ) ) {
			return self::no( 'unknown_op', 'This plugin has no operation named ' . preg_replace( '/[^a-z0-9._-]/', '', strtolower( $op ) ) . '.' );
		}
		if ( ! $this->contracts->check( 'roles/live/request', $obj )['ok'] ) {
			return self::no( 'malformed', 'The request needs op, args, at and nonce, as roles/live/request says.' );
		}
		$key = 'site.link' === $op ? self::linking_key( $req, $key_id ) : ( $this->key )( $key_id );
		if ( null === $key ) {
			return self::no( 'unknown_key', 'No key named in X-MW-Key is held here.' );
		}
		$public = base64_decode( (string) $key['public'], true );
		$sig    = base64_decode( $signature, true );
		if ( false === $public || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public )
			|| false === $sig || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig )
			|| ! sodium_crypto_sign_verify_detached( $sig, $body, $public ) ) {
			return self::no( 'bad_signature', "The request isn't signed by the key it names." );
		}
		if ( ! in_array( $op, (array) $key['ops'], true ) || ! $this->ops->allows( $op, (string) $key['caller'] ) ) {
			return self::no( 'not_allowed', "That key isn't allowed {$op}." );
		}
		if ( null === $this->site ) {
			if ( 'site.link' !== $op ) {
				return self::no( 'not_linked', 'This site is not linked yet, so it answers only site.link.' );
			}
		} elseif ( ( $req['site'] ?? null ) !== $this->site ) {
			return self::no( 'wrong_site', 'The request is for another site.' );
		}
		if ( abs( $now - (int) $req['at'] ) > self::WINDOW ) {
			return self::no( 'stale', 'The request is more than ' . self::WINDOW . " seconds from this site's clock." );
		}
		if ( ! ( $this->remember )( (string) $req['nonce'], $now ) ) {
			return self::no( 'replayed', 'This request has already been used.' );
		}
		if ( ( $this->moved )( $op ) ) {
			return self::no( 'moved', 'This site has moved to its new host, and takes no more of these requests.' );
		}
		$args = $req['args'] ?? array();
		$fit  = $this->contracts->check( "roles/live/{$op}.request", $obj->args ?? new \stdClass() );
		if ( ! $fit['ok'] ) {
			return self::no( 'malformed', "The arguments don't meet roles/live/{$op}.request: " . substr( $fit['errors'], 0, 500 ) );
		}
		$req['args']   = $args;
		$req['caller'] = (string) $key['caller'];
		$req['key']    = (string) $key['key'];
		return array( true, $req );
	}

	/** The key a site.link brings: the linking caller's own, which signs the request. */
	private static function linking_key( array $req, string $key_id ): ?array {
		foreach ( (array) ( $req['args']['keys'] ?? array() ) as $k ) {
			if ( is_array( $k ) && ( $k['key'] ?? null ) === $key_id && in_array( $k['caller'] ?? '', array( 'care', 'hosting' ), true ) ) {
				return $k;
			}
		}
		return null;
	}

	/** Which refusals pass with time: a clock out of step, or a request seen before (a retry may send a fresh one). */
	public static function passes( string $refused ): bool {
		return in_array( $refused, array( 'stale', 'replayed', 'busy' ), true );
	}

	/** @return array{0: false, 1: array{refused: string, why: string}} */
	private static function no( string $refused, string $why ): array {
		return array( false, array( 'refused' => $refused, 'why' => $why ) );
	}
}
