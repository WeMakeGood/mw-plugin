<?php
/**
 * Writing a pull's outputs, every write checked: a disk that fills up, or a folder that goes away, fails the pull with
 * a reason instead of leaving a short file marked ready. Every JSON output is encoded with JSON_THROW_ON_ERROR.
 *
 * Messages name the output (database.sql.gz), never its folder: a failure's reason is stored and returned to the
 * caller, and PHP's own warnings, which carry the full path, are kept out of the site's logs (quietly()), since a
 * web-readable debug.log would otherwise show where the private folder is.
 */

namespace ManagedWord\Plugin\Pull;

final class Out {

	const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

	public static function json( $value, int $flags = 0 ): string {
		return json_encode( $value, self::JSON | $flags );
	}

	/** Writes a whole file. */
	public static function put( string $path, string $data ): void {
		$n = @file_put_contents( $path, $data ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( strlen( $data ) !== $n ) {
			throw new Failure( 'write_failed', 'Writing ' . basename( $path ) . ' failed (the disk may be full).' );
		}
	}

	/** @return resource A file opened for writing. */
	public static function open( string $path ) {
		$fh = @fopen( $path, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $fh ) {
			throw new Failure( 'write_failed', 'Opening ' . basename( $path ) . ' failed.' );
		}
		return $fh;
	}

	/** @param resource $fh */
	public static function write( $fh, string $data, string $name ): void {
		if ( '' === $data ) {
			return;
		}
		$n = @fwrite( $fh, $data ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( strlen( $data ) !== $n ) {
			throw new Failure( 'write_failed', "Writing {$name} failed (the disk may be full)." );
		}
	}

	/** @param resource $fh */
	public static function close( $fh, string $name ): void {
		if ( ! @fflush( $fh ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@fclose( $fh ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "Finishing {$name} failed (the disk may be full)." );
		}
		if ( ! @fclose( $fh ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "Finishing {$name} failed (the disk may be full)." );
		}
	}

	/** SHA-256 of a file, read a piece at a time so a long hash can keep the lease ($tick). */
	public static function sha256( string $path, ?\Closure $tick = null ): string {
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $fh ) {
			throw new \RuntimeException( 'Reading ' . basename( $path ) . ' failed.' );
		}
		$ctx = hash_init( 'sha256' );
		while ( ! feof( $fh ) ) {
			$piece = fread( $fh, 8388608 );
			if ( false === $piece ) {
				fclose( $fh );
				throw new \RuntimeException( 'Reading ' . basename( $path ) . ' failed.' );
			}
			hash_update( $ctx, $piece );
			if ( null !== $tick ) {
				$tick();
			}
		}
		fclose( $fh );
		return hash_final( $ctx );
	}

	/** Runs $fn with PHP's warnings and notices kept out of the logs (they carry paths); our own exceptions still rise. */
	public static function quietly( callable $fn ) {
		set_error_handler( static fn(): bool => true, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED );
		try {
			return $fn();
		} finally {
			restore_error_handler();
		}
	}

	/** A message with any of these absolute paths replaced by what they are. @param array<string,string> $paths label => path */
	public static function scrub( string $message, array $paths ): string {
		uasort( $paths, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) ); // the longest first, so a folder inside another is named as itself
		foreach ( $paths as $label => $path ) {
			if ( '' !== $path && '/' !== $path ) {
				$message = str_replace( rtrim( $path, '/' ), "<{$label}>", $message );
			}
		}
		return $message;
	}
}
