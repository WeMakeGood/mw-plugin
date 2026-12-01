<?php
/**
 * The update's checks: GETs, each a fresh request with the update's pass (Loopback), each with an argument no cache
 * has seen (mw-check) and cookies page caches serve no cached page for, to the site's home page (home),
 * wp-login.php (login), the admin as an administrator (admin: wp-admin/profile.php, which loads every plugin's admin
 * and runs admin_init, without the dashboard's own writes: its quick draft makes a post and a user setting on every
 * visit), and each extra path the update names (by its path, from the site's home). A check passes when it answers 200 (login:
 * or a redirect; home: or a redirect on the site's own host, followed once, that answers 200) and its answer holds no PHP
 * fatal error and no WordPress critical-error page. Each check's status is kept (0: no answer); the first that fails is
 * named, with why. Nothing is read from the site's logs or PHP's last error (they carry paths).
 */

namespace ManagedWord\Plugin\Update;

final class Checks {

	const TIMEOUT = 60;

	/**
	 * Runs every check (all of them, even after one fails, so the record shows each).
	 *
	 * @param string[] $extra Paths from the site's home.
	 * @return array{checks: array<string,int>, failed: ?array{check: string, status: int, why: string}}
	 */
	public static function run( string $pass, ?array $admin, array $extra, ?\Closure $before = null ): array {
		$list = array(
			'home'  => array( home_url( '/' ), false, false ),
			'login' => array( site_url( 'wp-login.php', 'login' ), true, false ),
			'admin' => array( admin_url( 'profile.php' ), false, true ),
		);
		foreach ( $extra as $path ) {
			$list[ (string) $path ] = array( home_url( (string) $path ), false, false );
		}
		$out    = array();
		$failed = null;
		foreach ( $list as $name => [ $url, $redirect_ok, $as_admin ] ) {
			$cookie = self::NO_CACHE . ( $as_admin && null !== $admin ? '; ' . $admin[2] : '' );
			$get    = static function ( string $url ) use ( $before, $pass, $cookie ): array {
				if ( null !== $before ) {
					$before( self::TIMEOUT );
				}
				return Loopback::send( 'GET', self::bust( $url ), $pass, array( 'Cookie' => $cookie ), null, self::TIMEOUT );
			};
			[ $status, $body, $none, $location ] = $get( $url );
			$why = null;
			if ( 'home' === $name && $status >= 300 && $status < 400 ) {
				// A home page that sends visitors on (a language, say) is followed once, on the site's own host only.
				$next = self::follow( self::unbust( $location ), home_url( '/' ) );
				if ( null === $next ) {
					$why = "It answered {$status}, sending visitors to another host.";
				} else {
					[ $status, $body, $none ] = $get( $next );
					$why = null === ( $w = self::why( $status, $body, $none, false ) ) ? null : 'It redirected on the site\'s own host, and there: ' . lcfirst( $w );
				}
			} else {
				$why = self::why( $status, $body, $none, $redirect_ok );
			}
			$out[ $name ] = $status;
			if ( null !== $why && null === $failed ) {
				$failed = array( 'check' => $name, 'status' => $status, 'why' => $why );
			}
		}
		return array( 'checks' => $out, 'failed' => $failed );
	}

	/** Cookies a page cache serves no cached page for (WordPress's own page caches skip a commenter's). */
	const NO_CACHE = 'wordpress_no_cache=1; comment_author_mwcheck=1';

	/** A check's address with an argument no cache has seen. */
	public static function bust( string $url ): string {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . 'mw-check=' . bin2hex( random_bytes( 8 ) );
	}

	/** A redirect's address without the argument the check added. */
	private static function unbust( string $url ): string {
		return rtrim( (string) preg_replace( '/([?&])mw-check=[0-9a-f]{16}(&|$)/', '$1', $url ), '?&' );
	}

	/**
	 * Where a redirect from the home page goes, as an address to check, when it's on the site's own host (and port; by
	 * either scheme, the site's own kept); null when it's another host, or no address.
	 */
	public static function follow( string $location, string $home ): ?string {
		$h = parse_url( $home );
		if ( '' === trim( $location ) || ! is_array( $h ) || empty( $h['host'] ) ) {
			return null;
		}
		if ( str_starts_with( $location, '//' ) ) {
			return null; // another host, by its scheme-relative form
		}
		$l = parse_url( $location );
		if ( ! is_array( $l ) ) {
			return null;
		}
		$origin = $h['scheme'] . '://' . $h['host'] . ( isset( $h['port'] ) ? ':' . $h['port'] : '' );
		if ( isset( $l['host'] ) ) {
			if ( strtolower( $l['host'] ) !== strtolower( $h['host'] ) || ( $l['port'] ?? null ) !== ( $h['port'] ?? null ) ) {
				return null;
			}
			return $origin . ( $l['path'] ?? '/' ) . ( isset( $l['query'] ) ? '?' . $l['query'] : '' );
		}
		if ( str_starts_with( $location, '/' ) ) {
			return $origin . $location;
		}
		return rtrim( $home, '/' ) . '/' . $location;
	}

	/** Why an answer fails its check, or null when it passes. */
	public static function why( int $status, string $body, string $none, bool $redirect_ok ): ?string {
		if ( 0 === $status ) {
			return "It gave {$none}.";
		}
		$fatal = Loopback::fatal( $body );
		if ( 200 === $status && ! $fatal ) {
			return null;
		}
		if ( $redirect_ok && $status >= 300 && $status < 400 && ! $fatal ) {
			return null;
		}
		return "It answered {$status}" . ( $fatal ? ", with PHP's fatal error or WordPress's critical-error page in it." : '.' );
	}
}
