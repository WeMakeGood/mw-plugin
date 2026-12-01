<?php
/**
 * files.json: the site's files in its three roots (Layout), so a caller can choose what to stream by comparing each
 * entry's size and modification time with its own copy. One entry per file, and per empty folder (a path ending in /:
 * some plugins expect theirs to exist), by root (wordpress, content, uploads) then path:
 *   [ root, path from it, size, modification time, "0644" ]
 * A path that isn't valid UTF-8 (a file name in another encoding) is carried as {"base64": the path's bytes}.
 *
 * What's left out is the caller's to say, as glob patterns on a root (leave_out_files). The plugin itself leaves out
 * only its own private folder, symbolic links (a link can point anywhere on the server) and a root inside another
 * (walked as itself). A file or folder it can't read is left out too and counted as unreadable; a folder with
 * something unreadable in it is never listed as empty.
 *
 * A pattern is "root:glob" (the root may be *, every root). The glob is matched against the whole path from the root:
 * * is any run of characters within one folder or file name, ** any run across folders (**\/ also matches no folder),
 * ? one character; anything else is itself. So *.log is a .log file at the root's top level only, and **\/*.log one
 * anywhere. Only a pattern ending in / leaves out a folder (and everything in it); any other leaves out files only.
 * At most 8 wildcard characters per pattern, so no pattern can backtrack without end; a match that still fails (PCRE's
 * limits) fails the pull rather than letting a file through or keeping one out unasked.
 */

namespace ManagedWord\Plugin\Pull;

final class FileList {

	/** The private folder's names (PrivateDir), left out at the content root's top level: an earlier choice included. */
	const PRIVATE_RE = '#^mw-private(-[0-9a-f]+)?$#';

	const MAX_WILDCARDS = 8;

	/**
	 * @param array<string, array{path: string, skip: string[]}> $walk Layout::plan()['walk']
	 * @param string[] $leave_out "root:glob" patterns from the caller.
	 * @param string[] $private   Folders never listed (absolute): the private folder, wherever it is.
	 * @return array{0: array<int, array>, 1: array<string,int>, 2: int, 3: string[]}
	 *         The entries, how many were left out by reason, the files' total size, and the patterns that matched nothing.
	 */
	public static function walk( array $walk, array $leave_out = array(), array $private = array(), ?\Closure $tick = null ): array {
		$patterns = array();
		foreach ( array_values( $leave_out ) as $n => $spec ) {
			$p = Layout::parse( (string) $spec, true );
			if ( null === $p || substr_count( $p[1], '*' ) + substr_count( $p[1], '?' ) > self::MAX_WILDCARDS ) {
				throw new \InvalidArgumentException( 'Not a leave_out_files pattern: ' . $spec );
			}
			$patterns[ $n ] = array( 'root' => $p[0], 'regex' => self::regex( $p[1] ), 'folder' => str_ends_with( $p[1], '/' ) );
		}
		$matched = array();
		$private = array_values( array_filter( array_map( static fn( $p ) => realpath( $p ) ?: null, $private ) ) );
		$skipped = array();
		$bytes   = 0;
		$out     = array();
		foreach ( $walk as $role => $w ) {
			$mine = array_filter( $patterns, static fn( $p ) => '*' === $p['root'] || $role === $p['root'] );
			[ $entries, $size ] = self::root( $role, $w['path'], $w['skip'], $mine, $private, $skipped, $matched, $tick );
			$bytes += $size;
			foreach ( $entries as $e ) {
				$out[] = $e;
			}
		}
		$unmatched = array();
		foreach ( array_values( $leave_out ) as $n => $spec ) {
			if ( ! isset( $matched[ $n ] ) ) {
				$unmatched[] = (string) $spec;
			}
		}
		return array( $out, $skipped, $bytes, $unmatched );
	}

	/** One root's entries, sorted by path, and the files' total size. */
	private static function root( string $role, string $root, array $skip, array $patterns, array $private, array &$skipped, array &$matched, ?\Closure $tick ): array {
		$tainted = array(); // folders with something unreadable in them: never listed as empty
		$seen    = 0;
		$filter  = static function ( \SplFileInfo $f ) use ( $role, $root, $skip, $patterns, $private, &$skipped, &$matched, &$tainted, &$seen, $tick ): bool {
			if ( null !== $tick && 0 === ++$seen % 1000 ) {
				$tick();
			}
			$rel = substr( $f->getPathname(), strlen( $root ) + 1 );
			if ( $f->isLink() ) {
				$why = 'link';
			} elseif ( $f->isDir() && in_array( $f->getRealPath(), $skip, true ) ) {
				return false; // another root, walked as itself
			} elseif ( $f->isDir() && ( in_array( $f->getRealPath(), $private, true ) || ( 'content' === $role && ! str_contains( $rel, '/' ) && preg_match( self::PRIVATE_RE, $rel ) ) ) ) {
				$why = 'private';
			} elseif ( null !== ( $n = self::match( $patterns, $rel, $f->isDir() ) ) ) {
				$matched[ $n ] = true;
				$why           = 'leave_out_files';
			} elseif ( ! $f->isReadable() || ( $f->isDir() && ! $f->isExecutable() ) ) {
				$why                       = 'unreadable';
				$tainted[ dirname( $rel ) ] = true;
			} else {
				return true;
			}
			$skipped[ $why ] = ( $skipped[ $why ] ?? 0 ) + 1;
			return false;
		};
		$it      = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), $filter ),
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
				$entries[ $rel ] = array( $role, self::path( $rel ), $size, (int) $f->getMTime(), self::mode( $f->getPerms() ) );
				$bytes          += $size;
			}
			unset( $dirs[ dirname( $rel ) ] ); // a folder with anything in it isn't empty
		}
		foreach ( $dirs as $rel => [ $mtime, $perms ] ) {
			if ( isset( $tainted[ $rel ] ) ) {
				$skipped['unreadable'] = ( $skipped['unreadable'] ?? 0 ) + 1; // not empty: what's in it couldn't be read
				continue;
			}
			$entries[ "{$rel}/" ] = array( $role, self::path( "{$rel}/" ), 0, $mtime, self::mode( $perms ) );
		}
		ksort( $entries, SORT_STRING );
		return array( array_values( $entries ), $bytes );
	}

	/**
	 * The index of the first pattern that leaves this path out, or null. A folder is matched (as its path and /) only
	 * by patterns ending in /, a file only by the others. A match PCRE can't finish fails the pull.
	 *
	 * @param array<int, array{regex: string, folder: bool}> $patterns
	 */
	public static function match( array $patterns, string $rel, bool $dir ): ?int {
		foreach ( $patterns as $n => $p ) {
			if ( $p['folder'] !== $dir ) {
				continue;
			}
			$m = @preg_match( $p['regex'], $dir ? "{$rel}/" : $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $m || PREG_NO_ERROR !== preg_last_error() ) {
				throw new \RuntimeException( 'A leave_out_files pattern could not be matched against a path (' . preg_last_error_msg() . ').' );
			}
			if ( 1 === $m ) {
				return $n;
			}
		}
		return null;
	}

	/** A glob as an anchored regex. */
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
		return '#^' . $re . '$#sD';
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
}
