<?php
/**
 * The update's own requests to the site, each a fresh request (so it runs the code now on disk), carrying the update's
 * pass through maintenance. They go to the site's own addresses (home_url, site_url, admin_url), as WordPress's own
 * loopbacks do (cron, its core database upgrade), never following a redirect. The filter mw_update_loopback may send
 * them elsewhere where the site can't reach its own address from inside (a container, a test): it gets and returns
 * { url, headers }.
 *
 * As an administrator: the update's migration and the admin check run as the site's first administrator, through a
 * session of WordPress's own (WP_Session_Tokens) made for the update and destroyed after it, which lasts at most
 * SESSION seconds: its auth cookie is sent on those requests only, never shown or kept.
 */

namespace ManagedWord\Plugin\Update;

final class Loopback {

	const SESSION = 1800;

	/** The most of an answer read. */
	const LIMIT = 4194304;

	/**
	 * One request. Returns [ status (0: no answer), body, why when there was no answer, its Location header ].
	 *
	 * @param array<string,string> $headers
	 * @return array{0: int, 1: string, 2: string, 3: string}
	 */
	public static function send( string $method, string $url, string $pass, array $headers = array(), ?array $body = null, int $timeout = 60 ): array {
		$to = (array) apply_filters( 'mw_update_loopback', array( 'url' => $url, 'headers' => array( Maintenance::HEADER => $pass, 'Cache-Control' => 'no-cache' ) + $headers ) );
		$r  = wp_remote_request( (string) $to['url'], array(
			'method'              => $method,
			'headers'             => (array) $to['headers'],
			'body'                => $body,
			'timeout'             => $timeout,
			'redirection'         => 0,
			'limit_response_size' => self::LIMIT,
			'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // as WordPress's own loopbacks
			'blocking'            => true,
		) );
		if ( is_wp_error( $r ) ) {
			return array( 0, '', 'no answer (' . preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $r->get_error_code() ) ) . ')', '' );
		}
		$location = wp_remote_retrieve_header( $r, 'location' );
		return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ), '', is_array( $location ) ? (string) end( $location ) : (string) $location );
	}

	/** What in an answer shows PHP failed: its fatal error printed, or WordPress's critical-error page. */
	const FATAL_RE = '#<b>(Fatal|Parse) error</b>|(^|\n)(PHP )?(Fatal|Parse) error: |There has been a critical error on (this|your) website#i';

	public static function fatal( string $body ): bool {
		return (bool) preg_match( self::FATAL_RE, $body );
	}

	/**
	 * A session as the site's first administrator: [ user ID, its token, the Cookie header for admin_url() ]; null when
	 * the site has no administrator.
	 *
	 * @return ?array{0: int, 1: string, 2: string}
	 */
	public static function admin(): ?array {
		$user = 0;
		if ( is_multisite() ) {
			foreach ( get_super_admins() as $login ) {
				$u = get_user_by( 'login', $login );
				if ( $u ) {
					$user = (int) $u->ID;
					break;
				}
			}
		} else {
			$ids  = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID' ) );
			$user = (int) ( $ids[0] ?? 0 );
		}
		if ( $user <= 0 ) {
			return null;
		}
		$until  = time() + self::SESSION;
		$token  = \WP_Session_Tokens::get_instance( $user )->create( $until );
		$secure = 'https' === wp_parse_url( admin_url(), PHP_URL_SCHEME );
		$name   = $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE;
		return array( $user, $token, $name . '=' . rawurlencode( wp_generate_auth_cookie( $user, $until, $secure ? 'secure_auth' : 'auth', $token ) ) );
	}

	/** The session made by admin() ended. */
	public static function end( ?array $admin ): void {
		if ( null !== $admin ) {
			\WP_Session_Tokens::get_instance( (int) $admin[0] )->destroy( (string) $admin[1] );
		}
	}
}
