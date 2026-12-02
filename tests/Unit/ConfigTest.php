<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Pull\Config;
use PHPUnit\Framework\TestCase;

/** A move pull's config.json from a wp-config.php, tokenised and never run. */
final class ConfigTest extends TestCase {

	const SOURCE = <<<'PHP'
<?php
// A test wp-config.php: literal and non-literal defines, the install's own, and some that only look like defines.
define( 'DB_NAME', 'site_db' );
define( 'DB_PASSWORD', getenv( 'DB_PASSWORD' ) );
define('AUTH_KEY',         'a$b\'c\\d "e"');
define( "SECURE_AUTH_SALT", "tab\there \x41\u{263A} \$x" );
\define( 'WP_MEMORY_LIMIT', '256M' );
define( 'WP_POST_REVISIONS', 5 );
define( 'NEGATIVE', -3 );
define( 'RATIO', 1.5 );
define( 'MASK', 0755 );
define( 'HEX', 0x1F );
define( 'BIG', 1_000 );
define( 'DISALLOW_FILE_EDIT', TRUE );
define( 'WP_CACHE_KEY_SALT', null );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_LOG', '/var/log/wp/debug.log' );
define( 'WP_ENVIRONMENT_TYPE', getenv( 'WP_ENV' ) ?: 'production' );
define( 'JOINED', 'a' . 'b' );
define( 'INTERPOLATED', "x{$table_prefix}" );
define( 'TWICE', 'one' );
if ( ! defined( 'TWICE' ) ) { define( 'TWICE', 'two' ); }
define( 'SAME_TWICE', 7 );
define( 'SAME_TWICE', 7 );
define( 'WP_CONTENT_DIR', __DIR__ . '/content' );
define( 'WP_CONTENT_URL', 'https://example.org/content' );
define( 'UPLOADS', 'media' );
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_HOME', 'https://example.org' );
define( 'CASE_ARG', 'x', true );
// define( 'COMMENTED', 'out' );
/* define( 'BLOCK', 'out' ); */
$config->define( 'METHOD', 'no' );
Thing::define( 'STATIC_CALL', 'no' );
define( $name, 'not named' );
$table_prefix = 'site_';
require_once ABSPATH . 'wp-settings.php';
PHP;

	public function test_literal_defines_are_carried_and_the_rest_named_or_left_out(): void {
		$c = Config::parse( self::SOURCE );
		$this->assertSame( 'site_', $c['table_prefix'] );
		$this->assertSame(
			array(
				'AUTH_KEY'           => 'a$b\'c\\d "e"',
				'SECURE_AUTH_SALT'   => "tab\there A\u{263A} \$x",
				'WP_MEMORY_LIMIT'    => '256M',
				'WP_POST_REVISIONS'  => 5,
				'NEGATIVE'           => -3,
				'RATIO'              => 1.5,
				'MASK'               => 0755,
				'HEX'                => 31,
				'BIG'                => 1000,
				'DISALLOW_FILE_EDIT' => true,
				'WP_CACHE_KEY_SALT'  => null,
				'WP_DEBUG'           => false,
				'SAME_TWICE'         => 7,
				'CASE_ARG'           => 'x',
			),
			(array) $c['constants']
		);
		$this->assertSame( array( 'WP_ENVIRONMENT_TYPE', 'JOINED', 'INTERPOLATED', 'TWICE' ), $c['not_literal'] );
		foreach ( array( 'DB_NAME', 'DB_PASSWORD', 'WP_DEBUG_LOG', 'WP_CONTENT_DIR', 'WP_CONTENT_URL', 'UPLOADS', 'ABSPATH', 'WP_HOME', 'COMMENTED', 'BLOCK', 'METHOD', 'STATIC_CALL' ) as $gone ) {
			$this->assertArrayNotHasKey( $gone, (array) $c['constants'], $gone );
			$this->assertNotContains( $gone, $c['not_literal'], $gone );
		}
	}

	public function test_a_debug_log_set_to_true_is_carried_and_a_prefix_that_isnt_a_literal_is_null(): void {
		$c = Config::parse( "<?php\ndefine( 'WP_DEBUG_LOG', true );\n\$table_prefix = getenv( 'PREFIX' );\n" );
		$this->assertSame( array( 'WP_DEBUG_LOG' => true ), (array) $c['constants'] );
		$this->assertNull( $c['table_prefix'] );
		$this->assertSame( array(), $c['not_literal'] );
	}

	public function test_the_file_is_read_whole_and_meets_its_contract_or_says_why_it_wasnt(): void {
		$contracts = new Contracts( dirname( __DIR__, 2 ) . '/contracts' );
		$file      = tempnam( sys_get_temp_dir(), 'mw-config-' );
		file_put_contents( $file, self::SOURCE . "\ndefine( 'LATIN1', \"caf\\xe9\" );\n" );
		$c = json_decode( (string) json_encode( Config::read( $file ) ) );
		$this->assertTrue( $contracts->check( 'files/config', $c )['ok'], $contracts->check( 'files/config', $c )['errors'] );
		$this->assertSame( 'read', $c->wp_config );
		$this->assertContains( 'LATIN1', $c->not_literal, "a string JSON can't carry is named" );
		$this->assertStringNotContainsString( sys_get_temp_dir(), (string) json_encode( $c ), 'no path' );

		file_put_contents( $file, '<?php define( "BIG", "' . str_repeat( 'x', Config::MAX ) . '" );' );
		$this->assertSame( 'unreadable', Config::read( $file )['wp_config'] );
		unlink( $file );
		$missing = Config::read( null );
		$this->assertSame( 'missing', $missing['wp_config'] );
		$this->assertTrue( $contracts->check( 'files/config', json_decode( (string) json_encode( $missing ) ) )['ok'] );
	}
}
