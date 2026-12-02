<?php
/**
 * After a restore, whether the site answers: its home page and wp-login.php, each a fresh request through the restore's
 * maintenance with its pass, judged as an update's checks are (Update\Checks: 200, or a redirect where allowed, with no
 * PHP fatal error and no critical-error page). Always run, whatever the restore repaired: they gate nothing (there's no
 * going back from a restore), and say whether the backup itself gives a working site (outcome checks_failed when it
 * doesn't). The update's administrator check isn't run: it needs WordPress's sessions, which may not load here.
 *
 * Where restore.php or the signed route answers a web request, the checks go to that very server (its address and
 * port, by the scheme the request came in by), with the site's own host named, so they reach the site however it's
 * fronted; the X-Forwarded-Proto the request came with is sent on too. From the command line (WP-CLI, the tests),
 * they go as an update's do (Update\Loopback, which mw_update_loopback may send elsewhere). Requests go through the
 * Requests library WordPress ships, never its HTTP API.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Update\Checks as UpdateChecks;
use ManagedWord\Plugin\Update\Loopback;
use ManagedWord\Plugin\Update\Maintenance;

final class Checks {

	const TIMEOUT = 60;

	/**
	 * @param \Closure $before fn( int $timeout ): void, before each request (the lease kept that long).
	 * @return array{checks: array<string, int>, failed: ?array{check: string, status: int, why: string}}
	 */
	public static function run( Env $env, string $pass, \Closure $before ): array {
		$home   = $env->home() . '/';
		$list   = array( 'home' => array( $home, false ), 'login' => array( $env->siteurl() . '/wp-login.php', true ) );
		$out    = array();
		$failed = null;
		foreach ( $list as $name => [ $url, $redirect_ok ] ) {
			$get = static function ( string $url ) use ( $before, $pass ): array {
				$before( self::TIMEOUT );
				return self::send( UpdateChecks::bust( $url ), $pass );
			};
			[ $status, $body, $none, $location ] = $get( $url );
			if ( 'home' === $name && $status >= 300 && $status < 400 ) {
				$next = UpdateChecks::follow( UpdateChecks::unbust( $location ), $home );
				if ( null === $next ) {
					$why = "It answered {$status}, sending visitors to another host.";
				} else {
					[ $status, $body, $none ] = $get( $next );
					$why = null === ( $w = UpdateChecks::why( $status, $body, $none, false ) ) ? null : 'It redirected on the site\'s own host, and there: ' . lcfirst( $w );
				}
			} else {
				$why = UpdateChecks::why( $status, $body, $none, $redirect_ok );
			}
			$out[ $name ] = $status;
			if ( null !== $why && null === $failed ) {
				$failed = array( 'check' => $name, 'status' => $status, 'why' => $why );
			}
		}
		return array( 'checks' => $out, 'failed' => $failed );
	}

	/** @return array{0: int, 1: string, 2: string, 3: string} As Loopback::send answers. */
	private static function send( string $url, string $pass ): array {
		$headers = array( 'Cookie' => UpdateChecks::NO_CACHE );
		if ( 'cli' === PHP_SAPI || empty( $_SERVER['SERVER_PORT'] ) ) {
			if ( function_exists( 'apply_filters' ) ) {
				return Loopback::send( 'GET', $url, $pass, $headers, null, self::TIMEOUT );
			}
		} else {
			$u     = parse_url( $url );
			$https = ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ); // phpcs:ignore WordPress.Security
			$addr  = (string) ( $_SERVER['SERVER_ADDR'] ?? '127.0.0.1' ); // phpcs:ignore WordPress.Security
			$addr  = str_contains( $addr, ':' ) ? "[{$addr}]" : $addr;
			$headers['Host'] = (string) ( $u['host'] ?? '' ) . ( isset( $u['port'] ) ? ':' . $u['port'] : '' );
			if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) { // phpcs:ignore WordPress.Security
				$headers['X-Forwarded-Proto'] = (string) $_SERVER['HTTP_X_FORWARDED_PROTO']; // phpcs:ignore WordPress.Security
			}
			$url = ( $https ? 'https' : 'http' ) . "://{$addr}:" . (int) $_SERVER['SERVER_PORT'] . ( $u['path'] ?? '/' ) . ( isset( $u['query'] ) ? '?' . $u['query'] : '' ); // phpcs:ignore WordPress.Security
		}
		if ( ! class_exists( '\\WpOrg\\Requests\\Requests' ) ) {
			$autoload = ABSPATH . 'wp-includes/Requests/src/Autoload.php';
			try {
				if ( ! is_file( $autoload ) ) {
					return array( 0, '', 'no answer (WordPress\'s Requests library is missing)', '' );
				}
				require_once $autoload;
				\WpOrg\Requests\Autoload::register();
			} catch ( \Throwable $e ) {
				return array( 0, '', 'no answer (WordPress\'s Requests library is broken)', '' );
			}
		}
		try {
			$r = \WpOrg\Requests\Requests::request(
				$url,
				array( Maintenance::HEADER => $pass, 'Cache-Control' => 'no-cache' ) + $headers,
				array(),
				\WpOrg\Requests\Requests::GET,
				array(
					'timeout'          => self::TIMEOUT,
					'connect_timeout'  => 10,
					'follow_redirects' => false,
					'verify'           => false, // the site's own server, by its address: as WordPress's own loopbacks
					'verifyname'       => false,
					'max_bytes'        => Loopback::LIMIT,
					'useragent'        => 'Managed Word restore',
					'hooks'            => new \WpOrg\Requests\Hooks(),
				)
			);
		} catch ( \Throwable $e ) {
			$type = $e instanceof \WpOrg\Requests\Exception ? (string) $e->getType() : 'failed';
			return array( 0, '', 'no answer (' . preg_replace( '/[^a-z0-9_]/', '', strtolower( $type ) ) . ')', '' );
		}
		return array( (int) $r->status_code, (string) $r->body, '', (string) ( $r->headers['location'] ?? '' ) );
	}
}
