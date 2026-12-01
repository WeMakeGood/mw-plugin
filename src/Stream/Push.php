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

	const RELEASE_RE = '/^rel_[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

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
		$pos  = strlen( self::MAGIC );
		$head = self::line( $body, $pos );
		$id   = is_array( $head ) && is_array( $head['push'] ?? null ) && 1 === count( $head ) && array( 'release' ) === array_keys( $head['push'] ) ? $head['push']['release'] : null;
		if ( ! is_string( $id ) || ! preg_match( self::RELEASE_RE, $id ) ) {
			$this->refuse( 400, 'malformed', 'A push begins with a push frame naming its release.' );
			return;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT state, token_hash, units FROM ' . $wpdb->prefix . 'mw_release_list WHERE release_id = %s', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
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
		$this->receive( $body, $pos, $dir, (array) json_decode( (string) $r['units'], true ) );
	}

	/**
	 * Takes a push's parts, from $pos (after its push frame), into a release's incoming folder, and answers how far each
	 * unit it touched got.
	 *
	 * @param array<int, array{n: int, f?: int, size: int, sha256: string}> $list The release's units (Manifest::units).
	 */
	public function receive( string $body, int $pos, string $dir, array $list ): void {
		$units = array();
		foreach ( $list as $u ) {
			$units[ Manifest::unit_name( (int) $u['n'], isset( $u['f'] ) ? (int) $u['f'] : null ) ] = $u;
		}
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
			$bytes = substr( $body, $pos, $p['length'] );
			$pos  += $p['length'];
			$sum   = self::line( $body, $pos );
			if ( strlen( $bytes ) !== $p['length'] || ! is_array( $sum ) || ! is_string( $sum['sum']['crc32'] ?? null ) ) {
				$this->frame( 'rejected', $named + array( 'offset' => $p['offset'], 'why' => 'cut_off' ) );
				break;
			}
			$u = $units[ $name ] ?? null;
			if ( null === $u ) {
				$this->frame( 'rejected', $named + array( 'offset' => $p['offset'], 'why' => 'unknown' ) );
				continue;
			}
			$touched[ $name ] = $named;
			if ( ! hash_equals( hash( 'crc32b', $bytes ), strtolower( $sum['sum']['crc32'] ) ) ) {
				$this->frame( 'rejected', $named + array( 'offset' => $p['offset'], 'why' => 'crc' ) );
				continue;
			}
			$why = $this->put( $dir, $name, $u, $p['offset'], $bytes );
			if ( '' !== $why ) {
				$this->frame( 'rejected', $named + array( 'offset' => $p['offset'], 'why' => $why ) );
			}
		}
		foreach ( $touched as $name => $named ) {
			[ $have, $complete ] = self::progress( $dir, $name );
			$this->frame( 'have', $named + array( 'offset' => $have, 'size' => (int) $units[ $name ]['size'], 'complete' => $complete ) );
		}
		$this->frame( 'end', array() );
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

	/** Writes a part where its unit's bytes so far end; returns '' or why it wasn't kept. */
	private function put( string $dir, string $name, array $u, int $offset, string $bytes ): string {
		$size = (int) $u['size'];
		[ $have, $complete ] = self::progress( $dir, $name );
		if ( $complete ) {
			return ''; // all there already: a resent part changes nothing
		}
		if ( $offset > $have ) {
			return 'gap';
		}
		if ( $offset + strlen( $bytes ) > $size ) {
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
		$ok = ftruncate( $fh, $offset ) && 0 === fseek( $fh, $offset ) && ( '' === $bytes || strlen( $bytes ) === @fwrite( $fh, $bytes ) ) && @fflush( $fh ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ok = @fclose( $fh ) && $ok; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $ok ) {
			return 'write_failed';
		}
		if ( $offset + strlen( $bytes ) === $size ) {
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
