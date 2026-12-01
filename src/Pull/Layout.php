<?php
/**
 * Where the site's files are. WordPress's folder (ABSPATH), its content folder (WP_CONTENT_DIR) and its uploads
 * folder usually nest (wp-content/uploads inside WordPress's folder), but needn't: Bedrock puts WordPress in web/wp/
 * and content in web/app/. The pull's root is the deepest folder containing all three; files.json's paths, the
 * stream's entries and the own-code paths a caller names are relative to it, and the manifest says where each of the
 * three is under it.
 */

namespace ManagedWord\Plugin\Pull;

final class Layout {

	/** @return array{root: string, wordpress: string, content: string, uploads: string} root absolute without a trailing /; the rest relative to it, '' or ending in / */
	public static function of( string $abspath, string $content, string $uploads ): array {
		$dirs = array();
		foreach ( array( 'wordpress' => $abspath, 'content' => $content, 'uploads' => $uploads ) as $k => $d ) {
			$real       = realpath( $d );
			$dirs[ $k ] = rtrim( false === $real ? $d : $real, '/' );
		}
		$root = $dirs['wordpress'];
		foreach ( $dirs as $d ) {
			while ( '/' !== $root && $root !== $d && ! str_starts_with( $d . '/', $root . '/' ) ) {
				$root = dirname( $root );
			}
		}
		if ( '' === $root || '/' === $root || '.' === $root ) {
			throw new \RuntimeException( "WordPress's folder, its content folder and its uploads share no folder but the filesystem's root." );
		}
		$out = array( 'root' => $root );
		foreach ( $dirs as $k => $d ) {
			$out[ $k ] = $d === $root ? '' : substr( $d, strlen( $root ) + 1 ) . '/';
		}
		return $out;
	}

	/** This site's layout. Needs WordPress fully loaded (wp_upload_dir). */
	public static function current(): array {
		$uploads = wp_upload_dir( null, false );
		return self::of( ABSPATH, WP_CONTENT_DIR, (string) ( $uploads['basedir'] ?? WP_CONTENT_DIR . '/uploads' ) );
	}

	/** An absolute path under the root, from a relative one; null when it would leave the root. */
	public static function inside( string $root, string $rel ): ?string {
		if ( '' === $rel || str_starts_with( $rel, '/' ) || preg_match( '#(^|/)\.\.?(/|$)#', $rel ) ) {
			return null;
		}
		return $root . '/' . rtrim( $rel, '/' );
	}
}
