<?php
/**
 * The stream's fallback route, POST /wp-json/managedword/v1/stream: the same answer as stream.php, for a host that
 * refuses direct requests to plugin files. It pays WordPress's full start once per request, which stream.php avoids.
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

	/** Answers outside the REST server's JSON: the stream is raw bytes, so it writes them and ends the request. */
	public static function handle( \WP_REST_Request $request ): void {
		Stream::http()->serve( (string) $request->get_body(), (string) $request->get_header( 'x_mw_token' ) );
		exit;
	}
}
