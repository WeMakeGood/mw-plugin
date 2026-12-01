<?php
/**
 * The hash of a piece of the site's own code (a custom plugin or theme, a file): SHA-256 over "path\0sha256\n" for
 * each file, in path order, with a repository's history (.git), symbolic links and the plugin's private folder (its
 * pulls, and any folder named as one) left out. It changes when a file is added, removed or edited, and not when a file is only touched. A file it
 * can't read is counted as unreadable and left out of the hash, so the hash says what it covers.
 */

namespace ManagedWord\Plugin\Pull;

final class OwnCode {

	/**
	 * @param ?\Closure $tick    Called after each file, so a long hash can keep the pull's lease.
	 * @param string[]  $private Folders never hashed (absolute).
	 * @return array{hash: string, files: int, bytes: int, unreadable?: int}
	 */
	public static function hash( string $path, ?\Closure $tick = null, array $private = array() ): array {
		$path       = rtrim( $path, '/' );
		$private    = array_values( array_filter( array_map( static fn( $p ) => realpath( $p ) ?: null, $private ) ) );
		$files      = array();
		$unreadable = 0;
		if ( is_file( $path ) ) {
			$files[ basename( $path ) ] = $path;
		} else {
			$stack = array( '' ); // walked by hand, as FileList does: links never followed, nothing gone part-way is fatal
			while ( $stack ) {
				$dir = array_pop( $stack );
				$h   = @opendir( '' === $dir ? $path : "{$path}/{$dir}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( false === $h ) {
					$unreadable += '' === $dir ? 0 : 1;
					continue;
				}
				while ( false !== ( $n = readdir( $h ) ) ) {
					if ( '.' === $n || '..' === $n ) {
						continue;
					}
					$rel = '' === $dir ? $n : "{$dir}/{$n}";
					$st  = @lstat( "{$path}/{$rel}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					if ( false === $st || 0120000 === ( $st['mode'] & 0170000 ) ) {
						continue; // gone, or a link
					}
					if ( 0040000 === ( $st['mode'] & 0170000 ) ) {
						if ( '.git' === $n || preg_match( FileList::PRIVATE_RE, $n ) || in_array( realpath( "{$path}/{$rel}" ), $private, true ) ) {
							continue;
						}
						if ( ! is_readable( "{$path}/{$rel}" ) || ! is_executable( "{$path}/{$rel}" ) ) {
							++$unreadable;
							continue;
						}
						$stack[] = $rel;
					} elseif ( 0100000 === ( $st['mode'] & 0170000 ) ) {
						$files[ $rel ] = "{$path}/{$rel}";
					}
				}
				closedir( $h );
			}
		}
		ksort( $files, SORT_STRING );
		$ctx   = hash_init( 'sha256' );
		$bytes = 0;
		$count = 0;
		foreach ( $files as $rel => $abs ) {
			if ( ! is_readable( $abs ) ) {
				++$unreadable; // gone or unreadable since it was listed
				continue;
			}
			$sum = Out::sha256( $abs, $tick ); // a lost lease (from the tick) still fails the pull
			hash_update( $ctx, $rel . "\0" . $sum . "\n" );
			$bytes += (int) filesize( $abs );
			++$count;
		}
		return array( 'hash' => hash_final( $ctx ), 'files' => $count, 'bytes' => $bytes ) + ( $unreadable ? array( 'unreadable' => $unreadable ) : array() );
	}
}
