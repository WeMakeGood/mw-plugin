<?php
/**
 * Where pulls are written: a folder above the web root where the host allows it, otherwise an unguessable folder in
 * wp-content with a deny rule. The choice is made once and kept in the option mw_private_dir ("outside", or the
 * wp-content folder's name), so the web, cron and the CLI all use the same folder, and stream.php (SHORTINIT) can find
 * it with get_option alone. The option never travels in a pull (Export::OWN_OPTIONS).
 *
 * "Above the web root" is checked, not assumed: the parent of WordPress's folder is the web root itself when
 * WordPress sits in a subfolder of it. Outside is chosen only from a web request, where the document root is known,
 * and only when the parent is writable and not inside it.
 */

namespace ManagedWord\Plugin\Pull;

final class PrivateDir {

	const OPTION = 'mw_private_dir';

	/** The folder, made if it isn't there yet ($make), or '' when it has never been chosen and $make is false. */
	public static function path( bool $make = true ): string {
		$choice = get_option( self::OPTION );
		if ( ! is_string( $choice ) || '' === $choice ) {
			if ( ! $make ) {
				return '';
			}
			$choice = self::choose( ABSPATH );
			if ( ! add_option( self::OPTION, $choice, '', false ) ) {
				$choice = (string) get_option( self::OPTION ); // another request chose first
			}
		}
		$dir = self::at( (string) $choice, ABSPATH, self::content_dir() );
		if ( $make ) {
			self::make( $dir );
		}
		return $dir;
	}

	/** A new choice of folder, as path() makes it the first time ($abspath: WordPress's folder). */
	public static function choose( string $abspath ): string {
		return self::outside_allowed( dirname( rtrim( $abspath, '/' ) ), $_SERVER['DOCUMENT_ROOT'] ?? null, PHP_SAPI ) // phpcs:ignore WordPress.Security
			? 'outside' : 'mw-private-' . bin2hex( random_bytes( 16 ) );
	}

	/** The folder made if it isn't there, with its deny rule. */
	public static function make( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0700, true );
		}
		foreach ( array( 'index.php' => "<?php // Silence.\n", '.htaccess' => "Require all denied\nDeny from all\n" ) as $f => $c ) {
			is_file( "{$dir}/{$f}" ) || file_put_contents( "{$dir}/{$f}", $c );
		}
	}

	/** The folder a choice names: beside WordPress's folder ("outside"), or in the content folder under its name. */
	public static function at( string $choice, string $abspath, string $content ): string {
		return 'outside' === $choice ? dirname( rtrim( $abspath, '/' ) ) . '/mw-private' : rtrim( $content, '/' ) . '/' . basename( $choice );
	}

	/** Whether a folder beside WordPress's is outside the web root, writable, and asked from the web. */
	public static function outside_allowed( string $parent, ?string $docroot, string $sapi ): bool {
		if ( 'cli' === $sapi || ! is_string( $docroot ) || '' === $docroot || ! is_writable( $parent ) ) {
			return false;
		}
		$p = realpath( $parent );
		$d = realpath( $docroot );
		return false !== $p && false !== $d && $p !== $d && ! str_starts_with( $p . '/', rtrim( $d, '/' ) . '/' );
	}

	private static function content_dir(): string {
		return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : rtrim( ABSPATH, '/' ) . '/wp-content';
	}

	public static function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() && ! $f->isLink() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
		}
		rmdir( $dir );
	}
}
