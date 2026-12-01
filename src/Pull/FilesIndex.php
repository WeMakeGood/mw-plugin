<?php
/**
 * files.json with an index beside it (files.idx: for each entry, its byte offset and length in files.json, two
 * unsigned 64-bit big-endian numbers), so a stream answer reads only the entries it serves instead of decoding the
 * whole list, which on a large site is tens of megabytes per request. files.json stays one JSON array, one entry per
 * line, so the caller reads it as before; files.idx stays in the pull's folder and isn't streamed.
 */

namespace ManagedWord\Plugin\Pull;

final class FilesIndex {

	const ENTRY = 16;

	/** @var resource */
	private $json;
	/** @var resource */
	private $idx;
	private int $count;

	/** Writes files.json and files.idx. @param array<int, array> $entries */
	public static function write( string $json_path, string $idx_path, array $entries ): void {
		$json = Out::open( $json_path );
		$idx  = Out::open( $idx_path );
		$at   = 2;
		Out::write( $json, "[\n", 'files.json' );
		foreach ( $entries as $n => $e ) {
			$line = Out::json( $e );
			Out::write( $json, ( $n ? ",\n" : '' ) . $line, 'files.json' );
			$at += $n ? 2 : 0;
			Out::write( $idx, pack( 'J2', $at, strlen( $line ) ), 'files.idx' );
			$at += strlen( $line );
		}
		Out::write( $json, "\n]\n", 'files.json' );
		Out::close( $json, 'files.json' );
		Out::close( $idx, 'files.idx' );
	}

	/** The index of a pull's folder, or null when it has none. */
	public static function open( string $dir ): ?self {
		$json = @fopen( "{$dir}/files.json", 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$idx  = @fopen( "{$dir}/files.idx", 'rb' );  // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $json || false === $idx ) {
			return null;
		}
		$self        = new self();
		$self->json  = $json;
		$self->idx   = $idx;
		$self->count = intdiv( (int) fstat( $idx )['size'], self::ENTRY );
		return $self;
	}

	public function count(): int {
		return $this->count;
	}

	/** Entry $i, decoded, or null when it's out of range or unreadable. */
	public function entry( int $i ): ?array {
		if ( $i < 0 || $i >= $this->count || 0 !== fseek( $this->idx, $i * self::ENTRY ) ) {
			return null;
		}
		$raw = fread( $this->idx, self::ENTRY );
		if ( false === $raw || self::ENTRY !== strlen( $raw ) ) {
			return null;
		}
		[ , $at, $len ] = unpack( 'J2', $raw ) + array( 1 => 0, 2 => 0 );
		if ( $len < 2 || $len > 65536 || 0 !== fseek( $this->json, $at ) ) {
			return null;
		}
		$e = json_decode( (string) fread( $this->json, $len ), true );
		return is_array( $e ) && 8 === count( $e ) ? $e : null;
	}

	public function __destruct() {
		@fclose( $this->json ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		@fclose( $this->idx );  // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
