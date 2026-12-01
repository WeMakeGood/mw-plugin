<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Ids;
use PHPUnit\Framework\TestCase;

final class IdsTest extends TestCase {

	public function test_an_id_is_its_prefix_and_a_uuidv7_in_26_characters_of_crockford_base32(): void {
		$ms = 1764583200123;
		$id = Ids::make( 'pull', $ms );
		$this->assertMatchesRegularExpression( '/^pull_[0-7][0-9A-HJKMNP-TV-Z]{25}$/', $id );
		$this->assertSame( $ms, Ids::ms( $id ) );
		// Decoded back to 128 bits: version 7 and variant 0b10 where RFC 9562 puts them.
		$bits = '';
		foreach ( str_split( substr( $id, 5 ) ) as $c ) {
			$bits .= str_pad( decbin( strpos( Ids::ALPHABET, $c ) ), 5, '0', STR_PAD_LEFT );
		}
		$bits = substr( $bits, 2 );
		$this->assertSame( '0111', substr( $bits, 48, 4 ) );
		$this->assertSame( '10', substr( $bits, 64, 2 ) );
		$this->assertNotSame( $id, Ids::make( 'pull', $ms ) );
		$this->assertLessThan( Ids::make( 'pull', $ms + 1 ), $id, 'IDs sort by when they were made' );
	}

	public function test_the_encoding_matches_the_platforms_for_a_known_value(): void {
		// 2^127 - 1: all ones but the top bit, after the two zero bits base32 adds in front.
		$this->assertSame( '3ZZZZZZZZZZZZZZZZZZZZZZZZZ', Ids::encode( "\x7f" . str_repeat( "\xff", 15 ) ) );
		$this->assertSame( '00000000000000000000000001', Ids::encode( str_repeat( "\0", 15 ) . "\x01" ) );
	}
}
