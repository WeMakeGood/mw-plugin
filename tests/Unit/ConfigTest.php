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
DEFINE( 'DISALLOW_FILE_EDIT', TRUE );
define( 'WP_CACHE_KEY_SALT', 'shop_' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_LOG', '/var/log/wp/debug.log' );
define( 'WP_ENVIRONMENT_TYPE', getenv( 'WP_ENV' ) ?: 'production' );
define( 'JOINED', 'a' . 'b' );
define( 'INTERPOLATED', "x{$table_prefix}" );
define( 'TWICE', 'one' );
define( 'TWICE', 'two' );
define( 'SAME_TWICE', 7 );
define( 'SAME_TWICE', 7 );
if ( ! defined( 'WP_DEBUG_DISPLAY' ) ) { define( 'WP_DEBUG_DISPLAY', false ); }
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_CONTENT_DIR', __DIR__ . '/content' );
define( 'WP_CONTENT_URL', 'https://example.org/content' );
define( 'UPLOADS', 'media' );
define( 'WP_HOME', 'https://example.org' );
define( 'CASE_ARG', 'x', true );
define( 'NO_VALUE' );
// define( 'COMMENTED', 'out' );
/* define( 'BLOCK', 'out' ); */
$config->define( 'METHOD', 'no' );
require_once __DIR__ . '/shared-config.php';
$table_prefix = 'site_';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP;

	/** Nothing is a path on this server but what starts /srv/old/. */
	private static function parse( string $source ): array {
		return Config::parse( $source, static fn( string $v ): bool => str_starts_with( $v, '/srv/old/' ) );
	}

	private static function why( array $c ): array {
		return array_column( $c['not_literal'], 'why', 'name' );
	}

	public function test_literal_top_level_defines_are_carried_and_the_rest_named_or_left_out(): void {
		$c = self::parse( self::SOURCE );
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
				'WP_CACHE_KEY_SALT'  => 'shop_',
				'WP_DEBUG'           => false,
				'SAME_TWICE'         => 7,
				'WP_DEBUG_DISPLAY'   => false,
				'CASE_ARG'           => 'x',
			),
			(array) $c['constants']
		);
		$this->assertSame( array( 'WP_ENVIRONMENT_TYPE' => 'expression', 'JOINED' => 'expression', 'INTERPOLATED' => 'expression', 'TWICE' => 'redefined', 'NO_VALUE' => 'no_value' ), self::why( $c ) );
		$this->assertSame( array( 'DB_NAME', 'DB_PASSWORD', 'WP_DEBUG_LOG', 'WP_CONTENT_DIR', 'WP_CONTENT_URL', 'UPLOADS', 'WP_HOME', 'ABSPATH' ), $c['left_out'] );
		$this->assertSame( array( array( 'kind' => 'class_define', 'line' => 35, 'name' => 'METHOD' ), array( 'kind' => 'included', 'line' => 36 ) ), $c['not_followed'], "wp-settings.php isn't the site's" );
	}

	/** The cases an independent review tried, each as config.json now gives it. */
	public function test_the_reviewers_cases(): void {
		$cases = array(
			'concat name'     => array( "<?php define( \"DB_PASS\" . \"WORD\", 'secret1' );", array(), array(), array( array( 'kind' => 'name_not_literal', 'line' => 1 ) ), array() ),
			'hex name'        => array( "<?php define( \"DB\\x5fPASSWORD\", 'secret2' );", array(), array(), array(), array( 'DB_PASSWORD' ) ),
			'var value'       => array( "<?php \$p='secret3'; define('DB_PASSWORD', \$p); define('MY_PASS', \$p);", array(), array( 'MY_PASS' => 'expression' ), array(), array( 'DB_PASSWORD' ) ),
			'conditional'     => array( "<?php if ( isset(\$_SERVER['HTTP_X_FORWARDED_PROTO']) ) { define('FORCE_SSL_ADMIN', true); }\nif (\$_SERVER['HTTP_HOST']==='staging.x') define('WP_ENVIRONMENT_TYPE','staging');", array(), array( 'FORCE_SSL_ADMIN' => 'conditional', 'WP_ENVIRONMENT_TYPE' => 'conditional' ), array(), array() ),
			'alt syntax'      => array( "<?php if ( \$x ): define('A', 1); endif; define('B', 2); defined('C') || define('C', 3); \$y ? define('D', 4) : null;", array( 'B' => 2 ), array( 'A' => 'conditional', 'C' => 'conditional', 'D' => 'conditional' ), array(), array() ),
			'twice, same'     => array( "<?php if(!defined('WP_DEBUG')) define('WP_DEBUG', false); define('WP_DEBUG', false);", array( 'WP_DEBUG' => false ), array(), array(), array() ),
			'twice, differs'  => array( "<?php if(!defined('WP_DEBUG')) define('WP_DEBUG', true); define('WP_DEBUG', false);", array(), array( 'WP_DEBUG' => 'conditional' ), array(), array() ),
			'heredoc'         => array( "<?php define('X', <<<EOT\nabc\nEOT);", array(), array( 'X' => 'expression' ), array(), array() ),
			'require only'    => array( "<?php require_once dirname(__DIR__) . '/config/application.php'; require_once ABSPATH . 'wp-settings.php';", array(), array(), array( array( 'kind' => 'included', 'line' => 1 ) ), array() ),
			'Config::define'  => array( "<?php Config::define('AUTH_KEY', 'k'); Config::apply();", array(), array(), array( array( 'kind' => 'class_define', 'line' => 1, 'name' => 'AUTH_KEY' ) ), array() ),
			'const stmt'      => array( "<?php const AUTH_KEY = 'k';", array(), array(), array( array( 'kind' => 'const', 'line' => 1, 'name' => 'AUTH_KEY' ) ), array() ),
			'named args'      => array( "<?php define(constant_name: 'AUTH_KEY', value: 'k');", array(), array(), array( array( 'kind' => 'named_arguments', 'line' => 1, 'name' => 'AUTH_KEY' ) ), array() ),
			'old host'        => array( "<?php define('FS_METHOD','ftpext'); define('FTP_PASS','hostpw'); define('FTP_BASE','/srv/old/public_html/'); define('WPCACHEHOME','/srv/old/public_html/wp-content/plugins/wp-super-cache/'); define('WP_PROXY_PASSWORD','p'); define('MYSQL_SSL_CA','/etc/ssl/ca.pem'); define('WPE_APIKEY','abc'); define('DOMAIN_CURRENT_SITE','old.example.com'); define('WP_REDIS_PASSWORD','r'); define('WP_REDIS_PREFIX','shop'); define('KINSTA_CACHE_ZONE','x'); define('FS_CHMOD_FILE', 0644); define('COOKIEPATH', '/blog/');", array( 'WP_REDIS_PREFIX' => 'shop', 'COOKIEPATH' => '/blog/' ), array(), array(), array( 'FS_METHOD', 'FTP_PASS', 'FTP_BASE', 'WPCACHEHOME', 'WP_PROXY_PASSWORD', 'MYSQL_SSL_CA', 'WPE_APIKEY', 'DOMAIN_CURRENT_SITE', 'WP_REDIS_PASSWORD', 'KINSTA_CACHE_ZONE', 'FS_CHMOD_FILE' ) ),
			'in function'     => array( "<?php function f(){ define('WP_DEBUG', true); }", array(), array( 'WP_DEBUG' => 'conditional' ), array(), array() ),
			'comment inside'  => array( "<?php define('A', 'x' /* c */);", array( 'A' => 'x' ), array(), array(), array() ),
			'prefix concat'   => array( "<?php \$table_prefix = 'wp_' . 'x';", array(), array(), array(), array() ),
			'dollar escaped'  => array( "<?php define('A', \"a\\\$b\");", array( 'A' => 'a$b' ), array(), array(), array() ),
			'case DEFINE'     => array( "<?php DEFINE('AUTH_KEY','k');", array( 'AUTH_KEY' => 'k' ), array(), array(), array() ),
			'value missing'   => array( "<?php define('A');", array(), array( 'A' => 'no_value' ), array(), array() ),
			'parse error'     => array( "<?php define('A', 'b'); }} define('B', 'c');", array( 'A' => 'b', 'B' => 'c' ), array(), array( array( 'kind' => 'parse_error', 'line' => 1 ) ), array() ),
			'getenv'          => array( "<?php define('AUTH_KEY', getenv('AUTH_KEY'));", array(), array( 'AUTH_KEY' => 'expression' ), array(), array() ),
			'big int'         => array( "<?php define('A', 0x7FFFFFFFFFFFFFFFF); define('B', 0777); define('C', 0o17); define('D', 1_000); define('E', 99999999999999999999); define('F', -2.5);", array( 'B' => 511, 'C' => 15, 'D' => 1000, 'F' => -2.5 ), array( 'A' => 'unrepresentable', 'E' => 'unrepresentable' ), array(), array() ),
		);
		foreach ( $cases as $label => [ $src, $constants, $not, $followed, $left ] ) {
			$c = self::parse( $src );
			$this->assertSame( $constants, (array) $c['constants'], "{$label}: constants" );
			$this->assertSame( $not, self::why( $c ), "{$label}: not_literal" );
			$this->assertSame( $followed, $c['not_followed'], "{$label}: not_followed" );
			$this->assertSame( $left, $c['left_out'], "{$label}: left_out" );
			foreach ( array( 'secret1', 'secret2', 'secret3', 'hostpw' ) as $secret ) {
				$this->assertStringNotContainsString( $secret, (string) json_encode( $c ), "{$label}: a left-out value never travels" );
			}
		}
	}

	/** The final review's cases: a ; or a brace inside ( … ) or a string ends no statement, and an early return stops the file. */
	public function test_conditions_reach_past_parentheses_strings_and_an_early_return(): void {
		$cases = array(
			'for'             => '<?php for ($i = 0; $i < 1; $i++) define("A", 1);',
			'closure in if'   => '<?php if ( array_filter( $x, function ( $v ) { return $v; } ) ) define("A", 1);',
			'interpolation'   => '<?php if ( getenv( "X_{$env}" ) ) define("A", 1);',
			'early return'    => '<?php if ( PHP_SAPI === "cli" ) { return; } define("A", 1);',
			'early exit'      => '<?php if ( ! isset( $_SERVER["HTTP_HOST"] ) ) exit; define("A", 1);',
			'heredoc braces'  => "<?php if ( \$x === <<<EOT\n{\$y}\nEOT ) define(\"A\", 1);",
		);
		foreach ( $cases as $label => $src ) {
			$c = self::parse( $src );
			$this->assertSame( array(), (array) $c['constants'], $label );
			$this->assertSame( array( 'A' => 'conditional' ), self::why( $c ), $label );
		}
		$c = self::parse( '<?php function f() { return 1; } $g = function () { exit; }; define("A", 1); $t = "{$x}"; define("B", 2);' );
		$this->assertSame( array( 'A' => 1, 'B' => 2 ), (array) $c['constants'], "a function's return, and a string's braces, end nothing of the file's" );
		$this->assertNull( self::parse( '<?php return; $table_prefix = "a_";' )['table_prefix'] );
	}

	public function test_a_debug_log_set_to_true_is_carried_and_a_prefix_that_isnt_a_top_level_literal_is_null(): void {
		$c = self::parse( "<?php\ndefine( 'WP_DEBUG_LOG', true );\n\$table_prefix = getenv( 'PREFIX' );\n" );
		$this->assertSame( array( 'WP_DEBUG_LOG' => true ), (array) $c['constants'] );
		$this->assertNull( $c['table_prefix'] );
		$this->assertNull( self::parse( "<?php if ( \$x ) { \$table_prefix = 'a_'; }" )['table_prefix'], 'a prefix set conditionally' );
	}

	public function test_the_file_is_read_whole_and_meets_its_contract_or_says_why_it_wasnt(): void {
		$contracts = new Contracts( dirname( __DIR__, 2 ) . '/contracts' );
		$file      = tempnam( sys_get_temp_dir(), 'mw-config-' );
		file_put_contents( $file, self::SOURCE . "\ndefine( 'LATIN1', \"caf\\xe9\" );\ndefine( 'HERE', " . var_export( $file, true ) . " );\n" );
		$c = json_decode( (string) json_encode( Config::read( $file ) ) );
		$this->assertTrue( $contracts->check( 'files/config', $c )['ok'], $contracts->check( 'files/config', $c )['errors'] );
		$this->assertSame( 'read', $c->wp_config );
		$this->assertContains( array( 'name' => 'LATIN1', 'why' => 'unrepresentable' ), json_decode( (string) json_encode( $c->not_literal ), true ), "a string JSON can't carry is named" );
		$this->assertContains( 'HERE', $c->left_out, 'a path on this server is left out' );
		$this->assertStringNotContainsString( sys_get_temp_dir(), (string) json_encode( $c ), 'no path' );

		file_put_contents( $file, '<?php define( "BIG", "' . str_repeat( 'x', Config::MAX ) . '" );' );
		$this->assertSame( 'unreadable', Config::read( $file )['wp_config'] );
		unlink( $file );
		$missing = Config::read( null );
		$this->assertSame( 'missing', $missing['wp_config'] );
		$this->assertTrue( $contracts->check( 'files/config', json_decode( (string) json_encode( $missing ) ) )['ok'] );
	}
}
