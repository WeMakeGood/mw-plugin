<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Update\Checks;
use PHPUnit\Framework\TestCase;

/** The update's checks: what passes, and where a redirect from the home page may be followed. */
final class ChecksTest extends TestCase {

	public function test_the_admin_must_answer_200_and_login_may_redirect(): void {
		$this->assertNull( Checks::why( 200, '<html>', '', false ) );
		$this->assertNotNull( Checks::why( 302, '', '', false ), 'a redirect from the admin fails it (to the login, say)' );
		$this->assertNull( Checks::why( 302, '', '', true ), 'the login may redirect' );
		$this->assertNotNull( Checks::why( 200, '<b>Fatal error</b>: x', '', false ) );
		$this->assertNotNull( Checks::why( 0, '', 'no answer (http_request_failed)', false ) );
	}

	public function test_a_redirect_from_home_is_followed_only_on_the_sites_own_host(): void {
		$home = 'https://example.org/blog/';
		$this->assertSame( 'https://example.org/blog/en/', Checks::follow( 'https://example.org/blog/en/', $home ) );
		$this->assertSame( 'https://example.org/en/', Checks::follow( '/en/', $home ), 'a path from the host' );
		$this->assertSame( 'https://example.org/blog/en/', Checks::follow( 'en/', $home ), 'a path from home' );
		$this->assertSame( 'https://example.org/blog/', Checks::follow( 'http://example.org/blog/', $home ), 'its own host by the other scheme' );
		$this->assertNull( Checks::follow( 'https://elsewhere.example/', $home ), 'another host' );
		$this->assertNull( Checks::follow( 'https://example.org.evil.example/', $home ) );
		$this->assertNull( Checks::follow( '//elsewhere.example/x', $home ) );
		$this->assertNull( Checks::follow( 'https://example.org:8443/', $home ), 'another port' );
		$this->assertNull( Checks::follow( '', $home ) );
	}

	public function test_every_check_carries_a_cache_busting_argument(): void {
		$a = Checks::bust( 'https://example.org/?s=x' );
		$b = Checks::bust( 'https://example.org/?s=x' );
		$this->assertMatchesRegularExpression( '#^https://example\.org/\?s=x&mw-check=[0-9a-f]{16}$#', $a );
		$this->assertNotSame( $a, $b );
		$this->assertMatchesRegularExpression( '#^https://example\.org/wp-login\.php\?mw-check=[0-9a-f]{16}$#', Checks::bust( 'https://example.org/wp-login.php' ) );
	}
}
