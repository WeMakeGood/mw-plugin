<?php
namespace ManagedWord\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use ManagedWord\Plugin\Link;
use PHPUnit\Framework\TestCase;

final class LinkTest extends TestCase {

	private array $options = array();
	private string $home = 'https://alderstreetciviclab.org';

	protected function setUp(): void {
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => $this->options[ $k ] ?? $d );
		Functions\when( 'update_option' )->alias( function ( $k, $v ) { $this->options[ $k ] = $v; return true; } );
		Functions\when( 'delete_option' )->alias( function ( $k ) { unset( $this->options[ $k ] ); return true; } );
		Functions\when( 'home_url' )->alias( fn() => $this->home );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
	}

	public function test_a_code_works_once_and_for_an_hour_and_only_its_hash_is_kept(): void {
		$code = Link::new_code( 1000 );
		$this->assertMatchesRegularExpression( '/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/', $code );
		$this->assertStringNotContainsString( str_replace( '-', '', $code ), (string) json_encode( $this->options ) );
		$this->assertFalse( Link::use_code( 'AAAA-AAAA', 1001 ) );
		$this->assertTrue( Link::use_code( strtolower( $code ), 1001 ) );
		$this->assertFalse( Link::use_code( $code, 1002 ) );
		$late = Link::new_code( 1000 );
		$this->assertFalse( Link::use_code( $late, 1000 + Link::CODE_LIFE + 1 ) );
	}

	public function test_a_site_whose_address_changed_answers_only_site_get_and_site_link(): void {
		$this->options[ Link::OPTION ] = array( 'site' => 'site_01JDX4A9R2T6Y8B3N5C7D1E0FG', 'linked' => '2026-12-02T15:10:00+00:00', 'for' => 'care', 'home' => 'https://www.alderstreetciviclab.org/' );
		$this->assertFalse( Link::home_changed() ); // www and a trailing slash are the same address
		$this->assertFalse( Link::refuses( 'pull.create' ) );
		$this->home = 'https://alderstreet-copy.example';
		$this->assertTrue( Link::home_changed() );
		$this->assertTrue( Link::refuses( 'pull.create' ) );
		$this->assertFalse( Link::refuses( 'site.get' ) );
		$this->assertFalse( Link::refuses( 'site.link' ) );
		$this->assertFalse( Link::refuses( 'key.delete' ) ); // only takes access away: a move's key is revoked after the address changes
	}
}
