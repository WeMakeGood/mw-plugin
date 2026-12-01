<?php
/**
 * Record IDs in the platform's form (mw-platform packages/core/src/ids.ts): a type prefix and a UUIDv7 (RFC 9562: a
 * 48-bit millisecond timestamp, version 7, 12 random bits, variant 0b10, 62 random bits), written as 26 characters of
 * Crockford's base32, as in pull_01JDX4A9R2T6Y8B3N5C7D1E0FG. Only the plugin's own records are made here (pulls);
 * every other ID it sees is made elsewhere.
 */

namespace ManagedWord\Plugin;

final class Ids {

	const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/** A new ID of this type, made now (or at $ms, milliseconds since the epoch). */
	public static function make( string $prefix, ?int $ms = null ): string {
		if ( ! preg_match( '/^[a-z][a-z0-9]*$/', $prefix ) ) {
			throw new \InvalidArgumentException( "An ID prefix is lowercase letters and digits: {$prefix}" );
		}
		$ms    = $ms ?? (int) floor( microtime( true ) * 1000 );
		$bytes = substr( pack( 'J', $ms ), 2 ) . random_bytes( 10 ); // 6 bytes of time, then 10 random
		$bytes[6] = chr( 0x70 | ( ord( $bytes[6] ) & 0x0f ) );     // version 7
		$bytes[8] = chr( 0x80 | ( ord( $bytes[8] ) & 0x3f ) );     // variant 0b10
		return $prefix . '_' . self::encode( $bytes );
	}

	/** 16 bytes as 26 base32 characters: 130 bits, the top two always zero, so the first character is 0 to 7. */
	public static function encode( string $bytes ): string {
		$bits = '00';
		foreach ( str_split( $bytes ) as $b ) {
			$bits .= str_pad( decbin( ord( $b ) ), 8, '0', STR_PAD_LEFT );
		}
		$out = '';
		foreach ( str_split( $bits, 5 ) as $five ) {
			$out .= self::ALPHABET[ bindec( $five ) ];
		}
		return $out;
	}

	/** When an ID was made, in milliseconds since the epoch. */
	public static function ms( string $id ): int {
		$body = substr( $id, strrpos( $id, '_' ) + 1 );
		$bits = '';
		foreach ( str_split( $body ) as $c ) {
			$bits .= str_pad( decbin( strpos( self::ALPHABET, $c ) ), 5, '0', STR_PAD_LEFT );
		}
		return (int) bindec( substr( $bits, 2, 48 ) );
	}
}
