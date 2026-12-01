<?php
/**
 * A gzip file (level 6) written through Out's checked writes. PHP's gzopen stream reports a full disk nowhere (gzwrite
 * counts the bytes it was given, gzclose returns true), so the compression is done here with deflate_add and every
 * compressed byte is written, and checked, as a plain file's.
 */

namespace ManagedWord\Plugin\Pull;

final class Gzip {

	/** @var resource */
	private $fh;
	private \DeflateContext $z;

	public function __construct( string $path, private string $name ) {
		$this->fh = Out::open( $path );
		$z        = deflate_init( ZLIB_ENCODING_GZIP, array( 'level' => 6 ) );
		if ( false === $z ) {
			throw new Failure( 'write_failed', "Compressing {$name} failed." );
		}
		$this->z = $z;
	}

	public function write( string $data ): void {
		if ( '' !== $data ) {
			Out::write( $this->fh, $this->deflate( $data, ZLIB_NO_FLUSH ), $this->name );
		}
	}

	public function close(): void {
		Out::write( $this->fh, $this->deflate( '', ZLIB_FINISH ), $this->name );
		Out::close( $this->fh, $this->name );
	}

	private function deflate( string $data, int $flush ): string {
		$out = deflate_add( $this->z, $data, $flush );
		if ( false === $out ) {
			throw new Failure( 'write_failed', "Compressing {$this->name} failed." );
		}
		return $out;
	}

	/** Lets go of the file without finishing it (after a failure). */
	public function abandon(): void {
		@fclose( $this->fh ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
