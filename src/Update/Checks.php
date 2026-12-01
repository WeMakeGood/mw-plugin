<?php
/**
 * The update's checks: GETs, each a fresh request with the update's pass (Loopback), to the site's home page (home),
 * wp-login.php (login), the admin as an administrator (admin: wp-admin/profile.php, which loads every plugin's admin
 * and runs admin_init, without the dashboard's own writes: its quick draft makes a post and a user setting on every
 * visit), and each extra path the update names (by its path, from the site's home). A check passes when it answers 200 (login and admin: or a redirect) and its answer holds no PHP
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
			'admin' => array( admin_url( 'profile.php' ), true, true ),
		);
		foreach ( $extra as $path ) {
			$list[ (string) $path ] = array( home_url( (string) $path ), false, false );
		}
		$out    = array();
		$failed = null;
		foreach ( $list as $name => [ $url, $redirect_ok, $as_admin ] ) {
			if ( null !== $before ) {
				$before( self::TIMEOUT );
			}
			[ $status, $body, $none ] = Loopback::send( 'GET', $url, $pass, $as_admin && null !== $admin ? array( 'Cookie' => $admin[2] ) : array(), null, self::TIMEOUT );
			$out[ $name ] = $status;
			$why          = self::why( $status, $body, $none, $redirect_ok );
			if ( null !== $why && null === $failed ) {
				$failed = array( 'check' => $name, 'status' => $status, 'why' => $why );
			}
		}
		return array( 'checks' => $out, 'failed' => $failed );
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
