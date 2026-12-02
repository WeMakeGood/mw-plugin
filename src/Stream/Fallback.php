<?php
/**
 * The stream's fallback route, POST /wp-json/managedword/v1/stream: the same answer as stream.php (a stream, or a
 * push: Push), for a host that refuses direct requests to plugin files; and a restore's push as restore.php takes it,
 * where WordPress runs. It pays WordPress's full start once per request, which stream.php avoids.
 * The token is the permission, as on stream.php; nobody signs in.
 */

namespace ManagedWord\Plugin\Stream;

final class Fallback {

	public static function routes(): void {
		register_rest_route( 'managedword/v1', '/stream', array(
			'methods'             => 'POST',
			'callback'            => array( self::class, 'handle' ),
			'permission_callback' => '__return_true',
		) );
	}

	/**
	 * Answers outside the REST server's JSON: the stream is raw bytes, so it writes them and ends the request. A
	 * restore's push (its first frame naming an rst_ ID) is taken as restore.php takes it (Restore\Endpoint::push).
	 */
	public static function handle( \WP_REST_Request $request ): void {
		$body  = (string) $request->get_body();
		$token = (string) $request->get_header( 'x_mw_token' );
		if ( Push::is_push( $body ) && preg_match( \ManagedWord\Plugin\Restore\Restores::ID_RE, (string) Push::head( $body )[0] ) ) {
			\ManagedWord\Plugin\Pull\Out::quietly( static function () use ( $body, $token ): void {
				$env = \ManagedWord\Plugin\Restore\Env::wordpress();
				try {
					\ManagedWord\Plugin\Restore\Endpoint::push( $env, $body, $token, Push::http() );
				} finally {
					$env->close();
				}
			} );
			exit;
		}
		( Push::is_push( $body ) ? Push::http() : Stream::http() )->serve( $body, $token );
		exit;
	}
}
