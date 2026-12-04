<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Link;

/**
 * Linking a site for a move, and the move's key revoked by itself: a care site linked for a move keeps care's keys and
 * its link; a site linked as another site refuses the move's link; hosting's key may remove itself (a move's end),
 * care's may not; a key is removed even after the site's address changed.
 */
final class MoveLinkTest extends \WP_UnitTestCase {

	use Signing;

	const MOVE = 'key_01JDX9M0V3K3Y8B3N5C7D1E0FA';

	public function set_up(): void {
		parent::set_up();
		$this->link(); // for care, as Signing links it
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}mw_keys" );
		delete_option( Link::OPTION );
		delete_option( Link::CODE_OPTION );
		remove_all_filters( 'home_url' );
		parent::tear_down();
	}

	private function link_move( string $site ): \WP_REST_Response {
		$this->callers['move'] = array( 'key' => self::MOVE ) + $this->pair();
		$keys = array( array( 'key' => self::MOVE, 'caller' => 'hosting', 'public' => $this->callers['move']['public'], 'ops' => array( 'site.get', 'site.pause', 'site.resume', 'pull.create', 'pull.get', 'pull.delete', 'key.delete' ) ) ); // no site.link: a key it brings needn't keep it
		return $this->send( 'site.link', array( 'code' => Link::new_code( time() ), 'for' => 'hosting', 'keys' => $keys ), self::MOVE, $this->callers['move']['secret'], $site );
	}

	public function test_a_care_site_linked_for_a_move_keeps_cares_keys_and_its_link(): void {
		$link = get_option( Link::OPTION );
		$r    = $this->link_move( self::$site );
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		$this->assertSame( $link, get_option( Link::OPTION ), 'the link is care\'s, as it was' );
		[ $status ] = $this->call( 'care', 'site.get', array() );
		$this->assertSame( 200, $status, 'care\'s key still works' );
		[ $status ] = $this->call( 'move', 'site.get', array() );
		$this->assertSame( 200, $status, 'the move\'s key works' );
	}

	public function test_a_site_linked_as_another_site_is_not_linked_for_a_move_and_keeps_its_link(): void {
		$link = get_option( Link::OPTION );
		$r    = $this->link_move( 'site_01JDX9M0V3K3Y8B3N5C7D1E0FB' );
		$this->assertSame( 403, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		$this->assertSame( $link, get_option( Link::OPTION ) );
		[ $status ] = $this->call( 'care', 'site.get', array() );
		$this->assertSame( 200, $status, 'care\'s key still works' );
	}

	public function test_a_paused_site_links_for_a_move_with_an_answer_in_its_contract(): void {
		update_option( \ManagedWord\Plugin\Pause\Pause::OPTION, wp_json_encode( array( 'since' => time(), 'until' => time() + 600, 'reason' => 'move' ) ), true );
		$r = $this->link_move( self::$site );
		delete_option( \ManagedWord\Plugin\Pause\Pause::OPTION );
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/site.link.response', json_decode( (string) wp_json_encode( $r->get_data()['result'] ), true ) )['ok'] );
	}

	public function test_hosting_adds_only_hostings_keys_never_under_another_callers_id(): void {
		$this->link_move( self::$site );
		$k = array( 'key' => 'key_01JDX9M0V3K3Y8B3N5C7D1E0FB', 'caller' => 'care', 'public' => $this->callers['move']['public'], 'ops' => array( 'site.get' ) );
		[ , $no ] = $this->call( 'move', 'key.create', array( 'keys' => array( $k ) ) );
		$this->assertSame( 'not_allowed', $no['refused'] ?? null, 'not a care key' );
		[ , $no ] = $this->call( 'move', 'key.create', array( 'keys' => array( array( 'caller' => 'hosting', 'key' => $this->callers['care']['key'] ) + $k ) ) );
		$this->assertSame( 'not_allowed', $no['refused'] ?? null, 'not under care\'s key\'s ID' );
		[ $status ] = $this->call( 'care', 'site.get', array() );
		$this->assertSame( 200, $status, 'care\'s key is untouched' );
	}

	public function test_hostings_key_removes_itself_and_cares_cannot(): void {
		$this->link_move( self::$site );
		[ , $no ] = $this->call( 'care', 'key.delete', array( 'keys' => array( $this->callers['care']['key'] ) ) );
		$this->assertSame( 'not_allowed', $no['refused'] ?? null );
		[ , $no ] = $this->call( 'move', 'key.delete', array( 'keys' => array( $this->callers['care']['key'] ) ) );
		$this->assertSame( 'not_allowed', $no['refused'] ?? null, 'hosting removes only hosting\'s keys' );
		// The site's address changed since it was linked (a move's new install answering at the domain now): removing a key is still answered.
		add_filter( 'home_url', static fn() => 'https://alderstreet-moved.example' );
		[ $status, $done ] = $this->call( 'move', 'key.delete', array( 'keys' => array( self::MOVE ) ) );
		$this->assertSame( 200, $status, (string) wp_json_encode( $done ) );
		$this->assertNotContains( self::MOVE, $done['result']['keys'] );
		[ $status, $no ] = $this->call( 'move', 'site.get', array() );
		$this->assertSame( 'unknown_key', $no['refused'] ?? null, 'the move\'s key is gone' );
	}
}
