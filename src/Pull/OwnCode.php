<?php
/**
 * The hash of a piece of the site's own code (a custom plugin or theme, a file): SHA-256 over "path\0sha256\n" for
 * each file and "path/\0\n" for each empty folder (one holding nothing at all), in path order, with a repository's history (.git), symbolic links and the plugin's private folder (its
 * pulls, and any folder named as one) left out. It changes when a file is added, removed or edited, and not when a file is only touched. A file it
 * can't read is counted as unreadable and left out of the hash, so the hash says what it covers.
 */

namespace ManagedWord\Plugin\Pull;

final class OwnCode {

	/**
	 * @param ?\Closure $tick    Called after each file, so a long hash can keep the pull's lease.
	 * @param string[]  $private Folders never hashed (absolute).
	 * @return array{hash: string, files: int, bytes: int, unreadable?: int}|array{unreadable: true} The second when the
	 *         path itself can't be read: never the empty hash, which would claim there's nothing there.
	 */
	public static function hash( string $path, ?\Closure $tick = null, array $private = array() ): array {
		$path       = rtrim( $path, '/' );
		$private    = array_values( array_filter( array_map( static fn( $p ) => realpath( $p ) ?: null, $private ) ) );
		$files      = array();
		$unreadable = 0;
		if ( is_file( $path ) ) {
			if ( ! is_readable( $path ) ) {
				return array( 'unreadable' => true );
			}
			$sum = self::sum( $path, $tick );
			if ( null === $sum ) { // gone, or no longer the file it was: never the hash of nothing
				return false === @lstat( $path ) ? array( 'missing' => true ) : array( 'unreadable' => true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			return array( 'hash' => hash( 'sha256', basename( $path ) . "\0" . $sum[0] . "\n" ), 'files' => 1, 'bytes' => $sum[1] );
		} else {
			// Walked by hand, as FileList does: links never followed (not even a folder swapped for one after it was
			// seen), each folder once, nothing gone part-way fatal.
			$stack   = array( '' );
			$visited = array();
			$start   = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false !== $start ) {
				$visited[ $start['dev'] . ':' . $start['ino'] ] = true; // a loop back to where it began is walked once too
			}
			while ( $stack ) {
				$dir = array_pop( $stack );
				$abs = '' === $dir ? $path : "{$path}/{$dir}";
				$h   = @opendir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				clearstatcache( true );
				if ( false === $h && '' === $dir ) {
					return array( 'unreadable' => true );
				}
				if ( false === $h || ( '' !== $dir && realpath( $abs ) !== $abs ) ) {
					if ( false !== $h ) {
						closedir( $h );
					}
					++$unreadable;
					continue;
				}
				$lost  = array(); // names lstat couldn't see: the folder is listed again once, after
				$names = 0;
				while ( false !== ( $n = readdir( $h ) ) ) {
					if ( '.' === $n || '..' === $n ) {
						continue;
					}
					++$names;
					$rel = '' === $dir ? $n : "{$dir}/{$n}";
					$st  = @lstat( "{$path}/{$rel}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					if ( false === $st ) {
						$lost[] = $n;
						continue;
					}
					if ( 0120000 === ( $st['mode'] & 0170000 ) ) {
						continue; // a link
					}
					if ( 0040000 === ( $st['mode'] & 0170000 ) ) {
						if ( '.git' === $n || preg_match( FileList::PRIVATE_RE, $n ) || in_array( realpath( "{$path}/{$rel}" ), $private, true ) ) {
							continue;
						}
						if ( ! is_readable( "{$path}/{$rel}" ) || ! is_executable( "{$path}/{$rel}" ) ) {
							++$unreadable;
							continue;
						}
						$key = $st['dev'] . ':' . $st['ino'];
						if ( ! isset( $visited[ $key ] ) ) {
							$visited[ $key ] = true;
							$stack[]         = $rel;
						}
					} elseif ( 0100000 === ( $st['mode'] & 0170000 ) ) {
						$files[ $rel ] = "{$path}/{$rel}";
					}
				}
				closedir( $h );
				if ( 0 === $names && '' !== $dir ) {
					$files[ "{$dir}/" ] = null; // an empty folder: part of the code as it is (a plugin's languages/, cache/)
				}
				$unreadable += count( FileList::still_listed( $abs, $lost ) ); // there but unseeable; the rest are gone
			}
		}
		ksort( $files, SORT_STRING );
		$ctx   = hash_init( 'sha256' );
		$bytes = 0;
		$count = 0;
		$failed = array(); // folder => names that couldn't be hashed, each folder listed again once after
		foreach ( $files as $rel => $abs ) {
			if ( null === $abs ) {
				hash_update( $ctx, $rel . "\0\n" ); // an empty folder: its path and /, nothing after the NUL
				continue;
			}
			$sum = self::sum( $abs, $tick );
			if ( null === $sum ) {
				if ( ! is_link( $abs ) ) { // a link now: not counted
					$failed[ dirname( $abs ) ][] = basename( $abs );
				}
				continue;
			}
			hash_update( $ctx, $rel . "\0" . $sum[0] . "\n" );
			$bytes += $sum[1];
			++$count;
		}
		foreach ( $failed as $dir => $names ) {
			$unreadable += count( FileList::still_listed( $dir, $names ) ); // still there, so unreadable; the rest are gone
		}
		return array( 'hash' => hash_final( $ctx ), 'files' => $count, 'bytes' => $bytes ) + ( $unreadable ? array( 'unreadable' => $unreadable ) : array() );
	}

	/**
	 * A file's SHA-256 and size, read as the stream reads (without blocking, so a pipe can't hold it), and only when
	 * the file opened is the one at that path, through no link (same device and inode, a regular file); null otherwise.
	 *
	 * @return ?array{0: string, 1: int}
	 */
	private static function sum( string $abs, ?\Closure $tick ): ?array {
		$fh = @fopen( $abs, 'rbn' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $fh ) {
			return null;
		}
		clearstatcache( true );
		$open  = fstat( $fh );
		$there = @stat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $open || false === $there || realpath( $abs ) !== $abs || 0100000 !== ( $open['mode'] & 0170000 ) || $open['dev'] !== $there['dev'] || $open['ino'] !== $there['ino'] ) {
			fclose( $fh );
			return null;
		}
		stream_set_blocking( $fh, true );
		$ctx  = hash_init( 'sha256' );
		$size = 0;
		while ( ! feof( $fh ) ) {
			$piece = fread( $fh, 8388608 );
			if ( false === $piece ) {
				fclose( $fh );
				return null;
			}
			hash_update( $ctx, $piece );
			$size += strlen( $piece );
			if ( null !== $tick ) {
				$tick(); // a lost lease still fails the pull
			}
		}
		fclose( $fh );
		return array( hash_final( $ctx ), $size );
	}
}
