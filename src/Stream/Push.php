<?php
/**
 * A push: the stream in reverse (contracts/roles/live/stream.push.frame, stream.push.answer), carrying a release's
 * files into its folder on the site, before the release is applied. POST {plugin}/stream.php (or the fallback route)
 * with the release's token in X-MW-Token and a body that begins "MWSTREAM 1": a push frame naming the release, then
 * parts, each a part frame {n, f, offset, length}, exactly length raw bytes, and a sum frame with their CRC-32; then an
 * end frame. Unit 0 is the release's manifest (release.create takes only its summary); a unit is a file a release's put brings (n), or file f of a code folder it brings (n, f), as its manifest
 * lists them (Manifest::units). The caller sizes its requests (from 1 MB, growing to the site's push_max, which
 * release.create answers); the plugin accepts what fits.
 *
 * A part is kept only when its CRC-32 matches, and only where the unit's bytes so far end (offset at most what's held:
 * a part already held is taken again in place, one past it is refused as a gap). Units are written only in the
 * release's own folder, under names made of their numbers, never a caller's path, with the stream's care: each file is
 * looked at without following links (lstat), a regular file, and the one opened is the one looked at (the same device
 * and inode). A unit whose bytes are all there is checked against its SHA-256 and kept complete, or thrown away whole
 * (sha256) to be pushed again. The answer says how far each unit it touched got, so a push resumes from there; release.get
 * says it for every unit.
 *
 * It runs under SHORTINIT, as the stream does: only $wpdb, get_option and the classes stream.php loads by path.
 */

namespace ManagedWord\Plugin\Stream;

use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Release\Manifest;

final class Push {

	const MAGIC = "MWSTREAM 1\n";

	const RELEASE_RE = '/^(rel|upd)_[0-7][0-9A-HJKMNP-TV-Z]{25}$/'; // a release's, or an update's

	/** The most a push body is ever taken as, whatever the host allows; and what's left for the frames around the bytes. */
	const CAP      = 67108864;
	const OVERHEAD = 65536;

	private \Closure $start;
	private \Closure $emit;

	public function __construct( callable $start, callable $emit ) {
		$this->start = \Closure::fromCallable( $start );
		$this->emit  = \Closure::fromCallable( $emit );
	}

	public static function http(): self {
		return new self(
			static function ( int $status ): void {
				while ( ob_get_level() ) {
					ob_end_clean();
				}
				http_response_code( $status );
				header( 'Content-Type: ' . Stream::TYPE );
				header( 'Cache-Control: no-store' );
				header( 'X-Content-Type-Options: nosniff' );
			},
			static function ( string $s ): void {
				echo $s; // phpcs:ignore WordPress.Security.EscapeOutput
				flush();
			}
		);
	}

	/** Whether a stream body is a push (it begins with the stream's first line) rather than a stream request (JSON). */
	public static function is_push( string $body ): bool {
		return str_starts_with( $body, self::MAGIC );
	}

	/** The largest push body this site takes: post_max_size and a quarter of memory_limit, at most CAP, less OVERHEAD. */
	public static function limit( ?string $post = null, ?string $memory = null ): int {
		$cap = self::CAP;
		$p   = self::bytes( $post ?? (string) ini_get( 'post_max_size' ) );
		$m   = self::bytes( $memory ?? (string) ini_get( 'memory_limit' ) );
		if ( $p > 0 ) {
			$cap = min( $cap, $p );
		}
		if ( $m > 0 ) {
			$cap = min( $cap, intdiv( $m, 4 ) );
		}
		return max( self::OVERHEAD, $cap - self::OVERHEAD );
	}

	/** PHP's shorthand (8M, 1G) as bytes; 0 or less for none. */
	public static function bytes( string $v ): int {
		$v = trim( $v );
		if ( '' === $v ) {
			return 0;
		}
		$n = (int) $v;
		switch ( strtolower( substr( $v, -1 ) ) ) {
			case 'g':
				$n *= 1024;
				// fall through
			case 'm':
				$n *= 1024;
				// fall through
			case 'k':
				$n *= 1024;
		}
		return $n;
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

	/** Answers a push: the raw body and the X-MW-Token header. */
	public function serve( string $body, string $token ): void {
		Out::quietly( fn() => $this->answer( $body, $token ) );
	}

	private function answer( string $body, string $token ): void {
		global $wpdb;
		$no_token = 'No release has this token.';
		if ( ! preg_match( Stream::TOKEN_RE, $token ) ) {
			$this->refuse( 403, 'bad_token', $no_token );
			return;
		}
		if ( strlen( $body ) > self::limit() + self::OVERHEAD ) {
			$this->refuse( 413, 'too_large', 'The push is larger than this site takes (release.create says push_max).' );
			return;
		}
		[ $id, $pos ] = self::head( $body );
		if ( ! is_string( $id ) || ! preg_match( self::RELEASE_RE, $id ) ) {
			$this->refuse( 400, 'malformed', 'A push begins with a push frame naming its release.' );
			return;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT state, token_hash FROM ' . $wpdb->prefix . 'mw_release_list WHERE release_id = %s', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! is_array( $r ) || null === $r['token_hash'] || ! hash_equals( (string) $r['token_hash'], hash( 'sha256', $token ) ) ) {
			$this->refuse( 403, 'bad_token', $no_token ); // the same answer whether the release isn't there or the token isn't its
			return;
		}
		if ( 'created' !== $r['state'] ) {
			$this->refuse( 409, 'release_state', 'The release is ' . preg_replace( '/[^a-z_]/', '', (string) $r['state'] ) . ': files are pushed only before it is applied.' );
			return;
		}
		$base = PrivateDir::path( false );
		$dir  = '' === $base ? '' : "{$base}/release-{$id}/in";
		$st   = '' === $dir ? false : @lstat( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $st || 0040000 !== ( $st['mode'] & 0170000 ) ) {
			$this->refuse( 409, 'release_state', "The release's folder is gone." );
			return;
		}
		$table = $wpdb->prefix . 'mw_release_units';
		$this->receive(
			$body,
			$pos,
			$dir,
			static function ( array $named ) use ( $wpdb, $table, $id ): array { // only the units this push names
				$out = array();
				foreach ( array_chunk( $named, 500 ) as $chunk ) {
					$in = implode( ',', array_map( static fn( $u ) => '(' . (int) $u[0] . ',' . (int) $u[1] . ')', $chunk ) );
					foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT n, f, size, sha256 FROM {$table} WHERE release_id = %s AND (n, f) IN ({$in})", $id ), ARRAY_N ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL
						$out[ Manifest::unit_name( (int) $r[0], -1 === (int) $r[1] ? null : (int) $r[1] ) ] = "{$r[2]}:{$r[3]}";
					}
				}
				return $out;
			},
			static fn( array $got ) => self::record( $wpdb, $table, $id, $got )
		);
	}

	/**
	 * The release a push names in its first frame, and where its parts begin: [ ID or null, offset ]. Any ID's form is
	 * the caller's to check (a release's here, a restore's in restore.php).
	 *
	 * @return array{0: ?string, 1: int}
	 */
	public static function head( string $body ): array {
		$pos  = strlen( self::MAGIC );
		$head = self::line( $body, $pos );
		$id   = is_array( $head ) && is_array( $head['push'] ?? null ) && 1 === count( $head ) && array( 'release' ) === array_keys( $head['push'] ) ? $head['push']['release'] : null;
		return array( is_string( $id ) ? $id : null, $pos );
	}

	/**
	 * Records how far units got ([ n, f, have, complete ] each), only ever forward: a unit complete stays complete, and
	 * a smaller count read by a slower push at once never replaces a larger one.
	 */
	public static function record( $wpdb, string $table, string $id, array $got ): void {
		foreach ( self::record_sql( $table, (string) $wpdb->prepare( '%s', $id ), $got ) as $sql ) {
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
	}

	/**
	 * record()'s statements, for any connection: $id is the release's ID as a quoted SQL literal.
	 *
	 * @return string[]
	 */
	public static function record_sql( string $table, string $id, array $got ): array {
		$out   = array();
		$whole = array();
		foreach ( $got as [ $n, $f, $have, $complete ] ) {
			if ( $complete ) {
				$whole[] = '(' . (int) $n . ',' . (int) $f . ')';
			} else {
				$out[] = "UPDATE {$table} SET have = " . (int) $have . " WHERE release_id = {$id} AND n = " . (int) $n . ' AND f = ' . (int) $f . ' AND complete = 0 AND have < ' . (int) $have;
			}
		}
		foreach ( array_chunk( $whole, 500 ) as $chunk ) {
			$out[] = "UPDATE {$table} SET have = size, complete = 1 WHERE release_id = {$id} AND complete = 0 AND (n, f) IN (" . implode( ',', $chunk ) . ')';
		}
		return $out;
	}

	/**
	 * Takes a push's parts, from $pos (after its push frame), into a release's incoming folder, and answers how far each
	 * unit it touched got. Only the units the push names are looked up; a part's bytes are read from the body in pieces,
	 * never copied out whole.
	 *
	 * @param \Closure  $lookup     fn( array $named ): array, the release's units for these [ n, f ] (f -1 for none),
	 *                              by unit name (Manifest::unit_name), each "size:sha256"; units it hasn't are left out.
	 * @param ?\Closure $progressed fn( array $got ): void, told how far each unit touched got: [ n, f, have, complete ].
	 */
	public function receive( string $body, int $pos, string $dir, \Closure $lookup, ?\Closure $progressed = null ): void {
		$units = $lookup( self::named( $body, $pos ) ); // only the units this push names, looked up together
		( $this->start )( 200 );
		( $this->emit )( self::MAGIC );
		$touched = array();
		while ( $pos < strlen( $body ) ) {
			$frame = self::line( $body, $pos );
			if ( is_array( $frame ) && array( 'end' ) === array_keys( $frame ) ) {
				break;
			}
			$p = is_array( $frame ) && 1 === count( $frame ) ? ( $frame['part'] ?? null ) : null;
			if ( ! is_array( $p ) || array_diff( array_keys( $p ), array( 'n', 'f', 'offset', 'length' ) ) || ! is_int( $p['n'] ?? null ) || ! is_int( $p['offset'] ?? null ) || ! is_int( $p['length'] ?? null )
				|| ( isset( $p['f'] ) && ! is_int( $p['f'] ) ) || $p['n'] < 0 || $p['offset'] < 0 || $p['length'] < 0 ) {
				$this->frame( 'rejected', array( 'why' => 'malformed' ) );
				break; // nothing after a frame that can't be read can be placed
			}
			$name  = Manifest::unit_name( $p['n'], $p['f'] ?? null );
			$named = array( 'n' => $p['n'] ) + ( isset( $p['f'] ) ? array( 'f' => $p['f'] ) : array() );
			$start = $pos;
			$whole = strlen( $body ) - $pos >= $p['length'];
			$pos  += $p['length'];
			$sum   = $whole ? self::line( $body, $pos ) : null;
			if ( ! $whole || ! is_array( $sum ) || ! is_string( $sum['sum']['crc32'] ?? null ) ) {
				$this->frame( 'rejected', $named + array( 'offset' => $p['offset'], 'why' => 'cut_off' ) );
				break;
			}
			if ( ! isset( $units[ $name ] ) ) {
				$this->frame( 'rejected', $named + array( 'offset' => $p['offset'], 'why' => 'unknown' ) );
				continue;
			}
			[ $size, $sha ]   = explode( ':', $units[ $name ], 2 );
			$u                = array( 'size' => (int) $size, 'sha256' => $sha );
			$touched[ $name ] = true;
			if ( ! hash_equals( self::crc( $body, $start, $p['length'] ), strtolower( $sum['sum']['crc32'] ) ) ) {
				$this->frame( 'rejected', $named + array( 'offset' => $p['offset'], 'why' => 'crc' ) );
				continue;
			}
			$why = $this->put( $dir, $name, $u, $p['offset'], $body, $start, $p['length'] );
			if ( '' !== $why ) {
				$this->frame( 'rejected', $named + array( 'offset' => $p['offset'], 'why' => $why ) );
			}
		}
		$got = array();
		foreach ( array_keys( $touched ) as $name ) {
			[ $n, $f ]           = array_map( 'intval', explode( '.', $name . '.-1' ) );
			[ $have, $complete ] = self::progress( $dir, (string) $name );
			$got[]               = array( $n, $f, $have, $complete );
			$this->frame( 'have', array( 'n' => $n ) + ( $f >= 0 ? array( 'f' => $f ) : array() ) + array( 'offset' => $have, 'size' => (int) $units[ $name ], 'complete' => $complete ) );
		}
		if ( null !== $progressed && $got ) {
			$progressed( $got );
		}
		$this->frame( 'end', array() );
	}

	/**
	 * The units a push's parts name, in order, read from their frames alone (each part's bytes skipped): [ n, f ], f -1
	 * for a unit that's a whole change's. Stops where the body can't be read on, as receive() does.
	 *
	 * @return array<int, array{0: int, 1: int}>
	 */
	public static function named( string $body, int $pos ): array {
		$out = array();
		while ( $pos < strlen( $body ) ) {
			$frame = self::line( $body, $pos );
			$p     = is_array( $frame ) ? ( $frame['part'] ?? null ) : null;
			if ( ! is_array( $p ) || ! is_int( $p['n'] ?? null ) || ! is_int( $p['length'] ?? null ) || $p['length'] < 0 || ( isset( $p['f'] ) && ! is_int( $p['f'] ) ) ) {
				break;
			}
			$out[ "{$p['n']}." . ( $p['f'] ?? -1 ) ] = array( $p['n'], $p['f'] ?? -1 );
			$pos += $p['length'];
			self::line( $body, $pos ); // its sum
		}
		return array_values( $out );
	}

	/** One line of JSON from $pos (moved past it), decoded; null when it isn't one. */
	private static function line( string $body, int &$pos ) {
		$nl = strpos( $body, "\n", $pos );
		if ( false === $nl || $nl - $pos > 65536 ) {
			$pos = strlen( $body );
			return null;
		}
		$line = substr( $body, $pos, $nl - $pos );
		$pos  = $nl + 1;
		try {
			return json_decode( $line, true, 8, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return null;
		}
	}

	/**
	 * How far a unit got: [ bytes held, whether it's complete (all there and its SHA-256 checked) ].
	 *
	 * @return array{0: int, 1: bool}
	 */
	public static function progress( string $dir, string $name ): array {
		clearstatcache( true );
		foreach ( array( $name => true, "{$name}.part" => false ) as $f => $complete ) {
			$st = @lstat( "{$dir}/{$f}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false !== $st && 0100000 === ( $st['mode'] & 0170000 ) ) {
				return array( (int) $st['size'], $complete );
			}
		}
		return array( 0, false );
	}

	/** The CRC-32 of $length bytes of $body from $start, read a piece at a time. */
	private static function crc( string $body, int $start, int $length ): string {
		$h = hash_init( 'crc32b' );
		for ( $at = 0; $at < $length; $at += 1048576 ) {
			hash_update( $h, substr( $body, $start + $at, min( 1048576, $length - $at ) ) );
		}
		return hash_final( $h );
	}

	/** Writes a part ($length bytes of $body from $start) where its unit's bytes so far end; returns '' or why it wasn't kept. */
	private function put( string $dir, string $name, array $u, int $offset, string $body, int $start, int $length ): string {
		$size = (int) $u['size'];
		[ $have, $complete ] = self::progress( $dir, $name );
		if ( $complete ) {
			return ''; // all there already: a resent part changes nothing
		}
		if ( $offset > $have ) {
			return 'gap';
		}
		if ( $offset + $length > $size ) {
			return 'too_long';
		}
		$part = "{$dir}/{$name}.part";
		clearstatcache( true );
		$was = @lstat( $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $was && 0100000 !== ( $was['mode'] & 0170000 ) ) {
			return 'write_failed'; // something other than our own file is there: never written through
		}
		$fh = @fopen( $part, false === $was ? 'xb' : 'r+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- x: made new, never through a link
		if ( false === $fh ) {
			return 'write_failed';
		}
		$open = fstat( $fh );
		if ( false === $open || 0100000 !== ( $open['mode'] & 0170000 ) || ( false !== $was && ( $open['ino'] !== $was['ino'] || $open['dev'] !== $was['dev'] ) ) ) {
			fclose( $fh );
			return 'write_failed';
		}
		$ok = ftruncate( $fh, $offset ) && 0 === fseek( $fh, $offset );
		for ( $at = 0; $ok && $at < $length; $at += 1048576 ) {
			$piece = substr( $body, $start + $at, min( 1048576, $length - $at ) );
			$ok    = strlen( $piece ) === @fwrite( $fh, $piece ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$ok = $ok && @fflush( $fh ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ok = @fclose( $fh ) && $ok; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $ok ) {
			return 'write_failed';
		}
		if ( $offset + $length === $size ) {
			if ( ! hash_equals( (string) $u['sha256'], (string) hash_file( 'sha256', $part ) ) ) {
				@unlink( $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return 'sha256';
			}
			if ( ! @rename( $part, "{$dir}/{$name}" ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return 'write_failed';
			}
		}
		return '';
	}
}
