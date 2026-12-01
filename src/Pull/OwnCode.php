<?php
/**
 * The hash of a piece of the site's own code (a custom plugin or theme, a file): SHA-256 over "path\0sha256\n" for
 * each file, in path order, with a repository's history (.git), symbolic links and the plugin's private folder (its
 * pulls) left out. It changes when a file is added, removed or edited, and not when a file is only touched. A file it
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
			$it = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
					static function ( \SplFileInfo $f ) use ( $private, &$unreadable ): bool {
						if ( $f->isLink() || ( $f->isDir() && ( '.git' === $f->getFilename() || in_array( $f->getRealPath(), $private, true ) ) ) ) {
							return false;
						}
						if ( ! $f->isReadable() || ( $f->isDir() && ! $f->isExecutable() ) ) {
							++$unreadable;
							return false;
						}
						return true;
					}
				)
			);
			foreach ( $it as $f ) {
				if ( $f->isFile() ) {
					$files[ substr( $f->getPathname(), strlen( $path ) + 1 ) ] = $f->getPathname();
				}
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
