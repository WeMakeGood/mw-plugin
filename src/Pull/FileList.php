<?php
/**
 * files.json: the site's files, so a caller can choose what to stream by comparing each entry's size and modification
 * time with its own copy. One entry per file, and per empty folder (a path ending in /: some plugins expect theirs to
 * exist), sorted by path:
 *   [ path from WordPress's folder, size, modification time, "code"|"uploads", "0644" ]
 *
 * Left out: symbolic links (a link can point anywhere on the server), the plugin's private folder, and what belongs
 * to one install rather than the site: its config, caches, backups and database dumps, logs, a repository's history.
 * These are the rules the previous plugin took from the Sync Library's WordPress definition, fixed here because they
 * hold for every WordPress site.
 */

namespace ManagedWord\Plugin\Pull;

final class FileList {

	/** Path pattern => why it's left out. A folder's path ends with /. */
	const LEAVE_OUT = array(
		'#^wp-config\.php$#'                                                   => 'environment',
		'#^\.user\.ini$#'                                                      => 'environment',
		'#^wp-content/(advanced-cache|object-cache)\.php$#'                    => 'environment',
		'#^wp-content/mu-plugins/mw-dev-guard\.php$#'                          => 'environment',
		'#^wp-content/(cache|upgrade|upgrade-temp-backup)/#'                   => 'derived',
		'#^(wp-content/)?mw-private(-[0-9a-f]+)?/#'                            => 'secret',
		'#^wp-content/(backups?|ai1wm-backups|updraft|backup-db)/#'            => 'secret',
		'#\.(sql|sql\.gz|wpress|bak)$|\.bak-[\w.-]+$#'                         => 'secret',
		'#(^|/)\.git/#'                                                        => 'repository',
		'#(^|/)(error_log|debug\.log)$#'                                       => 'log',
	);

	/**
	 * @return array{0: array<int, array{0: string, 1: int, 2: int, 3: string, 4: string}>, 1: array<string,int>, 2: int}
	 *         The entries, how many were left out by reason, and the files' total size.
	 */
	public static function walk( string $root ): array {
		$root    = rtrim( $root, '/' );
		$skipped = array();
		$it      = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
				static function ( \SplFileInfo $f ) use ( $root, &$skipped ): bool {
					if ( $f->isLink() ) {
						$skipped['link'] = ( $skipped['link'] ?? 0 ) + 1;
						return false;
					}
					$why = self::why( substr( $f->getPathname(), strlen( $root ) + 1 ) . ( $f->isDir() ? '/' : '' ) );
					if ( null !== $why ) {
						$skipped[ $why ] = ( $skipped[ $why ] ?? 0 ) + 1;
						return false;
					}
					return true;
				}
			),
			\RecursiveIteratorIterator::SELF_FIRST, // folders too, so empty ones can be found
			\RecursiveIteratorIterator::CATCH_GET_CHILD // a folder that can't be read is passed over, not fatal
		);
		$entries = array();
		$dirs    = array();
		$bytes   = 0;
		foreach ( $it as $f ) {
			$rel = substr( $f->getPathname(), strlen( $root ) + 1 );
			if ( $f->isDir() ) {
				$dirs[ $rel ] = array( (int) $f->getMTime(), $f->getPerms() );
			} elseif ( $f->isFile() && $f->isReadable() ) {
				$size            = (int) $f->getSize();
				$entries[ $rel ] = array( $rel, $size, (int) $f->getMTime(), self::kind( $rel ), self::mode( $f->getPerms() ) );
				$bytes          += $size;
			}
			unset( $dirs[ dirname( $rel ) ] ); // a folder with anything in it isn't empty
		}
		foreach ( $dirs as $rel => [ $mtime, $perms ] ) {
			$entries[ "{$rel}/" ] = array( "{$rel}/", 0, $mtime, self::kind( "{$rel}/" ), self::mode( $perms ) );
		}
		ksort( $entries, SORT_STRING );
		return array( array_values( $entries ), $skipped, $bytes );
	}

	/** Why a path is left out, or null. A folder's path ends with /. */
	public static function why( string $rel ): ?string {
		foreach ( self::LEAVE_OUT as $re => $why ) {
			if ( preg_match( $re, $rel ) ) {
				return $why;
			}
		}
		return null;
	}

	public static function mode( int $perms ): string {
		return sprintf( '%04o', $perms & 0777 );
	}

	private static function kind( string $rel ): string {
		return str_starts_with( $rel, 'wp-content/uploads/' ) ? 'uploads' : 'code';
	}
}
