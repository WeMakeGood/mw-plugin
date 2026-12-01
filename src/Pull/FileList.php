<?php
/**
 * files.json: the site's files under the pull's root (Layout), so a caller can choose what to stream by comparing
 * each entry's size and modification time with its own copy. One entry per file, and per empty folder (a path ending
 * in /: some plugins expect theirs to exist), sorted by path:
 *   [ path, size, modification time, "code"|"uploads", "0644" ]
 * A path that isn't valid UTF-8 (a file name in another encoding) is carried as {"base64": the path's bytes}.
 *
 * What's left out is the caller's to say, as glob patterns (leave_out_files): a site's config, caches, logs or a
 * repository's history are only sometimes wanted. The plugin itself leaves out only its own private folder and
 * symbolic links (a link can point anywhere on the server). A file or folder it can't read is left out too, and
 * counted as unreadable, never listed as empty.
 *
 * Patterns are matched against the whole path from the root: * is any run of characters within one folder name,
 * ** any run across folders (**\/ also matches no folder at all), ? one character. A pattern ending in / names a
 * folder and everything in it; any other pattern names files or folders.
 */

namespace ManagedWord\Plugin\Pull;

final class FileList {

	/** The private folder's names (PrivateDir), left out wherever the plugin may have put one: an earlier choice included. */
	const PRIVATE_RE = '#^mw-private(-[0-9a-f]+)?$#';

	/**
	 * @param string[]  $leave_out  Glob patterns from the caller.
	 * @param string    $uploads    The uploads folder, relative to the root ('' or ending in /).
	 * @param string[]  $private    Folders never listed (absolute): the private folder, wherever it is.
	 * @param string[]  $parents    Folders the plugin may make a private folder in (the content folder, beside
	 *                              WordPress's): any folder in them named as one is left out.
	 * @return array{0: array<int, array>, 1: array<string,int>, 2: int} The entries, how many were left out by reason, and the files' total size.
	 */
	public static function walk( string $root, array $leave_out = array(), string $uploads = '', array $private = array(), array $parents = array(), ?\Closure $tick = null ): array {
		$root     = rtrim( $root, '/' );
		$patterns = array_map( array( self::class, 'regex' ), $leave_out );
		$real     = static fn( array $dirs ): array => array_values( array_filter( array_map( static fn( $p ) => realpath( $p ) ?: null, $dirs ) ) );
		$private  = $real( $private );
		$parents  = $real( $parents );
		$skipped  = array();
		$seen     = 0;
		$it       = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
				static function ( \SplFileInfo $f ) use ( $root, $patterns, $private, $parents, &$skipped, &$seen, $tick ): bool {
					if ( null !== $tick && 0 === ++$seen % 1000 ) {
						$tick();
					}
					$why = self::why( $f, substr( $f->getPathname(), strlen( $root ) + 1 ), $patterns, $private, $parents );
					if ( null !== $why ) {
						$skipped[ $why ] = ( $skipped[ $why ] ?? 0 ) + 1;
						return false;
					}
					return true;
				}
			),
			\RecursiveIteratorIterator::SELF_FIRST // folders too, so empty ones can be found
		);
		$entries = array();
		$dirs    = array();
		$bytes   = 0;
		foreach ( $it as $f ) {
			$rel = substr( $f->getPathname(), strlen( $root ) + 1 );
			if ( $f->isDir() ) {
				$dirs[ $rel ] = array( (int) $f->getMTime(), $f->getPerms() );
			} elseif ( $f->isFile() ) {
				$size            = (int) $f->getSize();
				$entries[ $rel ] = array( self::path( $rel ), $size, (int) $f->getMTime(), self::kind( $rel, $uploads ), self::mode( $f->getPerms() ) );
				$bytes          += $size;
			}
			unset( $dirs[ dirname( $rel ) ] ); // a folder with anything in it isn't empty
		}
		foreach ( $dirs as $rel => [ $mtime, $perms ] ) {
			$entries[ "{$rel}/" ] = array( self::path( "{$rel}/" ), 0, $mtime, self::kind( "{$rel}/", $uploads ), self::mode( $perms ) );
		}
		ksort( $entries, SORT_STRING );
		return array( array_values( $entries ), $skipped, $bytes );
	}

	/** Why an item is left out, or null. */
	private static function why( \SplFileInfo $f, string $rel, array $patterns, array $private, array $parents ): ?string {
		if ( $f->isLink() ) {
			return 'link';
		}
		$dir = $f->isDir();
		if ( $dir && ( in_array( $f->getRealPath(), $private, true ) || ( preg_match( self::PRIVATE_RE, $f->getFilename() ) && in_array( realpath( $f->getPath() ), $parents, true ) ) ) ) {
			return 'private';
		}
		if ( self::matches( $patterns, $rel, $dir ) ) {
			return 'leave_out_files';
		}
		if ( ! $f->isReadable() || ( $dir && ! $f->isExecutable() ) ) {
			return 'unreadable';
		}
		return null;
	}

	/** @param string[] $patterns Regexes (regex()). */
	public static function matches( array $patterns, string $rel, bool $dir ): bool {
		foreach ( $patterns as $re ) {
			if ( preg_match( $re, $dir ? "{$rel}/" : $rel ) || ( $dir && preg_match( $re, $rel ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** A glob pattern as an anchored regex. */
	public static function regex( string $glob ): string {
		$re = '';
		$n  = strlen( $glob );
		for ( $i = 0; $i < $n; $i++ ) {
			$c = $glob[ $i ];
			if ( '*' === $c && '*' === ( $glob[ $i + 1 ] ?? '' ) ) {
				if ( '/' === ( $glob[ $i + 2 ] ?? '' ) ) {
					$re .= '(?:.*/)?';
					$i  += 2;
				} else {
					$re .= '.*';
					++$i;
				}
			} elseif ( '*' === $c ) {
				$re .= '[^/]*';
			} elseif ( '?' === $c ) {
				$re .= '[^/]';
			} else {
				$re .= preg_quote( $c, '#' );
			}
		}
		return '#^' . $re . '$#s';
	}

	/** A path as files.json carries it: itself when it's UTF-8, else its bytes in base64. */
	public static function path( string $rel ) {
		return preg_match( '//u', $rel ) ? $rel : array( 'base64' => base64_encode( $rel ) );
	}

	/** A path from files.json, back as bytes; null when it isn't one. */
	public static function bytes( $path ): ?string {
		if ( is_string( $path ) && '' !== $path ) {
			return $path;
		}
		if ( is_array( $path ) && is_string( $path['base64'] ?? null ) ) {
			$b = base64_decode( $path['base64'], true );
			return false === $b || '' === $b ? null : $b;
		}
		return null;
	}

	public static function mode( int $perms ): string {
		return sprintf( '%04o', $perms & 0777 );
	}

	private static function kind( string $rel, string $uploads ): string {
		return '' !== $uploads && str_starts_with( $rel, $uploads ) ? 'uploads' : 'code';
	}
}
