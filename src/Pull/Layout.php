<?php
/**
 * Where the site's files are: three named roots, walked separately and never merged outward.
 *   wordpress  WordPress's folder (ABSPATH)
 *   content    its content folder (WP_CONTENT_DIR)
 *   uploads    its uploads folder (the uploads basedir)
 * Each is resolved (realpath), so a root reached through a link (Trellis's current -> releases/5, uploads ->
 * ../../shared/uploads) is walked where it really is, and nothing beside it is. A root inside another (wp-content in
 * WordPress's folder, uploads in wp-content) is left out of the outer walk and walked as itself; two roles that
 * resolve to the same folder are walked once, as the first. A root that doesn't exist (no uploads yet) is missing.
 *
 * files.json's entries, the stream's parts and the paths a caller names (own, leave_out_files) are all given as a
 * root's name and a path relative to it, written "content:plugins/acme". The manifest says how the roots relate
 * (which is inside which, and where), never their absolute paths.
 */

namespace ManagedWord\Plugin\Pull;

final class Layout {

	const ROLES = array( 'wordpress', 'content', 'uploads' );

	/** @return array<string, ?string> Each role's real folder (no trailing /), or null when it doesn't exist. */
	public static function roots( string $abspath, string $content, string $uploads ): array {
		$out = array();
		foreach ( array( 'wordpress' => $abspath, 'content' => $content, 'uploads' => $uploads ) as $role => $dir ) {
			$real         = realpath( $dir );
			$out[ $role ] = false !== $real && is_dir( $real ) ? rtrim( $real, '/' ) : null;
		}
		return $out;
	}

	/** This site's roots. Needs WordPress fully loaded (wp_upload_dir). */
	public static function current(): array {
		$uploads = wp_upload_dir( null, false );
		return self::roots( ABSPATH, WP_CONTENT_DIR, (string) ( $uploads['basedir'] ?? WP_CONTENT_DIR . '/uploads' ) );
	}

	/**
	 * What to walk, and what the manifest says of each root.
	 *
	 * @param array<string, ?string> $roots roots()
	 * @return array{walk: array<string, array{path: string, skip: string[]}>, manifest: array<string, array<string,mixed>>}
	 */
	public static function plan( array $roots ): array {
		$walk     = array();
		$manifest = array();
		foreach ( self::ROLES as $role ) {
			$path = $roots[ $role ] ?? null;
			if ( null === $path ) {
				$manifest[ $role ] = array( 'missing' => true );
				continue;
			}
			$same = array_search( $path, array_column( $walk, 'path', 'role' ), true );
			if ( false !== $same ) {
				$manifest[ $role ] = array( 'same_as' => $same );
				continue;
			}
			$walk[ $role ]     = array( 'role' => $role, 'path' => $path, 'skip' => array() );
			$manifest[ $role ] = array();
		}
		foreach ( $walk as $inner => $w ) {
			$closest = null;
			foreach ( $walk as $outer => $o ) {
				if ( $outer !== $inner && str_starts_with( $w['path'] . '/', $o['path'] . '/' ) && ( null === $closest || strlen( $o['path'] ) > strlen( $walk[ $closest ]['path'] ) ) ) {
					$closest = $outer;
				}
			}
			if ( null !== $closest ) {
				$walk[ $closest ]['skip'][] = $w['path'];
				$manifest[ $inner ]         = array( 'within' => array( 'root' => $closest, 'path' => substr( $w['path'], strlen( $walk[ $closest ]['path'] ) + 1 ) . '/' ) );
			}
		}
		foreach ( $walk as $role => $w ) {
			unset( $walk[ $role ]['role'] );
		}
		return array( 'walk' => $walk, 'manifest' => $manifest );
	}

	/** "content:plugins/acme" as [ role, path ], or null when it isn't one. The role may be * (every root) where allowed. */
	public static function parse( string $spec, bool $any = false ): ?array {
		if ( ! preg_match( '#^(wordpress|content|uploads' . ( $any ? '|\*' : '' ) . '):(.+)$#s', $spec, $m ) || str_starts_with( $m[2], '/' ) ) {
			return null;
		}
		return array( $m[1], $m[2] );
	}

	/**
	 * A path's absolute form under a root, only when it really is there: within the root, through no link at any
	 * level (its real path is exactly the root's and the path joined). Null otherwise, or when it doesn't exist.
	 */
	public static function resolve( string $root, string $rel ): ?string {
		$rel = rtrim( $rel, '/' );
		if ( '' === $rel || str_starts_with( $rel, '/' ) || preg_match( '#(^|/)\.\.?(/|$)#', $rel ) ) {
			return null;
		}
		$abs  = $root . '/' . $rel;
		$real = realpath( $abs );
		return false !== $real && $real === $abs ? $abs : null;
	}
}
