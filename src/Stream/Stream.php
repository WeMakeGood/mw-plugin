<?php
/**
 * The stream (contracts/roles/live/stream.request, stream.frame): a ready pull's outputs and the files its files.json
 * lists, raw, many to an answer, with a CRC-32 per part. Answered by stream.php under SHORTINIT (no plugins, no
 * theme, so a site's slow start is never paid per request) and by the fallback route /wp-json/managedword/v1/stream
 * where a host refuses direct requests to plugin files. It uses only PHP, $wpdb and get_option.
 *
 * The pull's token (X-MW-Token, 64 hex) is the permission; a token that isn't a pull's, and a pull that isn't there,
 * are refused alike. A path is never taken from a request: entries are named by list and index, the pull's outputs by
 * their place in Pull::OUTPUTS and the site's files by their place in the pull's own files.json, under the root the
 * pull recorded; a file that resolves outside that root, or is a link, is answered as gone.
 *
 * A file that is no longer as files.json lists it (another size or modification time) is answered as changed, before
 * its first part and before each later one, in an answer and on resume: its bytes would no longer be the ones the
 * pull listed. A pull made before the site's change mark moved (Changes) is refused as site_changed.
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
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Schema;

final class Stream {

	const MAGIC    = "MWSTREAM 1\n";
	const TYPE     = 'application/vnd.managedword.stream';
	const TOKEN_RE = '/^[0-9a-f]{64}$/';

	/** The most one part carries: a large file is split into parts by offset. */
	const PART_MAX = 16777216;

	/** Read and written 1 MiB at a time. */
	const PIECE = 1048576;

	/** The time budget when none is asked, and the most honoured. */
	const SECONDS     = 30;
	const MAX_SECONDS = 120;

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
		if ( array_diff( array_keys( $req ), array( 'pull', 'list', 'want', 'from', 'seconds' ) ) ) {
			return 'Only pull, list, want, from and seconds are understood.';
		}
		if ( ! is_string( $req['pull'] ?? null ) || ! preg_match( Pull::ID_RE, $req['pull'] ) ) {
			return 'No pull named.';
		}
		if ( ! in_array( $req['list'] ?? null, array( 'pull', 'files' ), true ) ) {
			return 'list is "pull" or "files".';
		}
		if ( isset( $req['want'] ) ) {
			if ( ! is_array( $req['want'] ) || ! $req['want'] || ! array_is_list( $req['want'] ) || count( $req['want'] ) > 10000 ) {
				return 'want is a list of index ranges.';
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
		if ( Changes::mark() !== (string) $p['change_mark'] ) {
			$this->refuse( 409, 'site_changed', 'The site has changed since this pull was made: make a new pull.' );
			return;
		}
		$this->send( $req, $dir, (string) $p['root'] );
	}

	/** Sends the entries wanted, from where the request resumes, until done or out of time. */
	public function send( array $req, string $dir, string $root ): void {
		$list = (string) $req['list'];
		if ( 'pull' === $list ) {
			$entries = array_map( static fn( $n ) => array( $n, null, null ), Pull::OUTPUTS );
		} else {
			$entries = json_decode( (string) @file_get_contents( "{$dir}/files.json" ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! is_array( $entries ) ) {
				$this->refuse( 403, 'not_ready', 'This pull has no file list.' );
				return;
			}
		}
		$count = count( $entries );
		$want  = array();
		foreach ( (array) ( $req['want'] ?? array( array( 0, max( 0, $count - 1 ) ) ) ) as [ $a, $b ] ) {
			for ( $i = $a; $i <= min( $b, $count - 1 ); $i++ ) {
				$want[ $i ] = true;
			}
		}
		ksort( $want );
		$from  = array( (int) ( $req['from']['i'] ?? 0 ), (int) ( $req['from']['offset'] ?? 0 ) );
		$limit = self::budget( $req['seconds'] ?? null );
		$root  = rtrim( $root, '/' );
		$real  = realpath( $root ) ?: $root; // a root behind a symlink (/var → /private/var) compares as resolved
		$t0    = ( $this->clock )();
		$parts = 0;
		( $this->start )( 200 );
		( $this->emit )( self::MAGIC );
		foreach ( array_keys( $want ) as $i ) {
			if ( $i < $from[0] ) {
				continue;
			}
			$off  = $i === $from[0] ? $from[1] : 0;
			$as   = $entries[ $i ][0];            // the path as files.json carries it (a string, or {base64})
			$rel  = FileList::bytes( $as );
			$base = array( 'list' => $list, 'i' => $i );
			if ( $parts > 0 && ( $this->clock )() - $t0 >= $limit ) {
				$this->frame( 'more', array( 'from' => array( 'i' => $i, 'offset' => $off ) ) );
				return;
			}
			if ( null === $rel ) {
				$this->frame( 'gone', $base );
				continue;
			}
			$abs = 'pull' === $list ? "{$dir}/{$rel}" : "{$root}/{$rel}";
			clearstatcache();
			if ( str_ends_with( $rel, '/' ) ) { // an empty folder: a part of length 0, so the receiver makes it
				$d = rtrim( $abs, '/' );
				if ( ! is_dir( $d ) || is_link( $d ) || ! self::inside( $d, $real ) ) {
					$this->frame( 'gone', $base );
					continue;
				}
				$this->frame( 'part', $base + array( 'path' => $as, 'size' => 0, 'mtime' => (int) filemtime( $d ), 'mode' => self::mode( $d ), 'offset' => 0, 'length' => 0 ) );
				$this->frame( 'sum', array( 'crc32' => hash( 'crc32b', '' ) ) );
				++$parts;
				continue;
			}
			if ( is_link( $abs ) || ! is_file( $abs ) || ( 'files' === $list && ! self::inside( $abs, $real ) ) ) {
				$this->frame( 'gone', $base );
				continue;
			}
			$listed = 'files' === $list ? array( (int) $entries[ $i ][1], (int) $entries[ $i ][2] ) : null;
			$fh     = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $fh ) {
				$this->frame( 'gone', $base );
				continue;
			}
			do {
				clearstatcache();
				$st   = fstat( $fh );
				$size = (int) $st['size'];
				if ( null !== $listed && array( $size, (int) $st['mtime'] ) !== $listed ) {
					$this->frame( 'changed', $base ); // no longer the file the pull listed
					break;
				}
				if ( $off > $size ) {
					$this->frame( 'changed', $base );
					break;
				}
				if ( $parts > 0 && ( $this->clock )() - $t0 >= $limit ) {
					fclose( $fh );
					$this->frame( 'more', array( 'from' => array( 'i' => $i, 'offset' => $off ) ) );
					return;
				}
				$len = (int) min( $size - $off, $this->part_max );
				$this->frame( 'part', $base + array( 'path' => $as, 'size' => $size, 'mtime' => (int) $st['mtime'], 'mode' => sprintf( '%04o', $st['mode'] & 0777 ), 'offset' => $off, 'length' => $len ) );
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
				$this->frame( 'sum', array( 'crc32' => hash_final( $h ) ) );
				$off += $len;
				++$parts;
			} while ( $off < $size );
			fclose( $fh );
		}
		$this->frame( 'end', array() );
	}

	private static function inside( string $path, string $real ): bool {
		$r = realpath( $path );
		return false !== $r && str_starts_with( $r, $real . '/' );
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
