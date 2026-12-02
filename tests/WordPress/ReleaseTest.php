<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\OwnCode;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Release\Apply;
use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Release\Recovery;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Rows;
use ManagedWord\Plugin\Release\Store;
use ManagedWord\Plugin\Stream\Push;

/**
 * Real releases against the test site: rows, uploads and an own-code plugin folder, applied, checked, reversed and
 * checked identical to before. What a release touches is committed (it works on a connection of its own, which can't see
 * the test's open transaction), so the test's own rows and files are removed by hand afterwards.
 */
final class ReleaseTest extends \WP_UnitTestCase {

	use Signing;

	const ACME = 'mw-test-acme';

	private int $first = 0;
	private int $post  = 0;
	private int $meta  = 0;
	private string $uploads = '';
	private string $acme    = '';

	/** @var array<int, int> the ID counter of posts and postmeta before the test, to remove everything after it */
	private array $was = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$p = $wpdb->prefix;
		$this->clean();
		$wpdb->query( "CREATE TABLE {$p}mw_t_rel ( id int NOT NULL AUTO_INCREMENT PRIMARY KEY, v varchar(40) NOT NULL, b varbinary(16) NULL, fl float NULL, flags bit(8) NULL ) ENGINE=InnoDB" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_rel VALUES (1, 'one', 0x0001, 1.2345678, b'101'), (2, 'two', NULL, NULL, NULL), (3, 'three', '', 16777217, b'0')" ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE {$p}mw_t_rel_myisam ( id int NOT NULL PRIMARY KEY, v varchar(10) ) ENGINE=MyISAM" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_rel_myisam VALUES (1, 'm')" ); // phpcs:ignore
		$this->first = (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID), 0) + 1 FROM {$p}posts" ); // phpcs:ignore
		$this->post  = (int) wp_insert_post( array( 'post_title' => 'Our hours', 'post_content' => 'Open nine to five.', 'post_status' => 'publish' ) );
		$this->meta  = (int) add_post_meta( $this->post, 'hours_note', 'weekdays' );
		$this->was   = array( 'meta' => (int) $wpdb->get_var( "SELECT COALESCE(MAX(meta_id), 0) + 1 FROM {$p}postmeta" ) ); // phpcs:ignore
		$wpdb->query( 'COMMIT' ); // the release's connection must see them, and nothing of the test's may hold a row it locks
		$this->uploads = wp_upload_dir( null, false )['basedir'] . '/mw-release-test';
		$this->acme    = WP_CONTENT_DIR . '/plugins/' . self::ACME;
		wp_mkdir_p( $this->uploads );
		file_put_contents( "{$this->uploads}/keep.txt", "the old flyer\n" );
		file_put_contents( "{$this->uploads}/old.txt", "last year's menu\n" );
		chmod( "{$this->uploads}/old.txt", 0640 );
		wp_mkdir_p( "{$this->acme}/inc" );
		file_put_contents( "{$this->acme}/acme.php", "<?php\n// Plugin Name: Acme (test)\n// v1\n" );
		file_put_contents( "{$this->acme}/inc/a.php", "<?php // a\n" );
		$this->link();
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
		$this->clean();
		parent::tear_down();
	}

	/** Everything the test committed, removed: its rows, its tables, the release records, its files. */
	private function clean(): void {
		global $wpdb;
		$p = $wpdb->prefix;
		remove_all_actions( 'mw_release_checked' );
		remove_all_actions( 'mw_release_committed' );
		$c = $this->db();
		if ( $this->first > 0 ) {
			$c->query( "DELETE FROM {$p}postmeta WHERE post_id >= {$this->first}" );
			$c->query( "DELETE FROM {$p}posts WHERE ID >= {$this->first}" );
		}
		foreach ( array( 'mw_release_list', 'mw_releases', 'mw_reservations' ) as $t ) {
			$c->query( "DELETE FROM {$p}{$t}" );
		}
		$c->query( "DROP TABLE IF EXISTS {$p}mw_t_child, {$p}mw_t_parent, {$p}mw_t_rel, {$p}mw_t_rel_myisam" );
		// What the test's calls committed (each op commits the test's transaction): the link, its keys, used one-use values.
		$c->query( "DELETE FROM {$p}mw_keys" );
		$c->query( $wpdb->prepare( "DELETE FROM {$p}options WHERE option_name IN (%s, %s, %s, %s, %s) OR option_name LIKE %s", Releases::ACTIVE, Lease::OPTION, 'mw_link', 'mw_link_code', \ManagedWord\Plugin\Pause\Pause::OPTION, 'mw\\_nonce\\_%' ) );
		wp_cache_flush();
		$c->close();
		if ( \ManagedWord\Plugin\Update\Maintenance::PAUSE === \ManagedWord\Plugin\Update\Maintenance::current() ) {
			unlink( \ManagedWord\Plugin\Update\Maintenance::path() );
		}
		foreach ( array( wp_upload_dir( null, false )['basedir'] . '/mw-release-test', WP_CONTENT_DIR . '/plugins/' . self::ACME, WP_CONTENT_DIR . '/plugins/mw-test-new', WP_CONTENT_DIR . '/mu-plugins/mw-test-mu' ) as $d ) {
			exec( 'rm -rf ' . escapeshellarg( $d ) );
		}
		foreach ( array_merge( glob( WP_CONTENT_DIR . '/plugins/.mw-*' ) ?: array(), glob( WP_CONTENT_DIR . '/plugins/.mw-*/' ) ?: array() ) as $d ) {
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

	/** A write on live, committed at once, as another request would make it. */
	private function live( string $sql ): void {
		$c = $this->db();
		$this->assertTrue( $c->query( $sql ), $c->error );
		$c->close();
	}

	/** What the test's rows and files hold now: compared before a release and after it's reversed. */
	private function state(): array {
		global $wpdb;
		$p    = $wpdb->prefix;
		$c    = $this->db();
		$rows = array();
		foreach ( array(
			"SELECT * FROM {$p}posts WHERE ID >= {$this->first} ORDER BY ID",
			"SELECT * FROM {$p}postmeta WHERE post_id >= {$this->first} ORDER BY meta_id",
			"SELECT id, v, HEX(b), fl + 0e0, flags + 0 FROM {$p}mw_t_rel ORDER BY id",
		) as $q ) {
			$rows[] = $c->query( $q )->fetch_all( MYSQLI_ASSOC );
		}
		$c->close();
		$files = array();
		clearstatcache();
		foreach ( array( 'uploads' => $this->uploads, 'acme' => $this->acme ) as $label => $d ) {
			if ( ! is_dir( $d ) ) {
				continue;
			}
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $d, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST ) as $f ) {
				$files[ $label . substr( (string) $f, strlen( $d ) ) ] = ( $f->isDir() ? 'folder' : hash_file( 'sha256', (string) $f ) ) . ' ' . sprintf( '%o', fileperms( (string) $f ) & 0777 );
			}
		}
		ksort( $files );
		return array( $rows, $files );
	}

	private function counter( string $table ): int {
		$c      = $this->db();
		$create = $c->query( 'SHOW CREATE TABLE `' . $GLOBALS['wpdb']->prefix . $table . '`' )->fetch_row()[1];
		$c->close();
		return preg_match( '/AUTO_INCREMENT=(\d+)/', $create, $m ) ? (int) $m[1] : 1;
	}

	/** Calls an operation as Staging, its answer checked against its contract; returns [ status, result or refusal ]. */
	private function op( string $op, array $args ): array {
		$GLOBALS['wpdb']->query( 'COMMIT' ); // nothing of the test's transaction may hold what the release's connection needs
		$r      = $this->send( $op, $args, $this->callers['staging']['key'], $this->callers['staging']['secret'] );
		$json   = (string) wp_json_encode( $r->get_data() ); // as the REST server sends it: an empty object stays one
		$status = $r->get_status();
		$data   = json_decode( $json, true );
		if ( 200 === $status ) {
			$check = Contracts::get()->check( "roles/live/{$op}.response", json_decode( $json )->result );
			$this->assertTrue( $check['ok'], "{$op}: " . $check['errors'] . ' ' . wp_json_encode( $data['result'] ) );
			return array( 200, $data['result'] );
		}
		$this->assertTrue( Contracts::get()->check( 'roles/live/refusal', $data )['ok'], wp_json_encode( $data ) );
		return array( $status, $data );
	}

	private function ok( string $op, array $args ): array {
		[ $status, $data ] = $this->op( $op, $args );
		$this->assertSame( 200, $status, "{$op}: " . wp_json_encode( $data ) );
		return $data;
	}

	/** A row as live holds it now (drift.get). */
	private function row( string $table, string $key ): array {
		return $this->ok( 'drift.get', array( 'rows' => array( array( 'table' => $table, 'key' => $key ) ) ) )['rows'][0];
	}

	private function id(): string {
		return \ManagedWord\Plugin\Ids::make( 'rel' );
	}

	/** Pushes units ([ n, f, bytes ]) as one push; returns the answer's frames. */
	private function push( string $id, string $token, array $units, ?\Closure $crc = null, int $offset = 0 ): array {
		$GLOBALS['wpdb']->query( 'COMMIT' ); // Push reads the release through wpdb, as stream.php does
		$body = Push::MAGIC . wp_json_encode( array( 'push' => array( 'release' => $id ) ) ) . "\n";
		foreach ( $units as [ $n, $f, $bytes ] ) {
			$body .= wp_json_encode( array( 'part' => array( 'n' => $n ) + ( null === $f ? array() : array( 'f' => $f ) ) + array( 'offset' => $offset, 'length' => strlen( $bytes ) ) ) ) . "\n" . $bytes
				. wp_json_encode( array( 'sum' => array( 'crc32' => null === $crc ? hash( 'crc32b', $bytes ) : $crc( $bytes ) ) ) ) . "\n";
		}
		$body  .= "{\"end\":{}}\n";
		$out    = '';
		$status = 0;
		( new Push( static function ( int $s ) use ( &$status ): void {
			$status = $s;
		}, static function ( string $b ) use ( &$out ): void {
			$out .= $b;
		} ) )->serve( $body, $token );
		$this->assertStringStartsWith( Push::MAGIC, $out );
		$frames = array();
		foreach ( array_filter( explode( "\n", substr( $out, strlen( Push::MAGIC ) ) ) ) as $line ) {
			$this->assertTrue( Contracts::get()->check( 'roles/live/stream.push.answer', json_decode( $line ) )['ok'], $line );
			$frames[] = json_decode( $line, true );
		}
		return array( $status, $frames );
	}

	/** A manifest's bytes and the summary release.create takes for it. @return array{0: string, 1: array} */
	private static function summary( array $manifest ): array {
		$bytes = (string) wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES );
		return array( $bytes, array( 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ), 'rows' => count( $manifest['rows'] ?? array() ), 'files' => count( $manifest['files'] ?? array() ), 'code' => count( $manifest['code'] ?? array() ) ) );
	}

	/**
	 * Makes a release: release.create with the manifest's summary, the manifest pushed (unit 0, in parts of $part
	 * bytes), then release.get, which checks it. Returns [ the release's ID, release.get's answer, release.create's ].
	 */
	private function make( array $manifest, ?string $id = null, int $part = 0 ): array {
		$id = $id ?? $this->id();
		[ $bytes, $summary ] = self::summary( $manifest );
		$made = $this->ok( 'release.create', array( 'release' => $id, 'summary' => $summary ) );
		$this->assertSame( array( array( 'n' => 0, 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ) ) ), $made['units'], 'the manifest is pushed first, as unit 0' );
		foreach ( str_split( $bytes, $part > 0 ? $part : max( 1, strlen( $bytes ) ) ) as $i => $piece ) {
			[ $status ] = $this->push( $id, $made['token'], array( array( 0, null, $piece ) ), null, $i * ( $part > 0 ? $part : 0 ) );
			$this->assertSame( 200, $status );
		}
		return array( $id, $this->ok( 'release.get', array( 'release' => $id ) ), $made );
	}

	/** Makes a release and pushes its files; returns its ID. @param array<string, string> $bytes unit name => bytes */
	private function release( array $manifest, array $bytes, ?string $id = null ): string {
		[ $id, $got, $made ] = $this->make( $manifest, $id );
		$this->assertSame( array( 'created', true ), array( $got['state'], $got['manifest']['checked'] ?? null ), wp_json_encode( $got ) );
		$units = array();
		foreach ( $got['push']['units'] as $u ) {
			if ( 0 !== $u['n'] ) {
				$units[] = array( $u['n'], $u['f'] ?? null, $bytes[ Manifest::unit_name( $u['n'], $u['f'] ?? null ) ] );
			}
		}
		if ( $units ) {
			[ $status, $frames ] = $this->push( $id, $made['token'], $units );
			$this->assertSame( 200, $status );
			foreach ( array_filter( $frames, static fn( $f ) => isset( $f['have'] ) ) as $f ) {
				$this->assertTrue( $f['have']['complete'], wp_json_encode( $frames ) );
			}
		}
		return $id;
	}

	/** A manifest the release's check refuses: [ its code, its refusals ]. */
	private function refused( array $manifest ): array {
		[ , $got ] = $this->make( $manifest );
		$this->assertSame( 'failed', $got['state'], wp_json_encode( $got ) );
		return array( $got['code'], $got['refusals'] ?? array(), $got['why'] ?? '' );
	}

	private static function file( string $bytes, string $mode = '0644' ): array {
		return array( 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ), 'mode' => $mode );
	}

	/** The new version of the Acme folder: its files (path => bytes). */
	private function acme_v2(): array {
		return array( 'acme.php' => "<?php\n// Plugin Name: Acme (test)\n// v2\n", 'inc/a.php' => "<?php // a\n", 'inc/b.php' => "<?php // b, new in v2\n" );
	}

	private function code_change( int $n, array $files, array $folders = array() ): array {
		$list = array();
		$sums = array();
		foreach ( $files as $path => $bytes ) {
			$list[]        = array( 'path' => $path ) + self::file( $bytes );
			$sums[ $path ] = hash( 'sha256', $bytes );
		}
		return array( 'n' => $n, 'root' => 'content', 'path' => 'plugins/' . self::ACME, 'op' => 'replace', 'expect' => OwnCode::hash( $this->acme )['hash'], 'hash' => Manifest::hash( $sums, $folders ), 'files' => $list ) + ( $folders ? array( 'folders' => $folders ) : array() );
	}

	/** The plugin's own reversal (what a failure after the commit and Recovery use), run on a release: its change states after. */
	private function undo( string $id ): array {
		global $wpdb;
		$db    = Db::open();
		$store = new Store( $db, $wpdb->prefix );
		$apply = new Apply( $id, $db, $store, new Rows( $db, $wpdb->prefix ), Layout::current(), Releases::dir( $id, false ), array( PrivateDir::path( false ) ) );
		$apply->reverse();
		$states = array_column( $store->changes( $id ), 'state', 'n' );
		$db->close();
		return $states;
	}

	/** A code change on a folder directly under a content folder: add, replace or remove. */
	private function code_op( int $n, string $path, string $op, array $files = array() ): array {
		$list = array();
		$sums = array();
		foreach ( $files as $p => $bytes ) {
			$list[]     = array( 'path' => $p ) + self::file( $bytes );
			$sums[ $p ] = hash( 'sha256', $bytes );
		}
		$abs    = WP_CONTENT_DIR . '/' . $path;
		$expect = is_dir( $abs ) ? OwnCode::hash( $abs )['hash'] : 'absent';
		return array( 'n' => $n, 'root' => 'content', 'path' => $path, 'op' => $op, 'expect' => $expect ) + ( 'remove' === $op ? array() : array( 'hash' => Manifest::hash( $sums ), 'files' => $list ) );
	}

	/** Units' bytes for a code change's files: "n.f" => bytes. */
	private static function code_bytes( int $n, array $files ): array {
		$out = array();
		foreach ( array_values( $files ) as $f => $bytes ) {
			$out[ "{$n}.{$f}" ] = $bytes;
		}
		return $out;
	}

	/**
	 * The whole release: an update to a post, a new post and its meta at reserved IDs, a row deleted, a binary row
	 * changed, a new upload in a new folder, an upload replaced, one deleted, and an own-code plugin folder replaced.
	 *
	 * @return array{0: array, 1: array<string,string>, 2: array} the manifest, the units' bytes, the reservation
	 */
	private function whole_release( string $id ): array {
		$reserved = $this->ok( 'reservation.create', array( 'release' => $id, 'counters' => array( 'posts' => 1, 'postmeta' => 1 ) ) );
		$new_post = (string) $reserved['posts']['start'];
		$new_meta = (string) $reserved['postmeta']['start'];
		$now      = gmdate( 'Y-m-d H:i:s' );
		$new      = "a new flyer\n";
		$flyer    = "the new flyer, larger\n";
		$code     = $this->acme_v2();
		$manifest = array(
			'rows'  => array(
				array( 'n' => 1, 'table' => 'posts', 'key' => (string) $this->post, 'op' => 'update', 'expect' => $this->row( 'posts', (string) $this->post )['fingerprint'], 'values' => array( 'post_title' => 'Our winter hours', 'post_content' => 'Open ten to four.' ) ),
				array( 'n' => 2, 'table' => 'posts', 'key' => $new_post, 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'ID' => $new_post, 'post_author' => '0', 'post_date' => $now, 'post_date_gmt' => $now, 'post_modified' => $now, 'post_modified_gmt' => $now, 'post_title' => 'Holiday closures', 'post_name' => 'holiday-closures', 'post_status' => 'publish', 'post_type' => 'post', 'post_content' => 'Closed the 25th.', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) ),
				array( 'n' => 3, 'table' => 'postmeta', 'key' => $new_meta, 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'meta_id' => $new_meta, 'post_id' => $new_post, 'meta_key' => 'hours_note', 'meta_value' => 'holidays' ) ),
				array( 'n' => 4, 'table' => 'mw_t_rel', 'key' => '2', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '2' )['fingerprint'] ),
				array( 'n' => 5, 'table' => 'mw_t_rel', 'key' => '1', 'op' => 'update', 'expect' => $this->row( 'mw_t_rel', '1' )['fingerprint'], 'values' => array( 'b' => '0x00ff10', 'fl' => '2.5', 'flags' => '255', 'v' => "it's \"one\"\\" ) ),
			),
			'files' => array(
				array( 'n' => 6, 'root' => 'uploads', 'path' => 'mw-release-test/2026/12/new.txt', 'op' => 'put', 'expect' => 'absent' ) + self::file( $new ),
				array( 'n' => 7, 'root' => 'uploads', 'path' => 'mw-release-test/keep.txt', 'op' => 'put', 'expect' => array( 'size' => 14, 'sha256' => hash_file( 'sha256', "{$this->uploads}/keep.txt" ) ) ) + self::file( $flyer, '0664' ),
				array( 'n' => 8, 'root' => 'uploads', 'path' => 'mw-release-test/old.txt', 'op' => 'delete', 'expect' => array( 'size' => 17, 'sha256' => hash_file( 'sha256', "{$this->uploads}/old.txt" ) ) ),
			),
			'code'  => array( $this->code_change( 9, $code ) ),
			'after' => array( array( 'action' => 'flush_rewrite' ), array( 'action' => 'delete_transients', 'names' => array( 'mw_test_cached' ) ) ),
		);
		$bytes = array( '6' => $new, '7' => $flyer, '9.0' => $code['acme.php'], '9.1' => $code['inc/a.php'], '9.2' => $code['inc/b.php'] );
		return array( $manifest, $bytes, $reserved );
	}

	/* ------------------------------------------------------------------------------------------ the tests */

	public function test_a_whole_release_is_applied_then_reversed_to_exactly_what_was_there(): void {
		global $wpdb;
		$before = $this->state();
		$mark   = Changes::mark();
		$id     = $this->id();
		[ $manifest, $bytes, $reserved ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		set_transient( 'mw_test_cached', 'stale' );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( 'applied', $got['state'], wp_json_encode( $got ) );
		$this->assertSame( array_fill( 0, 9, 'applied' ), array_column( $got['changes'], 'state' ) );
		$this->assertSame( "posts:{$this->post}", $got['changes'][0]['target'], 'a row named as a manifest names it: its table without the prefix' );

		$c    = $this->db();
		$post = $c->query( "SELECT post_title, post_content FROM {$wpdb->prefix}posts WHERE ID = {$this->post}" )->fetch_assoc();
		$this->assertSame( array( 'post_title' => 'Our winter hours', 'post_content' => 'Open ten to four.' ), $post );
		$new = (int) $reserved['posts']['start'];
		$this->assertSame( 'Holiday closures', $c->query( "SELECT post_title FROM {$wpdb->prefix}posts WHERE ID = {$new}" )->fetch_row()[0], 'the new post at its reserved ID' );
		$this->assertSame( 'holidays', $c->query( "SELECT meta_value FROM {$wpdb->prefix}postmeta WHERE meta_id = {$reserved['postmeta']['start']} AND post_id = {$new}" )->fetch_row()[0] );
		$this->assertSame( '0', $c->query( "SELECT COUNT(*) FROM {$wpdb->prefix}mw_t_rel WHERE id = 2" )->fetch_row()[0], 'the row deleted' );
		$this->assertSame( array( '00FF10', '2.5', '255', "it's \"one\"\\" ), $c->query( "SELECT HEX(b), fl + 0e0, flags + 0, v FROM {$wpdb->prefix}mw_t_rel WHERE id = 1" )->fetch_row(), 'binary, float, bit and quoted text, exactly' );
		$c->close();
		$this->assertSame( "a new flyer\n", file_get_contents( "{$this->uploads}/2026/12/new.txt" ) );
		$this->assertSame( "the new flyer, larger\n", file_get_contents( "{$this->uploads}/keep.txt" ) );
		$this->assertSame( '0664', sprintf( '%04o', fileperms( "{$this->uploads}/keep.txt" ) & 0777 ) );
		$this->assertFileDoesNotExist( "{$this->uploads}/old.txt" );
		$this->assertSame( $manifest['code'][0]['hash'], OwnCode::hash( $this->acme )['hash'], 'the plugin folder is the new one' );
		$this->assertSame( "<?php // b, new in v2\n", file_get_contents( "{$this->acme}/inc/b.php" ) );
		$this->assertEmpty( glob( WP_CONTENT_DIR . '/plugins/.mw-*' ), 'no half-made or old folder left among the plugins' );
		$this->assertNotSame( $mark, Changes::mark(), 'the change mark moved' );
		$this->assertNull( Lease::wordpress()->held( time() ), 'the lease is given back' );
		$this->assertFalse( get_option( Releases::ACTIVE ) );
		$this->assertFalse( get_transient( 'mw_test_cached' ), 'the after actions ran' );
		$this->assertDirectoryDoesNotExist( Releases::dir( $id, false ) . '/in', 'what was pushed is gone once it is in place' );
		$again = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( 'applied', $again['state'], 'applying again answers as it stands' );

		$this->assertSame( array_fill( 1, 9, 'reversed' ), $this->undo( $id ), 'the plugin\'s own reversal (a failure after the commit, Recovery)' );
		$this->assertSame( $before, $this->state(), 'rows, files, modes and the plugin folder exactly as before' );
	}

	public function test_a_write_on_live_to_a_row_the_release_holds_waits_and_lands_after_it(): void {
		global $wpdb;
		$id = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'posts', 'key' => (string) $this->post, 'op' => 'update', 'expect' => $this->row( 'posts', (string) $this->post )['fingerprint'], 'values' => array( 'post_title' => 'From the release' ) ) ) ), array() );
		$other   = $this->db();
		$waited  = null;
		add_action( 'mw_release_checked', function () use ( $other, $wpdb, &$waited ): void {
			$other->query( "UPDATE {$wpdb->prefix}posts SET post_excerpt = 'from live' WHERE ID = {$this->post}", MYSQLI_ASYNC );
			usleep( 500000 );
			$read = array( $other );
			$err  = array();
			$rej  = array();
			$waited = 0 === mysqli_poll( $read, $err, $rej, 0, 0 ); // still waiting on the release's lock
		} );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( 'applied', $got['state'] );
		$this->assertTrue( $waited, 'the write on live waited for the release' );
		$this->assertNotFalse( $other->reap_async_query(), $other->error );
		$other->close();
		$c = $this->db();
		$this->assertSame( array( 'From the release', 'from live' ), $c->query( "SELECT post_title, post_excerpt FROM {$wpdb->prefix}posts WHERE ID = {$this->post}" )->fetch_row(), 'both stand: the live write landed after the release, not under it' );
		$c->close();
		$this->assertSame( array( 1 => 'changed_since' ), $this->undo( $id ), 'the row live changed after the release is left' );
	}

	public function test_a_row_changed_since_the_rebase_refuses_the_whole_release_and_nothing_changes(): void {
		global $wpdb;
		$id = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		$this->live( "UPDATE {$wpdb->prefix}mw_t_rel SET v = 'edited on live' WHERE id = 1" );
		$before = $this->state();
		$got    = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'failed', 'refused', false ), array( $got['state'], $got['code'], $got['passes'] ) );
		$this->assertSame( array( array( 'n' => 5, 'code' => 'changed' ) ), array_map( static fn( $r ) => array( 'n' => $r['n'], 'code' => $r['code'] ), $got['refusals'] ) );
		$this->assertStringContainsString( 'Change 5', $got['why'] );
		$this->assertSame( array(), $got['changes'], 'nothing planned, nothing applied' );
		$this->assertSame( $before, $this->state(), 'no row written and no file moved' );
		$this->assertDirectoryDoesNotExist( Releases::dir( $id, false ) . '/in', 'a refused release leaves nothing it pushed' );
		$this->assertNull( Lease::wordpress()->held( time() ) );
		$this->assertFalse( get_option( Releases::ACTIVE ) );
		[ $status, $no ] = $this->op( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 409, 'release_state' ), array( $status, $no['refused'] ), 'Staging rebases and makes a new release' );
	}

	public function test_an_insert_at_an_id_taken_on_live_refuses(): void {
		global $wpdb;
		$id       = $this->id();
		$reserved = $this->ok( 'reservation.create', array( 'release' => $id, 'counters' => array( 'mw_t_rel' => 1 ) ) );
		$this->assertSame( 4, $reserved['mw_t_rel']['start'] );
		$this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '4', 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'id' => '4', 'v' => 'four' ) ) ) ), array(), $id );
		$this->live( "INSERT INTO {$wpdb->prefix}mw_t_rel (id, v) VALUES (4, 'an import took it')" ); // an import that ignores the counter
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'failed', 'key_taken' ), array( $got['state'], $got['refusals'][0]['code'] ) );
		$c = $this->db();
		$this->assertSame( 'an import took it', $c->query( "SELECT v FROM {$wpdb->prefix}mw_t_rel WHERE id = 4" )->fetch_row()[0] );
		$c->close();
		// Outside the range set aside: refused when the release is made.
		$nine = array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '9', 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'id' => '9', 'v' => 'x' ) ) ) );
		$this->assertSame( 'created', $this->make( $nine )[1]['state'], 'no reservation for this release: any free ID' );
		$rid = $this->id();
		$this->ok( 'reservation.create', array( 'release' => $rid, 'counters' => array( 'mw_t_rel' => 1 ) ) );
		$this->assertSame( 'outside_reservation', $this->make( $nine, $rid )[1]['code'] );
	}

	public function test_a_reservation_is_made_once_and_a_preview_writes_nothing(): void {
		global $wpdb;
		$id    = $this->id();
		$first = $this->ok( 'reservation.create', array( 'release' => $id, 'counters' => array( 'posts' => 2, 'mw_t_rel' => 3 ) ) );
		$this->assertSame( array( 'start' => 4, 'count' => 3 ), $first['mw_t_rel'] );
		$this->assertSame( 7, $this->counter( 'mw_t_rel' ) );
		$posts = $this->counter( 'posts' );
		$this->assertSame( $first['posts']['start'] + 2, $posts );
		$again = $this->ok( 'reservation.create', array( 'release' => $id, 'counters' => array( 'mw_t_rel' => 3, 'posts' => 2 ) ) );
		$this->assertSame( $first, $again, 'the same ranges' );
		$this->assertSame( array( 7, $posts ), array( $this->counter( 'mw_t_rel' ), $this->counter( 'posts' ) ), 'and no counter moved again' );
		[ $status, $no ] = $this->op( 'reservation.create', array( 'release' => $id, 'counters' => array( 'mw_t_rel' => 4, 'posts' => 2 ) ) );
		$this->assertSame( array( 409, 'request_reused' ), array( $status, $no['refused'] ) );

		$c     = $this->db();
		$count = static fn() => (int) $c->query( "SELECT COUNT(*) FROM {$wpdb->prefix}mw_reservations" )->fetch_row()[0];
		$had   = $count();
		$other = $this->id();
		$peek  = $this->ok( 'reservation.create', array( 'release' => $other, 'counters' => array( 'mw_t_rel' => 5 ), 'preview' => true ) );
		$this->assertSame( array( 'mw_t_rel' => array( 'start' => 7, 'count' => 5 ) ), $peek );
		$this->assertSame( 7, $this->counter( 'mw_t_rel' ), 'a preview moves no counter' );
		$this->assertSame( $had, $count(), 'and records nothing' );
		$this->assertNull( Lease::wordpress()->held( time() ) );
		$c->close();
		[ $status, $no ] = $this->op( 'reservation.create', array( 'release' => $other, 'counters' => array( 'mw_t_rel_myisam' => 1 ) ) );
		$this->assertSame( array( 409, 'bad_reservation' ), array( $status, $no['refused'] ), 'a table without a counter' );
	}

	public function test_a_failure_after_the_rows_are_in_reverses_everything(): void {
		global $wpdb;
		$id = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		$before = $this->state();
		// Between the commit and the files: something on live puts a file where the new upload's folder should be.
		add_action( 'mw_release_committed', function (): void {
			file_put_contents( "{$this->uploads}/2026", 'a file where a folder goes' );
		} );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'failed', 'changed' ), array( $got['state'], $got['code'] ), wp_json_encode( $got ) );
		$this->assertStringContainsString( 'reversed', $got['why'] );
		$this->assertSame( array( 'reversed', 'reversed', 'reversed', 'reversed', 'reversed', 'planned', 'planned', 'planned', 'planned' ), array_column( $got['changes'], 'state' ), 'the rows reversed; the files and code never made' );
		unlink( "{$this->uploads}/2026" );
		$this->assertSame( $before, $this->state(), 'every row back as it was, and no file or folder moved' );
		$this->assertNull( Lease::wordpress()->held( time() ) );
		$this->assertFalse( get_option( Releases::ACTIVE ) );
		$this->assertStringNotContainsString( ABSPATH, (string) $got['why'], 'no path in the reason' );
		$this->assertStringNotContainsString( WP_CONTENT_DIR, (string) $got['why'] );
	}

	public function test_an_apply_that_stops_part_way_is_reversed_on_the_next_boot(): void {
		global $wpdb;
		$id = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		$before = $this->state();
		// release.apply as far as its rows and its files, then its process dies: the lease runs out, the flag stays.
		$lease = Lease::wordpress();
		$lease->take( $id, 'release.apply', Apply::LEASE, time() );
		$db    = Db::open();
		$store = new Store( $db, $wpdb->prefix );
		$this->assertTrue( $store->set( $id, array( 'state' => 'applying', 'holder' => $id ), array( 'created' ) ) );
		update_option( Releases::ACTIVE, $id, true );
		$private = array( PrivateDir::path( false ) );
		$apply   = new Apply( $id, $db, $store, new Rows( $db, $wpdb->prefix ), Layout::current(), Releases::dir( $id, false ), $private, $lease );
		$this->assertSame( array(), $apply->rows() );
		$apply->files();
		$db->close();
		$this->assertSame( 'Our winter hours', $this->db()->query( "SELECT post_title FROM {$wpdb->prefix}posts WHERE ID = {$this->post}" )->fetch_row()[0], 'part-way: the rows are in' );
		$this->assertSame( '', Recovery::run(), 'nothing while the release still holds its lease' );
		$lease->take( $id, 'release.apply', 1, time() - 100 ); // it ran out
		$this->assertSame( 'reversed', Recovery::run() );
		$this->assertSame( $before, $this->state(), 'every row and file back as it was' );
		$this->assertFalse( get_option( Releases::ACTIVE ) );
		$this->assertNull( Lease::wordpress()->held( time() ) );
		$got = $this->ok( 'release.get', array( 'release' => $id ) );
		$this->assertSame( array( 'reversed', 'stopped', true ), array( $got['state'], $got['code'], $got['passes'] ) );
		$this->assertSame( '', Recovery::run(), 'and once only' );
	}

	public function test_reversing_leaves_what_live_changed_since_and_says_so(): void {
		global $wpdb;
		$id = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $id ) )['state'] );
		$this->live( "UPDATE {$wpdb->prefix}posts SET post_title = 'Edited on live after' WHERE ID = {$this->post}" );
		file_put_contents( "{$this->uploads}/keep.txt", "replaced on live after\n" );
		$states = $this->undo( $id );
		$this->assertSame( array( 1 => 'changed_since', 2 => 'reversed', 3 => 'reversed', 4 => 'reversed', 5 => 'reversed', 6 => 'reversed', 7 => 'changed_since', 8 => 'reversed', 9 => 'reversed' ), $states );
		$this->assertStringContainsString( 'changed on live since the release', $this->ok( 'release.get', array( 'release' => $id ) )['changes'][0]['why'] );
		$c = $this->db();
		$this->assertSame( 'Edited on live after', $c->query( "SELECT post_title FROM {$wpdb->prefix}posts WHERE ID = {$this->post}" )->fetch_row()[0], 'live\'s later edit stands' );
		$c->close();
		$this->assertSame( "replaced on live after\n", file_get_contents( "{$this->uploads}/keep.txt" ) );
		$this->assertSame( "last year's menu\n", file_get_contents( "{$this->uploads}/old.txt" ), 'the rest put back' );
	}

	public function test_a_part_with_a_bad_crc_is_refused_and_sent_again(): void {
		$bytes = str_repeat( 'flyer ', 100000 );
		$id    = $this->id();
		[ , , $made ] = $this->make( array( 'files' => array( array( 'n' => 1, 'root' => 'uploads', 'path' => 'mw-release-test/big.txt', 'op' => 'put', 'expect' => 'absent' ) + self::file( $bytes ) ) ), $id );
		$this->assertGreaterThanOrEqual( 65536, $made['push_max'] );
		$first = substr( $bytes, 0, 250000 );
		[ , $frames ] = $this->push( $id, $made['token'], array( array( 1, null, $first ) ), static fn( $b ) => '00000000' );
		$this->assertSame( array( array( 'rejected' => array( 'n' => 1, 'offset' => 0, 'why' => 'crc' ) ), array( 'have' => array( 'n' => 1, 'offset' => 0, 'size' => strlen( $bytes ), 'complete' => false ) ), array( 'end' => array() ) ), $frames );
		[ , $frames ] = $this->push( $id, $made['token'], array( array( 1, null, $first ) ) );
		$this->assertSame( array( 'n' => 1, 'offset' => 250000, 'size' => strlen( $bytes ), 'complete' => false ), $frames[0]['have'] );
		[ , $frames ] = $this->push( $id, $made['token'], array( array( 1, null, 'x' ) ), null, 300000 );
		$this->assertSame( 'gap', $frames[0]['rejected']['why'], 'a part past what is held' );
		$got = $this->ok( 'release.get', array( 'release' => $id ) );
		$this->assertFalse( $got['push']['complete'] );
		$this->assertSame( array( 0, 1 ), array_column( $got['push']['units'], 'n' ), 'the manifest (0), then the file' );
		$this->assertSame( array( 'n' => 1, 'size' => strlen( $bytes ), 'have' => 250000, 'complete' => false ), $got['push']['units'][1] );
		$this->assertTrue( $got['push']['units'][0]['complete'] );
		[ $status, $no ] = $this->op( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 409, 'push_incomplete' ), array( $status, $no['refused'] ) );
		[ , $frames ] = $this->push( $id, $made['token'], array( array( 1, null, substr( $bytes, 250000 ) ) ), null, 250000 );
		$this->assertTrue( $frames[0]['have']['complete'] );
		[ , $frames ] = $this->push( $id, str_repeat( '0', 64 ), array( array( 1, null, 'x' ) ) );
		$this->assertSame( 'bad_token', $frames[0]['refused']['refused'] );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $id ) )['state'] );
		$this->assertSame( $bytes, file_get_contents( "{$this->uploads}/big.txt" ) );
		[ , $frames ] = $this->push( $id, $made['token'], array( array( 1, null, 'x' ) ) );
		$this->assertSame( 'bad_token', $frames[0]['refused']['refused'], 'an applied release takes no more pushes: its token is gone' );
	}

	public function test_drift_fingerprints_are_the_pulls(): void {
		global $wpdb;
		$GLOBALS['wpdb']->query( 'COMMIT' );
		[ , $made ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup' ) );
		$this->assertSame( 'ready', $made['result']['state'] );
		$fp   = json_decode( (string) file_get_contents( Pull::dir( $made['result']['pull'], false ) . '/fingerprints.json' ), true );
		$keys = array( array( 'posts', (string) $this->post ), array( 'postmeta', (string) $this->meta ), array( 'mw_t_rel', '1' ), array( 'mw_t_rel', '2' ), array( 'mw_t_rel', '3' ) );
		$got  = $this->ok( 'drift.get', array( 'rows' => array_map( static fn( $k ) => array( 'table' => $k[0], 'key' => $k[1] ), $keys ), 'files' => array( array( 'root' => 'uploads', 'path' => 'mw-release-test/keep.txt' ), array( 'root' => 'uploads', 'path' => 'mw-release-test/none.txt' ) ), 'own' => array( 'content:plugins/' . self::ACME ) ) );
		foreach ( $keys as $i => [ $table, $key ] ) {
			$this->assertSame( $fp['tables'][ $wpdb->prefix . $table ]['rows'][ $key ], $got['rows'][ $i ]['fingerprint'], "{$table} {$key}" );
		}
		$this->assertSame( array( 'id' => '1', 'v' => 'one', 'b' => '0x0001', 'fl' => '1.2345677614212036', 'flags' => '5' ), $got['rows'][2]['values'] );
		$this->assertSame( '0x', $got['rows'][4]['values']['b'], 'an empty binary value' );
		$this->assertSame( hash( 'sha256', "the old flyer\n" ), $got['files'][0]['sha256'] );
		$this->assertTrue( $got['files'][1]['absent'] );
		$this->assertSame( OwnCode::hash( $this->acme ), $got['own'][ 'content:plugins/' . self::ACME ] );
		$miss = $this->ok( 'drift.get', array( 'rows' => array( array( 'table' => 'posts', 'key' => '999999999' ), array( 'table' => 'no_such', 'key' => '1' ), array( 'table' => 'mw_keys', 'key' => 'x' ), array( 'table' => 'posts', 'key' => 'x' ) ) ) );
		$this->assertSame( array( array( 'absent' => true ), array( 'refused' => 'no_table' ), array( 'refused' => 'own_table' ), array( 'refused' => 'bad_key' ) ), array_map( static fn( $r ) => array_diff_key( $r, array( 'table' => 1, 'key' => 1 ) ), $miss['rows'] ) );
		Pull::delete( $made['result']['pull'], $this->callers['backups']['key'] );
	}

	public function test_releases_are_kept_90_days_and_one_never_applied_loses_its_files_after_7(): void {
		global $wpdb;
		$file   = array( 'files' => array( array( 'n' => 1, 'root' => 'uploads', 'path' => 'mw-release-test/x.txt', 'op' => 'put', 'expect' => 'absent' ) + self::file( 'x' ) ) );
		$unused = $this->release( $file, array( '1' => 'x' ) );
		$old    = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) ), array() );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $old ) )['state'] );
		$busy = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '2', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '2' )['fingerprint'] ) ) ), array() );
		$this->live( "UPDATE {$wpdb->prefix}mw_release_list SET state = 'applying' WHERE release_id = '{$busy}'" );
		$this->live( "UPDATE {$wpdb->prefix}mw_release_list SET created = UTC_TIMESTAMP() - INTERVAL 8 DAY WHERE release_id = '{$unused}'" );
		$this->live( "UPDATE {$wpdb->prefix}mw_release_list SET created = UTC_TIMESTAMP() - INTERVAL 91 DAY WHERE release_id IN ('{$old}', '{$busy}')" );
		$this->assertDirectoryExists( Releases::dir( $old, false ) );
		$this->assertSame( 1, Releases::cleanup() );
		[ $status, $gone ] = $this->op( 'release.get', array( 'release' => $old ) );
		$this->assertSame( array( 409, 'unknown_release' ), array( $status, $gone['refused'] ) );
		$this->assertDirectoryDoesNotExist( Releases::dir( $old, false ), 'its folder, and what it kept, removed' );
		$got = $this->ok( 'release.get', array( 'release' => $unused ) );
		$this->assertSame( array( 'failed', 'expired' ), array( $got['state'], $got['code'] ) );
		$this->assertDirectoryDoesNotExist( Releases::dir( $unused, false ) . '/in' );
		$this->assertSame( 'applying', $this->ok( 'release.get', array( 'release' => $busy ) )['state'], 'never while it applies' );
	}

	public function test_what_a_release_may_change_is_checked_when_it_is_made(): void {
		$id = $this->id();
		$bad = array(
			'not_transactional' => array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel_myisam', 'key' => '1', 'op' => 'delete', 'expect' => str_repeat( 'a', 32 ) ) ) ),
			'bad_manifest'      => array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '1', 'op' => 'update', 'expect' => str_repeat( 'a', 32 ), 'values' => array( 'nope' => 'x' ) ) ) ),
		);
		foreach ( $bad as $code => $manifest ) {
			$this->assertSame( $code, $this->refused( $manifest )[0] );
		}
		$own = array( 'code' => array( array( 'n' => 1, 'root' => 'content', 'path' => 'plugins/managedword', 'op' => 'remove', 'expect' => str_repeat( 'a', 64 ) ) ) );
		[ $code, , $why ] = $this->refused( $own );
		$this->assertSame( 'bad_manifest', $code );
		$this->assertStringContainsString( "Managed Word plugin's own folder", $why );
		foreach ( array(
			'wp-config.php'  => array( 'files' => array( array( 'n' => 1, 'root' => 'wordpress', 'path' => 'wp-config.php', 'op' => 'delete', 'expect' => array( 'size' => 1, 'sha256' => str_repeat( 'a', 64 ) ) ) ) ),
			'an own option'  => array( 'rows' => array( array( 'n' => 1, 'table' => 'options', 'key' => '999999', 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'option_id' => '999999', 'option_name' => 'MW_Link ', 'option_value' => 'x' ) ) ) ),
			'a nested code'  => array( 'code' => array( $this->code_op( 1, 'plugins/' . self::ACME . '/inc', 'remove' ) ) ),
		) as $what => $manifest ) {
			$this->assertSame( 'bad_manifest', $this->refused( $manifest )[0], $what );
		}
		$keys = array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_keys', 'key' => 'key_x', 'op' => 'delete', 'expect' => str_repeat( 'a', 32 ) ) ) );
		$this->assertStringContainsString( "plugin's own table", $this->refused( $keys )[2] );
		// The same ID with the same manifest is the same release; with another, refused.
		$m     = array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) );
		$first = $this->ok( 'release.create', array( 'release' => $id, 'summary' => self::summary( $m )[1] ) );
		$again = $this->ok( 'release.create', array( 'release' => $id, 'summary' => self::summary( $m )[1] ) );
		$this->assertNotSame( $first['token'], $again['token'], 'a new token, the old one replaced' );
		[ $status, $no ] = $this->op( 'release.create', array( 'release' => $id, 'summary' => self::summary( array( 'rows' => array( $m['rows'][0], array( 'n' => 2, 'table' => 'mw_t_rel', 'key' => '2', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '2' )['fingerprint'] ) ) ) )[1] ) );
		$this->assertSame( array( 409, 'request_reused' ), array( $status, $no['refused'] ) );
		[ $status, $no ] = $this->call( 'care', 'release.get', array( 'release' => $id ) );
		$this->assertSame( 'not_allowed', $no['refused'], 'only Staging is ever allowed a release' );
	}

	/* ------------------------------------------------------------------------------------------ the lease */

	/** The lease as it stands, whoever holds it. */
	private function lease_now(): ?array {
		return ( new \ManagedWord\Plugin\WordPressLeaseStore() )->read();
	}

	/** A slow apply whose lease runs out mid-way: Recovery reverses it, and the apply stops at its next step. */
	public function test_recovery_during_a_slow_apply_leaves_one_actor_and_a_true_record(): void {
		$id = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		$before = $this->state();
		$ran    = '';
		add_action( 'mw_release_committed', function () use ( &$ran ): void {
			$store = new \ManagedWord\Plugin\WordPressLeaseStore();
			$held  = $store->read();
			$store->replace( $held, array( 'until' => time() - 1 ) + $held ); // the apply took longer than its lease
			$ran = Recovery::run();                                          // another request, meanwhile
		} );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( 'reversed', $ran, 'Recovery reversed it' );
		$this->assertSame( array( 'reversed', 'stopped' ), array( $got['state'], $got['code'] ), wp_json_encode( $got ) );
		$this->assertSame( $before, $this->state(), 'and the apply moved nothing after it: rows, files and code as before' );
		$this->assertFalse( get_option( Releases::ACTIVE ) );
		$this->assertNull( $this->lease_now() );
	}

	/** A second apply of the same release while the first holds the lease: busy, and the first's lease untouched. */
	public function test_a_second_apply_while_one_runs_is_busy_and_leaves_the_lease_alone(): void {
		$id = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) ), array() );
		$inner = null;
		$held  = null;
		add_action( 'mw_release_leased', function () use ( $id, &$inner, &$held ): void {
			$held = $this->lease_now();
			try {
				$inner = Releases::apply( $id, $this->callers['staging']['key'] );
			} catch ( \ManagedWord\Plugin\Refusal $r ) {
				$inner = $r->refused;
			}
			$this->assertSame( $held, $this->lease_now(), 'the second never touched the lease' );
		} );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( 'busy', $inner );
		$this->assertSame( 'applied', $got['state'] );
		$this->assertSame( array( 'applied' ), array_column( $got['changes'], 'state' ), 'applied once' );
		$this->assertNull( $this->lease_now() );
	}

	/** While the site is paused for a move, a release waits: busy, the pause named, the lease given back. */
	public function test_a_release_waits_while_the_site_is_paused(): void {
		$id = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) ), array() );
		\ManagedWord\Plugin\Pause\Pause::pause( 600, 'move', null );
		[ $status, $r ] = $this->op( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 409, 'busy', true ), array( $status, $r['refused'], $r['passes'] ), wp_json_encode( $r ) );
		$this->assertSame( 'move', $r['paused']['reason'] ?? null, 'the pause named' );
		$this->assertNull( $this->lease_now(), 'the lease given back' );
		$this->assertSame( 'created', $this->ok( 'release.get', array( 'release' => $id ) )['state'], 'nothing applied' );
		\ManagedWord\Plugin\Pause\Pause::resume( null );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $id ) )['state'], 'applied once the site resumes' );
	}

	/** A reservation retried while its release applies: busy, and the apply's lease untouched. */
	public function test_a_reservation_retry_during_its_apply_is_busy_and_leaves_the_lease_alone(): void {
		$id = $this->id();
		$this->ok( 'reservation.create', array( 'release' => $id, 'counters' => array( 'mw_t_rel' => 1 ) ) );
		$this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '4', 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'id' => '4', 'v' => 'four' ) ) ) ), array(), $id );
		$inner = null;
		add_action( 'mw_release_checked', function () use ( $id, &$inner ): void {
			$held = $this->lease_now();
			try {
				$inner = Releases::reserve( array( 'release' => $id, 'counters' => array( 'mw_t_rel' => 1 ) ), $this->callers['staging']['key'] );
			} catch ( \ManagedWord\Plugin\Refusal $r ) {
				$inner = $r->refused;
			}
			$this->assertSame( $held, $this->lease_now(), 'the retry never touched the lease' );
		} );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( 'busy', $inner );
		$this->assertSame( 'applied', $got['state'], wp_json_encode( $got ) );
		$this->assertNull( $this->lease_now() );
	}

	/* ------------------------------------------------------------------------------------------ code */

	public function test_a_code_folder_added_replaced_and_removed_is_each_applied_and_reversed(): void {
		$mu    = WP_CONTENT_DIR . '/mu-plugins';
		$had   = is_dir( $mu );
		$files = array( 'new.php' => "<?php // new\n", 'inc/deep/x.php' => "<?php // x\n" );
		foreach ( array(
			'add'     => array( 'plugins/mw-test-new', $files ),
			'add mu'  => array( 'mu-plugins/mw-test-mu', $files ),
			'replace' => array( 'plugins/' . self::ACME, $this->acme_v2() ),
			'remove'  => array( 'plugins/' . self::ACME, array() ),
		) as $what => [ $path, $bytes ] ) {
			$before = $this->state();
			$was    = is_dir( WP_CONTENT_DIR . "/{$path}" ) ? OwnCode::hash( WP_CONTENT_DIR . "/{$path}" )['hash'] : 'absent';
			$op     = explode( ' ', $what )[0];
			$change = $this->code_op( 1, $path, $op, $bytes );
			$id     = $this->release( array( 'code' => array( $change ) ), self::code_bytes( 1, $bytes ) );
			$got    = $this->ok( 'release.apply', array( 'release' => $id ) );
			$this->assertSame( 'applied', $got['state'], "{$what}: " . wp_json_encode( $got ) );
			$this->assertSame( 'remove' === $op ? 'absent' : $change['hash'], is_dir( WP_CONTENT_DIR . "/{$path}" ) ? OwnCode::hash( WP_CONTENT_DIR . "/{$path}" )['hash'] : 'absent', "{$what}: applied" );
			$this->assertSame( array( 1 => 'reversed' ), $this->undo( $id ), $what );
			$this->assertSame( $was, is_dir( WP_CONTENT_DIR . "/{$path}" ) ? OwnCode::hash( WP_CONTENT_DIR . "/{$path}" )['hash'] : 'absent', "{$what}: reversed" );
			$this->assertSame( $before, $this->state(), $what );
			$this->assertEmpty( glob( WP_CONTENT_DIR . '/plugins/.mw-*' ), "{$what}: nothing hidden left among the plugins" );
		}
		$this->assertSame( $had, is_dir( $mu ), 'a content folder the add made is removed with it' );
		$this->assertDirectoryDoesNotExist( WP_CONTENT_DIR . '/plugins/mw-test-new' );
	}

	/* ------------------------------------------------------------------------------------------ cascades */

	public function test_a_table_with_triggers_or_cascading_keys_is_refused_for_a_person(): void {
		global $wpdb;
		$p = $wpdb->prefix;
		$this->live( "CREATE TABLE {$p}mw_t_parent ( id int NOT NULL PRIMARY KEY, v varchar(10) ) ENGINE=InnoDB" );
		$this->live( "CREATE TABLE {$p}mw_t_child ( id int NOT NULL PRIMARY KEY, parent int NULL, FOREIGN KEY (parent) REFERENCES {$p}mw_t_parent (id) ON DELETE CASCADE ) ENGINE=InnoDB" );
		$this->live( "INSERT INTO {$p}mw_t_parent VALUES (1, 'p')" );
		$this->live( "INSERT INTO {$p}mw_t_child VALUES (1, 1)" );
		foreach ( array( 'mw_t_parent', 'mw_t_child' ) as $t ) {
			$this->assertSame( 'cascades', $this->refused( array( 'rows' => array( array( 'n' => 1, 'table' => $t, 'key' => '1', 'op' => 'delete', 'expect' => $this->row( $t, '1' )['fingerprint'] ) ) ) )[0], $t );
		}
		// A trigger made after the release was: refused at apply, and nothing changed.
		$id = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) ), array() );
		$this->live( "CREATE TRIGGER {$p}mw_t_rel_trigger AFTER DELETE ON {$p}mw_t_rel FOR EACH ROW SET @mw_deleted = OLD.id" );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'failed', 'cascades' ), array( $got['state'], $got['refusals'][0]['code'] ?? null ), wp_json_encode( $got ) );
		$this->assertSame( 'three', $this->db()->query( "SELECT v FROM {$p}mw_t_rel WHERE id = 3" )->fetch_row()[0] );
	}

	/** Live changes the folder while the new one is assembled: the swap is refused, and live's change stays. */
	public function test_a_code_folder_is_checked_again_just_before_it_is_set_aside(): void {
		$id = $this->release( array( 'code' => array( $this->code_change( 1, $this->acme_v2() ) ) ), self::code_bytes( 1, $this->acme_v2() ) );
		add_action( 'mw_release_assembled', function (): void {
			file_put_contents( "{$this->acme}/acme.php", "<?php // edited on live meanwhile\n" );
		} );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 'failed', 'changed' ), array( $got['state'], $got['code'] ), wp_json_encode( $got ) );
		$this->assertSame( "<?php // edited on live meanwhile\n", file_get_contents( "{$this->acme}/acme.php" ), 'live\'s edit stands' );
		$this->assertFileDoesNotExist( "{$this->acme}/inc/b.php" );
		$this->assertEmpty( glob( WP_CONTENT_DIR . '/plugins/.mw-*' ) );
	}

	/** What the own-code hash leaves out (a repository, an empty folder, a link) would be lost by a swap: refused. */
	public function test_a_code_folder_with_empty_folders_is_replaced_with_its_own_and_reversed(): void {
		mkdir( "{$this->acme}/cache" ); // live's, which the new version doesn't have
		$before = $this->state();
		$change = $this->code_change( 1, $this->acme_v2(), array( 'languages', 'assets/fonts' ) );
		$id     = $this->release( array( 'code' => array( $change ) ), self::code_bytes( 1, $this->acme_v2() ) );
		$got    = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( 'applied', $got['state'], wp_json_encode( $got ) );
		$this->assertDirectoryExists( "{$this->acme}/languages" );
		$this->assertDirectoryExists( "{$this->acme}/assets/fonts" );
		$this->assertDirectoryDoesNotExist( "{$this->acme}/cache", 'the folder replaced whole' );
		$this->assertSame( $change['hash'], OwnCode::hash( $this->acme )['hash'] );
		$this->assertSame( array( 1 => 'reversed' ), $this->undo( $id ) );
		$this->assertSame( $before, $this->state(), 'its empty folder back, the new ones gone' );
	}

	public function test_a_code_folder_holding_what_its_hash_skips_is_refused(): void {
		foreach ( array(
			'.git'         => fn() => mkdir( "{$this->acme}/.git" ) && file_put_contents( "{$this->acme}/.git/HEAD", "ref\n" ),
			'link'         => fn() => symlink( "{$this->acme}/acme.php", "{$this->acme}/linked.php" ),
		) as $what => $make ) {
			$make();
			$id  = $this->release( array( 'code' => array( $this->code_change( 1, $this->acme_v2() ) ) ), self::code_bytes( 1, $this->acme_v2() ) );
			$got = $this->ok( 'release.apply', array( 'release' => $id ) );
			$this->assertSame( array( 'failed', 'not_covered' ), array( $got['state'], $got['refusals'][0]['code'] ?? null ), "{$what}: " . wp_json_encode( $got ) );
			$this->assertStringContainsString( '<?php', file_get_contents( "{$this->acme}/acme.php" ) );
			$this->assertFileDoesNotExist( "{$this->acme}/inc/b.php", "{$what}: nothing swapped" );
			exec( 'rm -rf ' . escapeshellarg( "{$this->acme}/.git" ) . ' ' . escapeshellarg( "{$this->acme}/cache" ) . ' ' . escapeshellarg( "{$this->acme}/linked.php" ) );
		}
	}

	/** A code folder live removed after the release isn't brought back by a reversal. */
	public function test_reversing_leaves_a_code_folder_live_removed_since(): void {
		$id = $this->release( array( 'code' => array( $this->code_change( 1, $this->acme_v2() ) ) ), self::code_bytes( 1, $this->acme_v2() ) );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $id ) )['state'] );
		exec( 'rm -rf ' . escapeshellarg( $this->acme ) );
		$this->assertSame( array( 1 => 'changed_since' ), $this->undo( $id ) );
		$this->assertDirectoryDoesNotExist( $this->acme, 'live removed it: it stays removed' );
	}

	/* ------------------------------------------------------------------------------------------ undo */

	/** Reads kept files through the stream out: [ n => bytes ]. */
	private function kept( string $id, string $token, array $want ): array {
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$out = '';
		( new \ManagedWord\Plugin\Stream\Stream( static function ( int $s ): void {}, static function ( string $b ) use ( &$out ): void {
			$out .= $b;
		} ) )->serve( (string) wp_json_encode( array( 'release' => $id, 'list' => 'kept', 'want' => $want ) ), $token );
		$reader = new \ManagedWord\Tests\Support\StreamReader();
		$this->assertSame( array( 'end' ), $reader->read( $out ), substr( $out, 0, 300 ) );
		foreach ( $reader->lines as $line ) {
			$this->assertTrue( Contracts::get()->check( 'roles/live/stream.frame', json_decode( $line ) )['ok'], $line );
		}
		$got = array();
		foreach ( $reader->files as $path => $bytes ) {
			$got[ (int) $path ] = $bytes;
		}
		return $got;
	}

	/** Undoing a live release is a new release, built from what the plugin kept (Chris, 2026-12-01). */
	public function test_an_undo_is_a_new_release_built_from_what_was_kept(): void {
		global $wpdb;
		[ $status, $no ] = $this->op( 'release.reverse', array( 'release' => $this->id() ) );
		$this->assertSame( array( 400, 'unknown_op' ), array( $status, $no['refused'] ), 'no operation reverses a live release' );
		$id   = $this->id();
		$mode = sprintf( '%04o', fileperms( "{$this->uploads}/keep.txt" ) & 0777 );
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $id ) )['state'] );

		$got = $this->ok( 'release.get', array( 'release' => $id, 'read_token' => true ) );
		$by  = array_column( $got['changes'], null, 'n' );
		$this->assertSame( 'Our hours', $by[1]['before']['values']['post_title'] );
		$this->assertSame( 'Our winter hours', $by[1]['after']['values']['post_title'] );
		$this->assertSame( array( 'absent' => true ), $by[2]['before'], 'an insert found nothing' );
		$this->assertSame( array( 'size' => 14, 'sha256' => hash( 'sha256', "the old flyer\n" ), 'mode' => $mode, 'kept' => true ), $by[7]['before'] );
		$this->assertSame( array( 'size' => 22, 'sha256' => hash( 'sha256', "the new flyer, larger\n" ), 'mode' => '0664', 'made' => array() ), $by[7]['after'] );
		$this->assertSame( array( 'hash' => $manifest['code'][0]['expect'], 'kept' => true ), $by[9]['before'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $got['read_token'] );
		$this->assertSame( Pull::stream_urls(), $got['stream'] ?? null, 'where to read them, with the token' );
		$page = $this->ok( 'release.get', array( 'release' => $id, 'from' => 7 ) );
		$this->assertSame( array( 7, 8, 9 ), array_column( $page['changes'], 'n' ), 'a page from a change on' );
		$this->assertArrayNotHasKey( 'read_token', $page, 'a read token only when asked' );
		$this->assertArrayNotHasKey( 'stream', $page );

		$kept = $this->kept( $id, $got['read_token'], array( array( 7, 8 ) ) );
		$this->assertSame( array( 7 => "the old flyer\n", 8 => "last year's menu\n" ), $kept, 'what the release replaced, byte for byte' );

		// Staging builds the undo from that, rebased onto live as it is now, and it's applied like any release.
		$undo = $this->release( array(
			'rows'  => array( array( 'n' => 1, 'table' => 'posts', 'key' => (string) $this->post, 'op' => 'update', 'expect' => $by[1]['after']['fingerprint'], 'values' => array_intersect_key( $by[1]['before']['values'], array( 'post_title' => 1, 'post_content' => 1 ) ) ) ),
			'files' => array( array( 'n' => 2, 'root' => 'uploads', 'path' => 'mw-release-test/keep.txt', 'op' => 'put', 'expect' => array( 'size' => 22, 'sha256' => $by[7]['after']['sha256'] ) ) + self::file( $kept[7], $by[7]['before']['mode'] ) ),
		), array( '2' => $kept[7] ) );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $undo ) )['state'] );
		$this->assertSame( 'Our hours', $this->db()->query( "SELECT post_title FROM {$wpdb->prefix}posts WHERE ID = {$this->post}" )->fetch_row()[0] );
		$this->assertSame( "the old flyer\n", file_get_contents( "{$this->uploads}/keep.txt" ) );
	}

	/* ------------------------------------------------------------------------------------------ the manifest */

	/** A manifest larger than a request may be (1 MiB) arrives by the push, is checked, and is applied. */
	public function test_a_manifest_over_a_mebibyte_comes_by_the_push(): void {
		global $wpdb;
		$long     = str_repeat( "A very long page of opening hours.\n", 45000 ); // about 1.5 MiB
		$manifest = array( 'rows' => array( array( 'n' => 1, 'table' => 'posts', 'key' => (string) $this->post, 'op' => 'update', 'expect' => $this->row( 'posts', (string) $this->post )['fingerprint'], 'values' => array( 'post_content' => $long ) ) ) );
		$this->assertGreaterThan( 1048576, strlen( self::summary( $manifest )[0] ) );
		$id = $this->id();
		[ $bytes, $summary ] = self::summary( $manifest );
		$made = $this->ok( 'release.create', array( 'release' => $id, 'summary' => $summary ) );
		[ $status, $no ] = $this->op( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( array( 409, 'push_incomplete' ), array( $status, $no['refused'] ), 'nothing applies before its manifest is in' );
		$got = $this->ok( 'release.get', array( 'release' => $id ) );
		$this->assertSame( array( 'complete' => false, 'checked' => false ), $got['manifest'] );
		[ $id, $got ] = $this->make( $manifest, $id, 600000 );
		$this->assertSame( array( 'complete' => true, 'checked' => true ), $got['manifest'] );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $id ) )['state'] );
		$this->assertSame( $long, $this->db()->query( "SELECT post_content FROM {$wpdb->prefix}posts WHERE ID = {$this->post}" )->fetch_row()[0] );
		$page = $this->ok( 'release.get', array( 'release' => $id, 'from' => 0 ) );
		$this->assertCount( 1, $page['changes'] );
		$this->assertSame( $long, $page['changes'][0]['after']['values']['post_content'] );
	}

	/** A manifest not as its summary says, or not a manifest at all, fails the release; nothing applies. */
	public function test_a_manifest_unlike_its_summary_is_refused(): void {
		$manifest = array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) );
		[ $bytes, $summary ] = self::summary( $manifest );
		foreach ( array(
			'counts'   => array( (string) $bytes, array( 'rows' => 2 ) + $summary ),
			'contract' => array( $b = '{"rows":[{"n":1}]}', array( 'size' => strlen( $b ), 'sha256' => hash( 'sha256', $b ), 'rows' => 1, 'files' => 0, 'code' => 0 ) ),
			'json'     => array( $b = '{"rows":', array( 'size' => strlen( $b ), 'sha256' => hash( 'sha256', $b ), 'rows' => 1, 'files' => 0, 'code' => 0 ) ),
		) as $what => [ $body, $sum ] ) {
			$id   = $this->id();
			$made = $this->ok( 'release.create', array( 'release' => $id, 'summary' => $sum ) );
			$this->push( $id, $made['token'], array( array( 0, null, $body ) ) );
			$got = $this->ok( 'release.get', array( 'release' => $id ) );
			$this->assertSame( array( 'failed', 'bad_manifest' ), array( $got['state'], $got['code'] ), "{$what}: " . wp_json_encode( $got ) );
		}
		$id   = $this->id();
		$made = $this->ok( 'release.create', array( 'release' => $id, 'summary' => $summary ) );
		[ , $frames ] = $this->push( $id, $made['token'], array( array( 0, null, str_replace( '"3"', '"2"', $bytes ) ) ) );
		$this->assertSame( 'sha256', $frames[0]['rejected']['why'], 'bytes that aren\'t the manifest summarised are thrown away' );
	}

	/* ------------------------------------------------------------------------------------------ second review */

	/** The last state is written only by the process that holds the release: its state and its holder both. */
	public function test_a_final_state_is_written_only_by_the_releases_holder(): void {
		global $wpdb;
		$id    = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) ), array() );
		$db    = Db::open();
		$store = new Store( $db, $wpdb->prefix );
		$store->set( $id, array( 'state' => 'applying', 'holder' => "{$id}:aaaaaaaaaaaaaaaa" ), array( 'created' ) );
		$this->assertFalse( Releases::finish( $store, $id, 'applying', array( 'state' => 'applied' ), "{$id}:bbbbbbbbbbbbbbbb" ), 'another holder writes nothing' );
		$this->assertSame( 'applying', $store->release( $id )['state'] );
		$this->assertTrue( Releases::finish( $store, $id, 'applying', array( 'state' => 'applied' ), "{$id}:aaaaaaaaaaaaaaaa" ) );
		$db->close();
	}

	/** An after action outlasts the lease; Recovery takes the release over: one outcome recorded, and it's true. */
	public function test_recovery_taking_over_during_the_after_actions_leaves_one_true_outcome(): void {
		$id = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$manifest['after'] = array( array( 'action' => 'delete_transients', 'names' => array( 'mw_test_slow' ) ) );
		$this->release( $manifest, $bytes, $id );
		$before = $this->state();
		set_transient( 'mw_test_slow', 'x' );
		$ran = '';
		add_action( 'delete_transient_mw_test_slow', function () use ( &$ran ): void {
			if ( '' !== $ran ) {
				return;
			}
			$store = new \ManagedWord\Plugin\WordPressLeaseStore();
			$held  = $store->read();
			$store->replace( $held, array( 'until' => time() - 1 ) + $held ); // the after action outlasted the lease
			$ran = Recovery::run();
		} );
		$got = $this->ok( 'release.apply', array( 'release' => $id ) );
		$this->assertSame( 'reversed', $ran );
		$this->assertSame( array( 'reversed', 'stopped' ), array( $got['state'], $got['code'] ?? null ), wp_json_encode( $got ) );
		$this->assertSame( $before, $this->state(), 'and it is true: everything as before' );
		$this->assertFalse( get_option( Releases::ACTIVE ) );
		$this->assertNull( $this->lease_now() );
	}

	/** A release stopped part-way, its lease run out: another release's apply is busy until it's reversed. */
	public function test_a_new_apply_waits_for_a_stopped_release_to_be_reversed(): void {
		global $wpdb;
		$a = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $a );
		$this->release( $manifest, $bytes, $a );
		$before = $this->state();
		$lease  = Lease::wordpress();
		$lease->take( $a, 'release.apply', Apply::LEASE, time() );
		$db    = Db::open();
		$store = new Store( $db, $wpdb->prefix );
		$store->set( $a, array( 'state' => 'applying', 'holder' => $a ), array( 'created' ) );
		update_option( Releases::ACTIVE, $a, true );
		$apply = new Apply( $a, $db, $store, new Rows( $db, $wpdb->prefix ), Layout::current(), Releases::dir( $a, false ), array( PrivateDir::path( false ) ), $lease );
		$apply->rows();
		$db->close();
		$lease->take( $a, 'release.apply', 1, time() - 100 ); // A's process died: its lease ran out
		$b = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) ), array() );
		[ $status, $no ] = $this->op( 'release.apply', array( 'release' => $b ) );
		$this->assertSame( array( 409, 'busy', true ), array( $status, $no['refused'] ?? null, $no['passes'] ?? null ), wp_json_encode( $no ) );
		$this->assertSame( $a, get_option( Releases::ACTIVE ), 'the stopped release is still the one to reverse' );
		$this->assertSame( 'reversed', Recovery::run() );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $b ) )['state'] );
		$this->assertSame( 0, (int) $this->db()->query( "SELECT COUNT(*) FROM {$wpdb->prefix}mw_t_rel WHERE id = 3" )->fetch_row()[0] );
		$this->assertSame( $before[1], $this->state()[1], 'A\'s files and code as before' );
	}

	/**
	 * A swap that stopped with the old folder set aside beside its place: Recovery moves back only this release's
	 * folder for this change, and only once its hash is the one replaced; another release's, or one not as it was, stays.
	 */
	public function test_a_folder_set_aside_beside_is_found_by_its_release_and_checked_before_it_is_moved_back(): void {
		global $wpdb;
		$id       = $this->id();
		$manifest = array( 'code' => array( $this->code_change( 1, $this->acme_v2() ) ) );
		$this->release( $manifest, self::code_bytes( 1, $this->acme_v2() ), $id );
		$was    = OwnCode::hash( $this->acme )['hash'];
		$plugins = WP_CONTENT_DIR . '/plugins';
		$lease  = Lease::wordpress();
		$lease->take( $id, 'release.apply', Apply::LEASE, time() );
		$db    = Db::open();
		$store = new Store( $db, $wpdb->prefix );
		$store->set( $id, array( 'state' => 'applying', 'holder' => $id ), array( 'created' ) );
		update_option( Releases::ACTIVE, $id, true );
		( new Apply( $id, $db, $store, new Rows( $db, $wpdb->prefix ), Layout::current(), Releases::dir( $id, false ), array( PrivateDir::path( false ) ), $lease ) )->rows();
		$db->close();
		// It stopped between the two renames: the old folder beside its place, under this release's name.
		rename( $this->acme, "{$plugins}/.mw-old-{$id}-1-0a0a0a" );
		mkdir( "{$plugins}/.mw-old-1-deadbeef" );                            // another release's, by the old naming
		file_put_contents( "{$plugins}/.mw-old-1-deadbeef/acme.php", 'another release\'s' );
		mkdir( "{$plugins}/.mw-old-{$id}-1-0b0b0b" );                        // this release's name, not the folder it replaced
		file_put_contents( "{$plugins}/.mw-old-{$id}-1-0b0b0b/acme.php", 'not it' );
		$lease->take( $id, 'release.apply', 1, time() - 100 );
		$this->assertSame( 'reversed', Recovery::run() );
		$this->assertSame( $was, OwnCode::hash( $this->acme )['hash'], 'the folder it replaced, back' );
		$this->assertDirectoryExists( "{$plugins}/.mw-old-1-deadbeef", 'another release\'s folder untouched' );
		$this->assertDirectoryExists( "{$plugins}/.mw-old-{$id}-1-0b0b0b", 'a folder not as it was, untouched' );
	}

	/** A page of a release's changes is read from the database as a page, not the whole list. */
	public function test_a_page_of_changes_is_all_that_is_read(): void {
		global $wpdb;
		$id = $this->release( array( 'rows' => array(
			array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '1', 'op' => 'update', 'expect' => $this->row( 'mw_t_rel', '1' )['fingerprint'], 'values' => array( 'v' => 'uno' ) ),
			array( 'n' => 2, 'table' => 'mw_t_rel', 'key' => '2', 'op' => 'update', 'expect' => $this->row( 'mw_t_rel', '2' )['fingerprint'], 'values' => array( 'v' => 'dos' ) ),
			array( 'n' => 3, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'update', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'], 'values' => array( 'v' => 'tres' ) ),
		) ), array() );
		$this->assertSame( 'applied', $this->ok( 'release.apply', array( 'release' => $id ) )['state'] );
		$db    = Db::open();
		$store = new Store( $db, $wpdb->prefix );
		$this->assertSame( array( 2 ), array_keys( $store->changes( $id, 2, 1 ) ) );
		$this->assertSame( array( 2, 3 ), array_keys( $store->changes( $id, 2 ) ) );
		$db->close();
	}

	/** A read token for kept files lasts an hour; release.get renews it. */
	public function test_a_read_token_expires_after_an_hour_and_is_renewed(): void {
		global $wpdb;
		$id = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		$this->ok( 'release.apply', array( 'release' => $id ) );
		$token = $this->ok( 'release.get', array( 'release' => $id, 'read_token' => true ) )['read_token'];
		$this->assertSame( array( 8 => "last year's menu\n" ), $this->kept( $id, $token, array( array( 8, 8 ) ) ) );
		$this->live( "UPDATE {$wpdb->prefix}mw_release_list SET read_token_until = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE release_id = '{$id}'" );
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$out = '';
		( new \ManagedWord\Plugin\Stream\Stream( static function ( int $s ): void {}, static function ( string $b ) use ( &$out ): void {
			$out .= $b;
		} ) )->serve( (string) wp_json_encode( array( 'release' => $id, 'list' => 'kept' ) ), $token );
		$this->assertStringContainsString( '"refused":"bad_token"', $out, 'an hour on, the token is spent' );
		$again = $this->ok( 'release.get', array( 'release' => $id, 'read_token' => true ) )['read_token'];
		$this->assertSame( array( 8 => "last year's menu\n" ), $this->kept( $id, $again, array( array( 8, 8 ) ) ) );
	}

	/** A code folder kept beside its place (another device than the private folder) is reported kept too. */
	public function test_a_code_folder_kept_beside_its_place_is_reported_kept(): void {
		global $wpdb;
		$id = $this->release( array( 'code' => array( $this->code_change( 1, $this->acme_v2() ) ) ), self::code_bytes( 1, $this->acme_v2() ) );
		$this->ok( 'release.apply', array( 'release' => $id ) );
		$name = ".mw-old-{$id}-1-0c0c0c";
		rename( Releases::dir( $id, false ) . '/kept/1', WP_CONTENT_DIR . "/plugins/{$name}" ); // as set_aside() leaves it across devices
		$this->live( "UPDATE {$wpdb->prefix}mw_releases SET after_value = JSON_SET(after_value, '$.kept', '{$name}') WHERE release_id = '{$id}' AND n = 1" );
		$got = $this->ok( 'release.get', array( 'release' => $id ) );
		$this->assertTrue( $got['changes'][0]['before']['kept'] );
	}

	/* ------------------------------------------------------------------------------------------ final review */

	/** A code change whose kept folder is gone: the reversal touches nothing, and says so. */
	public function test_reversing_a_code_change_whose_kept_folder_is_gone_touches_nothing(): void {
		$id = $this->release( array( 'code' => array( $this->code_change( 1, $this->acme_v2() ) ) ), self::code_bytes( 1, $this->acme_v2() ) );
		$this->ok( 'release.apply', array( 'release' => $id ) );
		$now = OwnCode::hash( $this->acme )['hash'];
		PrivateDir::remove_tree( Releases::dir( $id, false ) . '/kept/1' );
		$this->assertSame( array( 1 => 'changed_since' ), $this->undo( $id ) );
		$this->assertSame( $now, OwnCode::hash( $this->acme )['hash'], 'the live folder left as it is' );
		$this->assertStringContainsString( "wasn't kept", $this->ok( 'release.get', array( 'release' => $id ) )['changes'][0]['why'] );
	}

	/** Recovery that fails says why on the release, and the site says which release blocks it, for our team. */
	public function test_a_release_recovery_cannot_reverse_blocks_the_site_and_says_why(): void {
		global $wpdb;
		$a = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $a );
		$this->release( $manifest, $bytes, $a );
		$lease = Lease::wordpress();
		$lease->take( $a, 'release.apply', Apply::LEASE, time() );
		$db    = Db::open();
		$store = new Store( $db, $wpdb->prefix );
		$store->set( $a, array( 'state' => 'applying', 'holder' => $a ), array( 'created' ) );
		update_option( Releases::ACTIVE, $a, true );
		$apply = new Apply( $a, $db, $store, new Rows( $db, $wpdb->prefix ), Layout::current(), Releases::dir( $a, false ), array( PrivateDir::path( false ) ), $lease );
		$apply->rows();
		$apply->files();
		$db->close();
		unlink( Releases::dir( $a, false ) . '/kept/7' ); // what change 7 replaced is lost: it can't be put back
		$lease->take( $a, 'release.apply', 1, time() - 100 );
		$this->assertSame( '', Recovery::run(), 'it failed' );
		$why = $this->ok( 'release.get', array( 'release' => $a ) )['why'] ?? '';
		$this->assertStringContainsString( 'Reversing the release after it stopped failed', $why );
		$this->assertStringNotContainsString( WP_CONTENT_DIR, $why, 'no path' );
		[ , $site ] = $this->call( 'staging', 'site.get', array() );
		$this->assertSame( $a, $site['result']['blocked_by']['release'] ?? null, wp_json_encode( $site['result'] ) );
		$this->assertSame( $why, $site['result']['blocked_by']['why'] );
		$fit = Contracts::get()->check( 'roles/live/site.get.response', json_decode( (string) wp_json_encode( $site['result'] ) ) );
		$this->assertTrue( $fit['ok'], $fit['errors'] );
		$b = $this->release( array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) ), array() );
		$this->assertSame( $a, $this->ok( 'release.get', array( 'release' => $b ) )['blocked_by']['release'] ?? null );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}options WHERE option_name = 'mw_lease'" ); // its retry's lease, run out
		[ $status, $no ] = $this->op( 'release.apply', array( 'release' => $b ) );
		$this->assertSame( array( 409, 'busy', $a ), array( $status, $no['refused'] ?? null, $no['blocked_by']['release'] ?? null ), wp_json_encode( $no ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		\ManagedWord\Plugin\Admin::page();
		$this->assertStringContainsString( 'stopped part-way', (string) ob_get_clean() );
	}

	/** A release of 63,360 units, as a large code release has once its manifest is checked: [ id, push token ]. */
	private function many_units( int $count = 63360 ): array {
		global $wpdb;
		$id   = $this->id();
		$sum  = array( 'size' => 9, 'sha256' => str_repeat( 'f', 64 ), 'rows' => 0, 'files' => 0, 'code' => 132 );
		$made = $this->ok( 'release.create', array( 'release' => $id, 'summary' => $sum ) );
		$c     = $this->db();
		$table = $wpdb->prefix . 'mw_release_units';
		$has   = (bool) $c->query( "SHOW TABLES LIKE '{$table}'" )->num_rows;
		$list  = array();
		$rows  = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$u      = array( 'n' => 1 + intdiv( $i, 480 ), 'f' => $i % 480, 'size' => 1000, 'sha256' => hash( 'sha256', "{$i}" ) );
			$list[] = $u;
			$rows[] = "('{$id}', {$u['n']}, {$u['f']}, 1000, '{$u['sha256']}', 'inc/sub{$i}/file.php', '0644')";
			if ( $has && ( count( $rows ) >= 1000 || $i === $count - 1 ) ) {
				$this->assertTrue( $c->query( "INSERT INTO {$table} (release_id, n, f, size, sha256, path, mode) VALUES " . implode( ',', $rows ) ), $c->error );
				$rows = array();
			}
		}
		// The units column too: where a release's units were kept before they had a table of their own.
		$this->assertTrue( $c->query( "UPDATE {$wpdb->prefix}mw_release_list SET units = '" . $c->real_escape_string( (string) wp_json_encode( array_merge( array( array( 'n' => 0, 'size' => 9, 'sha256' => str_repeat( 'f', 64 ) ) ), $list ) ) ) . "', checked = UTC_TIMESTAMP() WHERE release_id = '{$id}'" ), $c->error );
		$c->close();
		return array( $id, $made['token'] );
	}

	/** A push looks up only the units it names: its memory doesn't grow with the release's 63,360 units. */
	public function test_a_push_reads_only_the_units_it_names(): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'PHP 8.2 or later measures peak memory afresh.' );
		}
		[ $id, $token ] = $this->many_units();
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$bytes = str_repeat( 'x', 1000 );
		$body  = Push::MAGIC . wp_json_encode( array( 'push' => array( 'release' => $id ) ) ) . "\n" . wp_json_encode( array( 'part' => array( 'n' => 3, 'f' => 7, 'offset' => 0, 'length' => 1000 ) ) ) . "\n" . $bytes . wp_json_encode( array( 'sum' => array( 'crc32' => hash( 'crc32b', $bytes ) ) ) ) . "\n{\"end\":{}}\n";
		$out   = '';
		$push  = new Push( static function ( int $s ): void {}, static function ( string $b ) use ( &$out ): void {
			$out .= $b;
		} );
		gc_collect_cycles();
		$base = memory_get_usage();
		memory_reset_peak_usage();
		$push->serve( $body, $token );
		$grew = memory_get_peak_usage() - $base;
		$this->assertStringContainsString( '"rejected":{"n":3,"f":7,"offset":0,"why":"sha256"}', $out, 'the unit it named, found' );
		$this->assertLessThan( 4 * 1048576, $grew, 'a push of one part needs no list of every unit (' . round( $grew / 1048576, 1 ) . ' MiB)' );
	}

	/** release.get lists a created release's units a page at a time. */
	public function test_release_get_pages_the_units(): void {
		[ $id ] = $this->many_units( 2500 );
		$got = $this->ok( 'release.get', array( 'release' => $id ) );
		$this->assertCount( 1000, $got['push']['units'] );
		$this->assertSame( 1000, $got['push']['next'] );
		$this->assertSame( array( 'n' => 0, 'size' => 9, 'have' => 0, 'complete' => false ), $got['push']['units'][0] );
		$last = $this->ok( 'release.get', array( 'release' => $id, 'units_from' => 2000 ) );
		$this->assertCount( 501, $last['push']['units'], 'the manifest and 2,500 files: 2,501 units' );
		$this->assertArrayNotHasKey( 'next', $last['push'] );
		$this->assertFalse( $last['push']['complete'] );
	}

	/* ------------------------------------------------------------------------------------------ last review */

	/** A check stopped part-way leaves nothing behind, so the next check succeeds. */
	public function test_a_check_stopped_part_way_leaves_nothing_and_the_next_one_succeeds(): void {
		global $wpdb;
		$manifest = array( 'code' => array( $this->code_change( 1, $this->acme_v2() ) ) );
		[ $bytes, $summary ] = self::summary( $manifest );
		$id   = $this->id();
		$made = $this->ok( 'release.create', array( 'release' => $id, 'summary' => $summary ) );
		$this->push( $id, $made['token'], array( array( 0, null, $bytes ) ) );
		// Something stops the check after its changes are written and before its units are: a row in the units' way.
		$wpdb->query( 'COMMIT' ); // the test's own transaction holds nothing the insert below waits on
		$this->live( "INSERT INTO {$wpdb->prefix}mw_release_units (release_id, n, f, size, sha256) VALUES ('{$id}', 1, 0, 1, '" . str_repeat( 'a', 64 ) . "')" );
		[ $status ] = $this->op( 'release.get', array( 'release' => $id ) );
		$this->assertSame( 409, $status, 'the first check stopped' );
		$this->live( "DELETE FROM {$wpdb->prefix}mw_release_units WHERE release_id = '{$id}' AND n = 1" );
		$got = $this->ok( 'release.get', array( 'release' => $id ) );
		$this->assertSame( array( 'created', true ), array( $got['state'], $got['manifest']['checked'] ), wp_json_encode( $got ) );
		$this->assertSame( 4, count( $got['push']['units'] ), 'the manifest and its three code files' );
	}

	/** A retried create repairs a release whose unit 0 is missing. */
	public function test_a_retried_create_repairs_a_missing_manifest_unit(): void {
		global $wpdb;
		$manifest = array( 'rows' => array( array( 'n' => 1, 'table' => 'mw_t_rel', 'key' => '3', 'op' => 'delete', 'expect' => $this->row( 'mw_t_rel', '3' )['fingerprint'] ) ) );
		[ $bytes, $summary ] = self::summary( $manifest );
		$id = $this->id();
		$this->ok( 'release.create', array( 'release' => $id, 'summary' => $summary ) );
		$this->live( "DELETE FROM {$wpdb->prefix}mw_release_units WHERE release_id = '{$id}'" ); // as a create stopped between its two writes
		$again = $this->ok( 'release.create', array( 'release' => $id, 'summary' => $summary ) );
		[ , $frames ] = $this->push( $id, $again['token'], array( array( 0, null, $bytes ) ) );
		$this->assertTrue( $frames[0]['have']['complete'] ?? false, wp_json_encode( $frames ) );
		$this->assertTrue( $this->ok( 'release.get', array( 'release' => $id ) )['manifest']['checked'] );
	}

	/** A push's progress only moves forward: a slower push that read less never sets a unit back. */
	public function test_push_progress_only_moves_forward(): void {
		global $wpdb;
		[ $id ] = $this->many_units( 3 );
		$table  = $wpdb->prefix . 'mw_release_units';
		$wpdb->query( 'COMMIT' ); // a fresh view of the units just made
		$this->assertSame( 1, (int) $wpdb->query( "UPDATE {$table} SET have = size, complete = 1 WHERE release_id = '{$id}' AND n = 1 AND f = 0" ), $wpdb->last_error );
		$this->assertSame( 1, (int) $wpdb->query( "UPDATE {$table} SET have = 600 WHERE release_id = '{$id}' AND n = 1 AND f = 1" ), $wpdb->last_error );
		Push::record( $wpdb, $table, $id, array( array( 1, 0, 400, false ), array( 1, 1, 300, false ), array( 1, 2, 500, false ) ) );
		$rows = $wpdb->get_results( "SELECT f, have, complete FROM {$table} WHERE release_id = '{$id}' AND n = 1 ORDER BY f", ARRAY_A );
		$this->assertSame( array( array( 'f' => '0', 'have' => '1000', 'complete' => '1' ), array( 'f' => '1', 'have' => '600', 'complete' => '0' ), array( 'f' => '2', 'have' => '500', 'complete' => '0' ) ), $rows );
	}

	/** The admin page shows the plugin's page even when the release records can't be read. */
	public function test_the_admin_page_survives_the_release_records_failing(): void {
		global $wpdb;
		update_option( Releases::ACTIVE, $this->id(), true );
		$this->live( "RENAME TABLE {$wpdb->prefix}mw_release_list TO {$wpdb->prefix}mw_release_list_away" );
		try {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			ob_start();
			\ManagedWord\Plugin\Admin::page();
			$this->assertStringContainsString( 'Managed Word', (string) ob_get_clean() );
		} finally {
			$this->live( "RENAME TABLE {$wpdb->prefix}mw_release_list_away TO {$wpdb->prefix}mw_release_list" );
		}
	}

	/** release.get says which folders a change made; an undo removes them with rmdir, each only while it's empty. */
	public function test_an_undo_removes_the_folders_a_put_made_with_rmdir(): void {
		$id = $this->id();
		[ $manifest, $bytes ] = $this->whole_release( $id );
		$this->release( $manifest, $bytes, $id );
		$this->ok( 'release.apply', array( 'release' => $id ) );
		$by = array_column( $this->ok( 'release.get', array( 'release' => $id ) )['changes'], null, 'n' );
		$this->assertSame( array( 'mw-release-test/2026', 'mw-release-test/2026/12' ), $by[6]['after']['made'] ?? null, 'the folders change 6 made, outermost first' );
		$this->assertSame( array(), $by[9]['after']['made'] ?? null, 'a code replace made none' );
		$new = "a new flyer\n";
		// A folder that isn't empty isn't removed: the whole undo is refused, and nothing changes.
		$early = $this->release( array( 'files' => array( array( 'n' => 1, 'root' => 'uploads', 'path' => 'mw-release-test/2026/12', 'op' => 'rmdir', 'expect' => 'empty' ) ) ), array() );
		$got   = $this->ok( 'release.apply', array( 'release' => $early ) );
		$this->assertSame( array( 'failed', 'changed' ), array( $got['state'], $got['refusals'][0]['code'] ?? null ), wp_json_encode( $got ) );
		$this->assertFileExists( "{$this->uploads}/2026/12/new.txt" );
		// The undo: the file deleted, then the folders it was in, innermost first.
		$undo = $this->release( array( 'files' => array(
			array( 'n' => 1, 'root' => 'uploads', 'path' => 'mw-release-test/2026/12/new.txt', 'op' => 'delete', 'expect' => array( 'size' => strlen( $new ), 'sha256' => hash( 'sha256', $new ) ) ),
			array( 'n' => 2, 'root' => 'uploads', 'path' => 'mw-release-test/2026/12', 'op' => 'rmdir', 'expect' => 'empty' ),
			array( 'n' => 3, 'root' => 'uploads', 'path' => 'mw-release-test/2026', 'op' => 'rmdir', 'expect' => 'empty' ),
		) ), array() );
		$got = $this->ok( 'release.apply', array( 'release' => $undo ) );
		$this->assertSame( 'applied', $got['state'], wp_json_encode( $got ) );
		$this->assertDirectoryDoesNotExist( "{$this->uploads}/2026" );
		$by = array_column( $this->ok( 'release.get', array( 'release' => $undo ) )['changes'], null, 'n' );
		$this->assertSame( array( array( 'folder' => true ), array( 'absent' => true ) ), array( $by[2]['before'], $by[2]['after'] ) );
		// The plugin's own reversal of that undo puts the folders back (and the file), as they were.
		$this->assertSame( array( 1 => 'reversed', 2 => 'reversed', 3 => 'reversed' ), $this->undo( $undo ) );
		$this->assertSame( $new, file_get_contents( "{$this->uploads}/2026/12/new.txt" ) );
	}
}
