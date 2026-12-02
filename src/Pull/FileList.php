<?php
/**
 * files.json: the site's files in its three roots (Layout), so a caller can choose what to stream by comparing each
 * entry's size, modification time and change time with its own copy. One entry per file, and per empty folder (a
 * path ending in /: some plugins expect theirs to exist), by root (wordpress, content, uploads) then path:
 *   [ root, path from it, size, modification time, "0644", change time, inode, device ]
 * A path that isn't valid UTF-8 (a file name in another encoding) is carried as {"base64": the path's bytes}.
 *
 * What's left out is the caller's to say, as glob patterns on a root (leave_out_files). The plugin itself leaves out
 * only its own private folder (and any folder named as one, wherever it is), a folder holding another WordPress or that
 * is a mount point (not_walked, each named in the manifest: apart(); never WordPress's own folders), symbolic links (a link can point anywhere
 * on the server, and is never followed), sockets, pipes and devices, and a root inside another (walked as itself). A
 * file or folder it can't read, or that goes away while it's read, is left out too; what can't be read is counted as
 * unreadable, and a folder with something unreadable in it is never listed as empty.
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

	/** The private folder's names (PrivateDir), left out wherever a walk meets one: an earlier choice included. */
	const PRIVATE_RE = '#^mw-private(-[0-9a-f]+)?$#';

	const MAX_WILDCARDS = 8;

	/**
	 * @param array<string, array{path: string, skip: string[]}> $walk Layout::plan()['walk']
	 * @param string[] $leave_out "root:glob" patterns from the caller.
	 * @param string[] $private   Folders never listed (absolute): the private folder, wherever it is.
	 * @return array{0: array<int, array>, 1: array<string,int>, 2: int, 3: string[], 4: array<string,string>, 5: string[]}
	 *         The entries, how many were left out by reason, the files' total size, the patterns that matched nothing,
	 *         each root that couldn't be read, with why, and the folders not walked ("root:path/": another WordPress, or
	 *         another device).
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
		$skipped    = array();
		$bytes      = 0;
		$out        = array();
		$unreadable = array();
		$not_walked = array();
		$own        = self::own_folders( $walk );
		foreach ( $walk as $role => $w ) {
			$mine = array_filter( $patterns, static fn( $p ) => '*' === $p['root'] || $role === $p['root'] );
			[ $entries, $size, $why ] = self::root( $role, $w['path'], $w['skip'], $mine, $private, $skipped, $matched, $tick, $not_walked, $own );
			if ( null !== $why ) {
				$unreadable[ $role ] = $why;
			}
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
		self::unique( $out );
		return array( $out, $skipped, $bytes, $unmatched, $unreadable, $not_walked );
	}

	/**
	 * One root's entries, sorted by path, and the files' total size. Walked by hand with lstat and opendir: a link is
	 * seen as a link and never followed, and a folder or file that goes away part-way (a cache emptied while the pull
	 * runs) is passed over, not fatal. A folder that can't be opened is counted unreadable and never listed as empty,
	 * nor is the folder holding it. A folder that turns into a link between being seen and being opened is read no
	 * further, and a folder already walked (the same device and inode: a bind mount looping back) is walked once.
	 * An entry that can't be looked at (lstat fails while its folder still lists it: a path too long, an I/O error)
	 * is unreadable, not gone. A root that can't be opened at all is reported (the third value), not read as empty.
	 *
	 * @return array{0: array<int, array>, 1: int, 2: ?string} The entries, the files' size, and why the root couldn't be read.
	 */
	private static function root( string $role, string $root, array $skip, array $patterns, array $private, array &$skipped, array &$matched, ?\Closure $tick, array &$not_walked = array(), array $own = array() ): array {
		$count   = static function ( string $why ) use ( &$skipped ): void {
			$skipped[ $why ] = ( $skipped[ $why ] ?? 0 ) + 1;
		};
		$entries = array();
		$bytes   = 0;
		$seen    = 0;
		$stack   = array( array( '', null ) ); // [ folder's path from the root, its own lstat ]
		$visited = array();
		$rst     = @stat( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $rst ) {
			$visited[ $rst['dev'] . ':' . $rst['ino'] ] = true;
		}
		while ( $stack ) {
			[ $dir, $dst ] = array_pop( $stack );
			$abs           = '' === $dir ? $root : "{$root}/{$dir}";
			$h             = @opendir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			clearstatcache( true );
			if ( false === $h && '' === $dir ) {
				return array( array(), 0, "It can't be read: the plugin's user may not open it." );
			}
			if ( false === $h || ( '' !== $dir && realpath( $abs ) !== $abs ) ) {
				if ( false !== $h ) {
					closedir( $h );
				}
				$count( false === $h ? 'unreadable' : 'link' );
				continue;
			}
			$names = array();
			while ( false !== ( $n = readdir( $h ) ) ) {
				if ( '.' !== $n && '..' !== $n ) {
					$names[] = $n;
				}
			}
			closedir( $h );
			$holds   = false;   // anything listed, or a folder to walk
			$tainted = false;   // anything unreadable
			$lost    = array(); // names lstat couldn't see: gone, or there but unseeable (the folder is listed again once)
			foreach ( $names as $n ) {
				if ( null !== $tick && 0 === ++$seen % 1000 ) {
					$tick();
				}
				$rel = '' === $dir ? $n : "{$dir}/{$n}";
				$p   = "{$root}/{$rel}";
				$st  = @lstat( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( false === $st ) {
					$lost[] = $n;
					continue;
				}
				$type = $st['mode'] & 0170000;
				if ( 0120000 === $type ) {
					$count( 'link' );
					continue;
				}
				if ( 0040000 === $type ) {
					$real = realpath( $p );
					if ( in_array( $real, $skip, true ) ) {
						continue; // another root, walked as itself
					}
					if ( in_array( $real, $private, true ) || preg_match( self::PRIVATE_RE, $n ) ) {
						$count( 'private' );
						continue;
					}
					if ( self::apart( $p, $st, $own ) ) {
						$count( 'not_walked' );
						$not_walked[] = "{$role}:{$rel}/";
						continue;
					}
					$m = self::match( $patterns, $rel, true );
					if ( null !== $m ) {
						$matched[ $m ] = true;
						$count( 'leave_out_files' );
						continue;
					}
					if ( ! is_readable( $p ) || ! is_executable( $p ) ) {
						$count( 'unreadable' );
						$tainted = true;
						continue;
					}
					$key = $st['dev'] . ':' . $st['ino'];
					if ( isset( $visited[ $key ] ) ) {
						$count( 'loop' ); // already walked: a bind mount looping back
						continue;
					}
					$visited[ $key ] = true;
					$stack[]         = array( $rel, $st );
					$holds           = true;
					continue;
				}
				if ( 0100000 !== $type ) {
					$count( 'special' ); // a socket, a pipe, a device
					continue;
				}
				$m = self::match( $patterns, $rel, false );
				if ( null !== $m ) {
					$matched[ $m ] = true;
					$count( 'leave_out_files' );
					continue;
				}
				if ( ! is_readable( $p ) ) {
					$count( 'unreadable' );
					$tainted = true;
					continue;
				}
				$entries[ $rel ] = self::entry( $role, $rel, $st );
				$bytes          += (int) $st['size'];
				$holds           = true;
			}
			foreach ( self::still_listed( $abs, $lost ) as $n ) {
				$count( 'unreadable' ); // there, but it can't be looked at; the rest went away while the folder was read
				$tainted = true;
			}
			if ( '' === $dir || $holds ) {
				continue;
			}
			if ( $tainted ) {
				$count( 'unreadable' ); // not empty: what's in it couldn't be read
				continue;
			}
			$entries[ "{$dir}/" ] = self::entry( $role, "{$dir}/", array( 'size' => 0 ) + $dst );
		}
		ksort( $entries, SORT_STRING );
		return array( array_values( $entries ), $bytes, null );
	}

	/**
	 * Whether a folder inside a root is another's, never walked (nor restored into): another WordPress, by real
	 * evidence (its wp-settings.php and its wp-includes/version.php: a stray wp-config.php is no evidence), or a mount
	 * point (its device differs from its parent folder's: a network share, another disk). WordPress's own folders
	 * ($own: own_folders()) are never another's, whatever they hold and wherever they're mounted. $st is the folder's
	 * lstat.
	 *
	 * @param string[] $own
	 */
	public static function apart( string $abs, array $st, array $own ): bool {
		if ( in_array( $abs, $own, true ) ) {
			return false;
		}
		$parent = @stat( dirname( $abs ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $parent && (int) $st['dev'] !== (int) $parent['dev'] ) {
			return true;
		}
		return @is_file( "{$abs}/wp-settings.php" ) && @is_file( "{$abs}/wp-includes/version.php" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * WordPress's own folders, never another's (apart()): WordPress's wp-admin and wp-includes; the content folder and
	 * its plugins, themes, mu-plugins, languages and upgrade; the uploads folder. Absolute, from the roots (role =>
	 * path, as Layout::roots or a walk gives them).
	 *
	 * @return string[]
	 */
	public static function own_folders( array $roots ): array {
		$out = array();
		foreach ( $roots as $role => $r ) {
			$path = is_array( $r ) ? ( $r['path'] ?? null ) : $r;
			if ( ! is_string( $path ) ) {
				continue;
			}
			$names = array( 'wordpress' => array( 'wp-admin', 'wp-includes' ), 'content' => array( '', 'plugins', 'themes', 'mu-plugins', 'languages', 'upgrade' ), 'uploads' => array( '' ) )[ $role ] ?? array();
			foreach ( $names as $n ) {
				$out[] = '' === $n ? $path : "{$path}/{$n}";
			}
		}
		return $out;
	}

	/**
	 * Fails unless every entry's root and path is listed once: a caller keys its copy by them. Each root's entries are
	 * keyed by path as they're gathered, so this can't happen; it's checked so it never can. Paths are compared as
	 * bytes: names that differ only by case are different files on the site and stay different in the list.
	 */
	public static function unique( array $entries ): void {
		$seen = array();
		foreach ( $entries as $e ) {
			$k = $e[0] . "\0" . ( self::bytes( $e[1] ) ?? '' );
			if ( isset( $seen[ $k ] ) ) {
				throw new Failure( 'internal', "The file list would hold an entry twice ({$e[0]})." );
			}
			$seen[ $k ] = true;
		}
	}

	/** How many times a folder has been listed again (tests: a purge part-way costs one listing per folder). */
	public static int $relistings = 0;

	/**
	 * Which of these names a folder still lists (so an entry lstat couldn't see is there, not gone): the folder is
	 * listed once, however many names, so a cache purged mid-walk costs one listing per folder, not one per file.
	 *
	 * @param string[] $names
	 * @return string[]
	 */
	public static function still_listed( string $dir, array $names ): array {
		if ( ! $names ) {
			return array();
		}
		++self::$relistings;
		$now = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return is_array( $now ) ? array_values( array_intersect( $names, $now ) ) : array();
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

	/**
	 * An entry as files.json carries it: root, path, size, mtime, mode, then ctime, inode and device. The ctime changes
	 * with every write to the file and can't be set back (touch -r and rsync -t set only the mtime), so a file rewritten
	 * and given its old mtime still shows as changed, as git's index relies on.
	 */
	public static function entry( string $role, string $rel, array $st ): array {
		return array( $role, self::path( $rel ), (int) $st['size'], (int) $st['mtime'], self::mode( (int) $st['mode'] ), (int) $st['ctime'], (int) $st['ino'], (int) $st['dev'] );
	}

	public static function mode( int $perms ): string {
		return sprintf( '%04o', $perms & 0777 );
	}
}
