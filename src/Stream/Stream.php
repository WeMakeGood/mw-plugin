<?php
/**
 * The stream (contracts/roles/live/stream.request, stream.frame): a ready pull's outputs and the files its files.json
 * lists, raw, many to an answer, with a CRC-32 per part. Answered by stream.php under SHORTINIT (no plugins, no
 * theme, so a site's slow start is never paid per request) and by the fallback route /wp-json/managedword/v1/stream
 * where a host refuses direct requests to plugin files. It uses only PHP, $wpdb and get_option.
 *
 * The pull's token (X-MW-Token, 64 hex) is the permission; a token that isn't a pull's, and a pull that isn't there,
 * are refused alike. A path is never taken from a request: entries are named by list and index, the pull's outputs by
 * their place in Pull::OUTPUTS and the site's files by their place in the pull's own files.json, read through its
 * index (FilesIndex) so an answer reads only the entries it serves. Each file is found under the named root (Layout)
 * the pull recorded, and only when it really is there: within that root and through no link at any level
 * (Layout::resolve); otherwise it's answered as gone. It must be a regular file when looked at (lstat), and it's opened
 * without blocking (the "n" mode, O_NONBLOCK), so a named pipe swapped in for a listed file can't hold the answer open
 * waiting for a writer. PHP can't open a file without following links (no O_NOFOLLOW), so it's checked again after
 * the open: the file opened must be the one lstat saw (the same device and inode), a regular file, and the path must
 * still resolve inside its root, through no link, to it. Those checks look at paths, so a folder swapped for a link and
 * back between them can pass them all while the open went through the link; what settles it is the open file itself:
 * it must be the very file the pull listed (files.json's device and inode, found by the pull's walk, which follows no
 * link), or it's answered as changed before a byte of it is sent. A kept file or a pull's output, in the plugin's own
 * private folder, has no listing: it's held to its lstat alone.
 *
 * A file that is no longer as files.json lists it (another size, modification time or change time, or another file:
 * another device or inode) is answered as changed, before its first part and before each later one, in an answer and
 * on resume: its bytes would no longer be the ones the pull listed. Each part is checked again after its bytes are
 * read, and a file written to meanwhile is answered changed in place of the part's sum, so a torn read is never
 * delivered as complete. Times are whole
 * seconds, as PHP gives them: a write in the same second as the check, that leaves the size unchanged, can't be seen. A pull made before the site's change mark moved (Changes) is refused as site_changed.
 *
 * A release's kept files (what its file changes replaced) are read the same way, with the read token release.get
 * gave (it lasts an hour): list "kept", entry i being change i's kept file, found only in that release's own kept
 * folder, by its number. Kept code folders aren't served.
 *
 * An answer: the line "MWSTREAM 1", then frames, each one line of JSON:
 *   {"part":{list,i,path,size,mtime,mode,offset,length}}, then exactly length raw bytes, then {"sum":{"crc32":…}};
 *   {"gone":{list,i}} for an entry no longer there; {"changed":{list,i}} for one no longer as listed (and after a part
 *   that shrank while it was read: its bytes were padded to length with zeros, and no sum follows);
 *   {"more":{"from":{i,offset}}} when the time budget ran out, {"end":{}} when everything wanted was sent;
 *   {"refused":{refused,why}} or {"unavailable":{why}} alone, in place of everything else.
 * The budget is checked between parts, and every answer carries at least one part, so each answer makes progress.
 * PHP's warnings are kept out of the logs while it answers (they carry paths).
 */

namespace ManagedWord\Plugin\Stream;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Pull\FilesIndex;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Schema;

final class Stream {

	const MAGIC    = "MWSTREAM 1\n";
	const TYPE     = 'application/vnd.managedword.stream';
	const TOKEN_RE = '/^[0-9a-f]{64}$/';

	/** The most one part carries: a large file is split into parts by offset. A request may ask for less (part_max). */
	const PART_MAX = 16777216;
	const PART_MIN = 262144;

	/** Read and written 1 MiB at a time. */
	const PIECE = 1048576;

	/** The time budget when none is asked, and the most honoured. */
	const SECONDS     = 30;
	const MAX_SECONDS = 120;

	/** The most index ranges a request may name. */
	const MAX_RANGES = 100;

	public int $part_max = self::PART_MAX;

	private \Closure $start;
	private \Closure $emit;
	private \Closure $clock;

	/**
	 * @param callable $start fn( int $status ): void, before the first byte: the HTTP status and headers.
	 * @param callable $emit  fn( string $bytes ): void.
	 * @param ?callable $clock fn(): float, seconds; microtime by default (tests step it).
	 */
	public function __construct( callable $start, callable $emit, ?callable $clock = null ) {
		$this->start = \Closure::fromCallable( $start );
		$this->emit  = \Closure::fromCallable( $emit );
		$this->clock = \Closure::fromCallable( $clock ?? static fn(): float => microtime( true ) );
	}

	/** A stream that writes to the HTTP answer. */
	public static function http(): self {
		return new self(
			static function ( int $status ): void {
				while ( ob_get_level() ) {
					ob_end_clean();
				}
				http_response_code( $status );
				header( 'Content-Type: ' . self::TYPE );
				header( 'Cache-Control: no-store' );
				header( 'X-Content-Type-Options: nosniff' );
			},
			static function ( string $s ): void {
				echo $s; // phpcs:ignore WordPress.Security.EscapeOutput
				flush();
			}
		);
	}

	public function refuse( int $status, string $code, string $why ): void {
		( $this->start )( $status );
		( $this->emit )( self::MAGIC );
		$this->frame( 'refused', array( 'refused' => $code, 'why' => $why ) );
	}

	public function unavailable( string $why ): void {
		( $this->start )( 503 );
		( $this->emit )( self::MAGIC );
		$this->frame( 'unavailable', array( 'why' => $why ) );
	}

	private function frame( string $type, array $body ): void {
		( $this->emit )( Out::json( array( $type => (object) $body ) ) . "\n" );
	}

	/**
	 * Why a stream request doesn't meet stream.request, or null. Checked here by hand, as the contract says, because
	 * stream.php runs without the plugin's contract checker.
	 */
	public static function invalid( $req ): ?string {
		if ( ! is_array( $req ) || array_is_list( $req ) && $req ) {
			return 'The body is not a JSON object.';
		}
		if ( array_diff( array_keys( $req ), array( 'pull', 'release', 'list', 'want', 'from', 'seconds', 'part_max' ) ) ) {
			return 'Only pull or release, list, want, from, seconds and part_max are understood.';
		}
		if ( isset( $req['release'] ) ) {
			if ( isset( $req['pull'] ) || ! is_string( $req['release'] ) || ! preg_match( Push::RELEASE_RE, $req['release'] ) || 'kept' !== ( $req['list'] ?? null ) ) {
				return 'A release is read as list "kept", and names no pull.';
			}
			$req['pull'] = 'pull_00000000000000000000000000'; // the checks below are the same
			$req['list'] = 'pull';
		}
		if ( isset( $req['part_max'] ) && ( ! is_int( $req['part_max'] ) || $req['part_max'] < self::PART_MIN || $req['part_max'] > self::PART_MAX ) ) {
			return 'part_max is a whole number of bytes, from ' . self::PART_MIN . ' to ' . self::PART_MAX . '.';
		}
		if ( ! is_string( $req['pull'] ?? null ) || ! preg_match( Pull::ID_RE, $req['pull'] ) ) {
			return 'No pull named.';
		}
		if ( ! in_array( $req['list'] ?? null, array( 'pull', 'files' ), true ) ) {
			return 'list is "pull" or "files".';
		}
		if ( isset( $req['want'] ) ) {
			if ( ! is_array( $req['want'] ) || ! $req['want'] || ! array_is_list( $req['want'] ) || count( $req['want'] ) > self::MAX_RANGES ) {
				return 'want is a list of at most ' . self::MAX_RANGES . ' index ranges.';
			}
			foreach ( $req['want'] as $r ) {
				if ( ! is_array( $r ) || 2 !== count( $r ) || ! is_int( $r[0] ?? null ) || ! is_int( $r[1] ?? null ) || $r[0] < 0 || $r[1] < $r[0] ) {
					return 'Each range in want is [first, last], whole numbers, first <= last.';
				}
			}
		}
		if ( isset( $req['from'] ) ) {
			$f = $req['from'];
			if ( ! is_array( $f ) || array_diff( array_keys( $f ), array( 'i', 'offset' ) ) || ! is_int( $f['i'] ?? null ) || ! is_int( $f['offset'] ?? null ) || $f['i'] < 0 || $f['offset'] < 0 ) {
				return 'from is {i, offset}, whole numbers.';
			}
		}
		if ( isset( $req['seconds'] ) && ( ! is_int( $req['seconds'] ) && ! is_float( $req['seconds'] ) || $req['seconds'] < 1 ) ) {
			return 'seconds is a number, at least 1.';
		}
		return null;
	}

	/** The seconds this answer may run: the budget asked (capped), inside the host's own limit where it can't be raised. */
	public static function budget( $asked ): float {
		$s   = min( max( (float) ( $asked ?? self::SECONDS ), 1 ), self::MAX_SECONDS );
		$max = (int) ini_get( 'max_execution_time' );
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $max > 0 && (int) ini_get( 'max_execution_time' ) === $max ) {
			$s = min( $s, max( 1, $max - 5 ) );
		}
		return $s;
	}

	/** Answers a stream request: the raw body and the X-MW-Token header. */
	public function serve( string $body, string $token ): void {
		Out::quietly( fn() => $this->answer( $body, $token ) );
	}

	private function answer( string $body, string $token ): void {
		global $wpdb;
		$no_token = "No pull has this token.";
		if ( ! preg_match( self::TOKEN_RE, $token ) ) {
			$this->refuse( 403, 'bad_token', $no_token );
			return;
		}
		$req = json_decode( $body, true, 8 );
		$bad = self::invalid( $req );
		if ( null !== $bad ) {
			$this->refuse( 400, 'malformed', $bad );
			return;
		}
		if ( isset( $req['release'] ) ) {
			$r = $wpdb->get_row( $wpdb->prepare( 'SELECT state, read_token_hash, read_token_until FROM ' . $wpdb->prefix . 'mw_release_list WHERE release_id = %s', $req['release'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! is_array( $r ) || null === $r['read_token_hash'] || ! hash_equals( (string) $r['read_token_hash'], hash( 'sha256', $token ) ) || (int) strtotime( $r['read_token_until'] . ' UTC' ) <= time() ) {
				$this->refuse( 403, 'bad_token', 'No release has this token.' );
				return;
			}
			$base = PrivateDir::path( false );
			$dir  = '' === $base ? '' : "{$base}/release-{$req['release']}/kept";
			if ( '' === $dir || ! is_dir( $dir ) || is_link( $dir ) ) {
				$this->refuse( 403, 'not_ready', "The release's kept files are gone." );
				return;
			}
			$this->send( $req, $dir, array() );
			return;
		}
		$p = $wpdb->get_row( $wpdb->prepare( 'SELECT state, token_hash, root, change_mark FROM ' . Schema::pulls() . ' WHERE pull_id = %s', $req['pull'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! is_array( $p ) || null === $p['token_hash'] || ! hash_equals( (string) $p['token_hash'], hash( 'sha256', $token ) ) ) {
			$this->refuse( 403, 'bad_token', $no_token ); // the same answer whether the pull isn't there or the token isn't its
			return;
		}
		$base = PrivateDir::path( false );
		$dir  = '' === $base ? '' : "{$base}/pull-{$req['pull']}";
		if ( 'ready' !== $p['state'] || '' === $dir || ! is_dir( $dir ) || '' === (string) $p['root'] ) {
			$this->refuse( 403, 'not_ready', "The pull isn't ready, or its files are gone." );
			return;
		}
		if ( ! Changes::unchanged( (string) $p['change_mark'] ) ) {
			$this->refuse( 409, 'site_changed', 'The site has changed since this pull was made: make a new pull.' );
			return;
		}
		$roots = json_decode( (string) $p['root'], true );
		$this->send( $req, $dir, is_array( $roots ) ? $roots : array() );
	}

	/**
	 * Sends the entries wanted, from where the request resumes, until done or out of time.
	 *
	 * @param array<string, ?string> $roots The pull's roots, by name (Layout::roots()).
	 */
	public function send( array $req, string $dir, array $roots ): void {
		$list = (string) $req['list'];
		if ( 'kept' === $list ) {
			$index = null;
			$count = 1 + max( array_merge( array( -1 ), array_map( 'intval', array_filter( (array) scandir( $dir ), 'ctype_digit' ) ) ) );
		} elseif ( 'pull' === $list ) {
			$index = null;
			$count = count( Pull::OUTPUTS );
		} else {
			$index = FilesIndex::open( $dir );
			if ( null === $index ) {
				$this->refuse( 403, 'not_ready', 'This pull has no file list.' );
				return;
			}
			if ( ! $index->current() ) {
				$this->refuse( 403, 'not_ready', 'This pull was made by an older version of the plugin: make a new pull.' );
				return;
			}
			$count = $index->count();
		}
		$ranges = self::ranges( (array) ( $req['want'] ?? array( array( 0, PHP_INT_MAX ) ) ), $count );
		$from   = array( (int) ( $req['from']['i'] ?? 0 ), (int) ( $req['from']['offset'] ?? 0 ) );
		$limit  = self::budget( $req['seconds'] ?? null );
		$t0     = ( $this->clock )();
		$parts  = 0;
		( $this->start )( 200 );
		( $this->emit )( self::MAGIC );
		foreach ( $ranges as [ $a, $b ] ) {
			for ( $i = max( $a, $from[0] ); $i <= $b; $i++ ) {
				$off  = $i === $from[0] ? $from[1] : 0;
				$base = array( 'list' => $list, 'i' => $i );
				if ( $parts > 0 && ( $this->clock )() - $t0 >= $limit ) {
					$this->frame( 'more', array( 'from' => array( 'i' => $i, 'offset' => $off ) ) );
					return;
				}
				if ( 'kept' === $list ) {
					$entry = array( null, (string) $i, null, null );
					$abs   = "{$dir}/{$i}";
					$abs   = is_file( $abs ) && ! is_link( $abs ) ? $abs : null;
				} elseif ( 'pull' === $list ) {
					$entry = array( null, Pull::OUTPUTS[ $i ], null, null );
					$abs   = "{$dir}/" . Pull::OUTPUTS[ $i ];
					$abs   = is_file( $abs ) && ! is_link( $abs ) ? $abs : null;
				} else {
					try {
						$entry = $index->entry( $i );
					} catch ( \UnexpectedValueException $e ) {
						return; // a damaged list, part-way: the answer ends without end or more, so the caller can't take it as whole
					}
					$rel   = null === $entry ? null : FileList::bytes( $entry[1] );
					$root  = null === $entry ? null : ( $roots[ (string) $entry[0] ] ?? null );
					$abs   = null === $rel || ! is_string( $root ) || preg_match( '#(^|/)\.\.?(/|$)#', rtrim( $rel, '/' ) ) ? null : $root . '/' . rtrim( $rel, '/' );
				}
				if ( null === $abs ) {
					$this->frame( 'gone', $base );
					continue;
				}
				$named = 'files' !== $list ? array( 'path' => $entry[1] ) : array( 'root' => $entry[0], 'path' => $entry[1] );
				clearstatcache();
				if ( 'files' === $list && str_ends_with( (string) FileList::bytes( $entry[1] ), '/' ) ) { // an empty folder: a part of length 0, so the receiver makes it
					if ( null === Layout::resolve( (string) $root, (string) $rel ) || ! is_dir( $abs ) ) {
						$this->frame( 'gone', $base );
						continue;
					}
					$this->frame( 'part', $base + $named + array( 'size' => 0, 'mtime' => (int) filemtime( $abs ), 'mode' => self::mode( $abs ), 'offset' => 0, 'length' => 0 ) );
					$this->frame( 'sum', array( 'crc32' => hash( 'crc32b', '' ) ) );
					++$parts;
					continue;
				}
				$lst = 'files' === $list && null === Layout::resolve( (string) $root, (string) $rel ) ? false : @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$fh  = false !== $lst && 0100000 === ( $lst['mode'] & 0170000 ) ? @fopen( $abs, 'rbn' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( false === $fh ) {
					$this->frame( 'gone', $base );
					continue;
				}
				$opened = fstat( $fh );
				if ( false === $opened || 0100000 !== ( $opened['mode'] & 0170000 ) || $opened['dev'] !== $lst['dev'] || $opened['ino'] !== $lst['ino'] || ( 'files' === $list && ! self::same( $fh, (string) $root, (string) $rel ) ) ) {
					fclose( $fh );
					$this->frame( 'gone', $base );
					continue;
				}
				stream_set_blocking( $fh, true ); // a regular file now: read it as one
				$listed = 'files' === $list ? array( (int) $entry[2], (int) $entry[3], (int) $entry[5], (int) $entry[6], (int) $entry[7] ) : null; // size, mtime, ctime, inode, device
				do {
					clearstatcache();
					$st   = fstat( $fh );
					$size = (int) $st['size'];
					$now  = array( $size, (int) $st['mtime'], (int) $st['ctime'], (int) $st['ino'], (int) $st['dev'] ); // the open file's own: no path can stand in for it
					if ( ( null !== $listed && $now !== $listed ) || $off > $size ) {
						$this->frame( 'changed', $base ); // no longer the file the pull listed
						break;
					}
					if ( $parts > 0 && ( $this->clock )() - $t0 >= $limit ) {
						fclose( $fh );
						$this->frame( 'more', array( 'from' => array( 'i' => $i, 'offset' => $off ) ) );
						return;
					}
					$len = (int) min( $size - $off, $this->part_max, (int) ( $req['part_max'] ?? self::PART_MAX ) );
					$this->frame( 'part', $base + $named + array( 'size' => $size, 'mtime' => (int) $st['mtime'], 'mode' => sprintf( '%04o', $st['mode'] & 0777 ), 'offset' => $off, 'length' => $len ) );
					fseek( $fh, $off );
					$h    = hash_init( 'crc32b' );
					$left = $len;
					while ( $left > 0 ) {
						$piece = (string) fread( $fh, (int) min( self::PIECE, $left ) );
						if ( '' === $piece ) {
							break;
						}
						hash_update( $h, $piece );
						( $this->emit )( $piece );
						$left -= strlen( $piece );
					}
					if ( $left > 0 ) { // it shrank while being read: keep the part's length, and say so
						( $this->emit )( str_repeat( "\0", $left ) );
						$this->frame( 'changed', $base );
						break;
					}
					clearstatcache();
					$after = fstat( $fh );
					if ( array( (int) $after['size'], (int) $after['mtime'], (int) $after['ctime'], (int) $after['ino'], (int) $after['dev'] ) !== $now ) {
						$this->frame( 'changed', $base ); // written to while the part was read: a torn read is never delivered as complete
						break;
					}
					$this->frame( 'sum', array( 'crc32' => hash_final( $h ) ) );
					$off += $len;
					++$parts;
				} while ( $off < $size );
				fclose( $fh );
			}
		}
		$this->frame( 'end', array() );
	}

	/** Index ranges, inclusive, clipped to the list and merged, in order. @return array<int, array{0: int, 1: int}> */
	public static function ranges( array $want, int $count ): array {
		$r = array();
		foreach ( $want as [ $a, $b ] ) {
			$b = min( (int) $b, $count - 1 );
			if ( (int) $a <= $b ) {
				$r[] = array( (int) $a, $b );
			}
		}
		usort( $r, static fn( $x, $y ) => $x[0] <=> $y[0] );
		$out = array();
		foreach ( $r as [ $a, $b ] ) {
			if ( $out && $a <= $out[ count( $out ) - 1 ][1] + 1 ) {
				$out[ count( $out ) - 1 ][1] = max( $out[ count( $out ) - 1 ][1], $b );
			} else {
				$out[] = array( $a, $b );
			}
		}
		return $out;
	}

	/**
	 * Whether an open file is a regular file that its path still resolves to, inside its root, through no link. Path
	 * checks only: a swap and a swap back between them can pass, so the open file is also held to the pull's listing.
	 */
	private static function same( $fh, string $root, string $rel ): bool {
		$resolved = Layout::resolve( $root, $rel ); // clears the stat and realpath caches first
		$open     = fstat( $fh );
		$there    = null === $resolved ? false : @stat( $resolved ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false !== $open && false !== $there && 0100000 === ( $open['mode'] & 0170000 )
			&& $open['dev'] === $there['dev'] && $open['ino'] === $there['ino'];
	}

	private static function mode( string $path ): string {
		return sprintf( '%04o', ( (int) @fileperms( $path ) ) & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/** WordPress's loader, from the plugin's folder up: the usual layout, and Bedrock's wp/ beside the content folder. */
	public static function find_wp_load( string $from ): ?string {
		$d = $from;
		for ( $n = 0; $n < 6; $n++ ) {
			$d = dirname( $d );
			foreach ( array( "{$d}/wp-load.php", "{$d}/wp/wp-load.php" ) as $f ) {
				if ( is_file( $f ) ) {
					return $f;
				}
			}
		}
		return null;
	}
}
