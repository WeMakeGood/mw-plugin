<?php
/**
 * The hash of a piece of the site's own code (a custom plugin or theme, a file): SHA-256 over "path\0sha256\n" for
 * each file, in path order, with a repository's history (.git) and symbolic links left out. It changes when a file
 * is added, removed or edited, and not when a file is only touched.
 */

namespace ManagedWord\Plugin\Pull;

final class OwnCode {

	/** @return array{hash: string, files: int, bytes: int} */
	public static function hash( string $path ): array {
		$path  = rtrim( $path, '/' );
		$files = array();
		if ( is_file( $path ) ) {
			$files[ basename( $path ) ] = $path;
		} else {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
					static fn( \SplFileInfo $f ): bool => ! $f->isLink() && ! ( $f->isDir() && '.git' === $f->getFilename() )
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
		foreach ( $files as $rel => $abs ) {
			hash_update( $ctx, $rel . "\0" . hash_file( 'sha256', $abs ) . "\n" );
			$bytes += (int) filesize( $abs );
		}
		return array( 'hash' => hash_final( $ctx ), 'files' => count( $files ), 'bytes' => $bytes );
	}
}
