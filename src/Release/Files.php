<?php
/**
 * A release's files and code folders on disk, with the pull's care: a path is taken only under its named root, through
 * no link at any level; a file is read only when the file opened is the one at that path (the same device and inode, a
 * regular file), and never through a pipe (opened without blocking). PHP can't open without following links, so each
 * is checked again after the open, as the stream does.
 *
 * A file is put in place by copying it beside its target under a hidden temporary name, checking the copy's SHA-256,
 * and renaming it over the target: a reader sees the old file or the new one, never part of either, and the old one is
 * kept (copied into the release's folder, its SHA-256 checked) before it's replaced. A code folder is assembled beside
 * its target the same way, checked against its own-code hash, and swapped in by two renames; the old folder is moved
 * into the release's folder when it's on the same device, and otherwise kept beside the target under a hidden name
 * (WordPress lists no plugin or theme whose folder name starts with a dot).
 *
 * Errors name the change, never a path.
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\OwnCode;
use ManagedWord\Plugin\Pull\PrivateDir;

final class Files {

	/**
	 * What is at a path under a root now: absent; a regular file with its size and SHA-256; or other (a folder, a link,
	 * a pipe, something unreadable, or a link or file on the way to it).
	 *
	 * @return array{0: string, 1?: int, 2?: string} [ 'absent' ] | [ 'file', size, sha256 ] | [ 'other' ]
	 */
	public static function look( string $root, string $rel, ?\Closure $tick = null ): array {
		clearstatcache( true );
		$abs   = $root;
		$parts = explode( '/', $rel );
		$leaf  = array_pop( $parts );
		foreach ( $parts as $p ) {
			$abs .= '/' . $p;
			$st   = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $st ) {
				return array( 'absent' );
			}
			if ( 0040000 !== ( $st['mode'] & 0170000 ) ) {
				return array( 'other' ); // a link or a file where a folder should be
			}
		}
		$abs .= '/' . $leaf;
		$st   = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $st ) {
			return array( 'absent' );
		}
		if ( 0100000 !== ( $st['mode'] & 0170000 ) ) {
			return array( 'other' );
		}
		$sum = self::sum( $abs, null, $tick );
		return null === $sum ? array( 'other' ) : array( 'file', $sum[1], $sum[0] );
	}

	/** A folder at a path under a root now: "empty", "absent", or null (a folder with something in it, or not a folder). */
	public static function folder_state( string $root, string $rel ): ?string {
		$names = self::folder_names( $root, $rel );
		return null === $names ? ( 'absent' === self::look( $root, $rel )[0] ? 'absent' : null ) : ( $names ? null : 'empty' );
	}

	/** What a folder under a root holds (names), when it's a folder reached through no link; null otherwise. */
	public static function folder_names( string $root, string $rel ): ?array {
		if ( 'absent' === self::look( $root, $rel )[0] ) {
			return null;
		}
		$abs = "{$root}/{$rel}";
		clearstatcache( true );
		$st = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $st || 0040000 !== ( $st['mode'] & 0170000 ) || realpath( $abs ) !== $abs ) {
			return null;
		}
		$names = @scandir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return is_array( $names ) ? array_values( array_diff( $names, array( '.', '..' ) ) ) : null;
	}

	/** What look() found, in a release's terms: "absent", {size, sha256}, or null for anything else. */
	public static function state( string $root, string $rel, ?\Closure $tick = null ) {
		$l = self::look( $root, $rel, $tick );
		return 'absent' === $l[0] ? 'absent' : ( 'file' === $l[0] ? array( 'size' => $l[1], 'sha256' => $l[2] ) : null );
	}

	/**
	 * A file's SHA-256 and size, read only when the file opened is the one at that path, a regular file reached through
	 * no link; when $copy_to is given, the bytes are copied there too (a new file, written and checked). Null otherwise.
	 * $tick is called after every piece read, so a long read keeps the release's lease (and stops when it's lost).
	 *
	 * @return ?array{0: string, 1: int}
	 */
	public static function sum( string $abs, ?string $copy_to, ?\Closure $tick = null ): ?array {
		$fh = @fopen( $abs, 'rbn' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $fh ) {
			return null;
		}
		clearstatcache( true );
		$open  = fstat( $fh );
		$there = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $open || false === $there || realpath( $abs ) !== $abs || 0100000 !== ( $open['mode'] & 0170000 ) || 0100000 !== ( $there['mode'] & 0170000 ) || $open['dev'] !== $there['dev'] || $open['ino'] !== $there['ino'] ) {
			fclose( $fh );
			return null;
		}
		stream_set_blocking( $fh, true );
		$out = null;
		if ( null !== $copy_to ) {
			$out = @fopen( $copy_to, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- x: never over something already there, a link included
			if ( false === $out ) {
				fclose( $fh );
				return null;
			}
		}
		$ctx  = hash_init( 'sha256' );
		$size = 0;
		while ( ! feof( $fh ) ) {
			$piece = fread( $fh, 1048576 );
			if ( false === $piece ) {
				fclose( $fh );
				if ( null !== $out ) {
					fclose( $out );
				}
				return null;
			}
			hash_update( $ctx, $piece );
			$size += strlen( $piece );
			if ( null !== $out && '' !== $piece && strlen( $piece ) !== @fwrite( $out, $piece ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				fclose( $fh );
				fclose( $out );
				return null;
			}
			if ( null !== $tick ) {
				try {
					$tick();
				} catch ( \Throwable $e ) {
					fclose( $fh );
					if ( null !== $out ) {
						fclose( $out );
						@unlink( $copy_to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					}
					throw $e;
				}
			}
		}
		fclose( $fh );
		if ( null !== $out && ( ! @fflush( $out ) | ! @fclose( $out ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return null;
		}
		return array( hash_final( $ctx ), $size );
	}

	/**
	 * Makes a target's missing parent folders, each checked to be a folder through no link. Returns the folders it
	 * made, from the outermost, as paths from the root.
	 *
	 * @return string[]
	 */
	public static function parents( string $root, string $rel, int $n ): array {
		$made  = array();
		$at    = '';
		$parts = explode( '/', $rel );
		array_pop( $parts );
		foreach ( $parts as $p ) {
			$at  = '' === $at ? $p : "{$at}/{$p}";
			$abs = "{$root}/{$at}";
			clearstatcache( true );
			$st = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $st ) {
				if ( ! @mkdir( $abs, 0755 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					throw new Failure( 'write_failed', "Change {$n}: a folder for its file couldn't be made." );
				}
				$made[] = $at;
				continue;
			}
			if ( 0040000 !== ( $st['mode'] & 0170000 ) ) {
				throw new Failure( 'changed', "Change {$n}: something other than a folder is where its file's folder should be." );
			}
		}
		return $made;
	}

	/** Removes folders a change made, innermost first, while they're empty. @param string[] $made */
	public static function unmake( string $root, array $made ): void {
		foreach ( array_reverse( $made ) as $rel ) {
			$abs = "{$root}/{$rel}";
			if ( is_dir( $abs ) && ! is_link( $abs ) ) {
				@rmdir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- only when empty
			}
		}
	}

	/**
	 * Puts a file in place from $source (in the release's folder): copied beside the target under a hidden name, its
	 * SHA-256 checked, given its mode, and renamed over the target.
	 */
	public static function place( string $source, string $root, string $rel, string $sha256, string $mode, int $n, ?\Closure $tick = null ): void {
		$abs = "{$root}/{$rel}";
		$tmp = dirname( $abs ) . '/.mw-' . bin2hex( random_bytes( 8 ) ) . '.tmp';
		$sum = self::sum( $source, $tmp, $tick );
		if ( null === $sum || ! hash_equals( $sha256, $sum[0] ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "Change {$n}: its file couldn't be copied into place intact." );
		}
		@chmod( $tmp, octdec( $mode ) & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! @rename( $tmp, $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "Change {$n}: its file couldn't be moved into place." );
		}
	}

	/** Keeps a copy of the file at a path (which must still have this SHA-256) at $kept. */
	public static function keep( string $abs, string $kept, string $sha256, int $n, ?\Closure $tick = null ): void {
		$sum = self::sum( $abs, $kept, $tick );
		if ( null === $sum || ! hash_equals( $sha256, $sum[0] ) ) {
			@unlink( $kept ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'changed', "Change {$n}: the file it replaces changed while it was kept." );
		}
	}

	public static function unlink( string $abs, int $n ): void {
		clearstatcache( true );
		if ( ( is_file( $abs ) || is_link( $abs ) ) && ! @unlink( $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "Change {$n}: its file couldn't be removed." );
		}
	}

	/* -------------------------------------------------------------------------------------------- code */

	/** The own-code hash of a folder now: its hash, "absent", or null when it can't be read whole. */
	public static function code_state( string $root, string $rel, array $private, ?\Closure $tick = null ) {
		clearstatcache( true );
		$abs = "{$root}/{$rel}";
		$st  = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $st ) {
			return 'absent' === self::look( $root, $rel )[0] ? 'absent' : null; // missing, and no link or file on the way
		}
		if ( 0040000 !== ( $st['mode'] & 0170000 ) || realpath( $abs ) !== $abs ) {
			return null;
		}
		$h = OwnCode::hash( $abs, $tick, $private );
		return isset( $h['hash'] ) && ! isset( $h['unreadable'] ) ? $h['hash'] : null;
	}

	/**
	 * Why a code folder holds something its own-code hash doesn't cover, and a swap would therefore lose without anyone
	 * having seen it: a repository's history (.git), a folder named as a private folder, a link, an empty folder, a pipe
	 * or device, or something that can't be read. Null when the hash covers all of it. For an update ($empty_ok), an
	 * empty folder isn't a reason: the vendor's new folder replaces the old one whole, as WordPress's own updater does,
	 * and the old one is kept whole until the update has ended.
	 */
	public static function uncovered( string $abs, bool $empty_ok = false ): ?string {
		$stack = array( $abs );
		while ( $stack ) {
			$dir = array_pop( $stack );
			$h   = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $h ) {
				return 'a folder in it can\'t be read';
			}
			$any = false;
			while ( false !== ( $name = readdir( $h ) ) ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$any = true;
				$p   = "{$dir}/{$name}";
				$st  = @lstat( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$t   = false === $st ? 0 : $st['mode'] & 0170000;
				if ( 0120000 === $t ) {
					closedir( $h );
					return 'it holds a link (' . substr( $p, strlen( $abs ) + 1 ) . ')';
				}
				if ( 0040000 === $t ) {
					if ( '.git' === $name || preg_match( '#^mw-private#', $name ) ) {
						closedir( $h );
						return "it holds a folder the own-code hash leaves out ({$name})";
					}
					$stack[] = $p;
				} elseif ( 0100000 !== $t || ! is_readable( $p ) ) {
					closedir( $h );
					return 'it holds something that isn\'t a readable file (' . substr( $p, strlen( $abs ) + 1 ) . ')';
				}
			}
			closedir( $h );
			if ( ! $any && $dir !== $abs && ! $empty_ok ) {
				return 'it holds an empty folder (' . substr( $dir, strlen( $abs ) + 1 ) . ')';
			}
		}
		return null;
	}

	/**
	 * Assembles a code folder beside its target from the release's pushed files, and checks it against its hash.
	 * Returns the hidden folder's path. The target's own missing parent folders are made first ($made: as parents()
	 * says), never the target itself, which is moved in whole.
	 *
	 * @param array<int, array{path: string, sha256: string, mode: string}> $files
	 * @param \Closure $unit fn( int $f ): string, where file f of this change was pushed.
	 */
	public static function assemble( string $root, string $rel, array $files, \Closure $unit, string $hash, array $private, int $n, ?\Closure $tick = null, ?array &$made = null, string $release = '' ): string {
		$parent = dirname( "{$root}/{$rel}" );
		$made   = self::parents( $root, $rel, $n );
		$new    = "{$parent}/.mw-new-" . self::tag( $release, $n ) . bin2hex( random_bytes( 6 ) );
		if ( ! @mkdir( $new, 0755 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "Change {$n}: a folder for its code couldn't be made." );
		}
		try {
			foreach ( array_values( $files ) as $f => $file ) {
				$dir = dirname( "{$new}/{$file['path']}" );
				if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					throw new Failure( 'write_failed', "Change {$n}: a folder for its code couldn't be made." );
				}
				$sum = self::sum( $unit( $f ), "{$new}/{$file['path']}", $tick );
				if ( null === $sum || ! hash_equals( (string) $file['sha256'], $sum[0] ) ) {
					throw new Failure( 'write_failed', "Change {$n}: its code couldn't be copied into place intact." );
				}
				@chmod( "{$new}/{$file['path']}", octdec( (string) $file['mode'] ) & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			$got = OwnCode::hash( $new, $tick, $private );
			if ( ( $got['hash'] ?? '' ) !== $hash || isset( $got['unreadable'] ) ) {
				throw new Failure( 'write_failed', "Change {$n}: its code, assembled, doesn't have the hash the release names." );
			}
		} catch ( \Throwable $e ) {
			PrivateDir::remove_tree( $new );
			throw $e;
		}
		return $new;
	}

	/**
	 * Moves a folder out of its place, to $kept (in the release's folder) when that's on the same device, otherwise to a
	 * hidden name beside it. Returns where it went.
	 */
	public static function set_aside( string $abs, string $kept, int $n, string $release = '' ): string {
		$parent = dirname( $abs );
		$beside = "{$parent}/.mw-old-" . self::tag( $release, $n ) . bin2hex( random_bytes( 6 ) );
		$p      = @stat( $parent ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$k      = @stat( dirname( $kept ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$to     = false !== $p && false !== $k && $p['dev'] === $k['dev'] ? $kept : $beside;
		if ( ! @rename( $abs, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "Change {$n}: the folder it replaces couldn't be moved aside." );
		}
		return $to;
	}

	/**
	 * Whether a folder's filesystem ignores case: one of its entries with a letter in its name is looked up by another
	 * case, and is found as the same file (device and inode). Without such an entry it can't be told, and is taken as
	 * ignoring case: two names differing only by case are then refused up front, rather than colliding after the commit.
	 */
	public static function case_blind( string $dir ): bool {
		$h = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $h ) {
			return false;
		}
		while ( false !== ( $name = readdir( $h ) ) ) {
			$other = strtolower( $name ) !== $name ? strtolower( $name ) : strtoupper( $name );
			if ( '.' === $name || '..' === $name || $other === $name ) {
				continue;
			}
			closedir( $h );
			$a = @lstat( "{$dir}/{$name}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$b = @lstat( "{$dir}/{$other}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false !== $a && false !== $b && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
		}
		closedir( $h );
		return true;
	}

	/** A hidden folder's name part for a release's change n: "<release>-<n>-", so no release ever takes another's. */
	public static function tag( string $release, int $n ): string {
		return ( '' === $release ? '' : "{$release}-" ) . "{$n}-";
	}

	/** Renames a folder into a place that must be empty. */
	public static function move_in( string $from, string $abs, int $n ): void {
		clearstatcache( true );
		if ( false !== @lstat( $abs ) || ! @rename( $from, $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "Change {$n}: its code folder couldn't be moved into place." );
		}
	}

	/** Clears PHP's compiled code after code changed, so the next request runs the new files. */
	public static function opcache(): void {
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
}
