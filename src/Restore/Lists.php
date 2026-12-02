<?php
/**
 * A restore's manifest and its roots' file lists, checked once they've arrived (where restore.get or restore.apply first
 * asks, outside the lease: nothing on the site changes, and what's written is one transaction, so a stop leaves
 * nothing).
 *
 * The manifest (unit 0, files/restore-manifest): at most Restores::MANIFEST_MAX bytes, read whole; its contract; this
 * restore's ID; this site's table prefix; the roots laid out now as the backup's were (its layout, exactly as
 * Layout::plan() gives this site's now); a list for each root that was walked and for no other; and leave_alone's
 * patterns; its not_walked (what the backup's pull left out as another's: never removed). Then units 1 (the dump) and
 * 2 to 4 (the lists) are listed, and step is listing.
 *
 * The lists (files/restore-list), each read a line at a time, never whole: each line an entry the contract allows,
 * every path one a release could name (no leading /, no . or .. part, no empty part, no NUL), in a depth-first walk's
 * order with each folder's entries in byte order (each path's key, the path with every / as NUL, strictly greater than
 * the last), nothing under a file or under a folder listed empty, and as many entries as the manifest says. Each file of
 * more than 0 bytes becomes a unit (n 5 to 7, f its line), written in batches in the same transaction. Then the restore
 * is checked. A problem fails the restore (bad_manifest), naming the list and the line.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Release\Store;
use ManagedWord\Plugin\Stream\Push;

final class Lists {

	/** The longest line a list may hold. */
	const LINE_MAX = 65536;

	/**
	 * Checks what has arrived and isn't checked yet; returns the record as it is then.
	 */
	public static function check( Env $env, Store $store, array $r ): array {
		if ( 'created' !== $r['state'] || null !== $r['checked'] ) {
			return $r;
		}
		$id = (string) $r['release_id'];
		$in = Restores::dir( $env, $id, false ) . '/in';
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		ignore_user_abort( true );
		if ( null === $r['step'] ) {
			if ( ! Push::progress( $in, '0' )[1] ) {
				return $r;
			}
			$problem = self::manifest( $env, $in, $id, $m );
			if ( null !== $problem ) {
				return self::fail( $store, $id, $in, $problem );
			}
			$store->transaction( static function () use ( $store, $id, $m, $env ): void {
				$held = $store->hold( $id );
				if ( null === $held || 'created' !== $held['state'] || null !== $held['step'] ) {
					return; // another check finished it meanwhile
				}
				$units = array( array( 'n' => Restores::DATABASE ) + $m['database'] );
				foreach ( $m['lists'] as $role => $l ) {
					$units[] = array( 'n' => Restores::LIST_UNIT[ $role ], 'size' => $l['size'], 'sha256' => $l['sha256'] );
				}
				$store->add_units( $id, $units );
				$items = array( 'lists' => $m['lists'], 'leave_alone' => $m['leave_alone'], 'roots' => $env->roots(), 'not_walked' => array_values( (array) ( $m['not_walked'] ?? array() ) ) );
				$store->set( $id, array( 'step' => 'listing', 'items' => Out::json( $items ) ), array( 'created' ) );
			} );
			$r = (array) $store->release( $id );
		}
		if ( 'listing' !== $r['step'] ) {
			return $r;
		}
		$items = self::items( $r );
		foreach ( array_keys( $items['lists'] ) as $role ) {
			if ( ! Push::progress( $in, (string) Restores::LIST_UNIT[ $role ] )[1] ) {
				return $r; // not all there yet
			}
		}
		foreach ( $items['lists'] as $role => $l ) {
			$root    = $items['roots'][ $role ] ?? null;
			$problem = self::scan( "{$in}/" . Restores::LIST_UNIT[ $role ], $role, (int) $l['entries'], null, is_string( $root ) && \ManagedWord\Plugin\Release\Files::case_blind( $root ) );
			if ( null !== $problem ) {
				return self::fail( $store, $id, $in, $problem );
			}
		}
		$store->transaction( static function () use ( $store, $id, $in, $items ): void {
			$held = $store->hold( $id );
			if ( null === $held || 'created' !== $held['state'] || 'listing' !== $held['step'] ) {
				return;
			}
			foreach ( $items['lists'] as $role => $l ) {
				$n = Restores::LIST_UNIT[ $role ] + Restores::FILES;
				$store->add_units( $id, ( static function () use ( $in, $role, $n ) {
					foreach ( self::read( "{$in}/" . Restores::LIST_UNIT[ $role ] ) as $e ) { // a line at a time: never the list
						if ( 'file' === $e['kind'] && $e['size'] > 0 ) {
							yield array( 'n' => $n, 'f' => $e['f'], 'size' => $e['size'], 'sha256' => $e['sha256'] );
						}
					}
				} )() );
			}
			$store->set( $id, array( 'step' => null, 'checked' => gmdate( 'Y-m-d H:i:s' ) ), array( 'created' ) );
		} );
		return (array) $store->release( $id );
	}

	/** What a checked restore keeps of its manifest: lists, leave_alone, and the roots it was checked against. */
	public static function items( array $r ): array {
		$v = json_decode( (string) ( $r['items'] ?? '' ), true );
		$not = array();
		foreach ( (array) ( $v['not_walked'] ?? array() ) as $spec ) { // "root:path/", as the backup's pull named them
			$b = FileList::bytes( $spec );
			if ( null !== $b && preg_match( '#^(wordpress|content|uploads):(.+)/$#s', $b, $m ) ) {
				$not[ $m[1] ][] = $m[2];
			}
		}
		return array( 'lists' => (array) ( $v['lists'] ?? array() ), 'leave_alone' => (array) ( $v['leave_alone'] ?? array() ), 'roots' => (array) ( $v['roots'] ?? array() ), 'not_walked' => $not );
	}

	private static function fail( Store $store, string $id, string $in, array $problem ): array {
		$store->set( $id, array( 'state' => 'failed', 'code' => 'bad_manifest', 'why' => 'Nothing was changed: ' . substr( $problem['why'], 0, 800 ), 'refusals' => Out::json( array( $problem ) ), 'finished' => gmdate( 'Y-m-d H:i:s' ), 'token_hash' => null ), array( 'created' ) );
		PrivateDir::remove_tree( $in );
		return (array) $store->release( $id );
	}

	private static function bad( string $why ): array {
		return array( 'why' => $why, 'code' => 'bad_manifest' );
	}

	/** Checks the manifest (see the top); returns a problem, or null with the manifest in $m. */
	private static function manifest( Env $env, string $in, string $id, ?array &$m ): ?array {
		$size = (int) @filesize( "{$in}/0" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $size > Restores::MANIFEST_MAX ) {
			return self::bad( 'The manifest is larger than ' . Restores::MANIFEST_MAX . ' bytes.' );
		}
		$json = (string) @file_get_contents( "{$in}/0" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$obj  = json_decode( $json, false, 32 );
		if ( ! is_object( $obj ) ) {
			return self::bad( "The manifest isn't a JSON object." );
		}
		$fit = Contracts::get()->check( 'files/restore-manifest', $obj );
		if ( ! $fit['ok'] ) {
			return self::bad( "The manifest doesn't meet files/restore-manifest: " . substr( $fit['errors'], 0, 500 ) );
		}
		$m = json_decode( $json, true, 32 );
		if ( $m['restore'] !== $id ) {
			return self::bad( "The manifest is another restore's ({$m['restore']})." );
		}
		if ( $m['prefix'] !== $env->prefix ) {
			return self::bad( "The backup's tables are named {$m['prefix']}, and this site's {$env->prefix}: it's another site's backup, or the site's table prefix has changed." );
		}
		$now = Layout::plan( $env->roots(), $env->private_dir() )['manifest'];
		if ( self::canon( $now ) !== self::canon( $m['layout'] ) ) {
			return self::bad( "The site's folders aren't laid out as they were when the backup was made (its roots: " . Out::json( $m['layout'] ) . '; now: ' . Out::json( $now ) . '), so its files would land in the wrong places. A person handles it.' );
		}
		$walked = array();
		foreach ( Layout::ROLES as $role ) {
			$l = (array) $m['layout'][ $role ];
			if ( array() === $l || isset( $l['within'] ) ) {
				$walked[] = $role;
			}
		}
		$listed = array_keys( (array) $m['lists'] );
		sort( $listed );
		sort( $walked );
		if ( $listed !== $walked ) {
			return self::bad( 'The manifest lists the roots ' . ( implode( ', ', $listed ) ?: 'none' ) . ', and its layout walked ' . ( implode( ', ', $walked ) ?: 'none' ) . ': each walked root has a list, and no other.' );
		}
		foreach ( (array) $m['leave_alone'] as $spec ) {
			$p = Layout::parse( (string) $spec, true );
			if ( null === $p || substr_count( $p[1], '*' ) + substr_count( $p[1], '?' ) > FileList::MAX_WILDCARDS ) {
				return self::bad( "leave_alone holds a pattern that isn't one: {$spec}" );
			}
		}
		return null;
	}

	/** Layout's form compared as data: an empty object and an empty array alike, keys in order. */
	private static function canon( $v ) {
		$v = json_decode( (string) json_encode( $v ), true );
		$sort = static function ( $x ) use ( &$sort ) {
			if ( ! is_array( $x ) ) {
				return $x;
			}
			ksort( $x );
			return array_map( $sort, $x );
		};
		return Out::json( $sort( $v ) );
	}

	/**
	 * Reads a list a line at a time, checking each (see the top) and passing each entry to $each when given. Returns a
	 * problem, or null.
	 *
	 * @param ?\Closure $each  fn( array $entry ): void, each entry as entry() gives it.
	 * @param bool      $blind The root's filesystem ignores case (Release\Files::case_blind): two names in one folder
	 *                         that differ only by case would be one file there, so a list holding both is refused.
	 */
	public static function scan( string $file, string $role, int $entries, ?\Closure $each, bool $blind = false ): ?array {
		$fh = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $fh ) {
			return self::bad( "The {$role} list can't be read." );
		}
		try {
			$prev  = null;
			$f     = 0;
			$names = array(); // on a case-blind root: per depth, the folded names seen in the folder at that depth
			$was   = array(); // the last entry's parts
			while ( false !== ( $line = fgets( $fh, self::LINE_MAX + 2 ) ) ) {
				$e = self::entry( $line, $f );
				if ( is_string( $e ) ) {
					return self::bad( "The {$role} list's line " . ( $f + 1 ) . ": {$e}" );
				}
				if ( null !== $prev ) {
					if ( strcmp( $e['key'], $prev['key'] ) <= 0 ) {
						return self::bad( "The {$role} list's line " . ( $f + 1 ) . ' is out of order, or twice: a list is in a depth-first walk\'s order, each folder\'s entries in byte order.' );
					}
					$under = 'file' === $prev['kind'] ? $prev['key'] . "\0" : $prev['key'];
					if ( str_starts_with( $e['key'], $under ) ) {
						return self::bad( "The {$role} list's line " . ( $f + 1 ) . ' is inside ' . ( 'file' === $prev['kind'] ? 'a file' : 'a folder listed empty' ) . '.' );
					}
				}
				if ( $blind ) {
					$parts = explode( '/', $e['path'] );
					$d     = 0;
					while ( $d < count( $parts ) && ( $was[ $d ] ?? null ) === $parts[ $d ] ) {
						++$d; // the folders it shares with the last entry: their names are known already
					}
					foreach ( array_keys( $names ) as $k ) {
						if ( $k > $d ) {
							unset( $names[ $k ] ); // a folder left behind: the walk's order never comes back to it
						}
					}
					for ( $i = $d; $i < count( $parts ); $i++ ) {
						$fold = preg_match( '//u', $parts[ $i ] ) ? mb_strtolower( $parts[ $i ], 'UTF-8' ) : strtolower( $parts[ $i ] );
						if ( isset( $names[ $i ][ $fold ] ) && $names[ $i ][ $fold ] !== $parts[ $i ] ) {
							return self::bad( "The {$role} list's line " . ( $f + 1 ) . ' names ' . Tree::name( $parts[ $i ] ) . ' beside ' . Tree::name( $names[ $i ][ $fold ] ) . ": names that differ only by case are one file on this site's filesystem, which ignores case." );
						}
						$names[ $i ][ $fold ] = $parts[ $i ];
						unset( $names[ $i + 1 ] );
					}
					$was = $parts;
				}
				if ( null !== $each ) {
					$each( $e );
				}
				$prev = array( 'key' => $e['key'], 'kind' => $e['kind'] );
				++$f;
			}
			if ( ! feof( $fh ) ) {
				return self::bad( "The {$role} list couldn't be read whole." );
			}
		} finally {
			fclose( $fh );
		}
		if ( $f !== $entries ) {
			return self::bad( "The {$role} list holds {$f} entries, and the manifest said {$entries}." );
		}
		return null;
	}

	/**
	 * A checked list's entries, a line at a time (entry()).
	 *
	 * @return \Generator<int, array>
	 */
	public static function read( string $file ): \Generator {
		$fh = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $fh ) {
			throw new \ManagedWord\Plugin\Pull\Failure( 'write_failed', "A restore's file list can't be read." );
		}
		try {
			$f = 0;
			while ( false !== ( $line = fgets( $fh, self::LINE_MAX + 2 ) ) ) {
				$e = self::entry( $line, $f++ );
				if ( is_string( $e ) ) {
					throw new \ManagedWord\Plugin\Pull\Failure( 'internal', "A restore's file list changed after it was checked." );
				}
				yield $e;
			}
		} finally {
			fclose( $fh );
		}
	}

	/**
	 * One line of a list as an entry: { kind: file|folder, path (bytes, a folder's without its /), key, size, sha256,
	 * mode, f }, or why it isn't one.
	 *
	 * @return array|string
	 */
	public static function entry( string $line, int $f ) {
		if ( ! str_ends_with( $line, "\n" ) || strlen( $line ) > self::LINE_MAX + 1 ) {
			return 'it is too long, or has no newline at its end.';
		}
		$v = json_decode( substr( $line, 0, -1 ), true, 4 );
		if ( ! is_array( $v ) || ! array_is_list( $v ) || ! in_array( count( $v ), array( 2, 4 ), true ) ) {
			return "it isn't an entry: [path, size, sha256, mode] for a file, [path/, mode] for an empty folder.";
		}
		$path = FileList::bytes( $v[0] );
		$mode = $v[ count( $v ) - 1 ];
		if ( null === $path || ! is_string( $mode ) || ! preg_match( '/^0[0-7]{3}$/D', $mode ) ) {
			return 'its path or its permissions are not as a list gives them.';
		}
		$folder = 2 === count( $v );
		if ( $folder !== str_ends_with( $path, '/' ) ) {
			return 'a folder is [path/, mode], and a file [path, size, sha256, mode].';
		}
		$rel = $folder ? substr( $path, 0, -1 ) : $path;
		if ( ! Manifest::path_ok( $rel ) ) {
			return 'its path is not a plain relative path.';
		}
		if ( ! $folder && ( ! is_int( $v[1] ) || $v[1] < 0 || ! is_string( $v[2] ) || ! preg_match( '/^[0-9a-f]{64}$/D', $v[2] ) ) ) {
			return 'its size or its SHA-256 is not as a list gives them.';
		}
		return array(
			'kind'   => $folder ? 'folder' : 'file',
			'path'   => $rel,
			'key'    => strtr( $rel, '/', "\0" ) . ( $folder ? "\0" : '' ),
			'size'   => $folder ? 0 : $v[1],
			'sha256' => $folder ? '' : $v[2],
			'mode'   => $mode,
			'f'      => $f,
		);
	}
}
