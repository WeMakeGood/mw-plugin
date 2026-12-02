<?php
/**
 * The one route signed requests arrive on:
 *
 *   POST /wp-json/managedword/v1/request
 *   X-MW-Key: the caller's key ID
 *   X-MW-Signature: base64 Ed25519 signature of the raw body
 *
 * The signature is the permission: nobody signs in, and WordPress's cookie nonce doesn't apply.
 */

namespace ManagedWord\Plugin\Request;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\History\Journal;
use ManagedWord\Plugin\Keys;
use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Plugin;
use ManagedWord\Plugin\Refusal;

final class Router {

	public static function routes(): void {
		register_rest_route( 'managedword/v1', '/request', array(
			'methods'             => 'POST',
			'callback'            => array( self::class, 'handle' ),
			'permission_callback' => '__return_true',
		) );
	}

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		[ $ok, $out ] = self::envelope()->verify(
			(string) $request->get_body(),
			(string) $request->get_header( 'x_mw_key' ),
			(string) $request->get_header( 'x_mw_signature' ),
			time()
		);
		if ( ! $ok ) {
			$status = in_array( $out['refused'], array( 'unknown_op', 'malformed', 'too_large' ), true ) ? 400 : 403;
			return new \WP_REST_Response( $out + array( 'passes' => Envelope::passes( $out['refused'] ) ), $status );
		}
		Journal::through( isset( $out['by'] ) ? (string) $out['by'] : null ); // what it changes is Managed Word's, by the person sent
		try {
			$result = Plugin::ops()->run( $out['op'], (array) $out['args'], $out );
			return new \WP_REST_Response( array( 'op' => $out['op'], 'result' => (object) $result ), 200 );
		} catch ( Refusal $r ) {
			return new \WP_REST_Response( array( 'refused' => $r->refused, 'why' => $r->getMessage(), 'passes' => Envelope::passes( $r->refused ) ) + $r->more, 409 );
		} finally {
			Journal::done();
		}
	}

	public static function envelope(): Envelope {
		return new Envelope(
			\Closure::fromCallable( array( Keys::class, 'get' ) ),
			Link::site(),
			Plugin::ops(),
			Contracts::get(),
			\Closure::fromCallable( array( self::class, 'remember' ) ),
			static fn( string $op ): bool => Link::refuses( $op )
		);
	}

	/**
	 * Remembers a nonce for twice the window. add_option fails when the row exists, so two copies of one request
	 * arriving at once can't both pass.
	 */
	public static function remember( string $nonce, int $now ): bool {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
			$wpdb->esc_like( 'mw_nonce_' ) . '%',
			$now - 2 * Envelope::WINDOW
		) );
		return add_option( 'mw_nonce_' . $nonce, (string) $now, '', false );
	}
}
