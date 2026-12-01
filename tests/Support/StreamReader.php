<?php
namespace ManagedWord\Tests\Support;

/** Reads stream answers back into files, as a caller would: every part's CRC-32 checked, resumed from each more. */
final class StreamReader {

	/** @var array<string, string> path => bytes (when kept) */
	public array $files = array();

	/** @var array<string, array{0: \HashContext, 1: int}> path => running SHA-256 and length */
	private array $sums = array();

	public function __construct( private bool $keep = true ) {}

	/** @return array<string, string> path => SHA-256 of what was received */
	public function sha256(): array {
		$out = array();
		foreach ( $this->sums as $p => [ $ctx ] ) {
			$out[ $p ] = hash_final( hash_copy( $ctx ) );
		}
		return $out;
	}

	/** @var array<int, array> every frame, in order */
	public array $frames = array();

	/** @var string[] every frame's line, as sent (for contract checks: an empty {} stays an object) */
	public array $lines = array();

	public int $answers = 0;

	/**
	 * Parses one answer. Returns ['more', from] or ['end'] or ['refused', frame].
	 */
	public function read( string $answer ): array {
		++$this->answers;
		if ( ! str_starts_with( $answer, "MWSTREAM 1\n" ) ) {
			throw new \RuntimeException( 'Not a stream answer: ' . substr( $answer, 0, 200 ) );
		}
		$pos = strlen( "MWSTREAM 1\n" );
		while ( $pos < strlen( $answer ) ) {
			$nl    = strpos( $answer, "\n", $pos );
			$frame = json_decode( substr( $answer, $pos, $nl - $pos ), true );
			if ( $this->keep ) {
				$this->lines[] = substr( $answer, $pos, $nl - $pos );
			}
			$pos   = $nl + 1;
			if ( $this->keep ) {
				$this->frames[] = $frame;
			}
			$type  = array_key_first( $frame );
			$f     = $frame[ $type ];
			if ( 'part' === $type ) {
				$bytes = substr( $answer, $pos, $f['length'] );
				$pos  += $f['length'];
				$nl    = strpos( $answer, "\n", $pos );
				$sum   = json_decode( substr( $answer, $pos, $nl - $pos ), true );
				if ( $this->keep ) {
					$this->lines[] = substr( $answer, $pos, $nl - $pos );
					$this->frames[] = $sum;
				}
				$pos   = $nl + 1;
				if ( hash( 'crc32b', $bytes ) !== $sum['sum']['crc32'] ) {
					throw new \RuntimeException( 'CRC-32 mismatch at ' . json_encode( $f['path'] ) . " offset {$f['offset']}" );
				}
				$p = ( isset( $f['root'] ) ? "{$f['root']}:" : '' ) . ( is_array( $f['path'] ) ? json_encode( $f['path'] ) : $f['path'] ); // root:path; {base64} for a name that isn't UTF-8
				$this->sums[ $p ] ??= array( hash_init( 'sha256' ), 0 );
				if ( $this->sums[ $p ][1] !== $f['offset'] ) {
					throw new \RuntimeException( "Out of order at {$p}: have {$this->sums[ $p ][1]}, part at {$f['offset']}" );
				}
				hash_update( $this->sums[ $p ][0], $bytes );
				$this->sums[ $p ][1] += strlen( $bytes );
				if ( $this->keep ) {
					$this->files[ $p ] = ( $this->files[ $p ] ?? '' ) . $bytes;
				}
			} elseif ( 'more' === $type ) {
				return array( 'more', $f['from'] );
			} elseif ( 'end' === $type ) {
				return array( 'end' );
			} elseif ( 'refused' === $type || 'unavailable' === $type ) {
				return array( $type, $f );
			}
		}
		throw new \RuntimeException( 'The answer ended without more or end.' );
	}
}
