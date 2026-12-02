<?php
/**
 * The update's own requests to the site, each a fresh request (so it runs the code now on disk), carrying the update's
 * pass through maintenance. They go to the site's own addresses (home_url, site_url, admin_url), as WordPress's own
 * loopbacks do (cron, its core database upgrade), never following a redirect, through the Requests library directly
 * rather than WordPress's HTTP API, so no plugin's hook sees the pass or the cookie they carry. The filter
 * mw_update_loopback may send them elsewhere where the site can't reach its own address from inside (a container, a
 * test): it gets and returns { url, headers }, the headers only those it adds (a Host), never the request's own.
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
		// Only the address goes through the filter (and any headers it adds, a Host for instance): never the pass or a cookie.
		$to = (array) apply_filters( 'mw_update_loopback', array( 'url' => $url, 'headers' => array() ) );
		if ( ! class_exists( '\\WpOrg\\Requests\\Requests' ) ) {
			require_once ABSPATH . WPINC . '/Requests/src/Autoload.php';
			\WpOrg\Requests\Autoload::register();
		}
		$verify = apply_filters( 'https_local_ssl_verify', false ); // as WordPress's own loopbacks
		try {
			// The Requests library itself, with hooks of its own: WordPress's HTTP API (and every plugin hooked to it,
			// that might log a request's headers) never sees the update's pass or its administrator's cookie.
			$r = \WpOrg\Requests\Requests::request(
				(string) $to['url'],
				array( Maintenance::HEADER => $pass, 'Cache-Control' => 'no-cache' ) + $headers + (array) ( $to['headers'] ?? array() ),
				null === $body ? array() : $body,
				'POST' === $method ? \WpOrg\Requests\Requests::POST : \WpOrg\Requests\Requests::GET,
				array(
					'timeout'          => $timeout,
					'connect_timeout'  => min( 10, $timeout ),
					'follow_redirects' => false,
					'verify'           => $verify ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : false,
					'verifyname'       => (bool) $verify,
					'max_bytes'        => self::LIMIT,
					'useragent'        => 'Managed Word update',
					'hooks'            => new \WpOrg\Requests\Hooks(),
				)
			);
		} catch ( \Throwable $e ) {
			$type = $e instanceof \WpOrg\Requests\Exception ? (string) $e->getType() : 'failed';
			return array( 0, '', 'no answer (' . preg_replace( '/[^a-z0-9_]/', '', strtolower( $type ) ) . ')', '' );
		}
		return array( (int) $r->status_code, (string) $r->body, '', (string) ( $r->headers['location'] ?? '' ) );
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
