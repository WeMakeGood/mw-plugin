<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\OwnCode;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Release\Recovery;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Rows;
use ManagedWord\Plugin\Stream\Push;
use ManagedWord\Plugin\Update\Maintenance;
use ManagedWord\Plugin\Update\RestorePoint;

/**
 * Real updates against the test site, served by wp-env's own web server (Apache) for the update's requests: a test
 * plugin installed at v1 and updated, its migration run in a fresh request, the site checked, and rolled back to the
 * restore point when anything fails. The test process and the web server share the database and WordPress's folder;
 * what an update does is committed, so the test's own rows, files and tables are removed by hand afterwards.
 *
 * The test process can't reset the web server's compiled code (it's PHP's CLI; on a real site update.apply runs in the
 * web server's own PHP, and its reset is the web server's), so after each swap it waits out the server's revalidation
 * (2 seconds in wp-env).
 */
final class UpdateTest extends \WP_UnitTestCase {

	use Signing;

	/** The test plugin's folder name: new for each test, so the web server never runs a copy it compiled for another. */
	private string $slug = '';

	private string $folder = '';

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' ); // a restore drops and makes tables: nothing of the test's may hold one open
		$this->clean();
		$this->slug   = 'mw-test-upd-' . bin2hex( random_bytes( 4 ) );
		$this->folder = WP_PLUGIN_DIR . '/' . $this->slug;
		$this->install( self::v( 1 ) );
		update_option( 'mw_test_upd_db', '1' );
		update_option( 'active_plugins', array( 'managedword/managedword.php', "{$this->slug}/mw-test-upd.php" ) ); // for the web server
		$this->link();
		$origin = self::origin();
		add_filter( 'mw_update_loopback', static function ( array $to ) use ( $origin ): array {
			// The site's address is the host's (localhost:8888); inside wp-env its web server is "wordpress".
			return array( 'url' => 'http://wordpress' . substr( $to['url'], strlen( $origin ) ), 'headers' => $to['headers'] + array( 'Host' => (string) wp_parse_url( $origin, PHP_URL_HOST ) . ':' . (string) wp_parse_url( $origin, PHP_URL_PORT ) ) );
		} );
		foreach ( array( 'mw_update_swapped', 'mw_update_reversed' ) as $hook ) {
			add_action( $hook, static fn() => sleep( 3 ) ); // the web server's compiled code revalidated (see above)
		}
		// The pages the update checks, loaded once before anything is compared: a page load schedules WordPress's cron.
		$admin = \ManagedWord\Plugin\Update\Loopback::admin();
		\ManagedWord\Plugin\Update\Checks::run( 'none', $admin, array( '/?s=hours' ) );
		\ManagedWord\Plugin\Update\Loopback::end( $admin );
	}

	public function tear_down(): void {
		$this->clean();
		parent::tear_down();
	}

	private static function origin(): string {
		$h = wp_parse_url( home_url( '/' ) );
		return "{$h['scheme']}://{$h['host']}" . ( isset( $h['port'] ) ? ":{$h['port']}" : '' );
	}

	private function clean(): void {
		global $wpdb;
		$c = $this->db();
		$p = $wpdb->prefix;
		foreach ( array( 'mw_release_list', 'mw_releases', 'mw_reservations', 'mw_release_items', 'mw_release_units', 'mw_journal' ) as $t ) {
			$c->query( "DELETE FROM {$p}{$t}" );
		}
		$c->query( "DROP TABLE IF EXISTS {$p}mw_test_upd, {$p}mw_t_restore, {$p}mw_t_after, {$p}mw_t_child, {$p}mw_t_parent, {$p}mw_t_keyless, {$p}mw_t_big, {$p}mw_t_made" );
		$c->query( "DELETE FROM {$p}mw_keys" );
		$c->query( $wpdb->prepare( "DELETE FROM {$p}options WHERE option_name IN (%s, %s, %s, %s, %s, %s) OR option_name LIKE %s", Releases::ACTIVE, Lease::OPTION, 'mw_link', 'mw_link_code', 'mw_test_upd_db', \ManagedWord\Plugin\Pause\Pause::OPTION, 'mw\\_nonce\\_%' ) );
		$c->close();
		wp_cache_flush();
		if ( is_file( Maintenance::path() ) ) {
			unlink( Maintenance::path() );
		}
		foreach ( array_merge( glob( WP_PLUGIN_DIR . '/mw-test-upd*', GLOB_ONLYDIR ) ?: array(), glob( WP_PLUGIN_DIR . '/.mw-*', GLOB_ONLYDIR ) ?: array() ) as $d ) {
			exec( 'rm -rf ' . escapeshellarg( $d ) );
		}
		$base = PrivateDir::path( false );
		foreach ( '' === $base ? array() : ( glob( "{$base}/release-*" ) ?: array() ) as $d ) {
			PrivateDir::remove_tree( $d );
		}
	}

	private function db(): \mysqli {
		$c = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		Export::prepare( $c );
		return $c;
	}

	/**
	 * The test plugin at a version: 2 and later upgrade on admin_init when the stored version is older (a table made and
	 * the version stored, as plugins do); 3 also fails on the site's front; 4's upgrade fails part-way.
	 *
	 * @return array<string,string> path => bytes
	 */
	private static function v( int $v ): array {
		$main = "<?php\n/**\n * Plugin Name: MW test update\n * Version: {$v}\n */\n";
		if ( $v >= 2 ) {
			$main .= "add_action( 'admin_init', static function () {\n\tglobal \$wpdb;\n\tif ( (int) get_option( 'mw_test_upd_db' ) < 2 ) {\n"
				. "\t\t\$wpdb->query( \"CREATE TABLE {\$wpdb->prefix}mw_test_upd ( id int NOT NULL PRIMARY KEY, note varchar(20) ) ENGINE=InnoDB\" );\n"
				. "\t\t\$wpdb->query( \"INSERT INTO {\$wpdb->prefix}mw_test_upd VALUES (1, 'migrated')\" );\n"
				. "\t\tupdate_option( 'mw_test_upd_db', '{$v}' );\n"
				. ( 4 === $v ? "\t\tthrow new \\RuntimeException( 'The test plugin\\'s upgrade failed part-way.' );\n" : '' )
				. "\t}\n} );\n";
		}
		if ( 3 === $v ) {
			$main .= "if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! str_contains( (string) ( \$_SERVER['REQUEST_URI'] ?? '' ), 'wp-login.php' ) ) {\n\tadd_action( 'template_redirect', 'mw_test_upd_no_such_function' );\n}\n";
		}
		// Empty folders as plugins ship them (paths ending in /): languages/ always, cache/pages/ from v2.
		return array( 'mw-test-upd.php' => $main, 'inc/note.txt' => "version {$v}\n", 'languages/' => '' ) + ( $v >= 2 ? array( 'cache/pages/' => '' ) : array() );
	}

	/** A file map's files alone, its empty folders (paths ending in /) left out. */
	private static function only_files( array $files ): array {
		return array_filter( $files, static fn( $p ) => ! str_ends_with( (string) $p, '/' ), ARRAY_FILTER_USE_KEY );
	}

	private function install( array $files ): void {
		exec( 'rm -rf ' . escapeshellarg( $this->folder ) );
		foreach ( $files as $path => $bytes ) {
			if ( str_ends_with( (string) $path, '/' ) ) {
				wp_mkdir_p( "{$this->folder}/{$path}" );
				continue;
			}
			wp_mkdir_p( dirname( "{$this->folder}/{$path}" ) );
			file_put_contents( "{$this->folder}/{$path}", $bytes );
			touch( "{$this->folder}/{$path}", time() - 3600 ); // never the same second as what an update puts in: PHP's compiled-code cache tells files apart by it
		}
	}

	/** Calls an operation as Staging, its answer checked against its contract; returns [ status, result or refusal ]. */
	private function op( string $op, array $args ): array {
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$r      = $this->send( $op, $args, $this->callers['staging']['key'], $this->callers['staging']['secret'] );
		$json   = (string) wp_json_encode( $r->get_data() );
		$status = $r->get_status();
		$data   = json_decode( $json, true );
		if ( 200 === $status ) {
			$check = Contracts::get()->check( "roles/live/{$op}.response", json_decode( $json )->result );
			$this->assertTrue( $check['ok'], "{$op}: " . $check['errors'] . ' ' . substr( $json, 0, 2000 ) );
			return array( 200, $data['result'] );
		}
		$this->assertTrue( Contracts::get()->check( 'roles/live/refusal', $data )['ok'], $json );
		return array( $status, $data );
	}

	private function ok( string $op, array $args ): array {
		[ $status, $data ] = $this->op( $op, $args );
		$this->assertSame( 200, $status, "{$op}: " . wp_json_encode( $data ) );
		return $data;
	}

	/** Pushes units ([ n, f, bytes ]), in bodies the CLI's post_max_size takes. */
	private function push( string $id, string $token, array $units ): void {
		$bodies = array();
		$body   = '';
		foreach ( $units as [ $n, $f, $bytes ] ) {
			$part = wp_json_encode( array( 'part' => array( 'n' => $n ) + ( null === $f ? array() : array( 'f' => $f ) ) + array( 'offset' => 0, 'length' => strlen( $bytes ) ) ) ) . "\n" . $bytes . wp_json_encode( array( 'sum' => array( 'crc32' => hash( 'crc32b', $bytes ) ) ) ) . "\n";
			if ( '' !== $body && strlen( $body ) + strlen( $part ) > 4000000 ) {
				$bodies[] = $body;
				$body     = '';
			}
			$body .= $part;
		}
		$bodies[] = $body;
		foreach ( $bodies as $b ) {
			$out    = '';
			$status = 0;
			( new Push( static function ( int $s ) use ( &$status ): void {
				$status = $s;
			}, static function ( string $x ) use ( &$out ): void {
				$out .= $x;
			} ) )->serve( Push::MAGIC . wp_json_encode( array( 'push' => array( 'release' => $id ) ) ) . "\n" . $b . "{\"end\":{}}\n", $token );
			$this->assertSame( 200, $status, substr( $out, 0, 500 ) );
			$this->assertStringNotContainsString( '"rejected"', $out );
		}
	}

	/** A code change replacing a folder under a root with these files. */
	private static function code( int $n, string $root, string $path, string $abs, array $files ): array {
		$list    = array();
		$sums    = array();
		$folders = array();
		foreach ( $files as $p => $bytes ) {
			if ( str_ends_with( (string) $p, '/' ) ) {
				$folders[] = rtrim( (string) $p, '/' );
				continue;
			}
			$list[]     = array( 'path' => (string) $p, 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ), 'mode' => '0644' );
			$sums[ $p ] = hash( 'sha256', $bytes );
		}
		return array( 'n' => $n, 'root' => $root, 'path' => $path, 'op' => 'replace', 'expect' => OwnCode::hash( $abs )['hash'], 'hash' => Manifest::hash( $sums, $folders ), 'files' => $list ) + ( $folders ? array( 'folders' => $folders ) : array() );
	}

	/**
	 * Makes an update (release.create, kind update), pushes its manifest and its files; returns [ its ID, release.get ].
	 *
	 * @param array<string, string> $bytes unit name => bytes
	 */
	private function make( array $items, array $manifest, array $bytes, array $checks = array() ): array {
		$id   = \ManagedWord\Plugin\Ids::make( 'upd' );
		$json = (string) wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES );
		$sum  = array( 'size' => strlen( $json ), 'sha256' => hash( 'sha256', $json ), 'rows' => count( $manifest['rows'] ?? array() ), 'files' => count( $manifest['files'] ?? array() ), 'code' => count( $manifest['code'] ?? array() ) );
		$made = $this->ok( 'release.create', array( 'release' => $id, 'kind' => 'update', 'summary' => $sum, 'items' => $items ) + ( $checks ? array( 'checks' => $checks ) : array() ) );
		$this->push( $id, $made['token'], array( array( 0, null, $json ) ) );
		$got = $this->ok( 'release.get', array( 'release' => $id ) );
		if ( 'created' !== $got['state'] ) {
			return array( $id, $got );
		}
		$page = $got;
		do { // release.get lists the units a page at a time
			$units = array();
			foreach ( $page['push']['units'] as $u ) {
				if ( 0 !== $u['n'] ) {
					$b       = $bytes[ Manifest::unit_name( $u['n'], $u['f'] ?? null ) ];
					$units[] = array( $u['n'], $u['f'] ?? null, $b instanceof \Closure ? $b() : $b );
				}
			}
			$this->push( $id, $made['token'], $units );
			unset( $units );
			$next = $page['push']['next'] ?? null;
			$page = null === $next ? null : $this->ok( 'release.get', array( 'release' => $id, 'units_from' => $next ) );
		} while ( null !== $page );
		return array( $id, $this->ok( 'release.get', array( 'release' => $id ) ) );
	}

	/** The test plugin's update from its v1 folder to version $to. */
	private function plugin_update( int $to, array $checks = array() ): string {
		$files = self::v( $to );
		$bytes = array();
		foreach ( array_values( self::only_files( $files ) ) as $f => $b ) {
			$bytes[ "1.{$f}" ] = $b;
		}
		[ $id, $got ] = $this->make( array( array( 'kind' => 'plugin', 'slug' => $this->slug, 'from' => '1', 'to' => (string) $to ) ), array( 'code' => array( self::code( 1, 'content', 'plugins/' . $this->slug, $this->folder, $files ) ) ), $bytes, $checks );
		$this->assertSame( array( 'created', true ), array( $got['state'], $got['push']['complete'] ?? null ), wp_json_encode( $got ) );
		return $id;
	}

	/** An HTTP request to the web server, as a visitor would send it (or with these headers). @return array{0: int, 1: string} */
	private function get( string $path, array $headers = array(), string $method = 'GET', ?string $body = null ): array {
		$origin = self::origin();
		$r      = wp_remote_request( 'http://wordpress' . $path, array( 'method' => $method, 'headers' => array( 'Host' => substr( $origin, strpos( $origin, '//' ) + 2 ) ) + $headers, 'body' => $body, 'redirection' => 0, 'timeout' => 60 ) );
		$this->assertNotWPError( $r );
		return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
	}

	/** A signed request to the web server, over HTTP, as Staging sends one: [ status, decoded answer ]. */
	private function signed( string $op, array $args ): array {
		$body = (string) wp_json_encode( array( 'site' => self::$site, 'op' => $op, 'args' => (object) $args, 'at' => time(), 'nonce' => bin2hex( random_bytes( 16 ) ) ) );
		[ $status, $out ] = $this->get( '/?rest_route=/managedword/v1/request', array( 'Content-Type' => 'application/json', 'X-MW-Key' => $this->callers['staging']['key'], 'X-MW-Signature' => base64_encode( sodium_crypto_sign_detached( $body, $this->callers['staging']['secret'] ) ) ), 'POST', $body );
		return array( $status, json_decode( $out, true ) );
	}

	/**
	 * Every table of the site but the plugin's own: its structure (AUTO_INCREMENT counters aside: the update's own
	 * administrator session takes a usermeta ID, given back but not reused) and every row (by MySQL's own checksum);
	 * the options table's rows one by one, but the plugin's own (the lease, the change mark, one-use values) and
	 * transients: after a rollback the site's pages are checked again, and a page load writes caches (WordPress's own
	 * theme pattern cache among them) as any visitor's would.
	 */
	private function tables(): array {
		global $wpdb;
		$c   = $this->db();
		$out = array();
		foreach ( array_keys( ( new Export( $c, $wpdb->prefix ) )->tables() ) as $t ) {
			if ( Rows::own_table( substr( $t, strlen( $wpdb->prefix ) ) ) ) {
				continue;
			}
			$create = preg_replace( '/ AUTO_INCREMENT=\d+/', '', $c->query( "SHOW CREATE TABLE `{$t}`" )->fetch_row()[1] );
			if ( $wpdb->prefix . 'options' === $t ) {
				$rows = array_filter( $c->query( "SELECT option_name, option_value, autoload FROM `{$t}` ORDER BY option_id" )->fetch_all( MYSQLI_ASSOC ), static fn( $r ) => ! Rows::own_name( $r['option_name'] ) && ! preg_match( '/^_(site_)?transient_/', $r['option_name'] ) );
				$out[ $t ] = array( $create, array_values( $rows ) );
				continue;
			}
			$out[ $t ] = array( $create, $c->query( "CHECKSUM TABLE `{$t}` EXTENDED" )->fetch_row()[1] );
		}
		$c->close();
		return $out;
	}

	private function report( string $id ): array {
		return $this->ok( 'release.get', array( 'release' => $id ) );
	}

	private function assert_ended( string $id ): void {
		clearstatcache();
		wp_cache_flush(); // as the database holds it: another process may have ended it
		$this->assertFileDoesNotExist( Maintenance::path(), 'maintenance is off' );
		$this->assertFileDoesNotExist( Releases::dir( $id, false ) . '/' . RestorePoint::FILE, 'the restore point is gone once the update has ended' );
		$this->assertNull( Lease::wordpress()->held( time() ), 'the lease is given back' );
		$this->assertFalse( get_option( Releases::ACTIVE ) );
		$this->assertEmpty( glob( WP_PLUGIN_DIR . '/.mw-*' ), 'no half-made or old folder left among the plugins' );
	}

	/* ------------------------------------------------------------------------------------------ the tests */

	public function test_an_update_is_applied_in_maintenance_with_its_migration_and_checks(): void {
		global $wpdb;
		$id   = $this->plugin_update( 2, array( '/?s=hours' ) );
		$mark = Changes::mark();
		$seen = array();
		add_action( 'mw_update_swapped', function () use ( $id, &$seen ): void {
			// In maintenance, the code swapped and not yet migrated: what a visitor gets, and what still answers.
			$seen['visitor']  = $this->get( '/' );
			$seen['signed']   = $this->signed( 'release.get', array( 'release' => $id ) );
			$seen['site']     = $this->signed( 'site.get', array() );
			$ask              = (string) wp_json_encode( array( 'pull' => 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ', 'list' => 'pull' ) );
			$seen['stream']   = $this->get( '/wp-content/plugins/managedword/stream.php', array( 'X-MW-Token' => str_repeat( 'a', 64 ) ), 'POST', $ask );
			$seen['fallback'] = $this->get( '/?rest_route=/managedword/v1/stream', array( 'X-MW-Token' => str_repeat( 'a', 64 ) ), 'POST', $ask );
			$seen['db']       = get_option( 'mw_test_upd_db' );
		}, 20 );
		$got = $this->ok( 'update.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'applied', 'applied', 'update' ), array( $got['state'], $got['outcome'] ?? null, $got['kind'] ), wp_json_encode( $got ) );
		$this->assertSame( array( 'home' => 200, 'login' => 200, 'admin' => 200, '/?s=hours' => 200 ), $got['checks'] );
		$this->assertSame( array( array( 'kind' => 'plugin', 'slug' => $this->slug, 'from' => '1', 'to' => '2' ) ), $got['items'] );

		$this->assertSame( 503, $seen['visitor'][0], 'a visitor gets maintenance' );
		$this->assertSame( array( 200, 'applying' ), array( $seen['signed'][0], $seen['signed'][1]['result']['state'] ?? null ), 'the signed route answers in maintenance: ' . wp_json_encode( $seen['signed'] ) );
		$plugins = array_column( (array) ( $seen['site'][1]['result']['plugins'] ?? array() ), 'active', 'slug' );
		$this->assertTrue( $plugins[ $this->slug ] ?? null, 'site.get in maintenance still tells the plugins active on the site: ' . wp_json_encode( $seen['site'] ) );
		$this->assertSame( 403, $seen['stream'][0], 'stream.php answers in maintenance (here, refusing a token that is no one\'s): ' . $seen['stream'][1] );
		$this->assertStringContainsString( 'bad_token', $seen['stream'][1] );
		$this->assertSame( 403, $seen['fallback'][0], 'the fallback route answers too: ' . substr( $seen['fallback'][1], 0, 200 ) );
		$this->assertSame( '1', $seen['db'], 'nothing migrated until the update ran its migration' );

		wp_cache_flush();
		$this->assertSame( '2', get_option( 'mw_test_upd_db' ), 'the migration ran, as an administrator, in the admin' );
		$this->assertSame( 'migrated', $this->db()->query( "SELECT note FROM {$wpdb->prefix}mw_test_upd WHERE id = 1" )->fetch_row()[0] ?? null );
		$this->assertSame( "version 2\n", file_get_contents( "{$this->folder}/inc/note.txt" ) );
		$this->assertDirectoryExists( "{$this->folder}/cache/pages", 'its new empty folder' );
		$this->assertDirectoryExists( "{$this->folder}/languages", 'and the one it kept' );
		$this->assertNotSame( $mark, Changes::mark(), 'the change mark moved' );
		$this->assert_ended( $id );
		$this->assertSame( 200, $this->get( '/' )[0], 'visitors are back' );
		$this->assertSame( $this->signed( 'site.get', array() )[1]['result']['themes'], $seen['site'][1]['result']['themes'], 'site.get told the themes in maintenance as it does after' );
		$this->assertSame( 'applied', $this->ok( 'update.apply', array( 'release' => $id ) )['state'], 'applying again answers as it stands' );
		$report = $this->report( $id );
		$this->assertSame( array( 'applied', 200 ), array( $report['outcome'], $report['checks']['home'] ) );
		$this->assertTrue( $report['changes'][0]['before']['kept'], 'the folder it replaced is kept, as a release keeps it' );
	}

	/** The site's history of one update, as history.list gives it. */
	public function test_an_update_waits_while_the_site_is_paused(): void {
		$id = $this->plugin_update( 2 );
		\ManagedWord\Plugin\Pause\Pause::pause( 600, 'move', null );
		[ $status, $r ] = $this->op( 'update.apply', array( 'release' => $id ) );
		$this->assertSame( array( 409, 'busy', true ), array( $status, $r['refused'], $r['passes'] ), wp_json_encode( $r ) );
		$this->assertSame( 'move', $r['paused']['reason'] ?? null, 'the pause named' );
		$this->assertNull( Lease::wordpress()->held( time() ), 'the lease given back' );
		$this->assertSame( Maintenance::PAUSE, Maintenance::current(), "the pause's maintenance, never the update's" );
		$this->assertSame( 'created', $this->report( $id )['state'], 'nothing applied' );
		\ManagedWord\Plugin\Pause\Pause::resume( null );
		$this->assertFileDoesNotExist( Maintenance::path() );
	}

	private function history_of( string $id ): array {
		\ManagedWord\Plugin\History\Journal::flush();
		[ $rows ] = \ManagedWord\Plugin\History\History::rows( array( 'release' => $id ), false, 0, 500 );
		return array_map( array( \ManagedWord\Plugin\History\History::class, 'entry' ), $rows );
	}

	/** update.apply through the signed route, with the person behind it. */
	private function apply_by( string $id, string $by ): array {
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$r = $this->send( 'update.apply', array( 'release' => $id ), $this->callers['staging']['key'], $this->callers['staging']['secret'], null, null, null, $by );
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		return json_decode( (string) wp_json_encode( $r->get_data() ), true )['result'];
	}

	public function test_an_update_records_its_changes_and_its_migrations_with_its_id_and_the_person_behind_it(): void {
		$by  = 'person_01JDX4A9R2T6Y8B3N5C7D1E0FG';
		$id  = $this->plugin_update( 2 );
		$got = $this->apply_by( $id, $by );
		$this->assertSame( 'applied', $got['state'], wp_json_encode( $got ) );
		$entries = array_column( $this->history_of( $id ), null, 'entity' );
		$plugin  = $entries[ "plugin:{$this->slug}" ] ?? null;
		$this->assertSame( array( 'update', 'person', $by, 'plugin:managedword' ), array( $plugin['action'] ?? null, $plugin['actor_type'] ?? null, $plugin['actor'] ?? null, $plugin['source'] ?? null ), wp_json_encode( $entries ) );
		foreach ( array( 'option:mw_test_upd_db', 'table:mw_test_upd' ) as $made ) {
			$this->assertSame( array( 'person', $by, $id, "plugin:{$this->slug}" ), array( $entries[ $made ]['actor_type'] ?? null, $entries[ $made ]['actor'] ?? null, $entries[ $made ]['release'] ?? null, $entries[ $made ]['source'] ?? null ), "its migration's write ({$made}), made in the update's own request, is the update's: " . wp_json_encode( $entries ) );
		}
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/history.list.response', array( 'entries' => array_values( $entries ) ) )['ok'] );
	}

	public function test_a_rolled_back_updates_entries_are_removed(): void {
		$seen = array();
		add_action( 'mw_update_rolling_back', function ( $id ) use ( &$seen ): void {
			$seen = array_column( $this->history_of( $id ), 'entity' ); // its migration's writes, recorded before the rollback
		} );
		$id  = $this->plugin_update( 3 );
		$got = $this->apply_by( $id, 'run_01JDX9C4M4N6P8Q0R2S4T6V8WX' );
		$this->assertSame( array( 'failed', 'rolled_back' ), array( $got['state'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assertContains( 'option:mw_test_upd_db', $seen, 'the migration had written, as the update' );
		$this->assertSame( array(), $this->history_of( $id ), 'what it changed is undone, and so are its entries' );
	}

	/** A must-use plugin for one test (removed after it), with these lines of PHP. */
	private function mu( string $name, string $php ): string {
		wp_mkdir_p( WPMU_PLUGIN_DIR );
		$file = WPMU_PLUGIN_DIR . "/mw-test-{$name}.php";
		file_put_contents( $file, "<?php\n{$php}\n" );
		return $file;
	}

	public function test_every_check_is_one_no_page_cache_answers(): void {
		$log = WP_CONTENT_DIR . '/mw-test-seen.log';
		@unlink( $log );
		$mu = $this->mu( 'seen', "if ( isset( \$_SERVER['HTTP_X_MW_PASS'] ) && 'GET' === \$_SERVER['REQUEST_METHOD'] ) {\n\tfile_put_contents( " . var_export( $log, true ) . ", wp_json_encode( array( 'uri' => \$_SERVER['REQUEST_URI'], 'cookies' => array_keys( \$_COOKIE ), 'donotcache' => defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) . \"\\n\", FILE_APPEND );\n}" );
		try {
			$got = $this->ok( 'update.apply', array( 'release' => $this->plugin_update( 2, array( '/?s=hours' ) ) ) );
		} finally {
			unlink( $mu );
		}
		$this->assertSame( 'applied', $got['state'], wp_json_encode( $got ) );
		$seen = array_map( static fn( $l ) => json_decode( $l, true ), array_filter( explode( "\n", (string) file_get_contents( $log ) ) ) );
		@unlink( $log );
		$this->assertCount( 8, $seen, 'four checks before the update and four after' );
		foreach ( $seen as $r ) {
			$this->assertMatchesRegularExpression( '/[?&]mw-check=[0-9a-f]{16}(&|$)/', $r['uri'] );
			$this->assertContains( 'wordpress_no_cache', $r['cookies'], $r['uri'] );
			$this->assertContains( 'comment_author_mwcheck', $r['cookies'], $r['uri'] );
			$this->assertTrue( $r['donotcache'], $r['uri'] );
		}
		$this->assertSame( 8, count( array_unique( array_column( $seen, 'uri' ) ) ), 'each with its own argument' );
	}

	public function test_a_home_page_that_redirects_on_its_own_host_is_followed_once_and_another_host_fails(): void {
		$mu  = $this->mu( 'lang', "add_action( 'template_redirect', static function () {\n\tif ( is_front_page() && ! isset( \$_GET['lang'] ) && empty( \$_GET['s'] ) ) {\n\t\twp_redirect( add_query_arg( 'lang', 'en', home_url( '/' ) ) );\n\t\texit;\n\t}\n}, 0 );" );
		try {
			$got = $this->ok( 'update.apply', array( 'release' => $this->plugin_update( 2 ) ) );
		} finally {
			unlink( $mu );
		}
		$this->assertSame( array( 'applied', 200 ), array( $got['state'], $got['checks']['home'] ?? null ), 'a language prefix on the site\'s own host: ' . wp_json_encode( $got ) );
		sleep( 3 );
		$this->install( self::v( 1 ) );
		update_option( 'mw_test_upd_db', '1' );
		$mu = $this->mu( 'away', "add_action( 'template_redirect', static function () {\n\tif ( is_front_page() ) {\n\t\twp_redirect( 'https://elsewhere.example/' );\n\t\texit;\n\t}\n}, 0 );" );
		try {
			$got = $this->ok( 'update.apply', array( 'release' => $this->plugin_update( 2 ) ) );
		} finally {
			unlink( $mu );
		}
		$this->assertSame( array( 'failed', 'check_failed', 'home' ), array( $got['state'], $got['code'] ?? null, $got['failed_check']['check'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringContainsString( 'another host', $got['failed_check']['why'] );
		$this->assertStringContainsString( 'Nothing was changed', $got['why'] );
	}

	public function test_an_admin_that_redirects_fails_its_check(): void {
		$mu = $this->mu( 'admin', "add_action( 'admin_init', static function () {\n\tif ( str_contains( \$_SERVER['REQUEST_URI'], 'profile.php' ) ) {\n\t\twp_redirect( admin_url( 'index.php' ) );\n\t\texit;\n\t}\n} );" );
		try {
			$got = $this->ok( 'update.apply', array( 'release' => $this->plugin_update( 2 ) ) );
		} finally {
			unlink( $mu );
		}
		$this->assertSame( array( 'failed', 'check_failed', 'admin', 302 ), array( $got['state'], $got['code'] ?? null, $got['failed_check']['check'] ?? null, $got['failed_check']['status'] ?? null ), wp_json_encode( $got ) );
	}

	public function test_no_plugin_sees_the_updates_pass_or_its_session(): void {
		$seen = array();
		$spy  = static function ( ...$args ) use ( &$seen ) {
			$seen[] = wp_json_encode( $args );
			return $args[0];
		};
		foreach ( array( 'pre_http_request', 'http_request_args', 'http_api_debug', 'http_response', 'requests-requests.before_request' ) as $hook ) {
			add_filter( $hook, $spy, 10, 5 );
		}
		add_filter( 'mw_update_loopback', $spy, 10, 1 );
		$got = $this->ok( 'update.apply', array( 'release' => $this->plugin_update( 2 ) ) );
		$this->assertSame( 'applied', $got['state'] );
		$all = implode( "\n", $seen );
		$this->assertStringNotContainsString( 'X-MW-Pass', $all, 'the pass never passes through a hook' );
		$this->assertStringNotContainsString( AUTH_COOKIE, $all, 'nor the session\'s cookie' );
		$this->assertStringNotContainsString( 'mw-check', implode( '', array_filter( $seen, static fn( $s ) => ! str_contains( $s, '"url"' ) ) ), 'the update\'s requests don\'t go through WordPress\'s HTTP API at all' );
	}

	public function test_an_update_that_breaks_the_site_is_rolled_back_to_exactly_what_was_there(): void {
		$before = $this->tables();
		$code   = OwnCode::hash( $this->folder )['hash'];
		$mark   = Changes::mark();
		$id     = $this->plugin_update( 3 ); // its migration runs (a table, an option), then its front page fails
		$got    = $this->ok( 'update.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'failed', 'check_failed', 'rolled_back' ), array( $got['state'], $got['code'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assertSame( 'home', $got['failed_check']['check'] );
		$this->assertSame( array( 'home' => 200, 'login' => 200, 'admin' => 200 ), $got['rollback_checks'], 'checked again once rolled back' );
		$this->assertStringContainsString( 'fatal error', $got['failed_check']['why'] );
		$this->assertStringContainsString( 'rolled back', $got['why'] );
		$this->assertSame( array( 'reversed' ), array_column( $got['changes'], 'state' ) );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'], 'the plugin\'s folder is v1 again' );
		$this->assertDirectoryDoesNotExist( "{$this->folder}/cache", 'without the empty folder v3 brought' );
		$this->assertDirectoryExists( "{$this->folder}/languages", 'with its own' );
		wp_cache_flush();
		$this->assertSame( $before, $this->tables(), 'every table as before the update: the migration\'s table gone, its option back' );
		$this->assertNotSame( $mark, Changes::mark() );
		$this->assert_ended( $id );
		$this->assertStringNotContainsString( ABSPATH, (string) $got['why'], 'no path in the reason' );
	}

	public function test_a_rollback_goes_on_when_its_maintenance_can_no_longer_be_renewed(): void {
		$before = $this->tables();
		$code   = OwnCode::hash( $this->folder )['hash'];
		$id     = $this->plugin_update( 3 );
		$file   = '';
		add_action( 'mw_update_rolling_back', static function () use ( &$file ): void {
			$file = (string) file_get_contents( Maintenance::path() );
			file_put_contents( Maintenance::path(), "<?php\n\$upgrading = time();\n" ); // another tool's, now
		} );
		$got = $this->ok( 'update.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'failed', 'check_failed', 'rolled_back' ), array( $got['state'], $got['code'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringNotContainsString( 'Rolling it back failed', $got['why'] );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'] );
		$this->assertStringStartsWith( '<?php', $file );
		$this->assertSame( '', Maintenance::current(), 'the other tool\'s maintenance is left alone' );
		unlink( Maintenance::path() );
		sleep( 3 ); // the web server's compiled copy of the other tool's file revalidated before the next test writes ours
		wp_cache_flush();
		$this->assertSame( $before, $this->tables() );
		$this->assert_ended( $id );
	}

	public function test_a_rollback_runs_once_and_ends_maintenance_only_after_its_record(): void {
		$id    = $this->plugin_update( 3 );
		$times = 0;
		$on    = null;
		add_action( 'mw_update_rolling_back', static function () use ( &$times ): void {
			++$times;
		} );
		add_action( 'mw_update_rolled_back', static function () use ( &$on ): void {
			clearstatcache();
			$on = is_file( Maintenance::path() );
			throw new \RuntimeException( 'The test: something fails once the rollback is recorded.' );
		} );
		$got = $this->ok( 'update.apply', array( 'release' => $id ) );
		$this->assertSame( 1, $times, 'rolled back once' );
		$this->assertTrue( $on, 'still in maintenance when its outcome was recorded' );
		$this->assertSame( array( 'failed', 'check_failed', 'rolled_back' ), array( $got['state'], $got['code'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assert_ended( $id );
	}

	public function test_a_rollback_whose_record_cant_be_written_is_left_in_maintenance_for_recovery(): void {
		$before = $this->tables();
		$code   = OwnCode::hash( $this->folder )['hash'];
		$id     = $this->plugin_update( 3 );
		$times  = 0;
		add_action( 'mw_update_rolling_back', static function () use ( &$times ): void {
			++$times;
		} );
		add_action( 'mw_update_rollback_recording', static function (): void {
			throw new \RuntimeException( 'The test: the record can\'t be written.' );
		} );
		$got = $this->ok( 'update.apply', array( 'release' => $id ) );
		remove_all_actions( 'mw_update_rollback_recording' );
		$this->assertSame( 1, $times, 'never rolled back a second time' );
		$this->assertSame( 'applying', $got['state'], wp_json_encode( $got ) );
		clearstatcache();
		$this->assertFileExists( Maintenance::path(), 'still in maintenance, for Recovery' );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'], 'its code was put back all the same' );
		$held = Lease::wordpress()->held( time() );
		Lease::wordpress()->take( $held['holder'], 'update.apply', 1, time() - 100 );
		$this->assertSame( 'reversed', Recovery::run() );
		wp_cache_flush();
		$this->assertSame( $before, $this->tables() );
		$this->assert_ended( $id );
	}

	public function test_an_update_whose_migration_fails_is_rolled_back(): void {
		$before = $this->tables();
		$code   = OwnCode::hash( $this->folder )['hash'];
		$id     = $this->plugin_update( 4 );
		$got    = $this->ok( 'update.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'failed', 'migration_failed', 'rolled_back', 'migration' ), array( $got['state'], $got['code'] ?? null, $got['outcome'] ?? null, $got['failed_check']['check'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringContainsString( 'fatal error', $got['failed_check']['why'], 'its admin load failed: ' . wp_json_encode( $got['failed_check'] ) );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'] );
		wp_cache_flush();
		$this->assertSame( $before, $this->tables() );
		$this->assert_ended( $id );
	}

	public function test_an_update_that_stops_part_way_is_rolled_back_by_recovery_and_maintenance_ends(): void {
		$before = $this->tables();
		$code   = OwnCode::hash( $this->folder )['hash'];
		$id     = $this->plugin_update( 2 );
		add_action( 'mw_update_migrated', static function (): void {
			throw new Failure( 'lease_lost', 'The test: the process is gone.' ); // stops where it is, touching nothing more
		} );
		$this->ok( 'update.apply', array( 'release' => $id ) );
		remove_all_actions( 'mw_update_migrated' );
		clearstatcache();
		$this->assertFileExists( Maintenance::path(), 'stopped in maintenance' );
		$this->assertSame( 503, $this->get( '/' )[0] );
		$this->assertNotSame( $code, OwnCode::hash( $this->folder )['hash'], 'with its code swapped' );
		$this->assertSame( '', Recovery::run(), 'nothing while it still holds its lease' );
		$held = Lease::wordpress()->held( time() );
		Lease::wordpress()->take( $held['holder'], 'update.apply', 1, time() - 100 ); // its lease runs out
		$this->assertSame( 'reversed', Recovery::run() );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'], 'the code back' );
		wp_cache_flush();
		$this->assertSame( $before, $this->tables(), 'and the database' );
		$this->assert_ended( $id );
		$got = $this->report( $id );
		$this->assertSame( array( 'reversed', 'stopped', true, 'rolled_back' ), array( $got['state'], $got['code'], $got['passes'], $got['outcome'] ?? null ) );
		$this->assertSame( 200, $got['rollback_checks']['home'] ?? null );
		$this->assertSame( '', Recovery::run(), 'and once only' );
	}

	public function test_once_maintenance_is_off_an_applied_update_is_never_rolled_back(): void {
		$id = $this->plugin_update( 2 );
		add_action( 'mw_update_applied', static function (): void {
			throw new \RuntimeException( 'The test: something fails once the site is live again.' );
		} );
		$got = $this->ok( 'update.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'applied', 'applied' ), array( $got['state'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assertSame( "version 2\n", file_get_contents( "{$this->folder}/inc/note.txt" ), 'its code stays' );
		wp_cache_flush();
		$this->assertSame( '2', get_option( 'mw_test_upd_db' ), 'and its migration' );
		$this->assert_ended( $id );
	}

	public function test_an_update_whose_final_record_another_holds_is_left_in_maintenance_for_that_one(): void {
		global $wpdb;
		$before = $this->tables();
		$code   = OwnCode::hash( $this->folder )['hash'];
		$id     = $this->plugin_update( 2 );
		add_action( 'mw_update_recording', static function () use ( $id, $wpdb ): void {
			// Another process took the update over (its lease ran out meanwhile, and Recovery claimed it).
			$c = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
			$c->query( "UPDATE {$wpdb->prefix}mw_release_list SET holder = '{$id}:another' WHERE release_id = '{$id}'" );
			$c->close();
		} );
		$got = $this->ok( 'update.apply', array( 'release' => $id ) );
		$this->assertSame( 'applying', $got['state'], 'not written as applied: ' . wp_json_encode( $got ) );
		clearstatcache();
		$this->assertFileExists( Maintenance::path(), 'still in maintenance: no visitor reaches a site another process may roll back' );
		$this->assertSame( 503, $this->get( '/' )[0] );
		// That process (here, Recovery once the lease has run out) rolls it back, still in maintenance, and ends it.
		$held = Lease::wordpress()->held( time() );
		Lease::wordpress()->take( $held['holder'], 'update.apply', 1, time() - 100 );
		$this->assertSame( 'reversed', Recovery::run() );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'] );
		wp_cache_flush();
		$this->assertSame( $before, $this->tables() );
		$this->assert_ended( $id );
	}

	/** Stops an update after its migration, as if its process died; its lease run out. */
	private function stopped_update( int $to = 2 ): string {
		$id = $this->plugin_update( $to );
		add_action( 'mw_update_migrated', static function (): void {
			throw new Failure( 'lease_lost', 'The test: the process is gone.' );
		} );
		$this->ok( 'update.apply', array( 'release' => $id ) );
		remove_all_actions( 'mw_update_migrated' );
		$held = Lease::wordpress()->held( time() );
		Lease::wordpress()->take( $held['holder'], 'update.apply', 1, time() - 100 );
		return $id;
	}

	/** A must-use plugin sending the web server's own update requests to itself (it can't reach localhost:8888). */
	private function self_loopback(): string {
		return $this->mu( 'loopback', "add_filter( 'mw_update_loopback', static fn( array \$to ): array => array( 'url' => 'http://localhost' . substr( \$to['url'], strlen( " . var_export( self::origin(), true ) . " ) ), 'headers' => \$to['headers'] + array( 'Host' => " . var_export( substr( self::origin(), strpos( self::origin(), '//' ) + 2 ), true ) . " ) ) );" );
	}

	public function test_a_stopped_update_whose_maintenance_has_lapsed_is_held_for_a_person_with_nothing_put_back(): void {
		global $wpdb;
		$new = '';
		$id  = $this->stopped_update();
		$new = OwnCode::hash( $this->folder )['hash'];
		touch( Maintenance::path(), time() - 601 ); // WordPress no longer honours it: visitors may have written since
		$this->get( '/' ); // a visitor's request finds the update stopped
		$got = $this->report( $id );
		$this->assertSame( array( 'held', 'maintenance_lapsed', false ), array( $got['state'], $got['code'] ?? null, $got['passes'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringNotContainsString( ABSPATH, $got['why'] );
		$this->assertSame( $new, OwnCode::hash( $this->folder )['hash'], 'its code left as it was found' );
		wp_cache_flush();
		$this->assertSame( '2', get_option( 'mw_test_upd_db' ), 'and the database: nothing restored' );
		$this->assertSame( 'migrated', $this->db()->query( "SELECT note FROM {$wpdb->prefix}mw_test_upd" )->fetch_row()[0] ?? null );
		$this->assertSame( $id, $got['blocked_by']['release'] ?? null, 'named in blocked_by, so Staging alerts our team' );
		clearstatcache();
		$this->assertFileDoesNotExist( Maintenance::path(), 'its lapsed maintenance is gone' );
		$this->assertSame( 200, $this->get( '/' )[0] );
		$this->assertSame( '', Recovery::run(), 'and Recovery leaves it alone' );
		[ $status, $no ] = $this->op( 'update.apply', array( 'release' => $this->plugin_update( 3 ) ) );
		$this->assertSame( array( 409, 'busy', $id ), array( $status, $no['refused'] ?? null, $no['blocked_by']['release'] ?? null ), 'later updates wait for a person: ' . wp_json_encode( $no ) );
	}

	public function test_a_held_update_resolved_by_a_person_no_longer_blocks_the_site(): void {
		$id = $this->stopped_update();
		touch( Maintenance::path(), time() - 601 );
		$this->get( '/' );
		$this->assertSame( 'held', $this->report( $id )['state'] );
		[ $status, $no ] = $this->op( 'release.update', array( 'release' => $this->plugin_update( 3 ), 'resolution' => 'accepted' ) );
		$this->assertSame( array( 409, 'release_state' ), array( $status, $no['refused'] ?? null ), 'only a held update is resolved' );
		$mark = Changes::mark();
		$got  = $this->ok( 'release.update', array( 'release' => $id, 'resolution' => 'accepted', 'note' => 'Checked the site by hand: right as the update left it.' ) );
		$this->assertSame( array( 'resolved', 'maintenance_lapsed', 'accepted', 'Checked the site by hand: right as the update left it.' ), array( $got['state'], $got['code'] ?? null, $got['resolution']['resolution'] ?? null, $got['resolution']['note'] ?? null ), wp_json_encode( $got ) );
		$this->assertArrayNotHasKey( 'blocked_by', $got );
		$this->assertArrayNotHasKey( 'blocked_by', $this->report( $id ) );
		$this->assertFileDoesNotExist( Releases::dir( $id, false ) . '/' . RestorePoint::FILE, 'its restore point is gone' );
		$this->assertNotSame( $mark, Changes::mark() );
		wp_cache_flush();
		$this->assertFalse( get_option( Releases::ACTIVE ) );
		[ $status ] = $this->op( 'release.update', array( 'release' => $id, 'resolution' => 'accepted' ) );
		$this->assertSame( 409, $status, 'and once only' );
		// The site as the update left it (v2) is where the next update starts.
		$files = self::v( 3 );
		$bytes = array();
		foreach ( array_values( self::only_files( $files ) ) as $f => $b ) {
			$bytes[ "1.{$f}" ] = $b;
		}
		[ $next ] = $this->make( array( array( 'kind' => 'plugin', 'slug' => $this->slug, 'from' => '2', 'to' => '3' ) ), array( 'code' => array( self::code( 1, 'content', 'plugins/' . $this->slug, $this->folder, $files ) ) ), $bytes );
		$after = $this->ok( 'update.apply', array( 'release' => $next ) );
		$this->assertNotSame( 'created', $after['state'], 'a later update is applied (here it fails its check and is rolled back: v3 breaks the front page)' );
		$this->assertSame( 'rolled_back', $after['outcome'] ?? null, wp_json_encode( $after ) );
	}

	public function test_a_signed_request_in_maintenance_rolls_back_a_stopped_update_and_ends_there(): void {
		$code = OwnCode::hash( $this->folder )['hash'];
		$id   = $this->stopped_update();
		$mu   = $this->self_loopback();
		try {
			[ $status ] = $this->signed( 'release.get', array( 'release' => $id ) ); // Staging's polling, let through maintenance
		} finally {
			unlink( $mu );
		}
		$this->assertSame( 503, $status, 'the request that rolled it back goes no further' );
		$got = $this->report( $id );
		$this->assertSame( array( 'reversed', 'rolled_back' ), array( $got['state'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'] );
		$this->assert_ended( $id );
	}

	public function test_a_rolled_back_update_still_named_costs_a_visitor_nothing(): void {
		$id = $this->stopped_update();
		$this->assertSame( 'reversed', Recovery::run() );
		update_option( Releases::ACTIVE, $id ); // as if the rollback's process had ended just after its record
		$this->assertSame( '', Recovery::run(), 'nothing to do for a finished rollback' );
		update_option( Releases::ACTIVE, $id );
		sleep( 3 );
		$this->assertSame( 200, $this->get( '/' )[0], 'and no request is stopped for it' );
		$this->assert_ended( $id );
	}

	public function test_a_failure_after_a_rollbacks_record_leaves_its_outcome(): void {
		$id = $this->stopped_update();
		add_action( 'mw_update_rolled_back', static function (): void {
			throw new \RuntimeException( 'The test: cleaning up after the record fails.' );
		} );
		Recovery::run();
		$got = $this->report( $id );
		$this->assertSame( array( 'reversed', 'stopped', 'rolled_back' ), array( $got['state'], $got['code'] ?? null, $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringNotContainsString( 'failed', $got['why'], 'its reason is the rollback\'s' );
	}

	public function test_constraint_names_are_repaired_after_a_stop_between_the_swap_and_renaming_them_back(): void {
		global $wpdb;
		$p = $wpdb->prefix;
		$c = $this->db();
		$c->query( "CREATE TABLE {$p}mw_t_parent ( id int NOT NULL PRIMARY KEY ) ENGINE=InnoDB" );
		$c->query( "CREATE TABLE {$p}mw_t_child ( id int NOT NULL PRIMARY KEY, parent int NOT NULL, n int NOT NULL, CONSTRAINT {$p}mw_t_fk FOREIGN KEY (parent) REFERENCES {$p}mw_t_parent (id) ON DELETE CASCADE, CONSTRAINT {$p}mw_t_positive CHECK (n > 0) ) ENGINE=InnoDB" );
		$c->query( "INSERT INTO {$p}mw_t_parent VALUES (1)" );
		$c->query( "INSERT INTO {$p}mw_t_child VALUES (10, 1, 5)" );
		$before = $this->tables();
		$id     = $this->plugin_update( 3 );
		add_action( 'mw_update_restored', static function (): void {
			update_option( 'mw_test_after_restore', 'kept' ); // written after the swap
			throw new Failure( 'lease_lost', 'The test: the rollback\'s process is gone just after the swap.' );
		} );
		$this->ok( 'update.apply', array( 'release' => $id ) );
		remove_all_actions( 'mw_update_restored' );
		$create = $c->query( "SHOW CREATE TABLE {$p}mw_t_child" )->fetch_row()[1];
		$this->assertStringNotContainsString( "CONSTRAINT `{$p}mw_t_fk`", $create, 'stopped with its constraints under working names' );
		$held = Lease::wordpress()->held( time() );
		Lease::wordpress()->take( $held['holder'], 'update.apply', 1, time() - 100 );
		$this->assertSame( 'reversed', Recovery::run() );
		$create = $c->query( "SHOW CREATE TABLE {$p}mw_t_child" )->fetch_row()[1];
		$this->assertStringContainsString( "CONSTRAINT `{$p}mw_t_fk` FOREIGN KEY", $create, 'the foreign key by its own name again' );
		$this->assertStringContainsString( "CONSTRAINT `{$p}mw_t_positive` CHECK", $create, 'and the check' );
		$this->assertSame( array(), $c->query( "SHOW TABLES LIKE '{$p}mw\\_restor%'" )->fetch_all(), 'its old tables cleared' );
		wp_cache_flush();
		$this->assertSame( 'kept', get_option( 'mw_test_after_restore' ), 'no second restore' );
		delete_option( 'mw_test_after_restore' );
		$this->assertSame( $before, $this->tables(), 'the data as at the restore point' );
		$c->close();
		$this->assert_ended( $id );
	}

	public function test_an_update_restores_its_database_at_most_once(): void {
		$id = $this->plugin_update( 3 );
		add_action( 'mw_update_reversed', static function (): void {
			update_option( 'mw_test_after_restore', 'kept' ); // written after the restore
			throw new Failure( 'lease_lost', 'The test: the rollback\'s process is gone after its restore.' );
		}, 1 );
		$this->ok( 'update.apply', array( 'release' => $id ) );
		remove_all_actions( 'mw_update_reversed' );
		$held = Lease::wordpress()->held( time() );
		Lease::wordpress()->take( $held['holder'], 'update.apply', 1, time() - 100 );
		$this->assertSame( 'reversed', Recovery::run(), 'Recovery finishes the rollback (its maintenance still in force)' );
		wp_cache_flush();
		$this->assertSame( 'kept', get_option( 'mw_test_after_restore' ), 'without restoring the database a second time' );
		delete_option( 'mw_test_after_restore' );
		$this->assert_ended( $id );
	}

	public function test_a_command_that_rolls_back_a_stopped_update_ends_before_init_with_an_error(): void {
		$code = OwnCode::hash( $this->folder )['hash'];
		$id   = $this->plugin_update( 2 );
		add_action( 'mw_update_migrated', static function (): void {
			throw new Failure( 'lease_lost', 'The test: the process is gone.' );
		} );
		$this->ok( 'update.apply', array( 'release' => $id ) );
		remove_all_actions( 'mw_update_migrated' );
		$held = Lease::wordpress()->held( time() );
		Lease::wordpress()->take( $held['holder'], 'update.apply', 1, time() - 100 );
		$init = WP_CONTENT_DIR . '/mw-test-init.txt'; // its maintenance in force: WP-CLI runs through it all the same
		@unlink( $init );
		$mus = array(
			$this->mu( 'loopback', "add_filter( 'mw_update_loopback', static fn( array \$to ): array => array( 'url' => 'http://wordpress' . substr( \$to['url'], strlen( " . var_export( self::origin(), true ) . " ) ), 'headers' => \$to['headers'] + array( 'Host' => " . var_export( substr( self::origin(), strpos( self::origin(), '//' ) + 2 ), true ) . " ) ) );" ),
			$this->mu( 'init', "if ( 'cli' === PHP_SAPI ) {\n\tadd_action( 'init', static fn() => file_put_contents( " . var_export( $init, true ) . ", 'init' ) );\n}" ), // the command's own init, not the rollback's checks'
		);
		try {
			exec( 'wp --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) ) . " eval 'echo \"the command ran\";' 2>&1", $out, $exit );
		} finally {
			array_map( 'unlink', $mus );
		}
		$out = implode( "\n", $out );
		$this->assertNotSame( 0, $exit, 'it ends with an error: ' . $out );
		$this->assertStringContainsString( 'rolled back', $out );
		$this->assertStringNotContainsString( 'the command ran', $out );
		$this->assertFileDoesNotExist( $init, 'before init: none of the new code\'s hooks ran' );
		$got = $this->report( $id );
		$this->assertSame( array( 'reversed', 'rolled_back' ), array( $got['state'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'] );
		$this->assert_ended( $id );
	}

	public function test_a_finished_update_still_named_active_costs_a_visitor_nothing(): void {
		$id = $this->plugin_update( 2 );
		$this->assertSame( 'applied', $this->ok( 'update.apply', array( 'release' => $id ) )['state'] );
		// As if its process had ended just after its record: still named, its maintenance (run out) still there.
		update_option( Releases::ACTIVE, $id );
		( new Maintenance( $id ) )->on();
		touch( Maintenance::path(), time() - 601 );
		sleep( 3 );
		$this->assertSame( 200, $this->get( '/' )[0], 'nothing was rolled back, so the request goes on' );
		$this->assert_ended( $id );
		$this->assertSame( 'applied', $this->report( $id )['state'] );
	}

	public function test_maintenance_lets_only_its_pass_through_and_ends_by_itself(): void {
		$id   = \ManagedWord\Plugin\Ids::make( 'upd' );
		update_option( Releases::ACTIVE, $id ); // as while it applies (otherwise the plugin ends a maintenance no update names)
		Lease::wordpress()->take( "{$id}:test", 'update.apply', 300, time() ); // and holds the lease (otherwise Recovery finishes it)
		$m    = new Maintenance( $id );
		$pass = $m->on();
		$this->assertSame( $id, Maintenance::current() );
		$this->assertSame( 503, $this->get( '/' )[0], 'a visitor' );
		$this->assertSame( 503, $this->get( '/', array( 'X-MW-Pass' => str_repeat( 'b', 64 ) ) )[0], 'a wrong pass' );
		$this->assertSame( 200, $this->get( '/', array( 'X-MW-Pass' => $pass ) )[0], 'the pass' );
		$file = (string) file_get_contents( Maintenance::path() ) . (string) file_get_contents( ABSPATH . Maintenance::PASS );
		$this->assertStringNotContainsString( $pass, $file, 'only the pass\'s hash is written, never the pass' );
		$at = (string) filemtime( Maintenance::path() );
		$this->assertSame( 503, $this->get( '/?wp_scrape_key=' . md5( $at ) . '&wp_scrape_nonce=' . $at )[0], "WordPress's scrape keys don't open it" );
		$this->assertSame( 503, $this->get( '/?rest_route=/wp/v2/posts' )[0], 'nor another REST route' );
		$this->assertSame( 503, $this->get( '/?rest_route=/managedword/v1/request' )[0], 'nor the plugin\'s route by GET' );
		touch( Maintenance::path(), time() - 601 );
		$this->assertSame( 200, $this->get( '/' )[0], 'WordPress ends it by itself ten minutes after the update last moved it on' );
		$this->assertFileExists( Maintenance::path(), 'an update still active keeps its file, for Recovery' );
		delete_option( Releases::ACTIVE );
		Lease::wordpress()->release( "{$id}:test" );
		$this->assertSame( 200, $this->get( '/' )[0] );
		clearstatcache();
		$this->assertFileDoesNotExist( Maintenance::path(), 'and the plugin removes one no running update names' );
		file_put_contents( Maintenance::path(), "<?php \$upgrading = time();\n" );
		$this->assertSame( '', Maintenance::current(), 'another tool\'s' );
		try {
			$m->on();
			$this->fail( 'another tool\'s maintenance is left alone' );
		} catch ( \ManagedWord\Plugin\Refusal $busy ) {
			$this->assertSame( 'busy', $busy->refused );
		}
		Maintenance::sweep();
		$this->assertFileExists( Maintenance::path(), 'and never removed' );
		unlink( Maintenance::path() );
		sleep( 3 ); // as above
	}

	public function test_maintenance_lets_the_plugins_routes_through_core_index_php_only(): void {
		$id = \ManagedWord\Plugin\Ids::make( 'upd' );
		update_option( Releases::ACTIVE, $id );
		Lease::wordpress()->take( "{$id}:test", 'update.apply', 300, time() );
		( new Maintenance( $id ) )->on();
		$q = '?rest_route=/managedword/v1/request';
		foreach ( array( 'wp-login.php', 'xmlrpc.php', 'wp-comments-post.php', 'wp-admin/admin-ajax.php', 'wp-admin/admin-post.php', 'wp-cron.php', 'wp-signup.php', 'wp-trackback.php', 'wp-links-opml.php', 'wp-mail.php', 'wp-admin/index.php', 'wp-blog-header.php' ) as $script ) {
			[ $status ] = $this->get( "/{$script}{$q}", array( 'Content-Type' => 'application/json' ), 'POST', '{}' );
			$this->assertSame( 503, $status, "{$script} with the plugin's route is still in maintenance" );
		}
		$this->assertSame( 503, $this->get( '/wp-json/managedword/v1/request', array( 'Content-Type' => 'application/json' ), 'POST', '{}' )[0], 'a path that WordPress doesn\'t parse as the route (no pretty permalinks here)' );
		$this->assertSame( 503, $this->get( '/?rest_route=/managedword/v1/requestx', array(), 'POST', '{}' )[0] );
		[ $status, $body ] = $this->get( "/{$q}", array( 'Content-Type' => 'application/json' ), 'POST', '{}' );
		$this->assertNotSame( 503, $status, 'core\'s index.php with the route answers: ' . $body );
		[ $status ] = $this->get( "/index.php{$q}", array( 'Content-Type' => 'application/json' ), 'POST', '{}' );
		$this->assertNotSame( 503, $status );
		Lease::wordpress()->release( "{$id}:test" );
	}

	public function test_the_sweep_reads_the_running_update_from_the_database_not_a_cache(): void {
		global $wpdb;
		$id = \ManagedWord\Plugin\Ids::make( 'upd' );
		$this->assertFalse( get_option( Releases::ACTIVE ), 'none, as this process\'s cache now says' );
		( new Maintenance( $id ) )->on();
		$c = $this->db(); // another process starts the update meanwhile
		$c->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'on')", Releases::ACTIVE, $id ) );
		$c->close();
		Maintenance::sweep();
		$this->assertSame( $id, Maintenance::current(), 'its maintenance is kept' );
		Maintenance::remove( $id );
	}

	public function test_a_restore_point_puts_every_table_back_exactly(): void {
		global $wpdb;
		$p = $wpdb->prefix;
		$c = $this->db();
		$c->query( "CREATE TABLE {$p}mw_t_restore ( id int NOT NULL AUTO_INCREMENT PRIMARY KEY, flags bit(8) NULL, b varbinary(300) NULL, v longtext NULL, fl float NULL, g int GENERATED ALWAYS AS (id * 2) VIRTUAL ) ENGINE=InnoDB" );
		$c->query( "INSERT INTO {$p}mw_t_restore (id, flags, b, v, fl) VALUES (1, b'101', 0x00ff1a27, 'it''s \"one\";\\n-- two', 1.2345678), (2, NULL, '', NULL, NULL), (3, b'0', NULL, REPEAT('x;\\'', 1500000), -0.5)" );
		$c->query( "CREATE TABLE {$p}mw_t_parent ( id int NOT NULL PRIMARY KEY ) ENGINE=InnoDB" );
		$c->query( "CREATE TABLE {$p}mw_t_child ( id int NOT NULL PRIMARY KEY, parent int NOT NULL, CONSTRAINT {$p}mw_t_fk FOREIGN KEY (parent) REFERENCES {$p}mw_t_parent (id) ON DELETE CASCADE ) ENGINE=InnoDB" );
		$c->query( "INSERT INTO {$p}mw_t_parent VALUES (1), (2)" );
		$c->query( "INSERT INTO {$p}mw_t_child VALUES (10, 1), (20, 2)" );
		$c->query( "INSERT INTO {$p}postmeta (post_id, meta_key, meta_value) SELECT 1, CONCAT('mw_k', seq), REPEAT('v', 100) FROM (SELECT @r := @r + 1 AS seq FROM information_schema.COLUMNS, (SELECT @r := 0) z LIMIT 3000) s" );
		$c->query( "CREATE TABLE {$p}mw_t_keyless ( a int NULL, b varchar(10) NULL ) ENGINE=InnoDB" );
		$c->query( "INSERT INTO {$p}mw_t_keyless VALUES (1, 'x'), (1, 'x'), (NULL, NULL)" );
		$this->assertTrue( $c->query( "CREATE TABLE {$p}mw_t_after ( id int NOT NULL PRIMARY KEY, n int NOT NULL, CONSTRAINT {$p}mw_t_positive CHECK (n > 0) ) ENGINE=InnoDB" ), $c->error );
		$c->query( "INSERT INTO {$p}mw_t_after VALUES (1, 5)" );
		$before = $this->tables();
		$dir    = Releases::dir( 'upd_01JDX8E6K7M2Q8R4T6V0W2X4YZ', true );
		$point  = new RestorePoint( $dir, $p );
		$point->take( 'upd_01JDX8E6K7M2Q8R4T6V0W2X4YZ' );
		$this->assertTrue( $point->exists() );
		$this->assertSame( array(), glob( "{$dir}/*.part" ) );
		Lease::wordpress()->take( 'upd_test:1', 'update.apply', 300, time() );
		$lease = Lease::wordpress()->held( time() );
		// What an update's migration might do: change rows, values and options, drop one table, make another.
		$c->query( "UPDATE {$p}mw_t_restore SET v = 'changed', flags = b'11111111' WHERE id = 1" );
		$c->query( "DELETE FROM {$p}mw_t_parent WHERE id = 2" );
		$c->query( "DROP TABLE {$p}mw_t_child" );
		$c->query( "CREATE TABLE {$p}mw_t_made ( id int NOT NULL PRIMARY KEY ) ENGINE=InnoDB" );
		$c->query( "UPDATE {$p}options SET option_value = 'changed' WHERE option_name = 'blogname'" );
		$c->query( "DELETE FROM {$p}postmeta WHERE meta_key LIKE 'mw\\_k%' LIMIT 100" );
		$this->assertNotSame( $before, $this->tables() );
		$watch   = $this->db();
		$count   = static fn( string $t ): int => (int) ( ( $r = $watch->query( "SELECT COUNT(*) FROM {$p}{$t}" ) ) ? $r->fetch_row()[0] : -1 );
		$had     = array();
		foreach ( array( 'posts', 'postmeta', 'options', 'mw_t_restore', 'mw_t_parent' ) as $t ) {
			$had[ $t ] = $count( $t );
		}
		$missing = array();
		$made    = $point->restore( static function () use ( $count, $had, &$missing ): void {
			// While it loads, every table of the site is there whole: nothing is dropped or emptied before what replaces it is.
			foreach ( $had as $t => $n ) {
				if ( $count( $t ) < $n ) {
					$missing[ $t ] = true;
				}
			}
		} );
		$watch->close();
		$this->assertSame( array(), array_keys( $missing ), 'no table was missing or part-filled while the restore point loaded' );
		$this->assertSame( 1, $made['dropped'], 'the table made since is gone' );
		wp_cache_flush();
		$this->assertSame( $before, $this->tables(), 'every table, its structure and its rows, as at the restore point' );
		$this->assertSame( $lease, Lease::wordpress()->held( time() ), 'the plugin\'s own rows as they are now: the lease never lost' );
		$this->assertSame( array( '1', '1' ), $c->query( "SELECT COUNT(*), (SELECT COUNT(*) FROM {$p}mw_t_child WHERE id = 20) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = '{$p}mw_t_fk'" )->fetch_row(), 'a foreign key comes back by its name' );
		$this->assertSame( '2', $c->query( "SELECT g FROM {$p}mw_t_restore WHERE id = 1" )->fetch_row()[0], 'a generated column computed again' );
		$this->assertStringContainsString( "CONSTRAINT `{$p}mw_t_positive` CHECK", $c->query( "SHOW CREATE TABLE {$p}mw_t_after" )->fetch_row()[1], 'a named check by its own name' );
		$this->assertFalse( $c->query( "INSERT INTO {$p}mw_t_after VALUES (2, -1)" ), 'and still checking' );
		$this->assertSame( array(), $c->query( "SHOW TABLES LIKE '{$p}mw\\_restor%'" )->fetch_all(), 'no working table left' );
		$again = $point->restore();
		$this->assertSame( 0, $again['dropped'] );
		$this->assertSame( $before, $this->tables(), 'and run again (a restore stopped part-way), the same' );
		$c->query( "DELETE FROM {$p}postmeta WHERE meta_key LIKE 'mw\\_k%'" );
		$c->close();
		Lease::wordpress()->release( 'upd_test:1' );
		$point->remove();
	}

	/** WordPress's package for a version, unpacked once into the test container's /tmp; its folder, or null offline. */
	private static function package( string $version ): ?string {
		$dir = "/tmp/mw-core/{$version}";
		if ( is_file( "{$dir}/wordpress/wp-includes/version.php" ) ) {
			return "{$dir}/wordpress";
		}
		wp_mkdir_p( $dir );
		$zip = "{$dir}.zip";
		$md5 = trim( (string) @file_get_contents( "https://downloads.wordpress.org/release/wordpress-{$version}.zip.md5" ) );
		if ( ! preg_match( '/^[0-9a-f]{32}$/', $md5 ) || false === @copy( "https://downloads.wordpress.org/release/wordpress-{$version}.zip", $zip ) || md5_file( $zip ) !== $md5 ) {
			return null;
		}
		exec( 'unzip -q -o ' . escapeshellarg( $zip ) . ' -d ' . escapeshellarg( $dir ), $out, $code );
		return 0 === $code ? "{$dir}/wordpress" : null;
	}

	/** Every file under a folder: relative path => absolute path. */
	private static function files_in( string $dir ): array {
		$out = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			$out[ substr( (string) $f, strlen( $dir ) + 1 ) ] = (string) $f;
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/** An update of WordPress itself to the package in $pkg: wp-admin and wp-includes whole, its top files that differ. */
	private function core_update( string $pkg, string $to, array $checks = array() ): string {
		$root     = rtrim( ABSPATH, '/' );
		$manifest = array( 'code' => array(), 'files' => array() );
		$bytes    = array();
		$n        = 0;
		foreach ( array( 'wp-admin', 'wp-includes' ) as $folder ) {
			$files = self::files_in( "{$pkg}/{$folder}" );
			$sums  = array();
			$list  = array();
			++$n;
			foreach ( array_values( $files ) as $f => $abs ) {
				$rel          = array_keys( $files )[ $f ];
				$sums[ $rel ] = hash_file( 'sha256', $abs );
				$list[]       = array( 'path' => $rel, 'size' => filesize( $abs ), 'sha256' => $sums[ $rel ], 'mode' => '0644' );
				$bytes[ "{$n}.{$f}" ] = static fn() => (string) file_get_contents( $abs );
			}
			$manifest['code'][] = array( 'n' => $n, 'root' => 'wordpress', 'path' => $folder, 'op' => 'replace', 'expect' => OwnCode::hash( "{$root}/{$folder}" )['hash'], 'hash' => Manifest::hash( $sums ), 'files' => $list );
		}
		$top = static fn( string $d ): array => self::top( $d );
		$now = $top( $root );
		foreach ( array_unique( array_merge( $top( $pkg ), $now ) ) as $f ) {
			$has  = is_file( "{$root}/{$f}" ) ? array( 'size' => filesize( "{$root}/{$f}" ), 'sha256' => hash_file( 'sha256', "{$root}/{$f}" ) ) : 'absent';
			if ( ! is_file( "{$pkg}/{$f}" ) ) {
				$manifest['files'][] = array( 'n' => ++$n, 'root' => 'wordpress', 'path' => $f, 'op' => 'delete', 'expect' => $has );
				continue;
			}
			if ( is_array( $has ) && hash_file( 'sha256', "{$pkg}/{$f}" ) === $has['sha256'] ) {
				continue; // the same in both
			}
			$manifest['files'][] = array( 'n' => ++$n, 'root' => 'wordpress', 'path' => $f, 'op' => 'put', 'expect' => $has, 'size' => filesize( "{$pkg}/{$f}" ), 'sha256' => hash_file( 'sha256', "{$pkg}/{$f}" ), 'mode' => '0644' );
			$bytes[ (string) $n ] = (string) file_get_contents( "{$pkg}/{$f}" );
		}
		if ( ! $manifest['files'] ) {
			unset( $manifest['files'] );
		}
		[ $id, $got ] = $this->make( array( array( 'kind' => 'core', 'slug' => 'wordpress', 'from' => (string) get_bloginfo( 'version' ), 'to' => $to ) ), $manifest, $bytes, $checks );
		$this->assertSame( array( 'created', true ), array( $got['state'], $got['push']['complete'] ?? null ), substr( (string) wp_json_encode( $got ), 0, 2000 ) );
		return $id;
	}

	/** WordPress's own files at the top of a folder (wp-config.php aside). @return string[] */
	private static function top( string $dir ): array {
		return array_values( array_filter( scandir( $dir ) ?: array(), static fn( $f ) => is_file( "{$dir}/{$f}" ) && in_array( $f, Manifest::CORE_ROOT_FILES, true ) ) );
	}

	/** What WordPress's own code is now: its two folders' own-code hashes and its top files. */
	private static function core_now(): array {
		$root = rtrim( ABSPATH, '/' );
		$out  = array( 'wp-admin' => OwnCode::hash( "{$root}/wp-admin" )['hash'], 'wp-includes' => OwnCode::hash( "{$root}/wp-includes" )['hash'] );
		foreach ( self::top( $root ) as $f ) {
			$out[ $f ] = hash_file( 'sha256', "{$root}/{$f}" );
		}
		ksort( $out );
		return $out;
	}

	private static function version_file(): string {
		return (string) file_get_contents( ABSPATH . WPINC . '/version.php' );
	}

	public function test_wordpress_itself_is_updated_as_a_set_and_rolled_back(): void {
		$was  = (string) get_bloginfo( 'version' );
		$back = self::package( $was );
		$to   = '7.1.4' === $was ? '7.1.3' : '7.1.4';
		$pkg  = self::package( $to );
		if ( null === $back || null === $pkg ) {
			$this->markTestSkipped( "WordPress {$was} and {$to} couldn't be fetched from wordpress.org." );
		}
		$core   = self::core_now();
		$before = $this->tables();
		try {
			// An update to another version that leaves the front page failing (a must-use plugin that fails, put in after
			// its migration and taken out before the rollback's checks): rolled back, WordPress as it was, file for file.
			$breaker = WPMU_PLUGIN_DIR . '/mw-test-break.php';
			add_action( 'mw_update_migrated', static function () use ( $breaker ): void {
				wp_mkdir_p( WPMU_PLUGIN_DIR );
				file_put_contents( $breaker, "<?php\nif ( ! is_admin() && ! str_contains( (string) ( \$_SERVER['REQUEST_URI'] ?? '' ), 'wp-login.php' ) ) {\n\tmw_test_break_no_such_function();\n}\n" );
			} );
			add_action( 'mw_update_reversed', static fn() => @unlink( $breaker ), 9 );
			$id  = $this->core_update( $pkg, $to, array( '/?s=hours' ) );
			$got = $this->ok( 'update.apply', array( 'release' => $id ) );
			remove_all_actions( 'mw_update_migrated' );
			$this->assertSame( array( 'failed', 'check_failed', 'rolled_back', 'home' ), array( $got['state'], $got['code'] ?? null, $got['outcome'] ?? null, $got['failed_check']['check'] ?? null ), wp_json_encode( $got ) );
			$this->assertSame( array( 'home' => 200, 'login' => 200, 'admin' => 200, '/?s=hours' => 200 ), $got['rollback_checks'] );
			$this->assertSame( array( 'reversed', 'reversed' ), array_column( $got['changes'], 'state' ) );
			$this->assertSame( $core, self::core_now(), 'wp-admin, wp-includes and the top files as they were' );
			wp_cache_flush();
			$this->assertSame( $before, $this->tables() );
			$this->assert_ended( $id );

			// Applied: WordPress's own database upgrade run (here a no-op: both versions share their database version).
			$id  = $this->core_update( $pkg, $to );
			$got = $this->ok( 'update.apply', array( 'release' => $id ) );
			$this->assertSame( array( 'applied', 'applied' ), array( $got['state'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
			$this->assertSame( array( 'home' => 200, 'login' => 200, 'admin' => 200 ), $got['checks'] );
			$this->assertStringContainsString( "\$wp_version = '{$to}';", self::version_file() );
			$this->assertSame( hash_file( 'sha256', "{$pkg}/wp-login.php" ), hash_file( 'sha256', ABSPATH . 'wp-login.php' ) );
			$this->assertSame( OwnCode::hash( "{$pkg}/wp-includes" )['hash'], OwnCode::hash( ABSPATH . WPINC )['hash'] );
			$this->assertFileExists( ABSPATH . 'wp-config.php', 'never touched' );
			$this->assert_ended( $id );

			// And back, by another update.
			$id  = $this->core_update( $back, $was );
			$got = $this->ok( 'update.apply', array( 'release' => $id ) );
			$this->assertSame( 'applied', $got['state'], wp_json_encode( $got ) );
			$this->assertSame( $core, self::core_now(), 'WordPress as it was' );
		} finally {
			@unlink( WPMU_PLUGIN_DIR . '/mw-test-break.php' );
			if ( self::core_now() !== $core ) { // never leave wp-env's WordPress on another version
				exec( 'cp -a ' . escapeshellarg( $back ) . '/. ' . escapeshellarg( rtrim( ABSPATH, '/' ) ) );
			}
		}
	}

	public function test_a_restore_that_fails_part_way_leaves_no_working_table_and_says_why(): void {
		global $wpdb;
		$p     = $wpdb->prefix;
		$dir   = Releases::dir( 'upd_01JDX8E6K7M2Q8R4T6V0W2X4YZ', true );
		$point = new RestorePoint( $dir, $p );
		$gz    = new \ManagedWord\Plugin\Pull\Gzip( $point->path(), 'restore.sql.gz' );
		$gz->write( "SET NAMES utf8mb4;\nDROP TABLE IF EXISTS `{$p}mw_t_restore`;\nCREATE TABLE `{$p}mw_t_restore` (\n  `id` int NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\nINSERT INTO `{$p}mw_t_restore` (`id`) VALUES\n('1');\nDROP TABLE IF EXISTS `{$p}mw_t_after`;\nCREATE TABLE `{$p}mw_t_after` (\n  `id` int NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\nINSERT INTO `{$p}mw_t_after` (`id`) VALUES\n('1','2');\n" );
		$gz->close();
		$before = $this->tables();
		try {
			$point->restore();
			$this->fail( 'a restore point that can\'t be loaded was loaded' );
		} catch ( Failure $e ) {
			$this->assertStringContainsString( 'Column count', $e->getMessage(), 'the database\'s own reason, kept' );
		}
		$c = $this->db();
		$this->assertSame( array(), $c->query( "SHOW TABLES LIKE '{$p}mw\\_restor%'" )->fetch_all(), 'no working table left' );
		$c->close();
		$this->assertSame( $before, $this->tables(), 'and the site\'s tables untouched' );
		$point->remove();
	}

	public function test_a_restore_that_loses_its_lease_leaves_its_tables_to_whoever_holds_it_now(): void {
		global $wpdb;
		$p     = $wpdb->prefix;
		$dir   = Releases::dir( 'upd_01JDX8E6K7M2Q8R4T6V0W2X4YZ', true );
		$point = new RestorePoint( $dir, $p );
		$point->take( 'upd_01JDX8E6K7M2Q8R4T6V0W2X4YZ' );
		try {
			$point->restore( static function (): void {
				throw new Failure( 'lease_lost', 'The test: another process holds the lease now.' );
			} );
			$this->fail( 'the restore went on without its lease' );
		} catch ( Failure $e ) {
			$this->assertSame( 'lease_lost', $e->kind );
		}
		$c    = $this->db();
		$left = $c->query( "SHOW TABLES LIKE '{$p}mw\\_restoring\\_%'" )->fetch_all();
		$this->assertNotEmpty( $left, 'touched no more: the working tables are for whoever holds the lease now' );
		foreach ( $left as [ $t ] ) {
			$c->query( "DROP TABLE `{$t}`" );
		}
		$c->close();
		$point->remove();
	}

	public function test_release_get_says_how_large_the_database_an_update_restores_is(): void {
		$got = $this->report( $this->plugin_update( 2 ) );
		$this->assertGreaterThan( 100000, $got['database_bytes'] ?? 0, wp_json_encode( $got ) );
	}

	public function test_a_database_the_restore_point_cant_bring_back_refuses_the_update_with_nothing_changed(): void {
		global $wpdb;
		$p    = $wpdb->prefix;
		$code = OwnCode::hash( $this->folder )['hash'];
		$c    = $this->db();
		// A table without a primary key, on a server that requires one for every table it makes.
		$c->query( "CREATE TABLE {$p}mw_t_keyless ( a int NULL ) ENGINE=InnoDB" );
		$this->assertTrue( $c->query( 'SET GLOBAL innodb_force_primary_key = ON' ), $c->error );
		try {
			$got = $this->ok( 'update.apply', array( 'release' => $this->plugin_update( 2 ) ) );
		} finally {
			$c->query( 'SET GLOBAL innodb_force_primary_key = OFF' );
		}
		$this->assertSame( array( 'failed', 'refused' ), array( $got['state'], $got['code'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringContainsString( 'mw_t_keyless', $got['why'] );
		$this->assertArrayNotHasKey( 'outcome', $got, 'nothing was changed' );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'] );
		$this->assertSame( array(), $c->query( "SHOW TABLES LIKE '{$p}mw\\_restor%'" )->fetch_all(), 'no trial table left' );
		$c->query( "DROP TABLE {$p}mw_t_keyless" );

		// A value larger than the database takes in one statement: the restore point couldn't be loaded back.
		$c->query( "CREATE TABLE {$p}mw_t_big ( id int NOT NULL PRIMARY KEY, v longtext ) ENGINE=InnoDB" );
		$c->query( "INSERT INTO {$p}mw_t_big VALUES (1, REPEAT('b', 2000000))" );
		$packet = (int) $c->query( 'SELECT @@GLOBAL.max_allowed_packet' )->fetch_row()[0];
		$this->assertTrue( $c->query( 'SET GLOBAL max_allowed_packet = 1048576' ), $c->error );
		try {
			$got = $this->ok( 'update.apply', array( 'release' => $this->plugin_update( 2 ) ) );
		} finally {
			$c->query( "SET GLOBAL max_allowed_packet = {$packet}" );
		}
		$this->assertSame( array( 'failed', 'not_covered' ), array( $got['state'], $got['code'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringContainsString( 'Nothing was changed', $got['why'] );
		$this->assertArrayNotHasKey( 'outcome', $got );
		$this->assertSame( $code, OwnCode::hash( $this->folder )['hash'] );
		$this->assert_ended( $got['release'] );
		$c->close();
	}

	public function test_wordpress_own_top_files_go_in_after_its_folders_and_come_out_first(): void {
		$root = rtrim( ABSPATH, '/' );
		$pkg  = '/tmp/mw-core/same/wordpress';
		exec( 'rm -rf /tmp/mw-core/same && mkdir -p ' . escapeshellarg( $pkg ) . ' && cp -a ' . escapeshellarg( "{$root}/wp-admin" ) . ' ' . escapeshellarg( "{$root}/wp-includes" ) . ' ' . escapeshellarg( $pkg ) );
		foreach ( self::top( $root ) as $f ) {
			copy( "{$root}/{$f}", "{$pkg}/{$f}" );
		}
		file_put_contents( "{$pkg}/readme.html", "\n<!-- changed by the test -->\n", FILE_APPEND );
		$core    = self::core_now();
		$readme  = hash_file( 'sha256', "{$root}/readme.html" );
		$order   = array();
		$breaker = WPMU_PLUGIN_DIR . '/mw-test-break.php';
		add_action( 'mw_release_assembled', static function () use ( $root, $readme, &$order ): void {
			$order[] = hash_file( 'sha256', "{$root}/readme.html" ) === $readme ? 'folder, top files not yet' : 'folder, after the top files';
		} );
		add_action( 'mw_release_reversing', static function ( $id, string $kind ) use ( &$order ): void {
			$order[] = "reversing {$kind}";
		}, 10, 2 );
		add_action( 'mw_update_migrated', static function () use ( $breaker ): void {
			wp_mkdir_p( WPMU_PLUGIN_DIR );
			file_put_contents( $breaker, "<?php\nif ( ! is_admin() && ! str_contains( (string) ( \$_SERVER['REQUEST_URI'] ?? '' ), 'wp-login.php' ) ) {\n\tmw_test_break_no_such_function();\n}\n" );
		} );
		add_action( 'mw_update_reversed', static fn() => @unlink( $breaker ), 9 );
		try {
			$id  = $this->core_update( $pkg, (string) get_bloginfo( 'version' ) );
			$got = $this->ok( 'update.apply', array( 'release' => $id ) );
		} finally {
			@unlink( $breaker );
		}
		$this->assertSame( array( 'failed', 'rolled_back' ), array( $got['state'], $got['outcome'] ?? null ), wp_json_encode( $got ) );
		$this->assertSame( array( 'folder, top files not yet', 'folder, top files not yet', 'reversing file', 'reversing code', 'reversing code' ), $order );
		$this->assertSame( $core, self::core_now() );
		exec( 'rm -rf /tmp/mw-core/same' );
	}

	public function test_an_update_refused_after_taking_the_lease_gives_it_back(): void {
		$id = $this->plugin_update( 2 );
		add_action( 'mw_update_leased', static function (): void {
			throw new Failure( 'internal', 'The test: something fails before the update starts.' );
		} );
		[ $status, $no ] = $this->op( 'update.apply', array( 'release' => $id ) );
		remove_all_actions( 'mw_update_leased' );
		$this->assertSame( array( 409, 'failed' ), array( $status, $no['refused'] ?? null ), wp_json_encode( $no ) );
		$this->assertNull( Lease::wordpress()->held( time() ), 'the lease is given back' );
		$this->assertSame( 'applied', $this->ok( 'update.apply', array( 'release' => $id ) )['state'], 'and the update can be applied straight after' );
	}

	public function test_an_update_leaves_another_running_updates_working_tables_alone(): void {
		global $wpdb;
		$p     = $wpdb->prefix;
		$other = \ManagedWord\Plugin\Ids::make( 'upd' );
		$id    = $this->plugin_update( 2 );
		$c     = $this->db();
		$c->query( "CREATE TABLE {$p}mw_restoring_abcdef_0 ( id int NOT NULL PRIMARY KEY ) ENGINE=InnoDB" ); // another update restoring now
		Lease::wordpress()->take( "{$other}:x", 'update.apply', 300, time() );
		try {
			[ $status, $no ] = $this->op( 'update.apply', array( 'release' => $id ) );
		} finally {
			Lease::wordpress()->release( "{$other}:x" );
		}
		$this->assertSame( array( 409, 'busy' ), array( $status, $no['refused'] ?? null ), wp_json_encode( $no ) );
		$this->assertSame( 1, $c->query( "SHOW TABLES LIKE '{$p}mw\\_restoring\\_abcdef\\_0'" )->num_rows, 'its working table is still there' );
		$c->query( "DROP TABLE {$p}mw_restoring_abcdef_0" );
		$c->close();
	}

	public function test_what_an_update_may_change_is_checked_when_it_is_made(): void {
		$item  = array( 'kind' => 'plugin', 'slug' => $this->slug, 'from' => '1', 'to' => '2' );
		$files = self::v( 2 );
		$code  = self::code( 1, 'content', 'plugins/' . $this->slug, $this->folder, $files );
		$cases = array(
			'not its item'       => array( array( array( 'kind' => 'plugin', 'slug' => 'another', 'from' => '1', 'to' => '2' ) ), array( 'code' => array( $code ) ), 'isn\'t the folder of one of the update\'s items' ),
			'an item unchanged'  => array( array( $item, array( 'kind' => 'theme', 'slug' => 'twentytwentyfive', 'from' => '1', 'to' => '2' ) ), array( 'code' => array( $code ) ), 'has 0 changes' ),
			'core, no core item' => array( array( $item ), array( 'code' => array( $code ), 'files' => array( array( 'n' => 2, 'root' => 'wordpress', 'path' => 'wp-login.php', 'op' => 'delete', 'expect' => array( 'size' => 1, 'sha256' => str_repeat( 'a', 64 ) ) ) ) ), 'WordPress itself' ),
			'wp-config.php'      => array( array( $item, array( 'kind' => 'core', 'slug' => 'wordpress', 'from' => '7.1.5', 'to' => '7.1.5' ) ), array( 'code' => array( $code ), 'files' => array( array( 'n' => 2, 'root' => 'wordpress', 'path' => 'wp-config.php', 'op' => 'delete', 'expect' => array( 'size' => 1, 'sha256' => str_repeat( 'a', 64 ) ) ) ) ), 'wp-config.php' ),
			'not core\'s file'   => array( array( $item, array( 'kind' => 'core', 'slug' => 'wordpress', 'from' => '7.1.5', 'to' => '7.1.5' ) ), array( 'code' => array( $code ), 'files' => array( array( 'n' => 2, 'root' => 'wordpress', 'path' => 'wp-custom.php', 'op' => 'put', 'expect' => 'absent', 'size' => 5, 'sha256' => str_repeat( 'a', 64 ), 'mode' => '0644' ) ) ), 'WordPress\'s own files at its top' ),
			'an upload'          => array( array( $item ), array( 'code' => array( $code ), 'files' => array( array( 'n' => 2, 'root' => 'uploads', 'path' => 'x.txt', 'op' => 'delete', 'expect' => array( 'size' => 1, 'sha256' => str_repeat( 'a', 64 ) ) ) ) ), 'WordPress\'s own files at its top' ),
			'the plugin itself'  => array( array( array( 'kind' => 'plugin', 'slug' => 'managedword', 'from' => '1', 'to' => '2' ) ), array( 'code' => array( self::code( 1, 'content', 'plugins/managedword', \ManagedWord\Plugin\Plugin::dir(), array( 'x.php' => '<?php' ) ) ) ), 'own folder' ),
			'an add'             => array( array( $item ), array( 'code' => array( array( 'op' => 'add', 'expect' => 'absent' ) + $code ) ), 'op replace' ),
		);
		foreach ( $cases as $what => [ $items, $manifest, $says ] ) {
			[ , $got ] = $this->make( $items, $manifest, array() );
			$this->assertSame( 'failed', $got['state'], "{$what}: " . wp_json_encode( $got ) );
			$this->assertStringContainsString( $says, wp_json_encode( array( $got['why'], $got['refusals'] ?? array() ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), $what );
		}
		// A release still never touches WordPress itself, and the two operations never apply each other's.
		$rel  = \ManagedWord\Plugin\Ids::make( 'rel' );
		[ $status, $no ] = $this->op( 'update.apply', array( 'release' => $rel ) );
		$this->assertSame( array( 400, 'malformed' ), array( $status, $no['refused'] ) );
		$id = $this->plugin_update( 2 );
		[ $status, $no ] = $this->op( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 400, 'malformed' ), array( $status, $no['refused'] ), 'release.apply never applies an update' );
		[ $status, $no ] = $this->op( 'release.create', array( 'release' => $rel, 'summary' => array( 'size' => 2, 'sha256' => str_repeat( 'a', 64 ), 'rows' => 0, 'files' => 0, 'code' => 1 ), 'items' => array( $item ) ) );
		$this->assertSame( array( 400, 'malformed' ), array( $status, $no['refused'] ), 'a release carries no items' );
	}
}
