<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Rows;
use ManagedWord\Plugin\Restore\Endpoint;
use ManagedWord\Plugin\Restore\Env;
use ManagedWord\Plugin\Restore\Restores;
use ManagedWord\Plugin\Stream\Push;
use ManagedWord\Plugin\Update\Maintenance;
use ManagedWord\Tests\Support\Restorer;

/**
 * Real restores of the test site from a real pull of it: in this process through the signed route, and over HTTP
 * through restore.php, served by wp-env's web server (Apache), with WordPress whole, only its database layer, or
 * nothing of it (a broken core file). The test process and the web server share the database and WordPress's folder;
 * a restore puts both back as the pull found them, so each test leaves the site as it began.
 */
final class RestoreTest extends \WP_UnitTestCase {

	use Signing;

	const CAS = '/tmp/mw-restore-test';

	/** Files a test broke or replaced, put back however it ends: path => bytes. */
	private array $saved = array();

	/** Folders a test made outside what a restore puts back, removed however it ends. */
	private array $made = array();

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' ); // a restore swaps every table: nothing of the test's may hold one open
		$this->clean();
		$this->link_restore();
		$origin = self::origin();
		add_filter( 'mw_update_loopback', static function ( array $to ) use ( $origin ): array {
			// The site's address is the host's (localhost:8888); inside wp-env its web server is "wordpress".
			return array( 'url' => 'http://wordpress' . substr( $to['url'], strlen( $origin ) ), 'headers' => $to['headers'] + array( 'Host' => substr( $origin, strpos( $origin, '//' ) + 2 ) ) );
		} );
	}

	public function tear_down(): void {
		foreach ( $this->saved as $path => $bytes ) {
			file_put_contents( $path, $bytes );
		}
		foreach ( $this->made as $d ) {
			exec( 'rm -rf ' . escapeshellarg( $d ) );
		}
		$this->clean();
		parent::tear_down();
	}

	private static function origin(): string {
		$h = wp_parse_url( home_url( '/' ) );
		return "{$h['scheme']}://{$h['host']}" . ( isset( $h['port'] ) ? ":{$h['port']}" : '' );
	}

	private function clean(): void {
		global $wpdb;
		$c = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		$p = $wpdb->prefix;
		foreach ( array( 'mw_release_list', 'mw_releases', 'mw_reservations', 'mw_release_items', 'mw_release_units', 'mw_pulls' ) as $t ) {
			$c->query( "DELETE FROM {$p}{$t}" );
		}
		$c->query( "DROP TABLE IF EXISTS {$p}mw_t_extra, {$p}mw_t_trig" );
		$c->query( "DELETE FROM {$p}mw_keys" );
		$c->query( "DELETE FROM {$p}options WHERE option_name IN ('" . Releases::ACTIVE . "', '" . Restores::ACTIVE . "', '" . Lease::OPTION . "', 'mw_pause', 'mw_test_rst', 'mw_link', 'mw_link_code') OR option_name LIKE 'mw\\_nonce\\_%'" );
		$c->close();
		wp_cache_flush();
		if ( is_file( Maintenance::path() ) ) {
			unlink( Maintenance::path() );
		}
		@unlink( ABSPATH . Maintenance::PASS );
		$base = PrivateDir::path( false );
		foreach ( '' === $base ? array() : array_merge( glob( "{$base}/release-*" ) ?: array(), glob( "{$base}/pull-*" ) ?: array(), glob( "{$base}/" . \ManagedWord\Plugin\Restore\HostFiles::KEEP ) ?: array() ) as $d ) {
			PrivateDir::remove_tree( $d );
		}
		exec( 'rm -rf ' . escapeshellarg( self::CAS ) );
	}

	/** Linked for care, with Backups' key allowed the restore's operations, and Staging's and hosting's keys. */
	private function link_restore(): void {
		$ops = array(
			'care'    => array( 'site.link', 'site.get', 'history.list', 'restore.create', 'restore.get', 'restore.apply' ),
			'staging' => array( 'site.get', 'pull.create', 'release.create', 'release.get', 'release.apply', 'update.apply', 'reservation.create', 'restore.create', 'restore.get', 'restore.apply' ),
			'backups' => array( 'pull.create', 'pull.get', 'pull.delete', 'restore.create', 'restore.get', 'restore.apply', 'restore.update' ),
			'hosting' => array( 'site.get', 'site.pause', 'site.resume', 'restore.create', 'restore.get', 'restore.apply', 'restore.update' ),
		);
		$ops['backups2'] = $ops['backups']; // a second key of Backups' (a rotation, another of its workers)
		$ids  = array( 'care' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ', 'staging' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', 'backups' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV', 'hosting' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WT', 'backups2' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WS' );
		$keys = array();
		foreach ( $ids as $caller => $id ) {
			$this->callers[ $caller ] = array( 'key' => $id ) + $this->pair();
			$keys[] = array( 'key' => $id, 'caller' => 'backups2' === $caller ? 'backups' : $caller, 'public' => $this->callers[ $caller ]['public'], 'ops' => $ops[ $caller ] );
		}
		$r = $this->send( 'site.link', array( 'code' => Link::new_code( time() ), 'for' => 'care', 'keys' => $keys ), $ids['care'], $this->callers['care']['secret'] );
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
	}

	/**
	 * The site as a move's new install: linked for hosting, holding hosting's key alone (allowed the restore's
	 * operations), as the move recipe leaves it.
	 */
	private function as_move_install(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}mw_keys" );
		update_option( Link::OPTION, array( 'site' => self::$site, 'linked' => gmdate( 'c' ), 'for' => 'hosting', 'home' => home_url() ), false );
		\ManagedWord\Plugin\Keys::put( array( array( 'key' => $this->callers['hosting']['key'], 'caller' => 'hosting', 'public' => $this->callers['hosting']['public'], 'ops' => array( 'site.get', 'restore.create', 'restore.get', 'restore.apply', 'restore.update', 'key.delete' ) ) ) );
		wp_cache_flush();
	}

	/* ------------------------------------------------------------------------------------------ transports */

	/** Backups (or hosting, loading a move's copy) in this process: the signed route, and pushes straight into Endpoint::push. */
	private function here( string $caller = 'backups' ): Restorer {
		return new Restorer(
			fn( string $op, array $args ): array => $this->call( $caller, $op, $args ),
			static function ( string $body, string $token ): array {
				$out    = '';
				$status = 0;
				$env    = Env::wordpress();
				try {
					Endpoint::push( $env, $body, $token, new Push( static function ( int $s ) use ( &$status ): void {
						$status = $s;
					}, static function ( string $x ) use ( &$out ): void {
						$out .= $x;
					} ) );
				} finally {
					$env->close();
				}
				return array( $status, $out );
			}
		);
	}

	/** Backups over HTTP, to restore.php on wp-env's web server. $loaded gets how far WordPress loaded there. */
	private function http( string $caller = 'backups', ?string &$loaded = null ): Restorer {
		$post = function ( string $body, array $headers ) use ( &$loaded ): array {
			$origin = self::origin();
			$r      = wp_remote_post( 'http://wordpress/wp-content/plugins/managedword/restore.php', array( 'headers' => array( 'Host' => substr( $origin, strpos( $origin, '//' ) + 2 ) ) + $headers, 'body' => $body, 'timeout' => 300, 'redirection' => 0 ) );
			$this->assertNotWPError( $r );
			$loaded = (string) wp_remote_retrieve_header( $r, 'x-mw-wordpress' );
			return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
		};
		return new Restorer(
			function ( string $op, array $args ) use ( $post, $caller ): array {
				$body             = (string) wp_json_encode( array( 'site' => self::$site, 'op' => $op, 'args' => (object) $args, 'at' => time(), 'nonce' => bin2hex( random_bytes( 16 ) ) ) );
				[ $status, $out ] = $post( $body, array( 'X-MW-Key' => $this->callers[ $caller ]['key'], 'X-MW-Signature' => base64_encode( sodium_crypto_sign_detached( $body, $this->callers[ $caller ]['secret'] ) ), 'Content-Type' => 'application/json' ) );
				$got              = json_decode( $out, true );
				return array( $status, is_array( $got ) ? $got : array( 'raw' => substr( $out, 0, 2000 ) ) );
			},
			static fn( string $body, string $token ): array => $post( $body, array( 'X-MW-Token' => $token ) )
		);
	}

	/* ------------------------------------------------------------------------------------------ the site */

	/** A backup of the site as it is now (a real pull at level backup). */
	private function backup(): array {
		$made = Pull::create( array( 'level' => 'backup' ), $this->callers['backups']['key'], 'backups', false );
		$this->assertSame( 'ready', $made['state'], (string) ( Pull::record( $made['pull'] )['why'] ?? '' ) );
		return Restorer::backup( $made['pull'], self::CAS );
	}

	/**
	 * The site's database as a restore puts it back: each of the install's tables but the plugin's own, by its contents
	 * (the options without the plugin's own, WordPress's cron and transients, which a page load rewrites).
	 *
	 * @return array<string, string>
	 */
	private function tables(): array {
		global $wpdb;
		$c   = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		Export::prepare( $c );
		$out = array();
		foreach ( array_keys( ( new Export( $c, $wpdb->prefix ) )->tables() ) as $t ) {
			$short = substr( $t, strlen( $wpdb->prefix ) );
			if ( Rows::own_table( $short ) ) {
				continue;
			}
			if ( 'options' === $short ) {
				$h = hash_init( 'sha256' );
				foreach ( $c->query( "SELECT option_name, option_value, autoload FROM `{$t}` WHERE option_name NOT LIKE 'mw\\_%' AND option_name NOT IN ('cron', 'active_plugins') AND option_name NOT LIKE '%transient%' ORDER BY option_name" )->fetch_all() as $row ) {
					hash_update( $h, json_encode( $row ) . "\n" );
				}
				$own = array();
				foreach ( $c->query( "SELECT option_name, option_value FROM `{$t}` WHERE option_name LIKE 'mw\\_%' ORDER BY option_name" )->fetch_all() as [ $name, $value ] ) {
					if ( ! Rows::own_name( $name ) ) {
						hash_update( $h, json_encode( array( $name, $value ) ) . "\n" ); // an option of a plugin named mw_ but not ours
					}
				}
				$out[ $t ] = hash_final( $h );
				continue;
			}
			$out[ $t ] = (string) $c->query( "CHECKSUM TABLE `{$t}` EXTENDED" )->fetch_row()[1];
		}
		$c->close();
		ksort( $out );
		return $out;
	}

	/** Every file and empty folder a backup lists is on the site exactly (but the plugin's own folder's). */
	private function assert_files( array $backup ): void {
		$checked = 0;
		foreach ( $backup['lists'] as $role => $entries ) {
			foreach ( $entries as $e ) {
				$rel = (string) FileList::bytes( $e[0] );
				$abs = $backup['roots'][ $role ] . '/' . $rel;
				if ( 2 === count( $e ) ) {
					$this->assertDirectoryExists( $abs, "{$role}:{$rel}" );
					continue;
				}
				if ( str_repeat( '0', 64 ) === $e[2] ) {
					continue; // the plugin's own: never touched
				}
				clearstatcache( true, $abs );
				$this->assertTrue( is_file( $abs ) && ! is_link( $abs ), "{$role}:{$rel} is there" );
				$this->assertSame( $e[2], hash_file( 'sha256', $abs ), "{$role}:{$rel}" );
				$this->assertSame( $e[3], sprintf( '%04o', fileperms( $abs ) & 0777 ), "{$role}:{$rel}'s permissions" );
				++$checked;
			}
		}
		$this->assertGreaterThan( 1000, $checked );
	}

	/** Changes rows, files and a plugin after the backup, as a site's life would; returns what to look for after. */
	private function change_the_site(): array {
		global $wpdb;
		$post = self::factory()->post->create( array( 'post_title' => 'Written after the backup' ) );
		update_option( 'blogname', 'Changed after the backup' );
		update_option( 'mw_test_rst', 'after' );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}mw_t_extra ( id int NOT NULL PRIMARY KEY ) ENGINE=InnoDB" );
		$wpdb->query( "UPDATE {$wpdb->users} SET display_name = 'Changed' WHERE ID = 1" );
		// Files: one changed, one removed, one added; a plugin installed, and its own file in uploads.
		$index = WP_CONTENT_DIR . '/index.php';
		$this->saved[ $index ] = (string) file_get_contents( $index );
		file_put_contents( $index, "<?php // changed after the backup\n" );
		$readme = ABSPATH . 'readme.html';
		$this->saved[ $readme ] = (string) file_get_contents( $readme );
		unlink( $readme );
		chmod( ABSPATH . 'license.txt', 0600 );
		$plugin = WP_PLUGIN_DIR . '/mw-test-rst';
		$this->made[] = $plugin;
		mkdir( "{$plugin}/inc/empty", 0755, true );
		file_put_contents( "{$plugin}/mw-test-rst.php", "<?php\n/**\n * Plugin Name: MW test restore\n */\n" );
		file_put_contents( "{$plugin}/inc/a.php", "<?php\n" );
		$up = wp_upload_dir()['basedir'] . '/mw-test-rst';
		$this->made[] = $up;
		mkdir( $up, 0755, true );
		file_put_contents( "{$up}/later.txt", 'later' );
		$history = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mw_journal" );
		return array( 'post' => $post, 'plugin' => $plugin, 'uploads' => $up, 'history' => $history );
	}

	/* ------------------------------------------------------------------------------------------ the tests */

	public function test_a_full_restore_puts_every_table_and_file_back_as_the_backup_held_them_and_keeps_the_plugins_own(): void {
		global $wpdb;
		$backup = $this->backup();
		$before = $this->tables();
		$keys   = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}mw_keys ORDER BY key_id", ARRAY_A );
		$link   = get_option( Link::OPTION );
		$after  = $this->change_the_site();
		$this->assertNotSame( $before, $this->tables(), 'the site changed since the backup' );
		$pulls  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mw_pulls" );
		$mark   = Changes::mark();

		$r            = $this->here();
		[ $id, $got ] = $r->prepare( $backup );
		$this->assertSame( 'created', $got['state'] );
		// The database as the restore left it, before its checks load a page (which WordPress may write on: a block
		// theme makes its navigation post, rewrite rules are flushed).
		$restored = null;
		add_action( 'mw_restore_checking', function () use ( &$restored ): void {
			$restored = $this->tables();
		} );
		$this->assertFalse( $got['push']['complete'] ?? true, 'only what the site no longer holds was pushed' );
		[ $status, $done ] = $r->apply( $id );
		$this->assertSame( 200, $status, wp_json_encode( $done ) );
		$done = $done['result'];
		$this->assertSame( array( 'restored', 'restored' ), array( $done['state'], $done['outcome'] ?? null ), wp_json_encode( $done ) );
		$this->assertSame( array( 'home' => 200, 'login' => 200 ), $done['checks'] );
		$this->assertArrayNotHasKey( 'blocked_by', $done );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/restore.apply.response', $done )['ok'] );

		wp_cache_flush();
		$this->assertSame( $before, $restored, 'every table is the backup\'s. Posts now: ' . wp_json_encode( $wpdb->get_results( "SELECT ID, post_type, post_status, post_title, post_date FROM {$wpdb->posts}" ) ) . ' Options now: ' . wp_json_encode( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '%transient%' ORDER BY option_id DESC LIMIT 15" ) ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = 'Written after the backup'" ), 'a post written since is gone (its ID may be taken again: the table is the backup\'s, its counter too)' );
		$this->assertFalse( get_option( 'mw_test_rst' ) );
		$this->assertNull( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}mw\\_t\\_extra'" ), 'a table made since is dropped' );
		$this->assert_files( $backup );
		$this->assertDirectoryDoesNotExist( $after['plugin'], 'a plugin installed since is removed' );
		$this->assertDirectoryDoesNotExist( $after['uploads'] );
		$this->assertFileExists( ABSPATH . 'wp-config.php' );
		$this->assertDirectoryExists( Env::plugin_dir() . '/src', 'the plugin\'s own folder is never touched' );
		$this->assertFileDoesNotExist( Maintenance::path() );

		// The plugin's own records are live's: its keys, link, pulls; the history, with the restore in it.
		$this->assertSame( $keys, $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}mw_keys ORDER BY key_id", ARRAY_A ) );
		$this->assertSame( $link, get_option( Link::OPTION ) );
		$this->assertSame( $pulls, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mw_pulls" ) );
		$this->assertGreaterThanOrEqual( $after['history'], (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mw_journal" ) - 1 );
		$entry = $wpdb->get_row( $wpdb->prepare( "SELECT entity, action, parts, actor_type, source, release_id FROM {$wpdb->prefix}mw_journal WHERE release_id = %s", $id ), ARRAY_A );
		$this->assertSame( array( 'entity' => 'site', 'action' => 'restore', 'parts' => '["database","files"]', 'actor_type' => 'managedword', 'source' => 'plugin:managedword', 'release_id' => $id ), $entry );
		[ , $listed ] = $this->call( 'care', 'history.list', array() );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/history.list.response', $listed['result'] )['ok'] );
		$this->assertNotSame( $mark, Changes::mark(), 'the change mark moved: no pull from before is streamed' );
		$this->assertNull( get_option( Restores::ACTIVE, null ) );
		$this->assertNull( Lease::wordpress()->held( time() ) );

		// Asked again, it answers how it ended; the same restore.create answers its state.
		$this->assertSame( 'restored', $r->get( $id )['state'] );
		[ , $again ] = $this->call( 'backups', 'restore.create', array( 'restore' => $id, 'summary' => array( 'size' => 2, 'sha256' => str_repeat( 'a', 64 ) ) ) );
		$this->assertSame( 'request_reused', $again['refused'] );
	}

	public function test_hostings_key_loads_a_moves_copy_as_backups_restores_a_backup(): void {
		global $wpdb;
		$backup = $this->backup();
		$before = $this->tables();
		$this->as_move_install();
		$keys   = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}mw_keys ORDER BY key_id", ARRAY_A );
		$this->change_the_site();
		$r            = $this->here( 'hosting' );
		[ $id, $got ] = $r->prepare( $backup );
		$this->assertSame( 'created', $got['state'] );
		$restored = null;
		add_action( 'mw_restore_checking', function () use ( &$restored ): void {
			$restored = $this->tables();
		} );
		[ $status, $done ] = $r->apply( $id );
		$this->assertSame( 200, $status, wp_json_encode( $done ) );
		$this->assertSame( 'restored', $done['result']['state'], wp_json_encode( $done ) );
		wp_cache_flush();
		$this->assertSame( $before, $restored, 'every table is the copy\'s' );
		$this->assert_files( $backup );
		$this->assertSame( $keys, $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}mw_keys ORDER BY key_id", ARRAY_A ), 'the install\'s own keys are kept' );
	}

	public function test_a_moves_copy_loads_on_a_server_whose_sql_mode_is_mysql_8s_default_which_refuses_zero_dates(): void {
		global $wpdb;
		$backup = $this->backup();
		$this->as_move_install();
		$this->change_the_site();
		// MySQL 8's default, as our servers have it: NO_ZERO_DATE refuses wp_comments' and wp_posts' own zero-date
		// defaults on a connection that keeps it. Each new connection the restore opens takes it.
		$was = (string) $wpdb->get_var( 'SELECT @@GLOBAL.sql_mode' );
		$this->assertNotFalse( $wpdb->query( "SET GLOBAL sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'" ), 'the test sets the server\'s mode' );
		try {
			$this->assertStringContainsString( "'0000-00-00 00:00:00'", (string) $wpdb->get_row( "SHOW CREATE TABLE {$wpdb->comments}", ARRAY_N )[1], 'WordPress\'s own zero-date default' );
			$r            = $this->here( 'hosting' );
			[ $id, $got ] = $r->prepare( $backup );
			$this->assertSame( 'created', $got['state'] );
			[ $status, $done ] = $r->apply( $id );
			$this->assertSame( 200, $status, wp_json_encode( $done ) );
			$this->assertSame( 'restored', $done['result']['state'], wp_json_encode( $done ) );
		} finally {
			$wpdb->query( "SET GLOBAL sql_mode = '" . esc_sql( $was ) . "'" );
		}
	}

	public function test_a_copy_from_another_install_whose_rows_hold_the_ids_of_this_installs_own_options_is_loaded_and_they_take_new_ids(): void {
		global $wpdb;
		$backup = $this->backup();
		$before = $this->tables();
		// This install's link sits at the option_id the copy's blogname holds (as a move's new install's rows do).
		$blogname = (int) $wpdb->get_var( "SELECT option_id FROM {$wpdb->options} WHERE option_name = 'blogname'" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'blogname'" );
		$this->as_move_install();
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_id = %d WHERE option_name = %s", $blogname, Link::OPTION ) );
		wp_cache_flush();
		$link = get_option( Link::OPTION );
		$r            = $this->here( 'hosting' );
		[ $id, $got ] = $r->prepare( $backup );
		[ $status, $done ] = $r->apply( $id );
		$this->assertSame( 200, $status, wp_json_encode( $done ) );
		$this->assertSame( 'restored', $done['result']['state'], wp_json_encode( $done ) );
		wp_cache_flush();
		$this->assertSame( $blogname, (int) $wpdb->get_var( "SELECT option_id FROM {$wpdb->options} WHERE option_name = 'blogname'" ), 'the copy\'s row keeps its id' );
		$this->assertNotSame( $blogname, (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", Link::OPTION ) ), 'the link took a new one' );
		$this->assertSame( $link, get_option( Link::OPTION ), 'and is this install\'s, as it was' );
		unset( $before );
	}

	public function test_a_restore_stops_before_its_swap_when_the_disk_falls_under_its_reserve_and_nothing_changes(): void {
		$backup = $this->backup();
		$this->change_the_site();
		$before = $this->tables();
		add_filter( 'mw_restore_disk_reserve', static fn() => PHP_INT_MAX );
		$r            = $this->here();
		[ $id, $got ] = $r->prepare( $backup );
		[ , $done ]   = $r->apply( $id );
		remove_all_filters( 'mw_restore_disk_reserve' );
		$this->assertStringContainsString( 'free on the disk', wp_json_encode( $done ) );
		wp_cache_flush();
		$this->assertSame( $before, $this->tables(), 'nothing changed' );
	}

	public function test_a_restore_never_changes_the_sites_address_so_it_still_answers_signed_requests(): void {
		global $wpdb;
		$home    = (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'home'" );
		$siteurl = (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'" );
		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'http://old-address.example' WHERE option_name IN ('home', 'siteurl')" );
		$ids = $wpdb->get_results( "SELECT option_name, option_id FROM {$wpdb->options} WHERE option_name IN ('home', 'siteurl') ORDER BY option_name", ARRAY_A );
		try {
			$backup = $this->backup(); // the backup holds another address (a copy made elsewhere, a domain since changed)
		} finally {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'home'", $home ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'siteurl'", $siteurl ) );
			wp_cache_flush();
		}
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( 'restored', $done['result']['state'] ?? null, wp_json_encode( $done ) );
		$this->assertSame( array( $home, $siteurl ), array( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'home'" ), (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'" ) ), 'live\'s address is kept' );
		$this->assertSame( $ids, $wpdb->get_results( "SELECT option_name, option_id FROM {$wpdb->options} WHERE option_name IN ('home', 'siteurl') ORDER BY option_name", ARRAY_A ), 'in the backup\'s own rows: their IDs are the backup\'s' );
		wp_cache_flush();
		[ $status, $site ] = $this->call( 'care', 'site.get', array() );
		$this->assertSame( array( 200, false ), array( $status, $site['result']['home_changed'] ?? null ), wp_json_encode( $site ) );
		[ $status ] = $this->call( 'backups', 'restore.get', array( 'restore' => $id ) );
		$this->assertSame( 200, $status, 'signed requests are still taken' );
	}

	public function test_any_of_backups_keys_reads_and_applies_a_restore_another_of_its_keys_made(): void {
		[ $id ]          = $this->here()->prepare( $this->backup() );
		[ $status, $got ] = $this->call( 'backups2', 'restore.get', array( 'restore' => $id ) );
		$this->assertSame( array( 200, 'created' ), array( $status, $got['result']['state'] ?? null ), wp_json_encode( $got ) );
		[ $status, $done ] = $this->call( 'backups2', 'restore.apply', array( 'restore' => $id ) );
		$this->assertSame( array( 200, 'restored' ), array( $status, $done['result']['state'] ?? null ), wp_json_encode( $done ) );
	}

	public function test_a_restore_stopped_within_a_root_resumes_after_what_it_had_made_and_counts_a_failure_that_repeats(): void {
		$backup                 = $this->backup();
		$after                  = $this->change_the_site();
		$r                      = $this->here();
		[ $id, , $token ]       = $r->prepare( $backup );
		$stop                   = static function ( string $rst, string $role, int $f ): void {
			if ( 'content' === $role ) {
				throw new \RuntimeException( "Stopped within the content root at line {$f}, for the test." );
			}
		};
		add_action( 'mw_restore_progress', $stop, 10, 3 );
		[ , $got ] = $r->apply( $id );
		remove_action( 'mw_restore_progress', $stop, 10 );
		$got = $got['result'];
		$this->assertSame( array( 'applying', 'files:wordpress', 'content' ), array( $got['state'], $got['step'] ?? null, $got['progress']['root'] ?? null ), wp_json_encode( $got ) );
		$line = $got['progress']['line'];
		$this->assertGreaterThanOrEqual( 499, $line, 'recorded in batches' );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/restore.get.response', $got )['ok'] );

		// A file late in the root the site no longer holds as the backup does, and that wasn't pushed: the restore stops on
		// it, and again, counted; then pushed, it goes on.
		$late = null;
		foreach ( $backup['lists']['content'] as $f => $e ) {
			if ( 4 === count( $e ) && $e[1] > 0 && str_repeat( '0', 64 ) !== $e[2] && str_starts_with( $e[0], 'themes/' ) ) {
				$late = $f;
			}
		}
		$path                 = $backup['roots']['content'] . '/' . $backup['lists']['content'][ $late ][0];
		$this->saved[ $path ] = (string) file_get_contents( $path );
		file_put_contents( $path, 'changed while the restore was stopped' );
		[ , $got ] = $r->apply( $id );
		$this->assertSame( 'push_incomplete', $got['result']['code'] ?? null, wp_json_encode( $got ) );
		\ManagedWord\Plugin\Restore\Tree::$hashed = 0;
		[ , $got ] = $r->apply( $id );
		$this->assertStringContainsString( 'It has failed 2 times on content:' . $backup['lists']['content'][ $late ][0], $got['result']['why'] ?? '', wp_json_encode( $got ) );
		$files_up_to = 0;
		foreach ( array_slice( $backup['lists']['content'], 0, $line + 1 ) as $e ) {
			$files_up_to += 4 === count( $e ) && $e[1] > 0 ? 1 : 0;
		}
		$files_after = 0;
		foreach ( array_slice( $backup['lists']['content'], $line + 1 ) as $e ) {
			$files_after += 4 === count( $e ) && $e[1] > 0 ? 1 : 0;
		}
		$this->assertGreaterThan( 0, $files_up_to );
		$this->assertLessThanOrEqual( $files_after, \ManagedWord\Plugin\Restore\Tree::$hashed, 'what was made before the stop isn\'t read again' );
		$r->send( $id, $token, array( array( 6, $late, (string) file_get_contents( self::CAS . '/' . $backup['lists']['content'][ $late ][2] ) ) ) );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( array( 'restored', 'restored' ), array( $done['result']['state'], $done['result']['outcome'] ?? null ), wp_json_encode( $done ) );
		$this->assertArrayNotHasKey( 'progress', $done['result'] );
		$this->assert_files( $backup );
		$this->assertDirectoryDoesNotExist( $after['plugin'] );
	}

	public function test_a_restore_whose_process_died_before_the_swap_is_ended_on_the_next_boot_with_nothing_changed(): void {
		global $wpdb;
		[ $id ] = $this->here()->prepare( $this->backup() );
		// As a process killed while it loaded the dump leaves it: applying, step database, its lease run out, named, in
		// maintenance, and a working table beside the site's.
		$this->stopped_before_the_swap( $id, $this->gone_connection() );
		$working = $wpdb->prefix . 'mw_restoring_' . \ManagedWord\Plugin\Update\RestorePoint::tag( $id ) . '_0';
		$restored = $wpdb->prefix . 'mw_restored_' . \ManagedWord\Plugin\Update\RestorePoint::tag( $id ) . '_0';
		$wpdb->query( "CREATE TABLE `{$restored}` ( id int NOT NULL PRIMARY KEY ) ENGINE=InnoDB" ); // a live table moved aside: never Recovery's to drop
		$blog = get_option( 'blogname' );
		\ManagedWord\Plugin\Restore\Recovery::boot();
		$this->assertSame( $restored, $wpdb->get_var( "SHOW TABLES LIKE '" . $wpdb->esc_like( $restored ) . "'" ), 'never a moved-aside live table' );
		$wpdb->query( "DROP TABLE `{$restored}`" );
		wp_cache_flush();
		$got = $this->here()->get( $id );
		$this->assertSame( array( 'failed', 'stopped' ), array( $got['state'], $got['code'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringStartsWith( 'Nothing was changed', $got['why'] );
		$this->assertArrayNotHasKey( 'blocked_by', $got );
		$this->assertNull( get_option( Restores::ACTIVE, null ) );
		$this->assertNull( Maintenance::current() );
		$this->assertNull( $wpdb->get_var( "SHOW TABLES LIKE '{$working}'" ) );
		$this->assertSame( $blog, get_option( 'blogname' ) );
		$this->assertNull( Lease::wordpress()->held( time() ) );
	}

	public function test_a_stopped_restore_is_ended_by_restore_update_abandoned_with_its_note_and_the_step_it_stopped_at(): void {
		$backup = $this->backup();
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ $status, $no ] = $this->call( 'backups', 'restore.update', array( 'restore' => $id, 'resolution' => 'abandoned' ) );
		$this->assertSame( array( 409, 'restore_state' ), array( $status, $no['refused'] ?? null ), 'only a stopped restore is ended: ' . wp_json_encode( $no ) );
		$stop = static function ( string $rst, string $role ): void {
			throw new \RuntimeException( 'Stopped after the swap, for the test.' );
		};
		add_action( 'mw_restore_root', $stop, 10, 2 );
		$r->apply( $id );
		remove_action( 'mw_restore_root', $stop, 10 );
		$this->assertSame( $id, Maintenance::current() );
		[ $status, $done ] = $this->call( 'backups', 'restore.update', array( 'restore' => $id, 'resolution' => 'abandoned', 'note' => 'The backup was broken: restored by hand.' ) );
		$this->assertSame( 200, $status, wp_json_encode( $done ) );
		$done = $done['result'];
		$this->assertSame( array( 'abandoned', 'abandoned', 'The backup was broken: restored by hand.', 'files:wordpress' ), array( $done['state'], $done['resolution']['resolution'] ?? null, $done['resolution']['note'] ?? null, $done['resolution']['step'] ?? null ), wp_json_encode( $done ) );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/restore.update.response', $done )['ok'] );
		$this->assertArrayNotHasKey( 'blocked_by', $done );
		$this->assertNull( Maintenance::current(), 'maintenance is off' );
		wp_cache_flush();
		$this->assertNull( get_option( Restores::ACTIVE, null ) );
		[ , $site ] = $this->call( 'care', 'site.get', array() );
		$this->assertArrayNotHasKey( 'blocked_by', $site['result'] );
		[ $status ] = $this->call( 'hosting', 'site.pause', array( 'until' => 60 ) );
		$this->assertSame( 200, $status, 'nothing is held any more' );
		$this->call( 'hosting', 'site.resume', array() );
		[ $status, $no ] = $r->apply( $id );
		$this->assertSame( array( 409, 'restore_state' ), array( $status, $no['refused'] ?? null ), wp_json_encode( $no ) );
	}

	public function test_a_restore_stopped_between_its_rename_and_recording_it_knows_it_swapped_and_never_loads_twice(): void {
		global $wpdb;
		$backup = $this->backup();
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		$crash  = static function (): void {
			throw new \RuntimeException( 'Stopped the moment the tables were renamed, before anything recorded it, for the test.' );
		};
		add_action( 'mw_restore_renamed', $crash );
		[ , $got ] = $r->apply( $id );
		remove_action( 'mw_restore_renamed', $crash );
		$this->assertSame( 'applying', $got['result']['state'] ?? null, 'the swap happened, so there is no going back: ' . wp_json_encode( $got ) );
		$this->assertSame( $id, Maintenance::current() );
		// Recovery on a boot meanwhile leaves it: the marker in the live options table says it swapped.
		\ManagedWord\Plugin\Restore\Recovery::boot();
		$this->assertSame( 'applying', $r->get( $id )['state'] );
		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'written during the stop' WHERE option_name = 'blogname'" );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( 'restored', $done['result']['state'] ?? null, wp_json_encode( $done ) );
		$this->assertSame( 'written during the stop', $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'" ), 'the dump is never loaded twice' );
		$this->assertNull( $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'mw_restore_swapped'" ), 'the marker goes with the restore' );
		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'Test Blog' WHERE option_name = 'blogname'" );
		$this->assert_files( $backup );
	}

	public function test_another_wordpress_inside_a_root_and_the_config_file_with_a_env_beside_it_are_never_pulled_or_touched(): void {
		$other        = wp_upload_dir()['basedir'] . '/mw-other-site';
		$this->made[] = $other;
		mkdir( "{$other}/wp-includes", 0755, true );
		file_put_contents( "{$other}/wp-settings.php", "<?php\n" ); // the evidence of another install: both of these
		file_put_contents( "{$other}/wp-includes/version.php", "<?php\n\$wp_version = '6.7';\n" );
		file_put_contents( "{$other}/index.php", "<?php // another site\n" );
		$made   = Pull::create( array( 'level' => 'backup' ), $this->callers['backups']['key'], 'backups', false );
		$dir    = Pull::dir( $made['pull'], false );
		$m      = json_decode( (string) file_get_contents( "{$dir}/manifest.json" ), true );
		$this->assertContains( 'uploads:mw-other-site/', $m['not_walked'] ?? array(), 'reported' );
		$this->assertSame( 1, $m['files']['left_out']['not_walked'] ?? null );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'files/manifest', json_decode( (string) file_get_contents( "{$dir}/manifest.json" ) ) )['ok'] );
		$this->assertStringNotContainsString( 'mw-other-site', (string) file_get_contents( "{$dir}/files.json" ), 'never pulled' );
		$backup = Restorer::backup( $made['pull'], self::CAS );
		// After the backup: the other site writes, and a .env appears beside wp-config.php.
		file_put_contents( "{$other}/later.php", "<?php // written later\n" );
		$env                = ABSPATH . '.env';
		$this->made[]       = $env;
		file_put_contents( $env, "SECRET=1\n" );
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( 'restored', $done['result']['state'] ?? null, wp_json_encode( $done ) );
		$this->assertFileExists( "{$other}/later.php", 'another site inside a root is never touched' );
		$this->assertContains( 'uploads:mw-other-site/', $done['result']['passed_over'] ?? array(), 'and the restore says it passed it over: ' . wp_json_encode( $done ) );
		$this->assertFileExists( "{$other}/index.php" );
		$this->assertFileExists( $env, 'a .env beside wp-config.php is never touched' );
		$this->assertFileExists( ABSPATH . 'wp-config.php' );
	}

	public function test_a_stray_wp_config_php_in_wordpress_own_folder_never_shields_it_from_the_restore(): void {
		$backup = $this->backup();
		// Malware leaves an empty wp-config.php in wp-includes and changes a file there: wp-includes is WordPress's own,
		// never another install's, so it's made as the backup held it, and the stray file goes.
		$stray        = ABSPATH . WPINC . '/wp-config.php';
		$this->made[] = $stray;
		file_put_contents( $stray, '' );
		$file                 = ABSPATH . WPINC . '/class-wp-error.php';
		$this->saved[ $file ] = (string) file_get_contents( $file );
		file_put_contents( $file, $this->saved[ $file ] . "\n// injected\n" );
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( 'restored', $done['result']['state'] ?? null, wp_json_encode( $done ) );
		$this->assertFileDoesNotExist( $stray );
		$this->assertSame( $this->saved[ $file ], file_get_contents( $file ), 'wp-includes is restored' );
		$this->assertArrayNotHasKey( 'passed_over', $done['result'] );
	}

	public function test_a_folder_the_backup_left_out_as_another_install_is_never_removed_even_once_it_no_longer_looks_like_one(): void {
		$other        = wp_upload_dir()['basedir'] . '/mw-other-site-b';
		$this->made[] = $other;
		mkdir( "{$other}/wp-includes", 0755, true );
		file_put_contents( "{$other}/wp-settings.php", "<?php\n" );
		file_put_contents( "{$other}/wp-includes/version.php", "<?php\n" );
		file_put_contents( "{$other}/data.txt", 'its own' );
		$backup = $this->backup();
		$this->assertContains( 'uploads:mw-other-site-b/', $backup['not_walked'] );
		unlink( "{$other}/wp-settings.php" ); // no longer looks like an install: still not the backup's to remove
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( 'restored', $done['result']['state'] ?? null, wp_json_encode( $done ) );
		$this->assertFileExists( "{$other}/data.txt" );
		$this->assertContains( 'uploads:mw-other-site-b/', $done['result']['passed_over'] ?? array() );
	}

	public function test_what_wp_config_php_includes_by_a_literal_path_and_a_env_beside_it_are_never_touched(): void {
		$config  = ABSPATH . 'wp-config.php';
		$was     = (string) file_get_contents( $config );
		$secrets = ABSPATH . 'mw-secrets.php';
		$this->saved[ $config ] = $was;
		$this->made[]           = $secrets;
		$this->made[]           = ABSPATH . '.env';
		file_put_contents( $secrets, "<?php\n" );
		file_put_contents( $config, (string) preg_replace( "#^require_once ABSPATH \\. 'wp-settings\\.php';#m", "require __DIR__ . '/mw-secrets.php';\nrequire_once ABSPATH . 'wp-settings.php';", $was, 1 ) );
		$this->assertStringContainsString( "__DIR__ . '/mw-secrets.php'", (string) file_get_contents( $config ) );
		$backup = $this->backup();
		file_put_contents( $secrets, "<?php // the host's, written after the backup\n" );
		file_put_contents( ABSPATH . '.env', "A=1\n" );
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( 'restored', $done['result']['state'] ?? null, wp_json_encode( $done ) );
		$this->assertSame( "<?php // the host's, written after the backup\n", file_get_contents( $secrets ), 'what wp-config.php includes is never touched' );
		$this->assertFileExists( ABSPATH . '.env' );
	}

	public function test_on_a_case_insensitive_root_ready_passes_over_the_private_folder_and_the_restores_and_maintenances_own_files(): void {
		$this->assertTrue( \ManagedWord\Plugin\Release\Files::case_blind( ABSPATH ), "wp-env's WordPress folder ignores case" );
		$backup = $this->backup();
		$none   = str_repeat( '0', 64 ); // never pushed: the site doesn't hold them either
		foreach ( array( 'MW-PRIVATE-ABC/x.txt', '.MW-RESTORE-AB12.tmp', '.MW-MAINTENANCE-AB12.tmp' ) as $path ) {
			$backup['lists']['wordpress'][] = array( $path, 5, $none, '0644' );
		}
		usort( $backup['lists']['wordpress'], static fn( $a, $b ) => strcmp( Restorer::key( $a ), Restorer::key( $b ) ) );
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ $status, $done ] = $r->apply( $id );
		$this->assertSame( array( 200, 'restored' ), array( $status, $done['result']['state'] ?? null ), 'kept whatever their case, so nothing is missing: ' . wp_json_encode( $done ) );
		$this->assertFileDoesNotExist( ABSPATH . '.MW-RESTORE-AB12.tmp' );
	}

	public function test_a_database_a_restore_couldnt_put_back_exactly_is_refused_before_maintenance_with_nothing_changed(): void {
		global $wpdb;
		$backup = $this->backup();
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}mw_t_trig ( id int NOT NULL PRIMARY KEY, n int ) ENGINE=InnoDB" );
		$wpdb->query( "CREATE TRIGGER {$wpdb->prefix}mw_t_trig_bi BEFORE INSERT ON {$wpdb->prefix}mw_t_trig FOR EACH ROW SET NEW.n = 1" );
		$seen = false;
		$spy  = static function () use ( &$seen ): void {
			$seen = true;
		};
		add_action( 'mw_restore_maintenance', $spy );
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ $status, $no ] = $r->apply( $id );
		remove_action( 'mw_restore_maintenance', $spy );
		$this->assertSame( array( 409, 'failed' ), array( $status, $no['refused'] ?? null ), wp_json_encode( $no ) );
		$this->assertStringContainsString( 'trigger', $no['why'] );
		$this->assertFalse( $seen, 'refused before maintenance went on' );
		$this->assertSame( 'created', $r->get( $id )['state'] );
		$this->assertSame( "{$wpdb->prefix}mw_t_trig", $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}mw\\_t\\_trig'" ), 'nothing changed' );
	}

	public function test_while_a_restore_is_applying_or_stopped_no_scheduled_task_or_queued_action_runs(): void {
		$this->assertNull( apply_filters( 'pre_get_ready_cron_jobs', null ) );
		update_option( Restores::ACTIVE, 'rst_01JDXB2C4D6E8F0G2H4J6K8M0N', true );
		wp_cache_flush();
		$this->assertSame( array(), apply_filters( 'pre_get_ready_cron_jobs', null ), 'no cron event is ready' );
		$this->assertSame( 0, apply_filters( 'action_scheduler_queue_runner_concurrent_batches', 5 ), 'Action Scheduler runs no batch' );
		$this->assertFalse( apply_filters( 'action_scheduler_allow_async_request_runner', true ) );
		$this->assertStringContainsString( 'restore', (string) \ManagedWord\Plugin\Pause\Pause::held_why() );
		delete_option( Restores::ACTIVE );
		wp_cache_flush();
		$this->assertNull( apply_filters( 'pre_get_ready_cron_jobs', null ) );
		$this->assertNull( \ManagedWord\Plugin\Pause\Pause::held_why() );
	}

	public function test_the_backups_own_copy_of_the_plugin_is_never_written_and_the_plugin_stays_active_under_lives_name(): void {
		global $wpdb;
		$copy         = WP_PLUGIN_DIR . '/mw-old-managedword';
		$this->made[] = $copy;
		mkdir( "{$copy}/src", 0755, true );
		file_put_contents( "{$copy}/managedword.php", "<?php\n/**\n * Plugin Name: Managed Word\n * Version: 0.9.0\n */\n" );
		file_put_contents( "{$copy}/src/Old.php", "<?php // an older copy of the plugin\n" );
		$was = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'active_plugins'" );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'active_plugins'", serialize( array( 'akismet/akismet.php', 'mw-old-managedword/managedword.php' ) ) ) );
		try {
			$backup = $this->backup(); // the backup's site ran an older copy, in a folder of another name
		} finally {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'active_plugins'", (string) $was ) );
			exec( 'rm -rf ' . escapeshellarg( $copy ) );
			wp_cache_flush();
		}
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( 'restored', $done['result']['state'] ?? null, wp_json_encode( $done ) );
		$this->assertDirectoryDoesNotExist( $copy, 'the backup\'s copy of the plugin is never written' );
		$active = unserialize( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'active_plugins'" ) );
		$this->assertContains( 'managedword/managedword.php', $active, 'active under live\'s name' );
		$this->assertNotContains( 'mw-old-managedword/managedword.php', $active );
		$this->assertContains( 'akismet/akismet.php', $active, 'the backup\'s other plugins as it had them' );
	}

	/** As a process killed while it loaded the dump leaves a restore: applying, step database, its lease run out, named, in maintenance, a working table beside the site's. */
	private function stopped_before_the_swap( string $id, int $connection ): void {
		global $wpdb;
		Releases::with( static fn( $db, $store ) => $store->set( $id, array( 'state' => 'applying', 'step' => 'database', 'holder' => "{$id}:dead", 'connection_id' => (string) $connection ) ) );
		update_option( Restores::ACTIVE, $id, true );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", Lease::OPTION, wp_json_encode( array( 'holder' => "{$id}:dead", 'op' => 'restore.apply', 'until' => time() - 5 ) ) ) );
		( new Maintenance( $id ) )->on();
		$working = $wpdb->prefix . 'mw_restoring_' . \ManagedWord\Plugin\Update\RestorePoint::tag( $id ) . '_0';
		$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$working}` ( id int NOT NULL PRIMARY KEY ) ENGINE=InnoDB" );
		wp_cache_flush();
	}

	/** A database connection's ID that no longer exists. */
	private function gone_connection(): int {
		$c  = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		$id = (int) $c->query( 'SELECT CONNECTION_ID()' )->fetch_row()[0];
		$c->close();
		usleep( 200000 );
		return $id;
	}

	public function test_recovery_leaves_a_restore_whose_process_still_has_its_connection_open_however_late_its_lease(): void {
		global $wpdb;
		[ $id ] = $this->here()->prepare( $this->backup() );
		$alive  = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ); // the restoring process, held up in one long statement
		$this->stopped_before_the_swap( $id, (int) $alive->query( 'SELECT CONNECTION_ID()' )->fetch_row()[0] );
		\ManagedWord\Plugin\Restore\Recovery::boot();
		$this->assertSame( 'applying', $this->here()->get( $id )['state'], 'its connection is open: it is still working' );
		$working = $wpdb->prefix . 'mw_restoring_' . \ManagedWord\Plugin\Update\RestorePoint::tag( $id ) . '_0';
		$this->assertSame( $working, $wpdb->get_var( "SHOW TABLES LIKE '" . $wpdb->esc_like( $working ) . "'" ) );
		$alive->close();
		usleep( 200000 );
		\ManagedWord\Plugin\Restore\Recovery::boot();
		$this->assertSame( 'failed', $this->here()->get( $id )['state'], 'its connection gone and its lease run out: it died' );
	}

	public function test_the_lease_is_renewed_immediately_before_the_swap(): void {
		$backup = $this->backup();
		$calls  = array();
		$point  = \ManagedWord\Plugin\Update\RestorePoint::backup( '/tmp/mw-restore-lease-test', $GLOBALS['wpdb']->prefix, $backup['dump'], 'rst_01JDXB2C4D6E8F0G2H4J6K8M0N' );
		$point->restore( static function ( bool $now = false ) use ( &$calls ): void {
			$calls[] = $now ? 'now' : 'tick';
		}, static function () use ( &$calls ): void {
			$calls[] = 'swapped';
		} );
		$at = array_search( 'swapped', $calls, true );
		$this->assertSame( 'now', $calls[ $at - 1 ] ?? null, 'renewed (forced) right before the marker and the RENAME: ' . implode( ',', $calls ) );
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'mw_restore_swapped'" );
	}

	public function test_abandoning_a_restore_drops_its_working_tables_before_the_swap_and_finishes_the_swap_after_it(): void {
		global $wpdb;
		$backup = $this->backup();
		[ $id ] = $this->here()->prepare( $backup );
		$this->stopped_before_the_swap( $id, $this->gone_connection() );
		$working = $wpdb->prefix . 'mw_restoring_' . \ManagedWord\Plugin\Update\RestorePoint::tag( $id ) . '_0';
		[ $status, $done ] = $this->call( 'backups', 'restore.update', array( 'restore' => $id, 'resolution' => 'abandoned' ) );
		$this->assertSame( array( 200, 'abandoned' ), array( $status, $done['result']['state'] ?? null ), wp_json_encode( $done ) );
		$this->assertNull( $wpdb->get_var( "SHOW TABLES LIKE '" . $wpdb->esc_like( $working ) . "'" ), 'its working tables are dropped' );

		// After the swap, stopped the moment the tables were renamed: the live tables moved aside are still there, and the
		// plugin's activation not yet kept.
		$active = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'active_plugins'" );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'active_plugins'", serialize( array() ) ) );
		$second = $this->backup();
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'active_plugins'", (string) $active ) );
		$r      = $this->here();
		[ $id ] = $r->prepare( $second );
		$crash  = static function (): void {
			throw new \RuntimeException( 'Stopped the moment the tables were renamed, for the test.' );
		};
		add_action( 'mw_restore_renamed', $crash );
		$r->apply( $id );
		remove_action( 'mw_restore_renamed', $crash );
		$tag = \ManagedWord\Plugin\Update\RestorePoint::tag( $id );
		$this->assertNotEmpty( $wpdb->get_col( "SHOW TABLES LIKE '" . $wpdb->esc_like( "{$wpdb->prefix}mw_restored_{$tag}_" ) . "%'" ) );
		[ $status, $done ] = $this->call( 'backups', 'restore.update', array( 'restore' => $id, 'resolution' => 'abandoned' ) );
		$this->assertSame( array( 200, 'abandoned' ), array( $status, $done['result']['state'] ?? null ), wp_json_encode( $done ) );
		$this->assertSame( array(), $wpdb->get_col( "SHOW TABLES LIKE '" . $wpdb->esc_like( "{$wpdb->prefix}mw_restored_{$tag}_" ) . "%'" ), 'the swap finished (repair)' );
		$this->assertContains( 'managedword/managedword.php', unserialize( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'active_plugins'" ) ), 'the plugin kept active' );
		$this->assertNull( Maintenance::current() );
		unset( $backup );
	}

	public function test_a_restore_while_a_plugin_fatals_on_load_goes_through_restore_php_and_the_site_answers_again(): void {
		$backup = $this->backup();
		$plugin = WP_PLUGIN_DIR . '/mw-test-fatal';
		$this->made[] = $plugin;
		mkdir( $plugin );
		file_put_contents( "{$plugin}/mw-test-fatal.php", "<?php\n/**\n * Plugin Name: MW test fatal\n */\nmw_no_such_function_at_load();\n" );
		update_option( 'active_plugins', array_merge( (array) get_option( 'active_plugins' ), array( 'mw-test-fatal/mw-test-fatal.php' ) ) );
		sleep( 3 ); // the web server's compiled code revalidated
		$this->assertTrue( $this->broken(), 'WordPress can\'t start: a plugin fatals as it loads' );
		$loaded       = null;
		$r            = $this->http( 'backups', $loaded );
		[ $id, $got ] = $r->prepare( $backup );
		$this->assertSame( 'database', $loaded, 'restore.php ran with WordPress\'s database layer only' );
		[ $status, $done ] = $r->apply( $id );
		$this->assertSame( 200, $status, wp_json_encode( $done ) );
		$this->assertSame( array( 'restored', 'restored' ), array( $done['result']['state'], $done['result']['outcome'] ?? null ), wp_json_encode( $done ) );
		$this->assertDirectoryDoesNotExist( $plugin );
		sleep( 3 );
		$this->assertFalse( $this->broken(), 'the site answers again' );
		$this->assert_files( $backup );
	}

	public function test_a_restore_when_a_core_file_is_broken_uses_the_fallback_with_nothing_of_wordpress(): void {
		$backup = $this->backup();
		$this->literal_config();
		$version = ABSPATH . WPINC . '/version.php';
		$this->saved[ $version ] = (string) file_get_contents( $version );
		file_put_contents( $version, "<?php\n\$wp_version = ;\n" ); // a parse error: WordPress can't load, even its database layer
		sleep( 3 );
		$this->assertTrue( $this->broken() );
		$loaded       = null;
		$r            = $this->http( 'backups', $loaded );
		[ $id ]       = $r->prepare( $backup );
		$this->assertSame( 'none', $loaded, 'restore.php ran with nothing of WordPress' );
		[ $status, $done ] = $r->apply( $id );
		$this->assertSame( 200, $status, wp_json_encode( $done ) );
		$this->assertSame( array( 'restored', 'restored' ), array( $done['result']['state'], $done['result']['outcome'] ?? null ), wp_json_encode( $done ) );
		$this->assertSame( $this->saved[ $version ], file_get_contents( $version ), 'WordPress\'s own file is the backup\'s again' );
		sleep( 3 );
		$this->assertFalse( $this->broken() );
	}

	public function test_without_wordpress_and_without_literal_database_settings_the_answer_says_nothing_of_the_site(): void {
		// wp-env's own wp-config.php reads every setting from the environment (getenv_docker): no signature can be
		// checked without the database, so nothing about the site's settings is said, signed or not.
		$version = ABSPATH . WPINC . '/version.php';
		$this->saved[ $version ] = (string) file_get_contents( $version );
		file_put_contents( $version, "<?php\nclass Exception {}\n" ); // a fatal error PHP can't catch: the endpoint answers as the request ends
		sleep( 3 );
		$loaded            = null;
		$r                 = $this->http( 'backups', $loaded );
		[ $status, $out ]  = $r->call( 'restore.get', array( 'restore' => 'rst_01JDXB2C4D6E8F0G2H4J6K8M0N' ) );
		$this->assertSame( array( 503, array( 'refused' => 'unavailable', 'why' => '', 'passes' => true ) ), array( $status, $out ) );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/refusal', $out )['ok'] );
		$this->assertSame( '', $loaded, 'nor how far WordPress loaded' );
	}

	public function test_without_wordpress_a_folder_setting_that_isnt_literal_is_refused_with_why_only_once_signed(): void {
		$backup = $this->backup();
		$this->literal_config();
		$file = ABSPATH . 'wp-config.php';
		file_put_contents( $file, (string) preg_replace( '/^\$table_prefix/m', "define( 'WP_CONTENT_DIR', __DIR__ . '/wp-content' );\n\$table_prefix", (string) file_get_contents( $file ), 1 ) );
		$version = ABSPATH . WPINC . '/version.php';
		$this->saved[ $version ] = (string) file_get_contents( $version );
		file_put_contents( $version, "<?php\n\$wp_version = ;\n" );
		sleep( 3 );
		$loaded = null;
		$r      = $this->http( 'backups', $loaded );
		[ $status, $out ] = $r->call( 'restore.get', array( 'restore' => 'rst_01JDXB2C4D6E8F0G2H4J6K8M0N' ) );
		$this->assertSame( array( 409, 'config_not_literal' ), array( $status, $out['refused'] ?? null ), wp_json_encode( $out ) );
		$this->assertStringContainsString( 'WP_CONTENT_DIR', $out['why'] );
		$this->assertSame( 'none', $loaded );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/refusal', $out )['ok'] );
		// Unsigned (or signed by another), it's refused as any request is, the settings never mentioned.
		$origin = self::origin();
		$no     = wp_remote_post( 'http://wordpress/wp-content/plugins/managedword/restore.php', array( 'headers' => array( 'Host' => substr( $origin, strpos( $origin, '//' ) + 2 ), 'X-MW-Key' => $this->callers['backups']['key'], 'X-MW-Signature' => base64_encode( str_repeat( 'x', 64 ) ) ), 'body' => '{"op":"restore.get"}' ) );
		$body   = json_decode( wp_remote_retrieve_body( $no ), true );
		$this->assertSame( 'bad_signature', $body['refused'] ?? null, wp_remote_retrieve_body( $no ) );
		$this->assertSame( '', (string) wp_remote_retrieve_header( $no, 'x-mw-wordpress' ) );
		unset( $backup );
	}

	public function test_a_restore_stopped_part_way_is_named_keeps_the_site_in_maintenance_refuses_other_changes_and_resumes(): void {
		global $wpdb;
		$backup = $this->backup();
		$before = $this->tables();
		$after  = $this->change_the_site();
		$r               = $this->here();
		[ $id, , $token ] = $r->prepare( $backup );

		// Before the database is swapped in, a failure changes nothing, and the restore can be applied again.
		$fail = static function (): void {
			throw new \RuntimeException( 'Stopped before the swap, for the test.' );
		};
		add_action( 'mw_restore_maintenance', $fail );
		[ , $got ] = $r->apply( $id );
		remove_action( 'mw_restore_maintenance', $fail );
		$this->assertSame( array( 'created', 'internal' ), array( $got['result']['state'], $got['result']['code'] ?? null ), wp_json_encode( $got ) );
		$this->assertStringStartsWith( 'Nothing was changed:', $got['result']['why'] );
		$this->assertFileDoesNotExist( Maintenance::path() );
		$this->assertDirectoryExists( $after['plugin'] );
		$this->assertSame( 'Changed after the backup', $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'" ) );

		// After the swap: stopped once WordPress's own folder is done.
		$stop = static function ( string $rst, string $role ): void {
			if ( 'wordpress' === $role ) {
				throw new \RuntimeException( 'Stopped after the swap, for the test.' );
			}
		};
		add_action( 'mw_restore_root', $stop, 10, 2 );
		[ , $got ] = $r->apply( $id );
		remove_action( 'mw_restore_root', $stop, 10 );
		$got = $got['result'];
		$this->assertSame( array( 'applying', 'files:wordpress', 'internal' ), array( $got['state'], $got['step'] ?? null, $got['code'] ?? null ), wp_json_encode( $got ) );
		$this->assertSame( $id, $got['blocked_by']['release'] ?? null );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/restore.get.response', $got )['ok'] );
		$this->assertSame( $id, Maintenance::current(), 'the site stays in maintenance' );
		clearstatcache();
		$this->assertGreaterThan( time() + 86400 * 365, filemtime( Maintenance::path() ), 'held on, however long it takes' );
		$this->assertSame( 503, $this->page( '/' )[0] );
		$this->assertDirectoryExists( $after['plugin'], 'the content root isn\'t done yet' );
		wp_cache_flush();
		$this->assertSame( $id, get_option( Restores::ACTIVE ) );

		// Nothing else changes the site meanwhile: each is refused as busy, the restore named.
		[ , $site ] = $this->call( 'care', 'site.get', array() );
		$this->assertSame( $id, $site['result']['blocked_by']['release'] ?? null, wp_json_encode( $site ) );
		foreach ( array(
			array( 'staging', 'reservation.create', array( 'release' => 'rel_01JDX8B3K7M2Q8R4T6V0W2X4YZ', 'counters' => array( 'posts' => 1 ) ) ),
			array( 'hosting', 'site.pause', array( 'until' => 600 ) ),
			array( 'backups', 'pull.create', array( 'level' => 'backup' ) ),
		) as [ $caller, $op, $args ] ) {
			[ $status, $no ] = $this->call( $caller, $op, $args );
			$this->assertSame( array( 409, 'busy', $id ), array( $status, $no['refused'] ?? null, $no['blocked_by']['release'] ?? null ), "{$op}: " . wp_json_encode( $no ) );
		}

		// A file the site held as the backup did (so it wasn't pushed) changes meanwhile: the restore stops for it, naming
		// its unit, which can still be pushed, and goes on.
		$silence                   = WP_CONTENT_DIR . '/plugins/index.php';
		$this->saved[ $silence ] = (string) file_get_contents( $silence );
		file_put_contents( $silence, "<?php // changed while the restore was stopped\n" );
		[ , $got ] = $r->apply( $id );
		$this->assertSame( array( 'applying', 'push_incomplete' ), array( $got['result']['state'], $got['result']['code'] ?? null ), wp_json_encode( $got ) );
		$f = null;
		foreach ( $backup['lists']['content'] as $i => $e ) {
			$f = 'plugins/index.php' === $e[0] ? $i : $f;
		}
		$this->assertStringContainsString( "unit 6.{$f}", $got['result']['why'] );
		$r->send( $id, $token, array( array( 6, $f, (string) file_get_contents( self::CAS . '/' . $backup['lists']['content'][ $f ][2] ) ) ) );

		// Sent again, it takes up from where it stopped: the database isn't loaded again.
		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'written during the stop' WHERE option_name = 'blogname'" );
		[ , $done ] = $r->apply( $id );
		$this->assertSame( array( 'restored', 'restored' ), array( $done['result']['state'], $done['result']['outcome'] ?? null ), wp_json_encode( $done ) );
		$this->assertSame( 'written during the stop', $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'" ), 'the database is loaded once' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'blogname'", 'Test Blog' ) );
		$this->assert_files( $backup );
		$this->assertDirectoryDoesNotExist( $after['plugin'] );
		$this->assertFileDoesNotExist( Maintenance::path() );
		wp_cache_flush();
		$this->assertNull( get_option( Restores::ACTIVE, null ) );
		[ , $site ] = $this->call( 'care', 'site.get', array() );
		$this->assertArrayNotHasKey( 'blocked_by', $site['result'] );
		unset( $before );
	}

	public function test_a_restore_is_refused_as_busy_while_the_site_is_leased_paused_or_a_release_stopped_part_way(): void {
		$backup = $this->backup();
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		$lease  = Lease::wordpress();
		$lease->take( 'rel_01JDX8B3K7M2Q8R4T6V0W2X4YZ:x', 'release.apply', 60, time() );
		[ $status, $no ] = $r->apply( $id );
		$this->assertSame( array( 409, 'busy' ), array( $status, $no['refused'] ?? null ), wp_json_encode( $no ) );
		$this->assertTrue( $no['passes'] );
		$lease->release( 'rel_01JDX8B3K7M2Q8R4T6V0W2X4YZ:x' );

		update_option( 'mw_pause', wp_json_encode( array( 'until' => time() + 600, 'since' => time(), 'reason' => 'move' ) ) );
		[ $status, $no ] = $r->apply( $id );
		$this->assertSame( array( 409, 'busy' ), array( $status, $no['refused'] ?? null ) );
		$this->assertArrayHasKey( 'paused', $no );
		delete_option( 'mw_pause' );

		$rel = 'upd_01JDX8B3K7M2Q8R4T6V0W2X4YZ';
		Releases::with( static fn( $db, $store ) => $store->add( array( 'release_id' => $rel, 'owner_key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', 'state' => 'held', 'kind' => 'update', 'manifest_hash' => str_repeat( 'a', 64 ), 'units' => '[]', 'created' => gmdate( 'Y-m-d H:i:s' ), 'why' => 'Held for the test.' ) ) );
		update_option( Releases::ACTIVE, $rel );
		[ $status, $no ] = $r->apply( $id );
		$this->assertSame( array( 409, 'busy', $rel ), array( $status, $no['refused'] ?? null, $no['blocked_by']['release'] ?? null ), wp_json_encode( $no ) );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/refusal', $no )['ok'] );
		delete_option( Releases::ACTIVE );

		$this->assertSame( 'created', $r->get( $id )['state'], 'nothing changed' );
		$this->assertNull( Lease::wordpress()->held( time() ) );
	}

	public function test_only_backups_and_hostings_keys_can_restore_on_either_endpoint_and_a_push_needs_the_restores_own_token(): void {
		$id   = 'rst_01JDXB2C4D6E8F0G2H4J6K8M0N';
		$args = array( 'restore' => $id, 'summary' => array( 'size' => 10, 'sha256' => str_repeat( 'a', 64 ) ) );
		// Hosting's key is refused them on a site linked for care, or holding other callers' keys.
		$moved = array( 'restore' => 'rst_01JDXB2C4D6E8F0G2H4J6K8M0P', 'summary' => $args['summary'] );
		[ , $no ] = $this->call( 'hosting', 'restore.create', $moved );
		$this->assertSame( 'not_allowed', $no['refused'] ?? null, 'not on a care site' );
		// Backups' restore is Backups' alone: hosting's key, even where it may restore, can't read it.
		$theirs = array( 'restore' => 'rst_01JDXB2C4D6E8F0G2H4J6K8M0Q', 'summary' => $args['summary'] );
		[ $status ] = $this->call( 'backups', 'restore.create', $theirs );
		$this->assertSame( 200, $status );
		$this->as_move_install();
		[ , $no ] = $this->call( 'hosting', 'restore.get', array( 'restore' => $theirs['restore'] ) );
		$this->assertSame( 'unknown_restore', $no['refused'] ?? null, 'a restore is its caller\'s' );
		// On a move's new install, on either endpoint.
		[ $status, $made ] = $this->call( 'hosting', 'restore.create', $moved );
		$this->assertSame( 200, $status, wp_json_encode( $made ) );
		[ $status, $made ] = $this->http( 'hosting' )->call( 'restore.get', array( 'restore' => $moved['restore'] ) );
		$this->assertSame( 200, $status, wp_json_encode( $made ) );
		$this->link_restore();
		foreach ( array( 'care', 'staging' ) as $caller ) {
			[ $status, $no ] = $this->call( $caller, 'restore.create', $args );
			$this->assertSame( array( 403, 'not_allowed' ), array( $status, $no['refused'] ?? null ), $caller );
			$r = $this->http( $caller );
			[ $status, $no ] = $r->call( 'restore.create', $args );
			$this->assertSame( array( 403, 'not_allowed' ), array( $status, $no['refused'] ?? null ), "{$caller} at restore.php" );
		}
		global $wpdb;
		$this->assertSame( array(), array_intersect( array( 'restore.create', 'restore.get', 'restore.apply' ), json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT ops FROM {$wpdb->prefix}mw_keys WHERE key_id = %s", $this->callers['staging']['key'] ) ), true ) ), 'a key is never stored with operations its caller can\'t have' );
		[ $status, $made ] = $this->http()->call( 'restore.create', $args );
		$this->assertSame( 200, $status, wp_json_encode( $made ) );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/restore.create.response', $made['result'] )['ok'] );
		$this->assertStringEndsWith( '/wp-content/plugins/managedword/restore.php', $made['result']['endpoint'] );
		foreach ( array( str_repeat( 'b', 64 ), 'nope' ) as $token ) {
			$out = '';
			try {
				$this->http()->send( $id, $token, array( array( 0, null, 'x' ) ) );
			} catch ( \RuntimeException $e ) {
				$out = $e->getMessage();
			}
			$this->assertStringContainsString( '"bad_token"', $out );
		}
		// Unsigned, or not POST: refused before WordPress loads.
		$origin = self::origin();
		$host   = array( 'Host' => substr( $origin, strpos( $origin, '//' ) + 2 ) );
		$get    = wp_remote_get( 'http://wordpress/wp-content/plugins/managedword/restore.php', array( 'headers' => $host ) );
		$this->assertSame( 400, wp_remote_retrieve_response_code( $get ) );
		$none   = wp_remote_post( 'http://wordpress/wp-content/plugins/managedword/restore.php', array( 'headers' => $host, 'body' => '{}' ) );
		$this->assertSame( array( 403, 'unknown_key' ), array( wp_remote_retrieve_response_code( $none ), json_decode( wp_remote_retrieve_body( $none ), true )['refused'] ?? null ) );
	}

	/** Whether the home page fails: an error status, or PHP's fatal error shown (wp-env displays errors, with 200). */
	private function broken(): bool {
		[ $code, $body ] = $this->page( '/' );
		return 200 !== $code || \ManagedWord\Plugin\Update\Loopback::fatal( $body );
	}

	public function test_where_a_host_refuses_restore_php_a_restores_push_goes_through_the_streams_fallback_route(): void {
		$was = get_option( 'active_plugins' );
		update_option( 'active_plugins', array( 'managedword/managedword.php' ) ); // the web server's site runs the plugin
		try {
			$origin = self::origin();
			$r      = new Restorer(
				fn( string $op, array $args ): array => $this->call( 'backups', $op, $args ),
				function ( string $body, string $token ) use ( $origin ): array {
					$got = wp_remote_post( 'http://wordpress/?rest_route=/managedword/v1/stream', array( 'headers' => array( 'Host' => substr( $origin, strpos( $origin, '//' ) + 2 ), 'X-MW-Token' => $token ), 'body' => $body, 'timeout' => 120 ) );
					$this->assertNotWPError( $got );
					return array( (int) wp_remote_retrieve_response_code( $got ), (string) wp_remote_retrieve_body( $got ) );
				}
			);
			[ $id, $got ] = $r->prepare( $this->backup() );
			$this->assertSame( array( 'created', true ), array( $got['state'], $got['manifest']['checked'] ), wp_json_encode( $got ) );
			$this->assertTrue( $got['push']['units'][1]['complete'], 'the database dump came through the fallback route' );
		} finally {
			update_option( 'active_plugins', $was );
		}
	}

	/* ------------------------------------------------------------------------------------------ .user.ini */

	/** The site's WordPress folder as the restore works it out, with no trailing slash. */
	private static function wp(): string {
		return rtrim( (string) realpath( ABSPATH ), '/' );
	}

	/** Wordfence's block, as it names the old server's folder. */
	private static function waf_block( string $named = '/home/olduser/example.org/public/wordfence-waf.php' ): string {
		return "; Wordfence WAF\nauto_prepend_file = '{$named}'\n; END Wordfence WAF\n";
	}

	/** The site holds a .user.ini (and the file it names) as the old server's files, then a backup is made of it. */
	private function backup_with_ini( string $ini, bool $waf = true ): array {
		$this->made[] = ABSPATH . '.user.ini';
		$this->made[] = ABSPATH . 'wordfence-waf.php';
		file_put_contents( ABSPATH . '.user.ini', $ini );
		chmod( ABSPATH . '.user.ini', 0640 );
		if ( $waf ) {
			file_put_contents( ABSPATH . 'wordfence-waf.php', "<?php // waf\n" );
		}
		return $this->backup();
	}

	/** The record's checks, as it keeps them (where what a restore changed in a .user.ini is recorded). */
	private function recorded( string $id ): array {
		$env = Env::wordpress();
		try {
			return (array) json_decode( (string) ( $env->store()->release( $id )['checks'] ?? '' ), true );
		} finally {
			$env->close();
		}
	}

	private function assert_restored( array $done ): void {
		$this->assertSame( array( 'restored', 'restored' ), array( $done['result']['state'], $done['result']['outcome'] ?? null ), wp_json_encode( $done ) );
		$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'roles/live/restore.apply.response', $done['result'] )['ok'], 'an answer an older reader takes' );
	}

	public function test_a_moved_sites_user_ini_naming_the_old_servers_wordfence_file_is_put_in_place_pointing_at_this_servers(): void {
		$backup = $this->backup_with_ini( self::waf_block() . "open_basedir = /home/olduser/example.org:/tmp\nmemory_limit = 256M\n" );
		unlink( ABSPATH . '.user.ini' ); // the new install holds none
		$r        = $this->here();
		[ $id ]   = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assert_restored( $done );

		$want = self::waf_block( self::wp() . '/wordfence-waf.php' ) . "; Managed Word: the next line named a folder on this site's previous server, so it is left out here.\n; open_basedir = /home/olduser/example.org:/tmp\nmemory_limit = 256M\n";
		$this->assertSame( $want, file_get_contents( ABSPATH . '.user.ini' ) );
		$this->assertSame( '0640', sprintf( '%04o', fileperms( ABSPATH . '.user.ini' ) & 0777 ), 'permissions as listed' );
		$this->assertSame( array(), glob( ABSPATH . '.mw-restore-*' ) ?: array(), 'no working file left behind' );
		// What was changed is recorded with no absolute path, and kept out of the answer.
		$this->assertArrayNotHasKey( 'host_settings', $done['result'] );
		$this->assertSame(
			array( array( 'root' => 'wordpress', 'path' => '.user.ini', 'setting' => 'auto_prepend_file', 'action' => 'moved' ), array( 'root' => 'wordpress', 'path' => '.user.ini', 'setting' => 'open_basedir', 'action' => 'left_out' ) ),
			$this->recorded( $id )['host_settings'] ?? null
		);
	}

	public function test_a_restore_on_the_same_server_gives_the_user_ini_exactly_the_backups(): void {
		$ini    = self::waf_block( self::wp() . '/wordfence-waf.php' ) . "open_basedir = " . self::wp() . ":/tmp\r\nmemory_limit = 256M";
		$backup = $this->backup_with_ini( $ini );
		file_put_contents( ABSPATH . '.user.ini', "; changed since\n" );
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assert_restored( $done );
		$this->assertSame( $ini, file_get_contents( ABSPATH . '.user.ini' ) );
		$this->assertSame( '0640', sprintf( '%04o', fileperms( ABSPATH . '.user.ini' ) & 0777 ) );
		$this->assertArrayNotHasKey( 'host_settings', $this->recorded( $id ) );
		$base = PrivateDir::path( false );
		$this->assertFileDoesNotExist( $base . '/' . \ManagedWord\Plugin\Restore\HostFiles::KEEP, 'nothing was adapted, so nothing is kept' );
	}

	public function test_a_user_ini_is_never_in_place_before_what_it_names_also_when_the_restore_stops_and_resumes_between(): void {
		$backup = $this->backup_with_ini( self::waf_block() );
		$there  = "; on the new install already\n";
		file_put_contents( ABSPATH . '.user.ini', $there );
		$last   = array_key_last( $backup['lists'] );
		$seen   = array();
		$watch  = function ( string $rst, string $role ) use ( &$seen, $last ): void {
			$seen[ $role ] = array( file_get_contents( ABSPATH . '.user.ini' ), file_exists( ABSPATH . 'wordfence-waf.php' ) );
			if ( $role === $last ) {
				throw new \RuntimeException( 'Stopped after the last root, for the test.' );
			}
		};
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		add_action( 'mw_restore_root', $watch, 10, 2 );
		[ , $got ] = $r->apply( $id );
		remove_action( 'mw_restore_root', $watch, 10 );
		$this->assertSame( 'applying', $got['result']['state'], wp_json_encode( $got ) );
		foreach ( $seen as $role => [ $ini, $target ] ) {
			$this->assertSame( $there, $ini, "the site's own .user.ini is left as it is once {$role} is made" );
		}
		$this->assertTrue( $seen['wordpress'][1], 'the file it names is in place by then' );
		[ , $done ] = $r->apply( $id );
		$this->assert_restored( $done );
		$this->assertSame( self::waf_block( self::wp() . '/wordfence-waf.php' ), file_get_contents( ABSPATH . '.user.ini' ) );
	}

	public function test_a_restore_stopped_after_the_user_ini_was_adapted_still_reports_what_it_changed(): void {
		$backup = $this->backup_with_ini( self::waf_block() );
		unlink( ABSPATH . '.user.ini' );
		$stop   = static function (): void {
			throw new \RuntimeException( 'Stopped at the checks, for the test.' );
		};
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		add_action( 'mw_restore_checking', $stop );
		[ , $got ] = $r->apply( $id );
		remove_action( 'mw_restore_checking', $stop );
		$this->assertSame( 'applying', $got['result']['state'], wp_json_encode( $got ) );
		[ , $done ] = $r->apply( $id );
		$this->assert_restored( $done );
		$this->assertSame( self::waf_block( self::wp() . '/wordfence-waf.php' ), file_get_contents( ABSPATH . '.user.ini' ) );
		$this->assertSame( array( array( 'root' => 'wordpress', 'path' => '.user.ini', 'setting' => 'auto_prepend_file', 'action' => 'moved' ) ), $this->recorded( $id )['host_settings'] ?? null );
	}

	public function test_a_second_restore_over_an_adapted_user_ini_works_when_its_unit_is_not_pushed_again(): void {
		$backup = $this->backup_with_ini( self::waf_block() );
		unlink( ABSPATH . '.user.ini' );
		$r      = $this->here();
		[ $first ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $first );
		$this->assert_restored( $done );
		$adapted = (string) file_get_contents( ABSPATH . '.user.ini' );
		$this->assertNotSame( self::waf_block(), $adapted );

		// The move's final copy: the source's file is unchanged since the first, so the pusher doesn't send it.
		[ $second, $got ] = $r->prepare( $backup, null, false, array( 'wordpress:.user.ini' ) );
		$this->assertFalse( $got['push']['complete'] ?? true );
		[ , $done ] = $r->apply( $second );
		$this->assert_restored( $done );
		$this->assertSame( $adapted, file_get_contents( ABSPATH . '.user.ini' ) );

		// Without the backup's own bytes kept, it is refused (nothing changed) until the unit is pushed.
		$this->clean_kept();
		file_put_contents( ABSPATH . '.user.ini', "; changed since\n" );
		[ $third ] = $r->prepare( $backup, null, false, array( 'wordpress:.user.ini' ) );
		[ , $refused ] = $r->apply( $third );
		$this->assertSame( 'push_incomplete', $refused['refused'] ?? $refused['result']['code'] ?? null, wp_json_encode( $refused ) );
	}

	public function test_a_prepend_whose_file_is_not_in_the_site_is_commented_out_and_reported_as_left_out(): void {
		$backup = $this->backup_with_ini( self::waf_block( '/home/olduser/example.org/public/not-in-this-site.php' ), false );
		unlink( ABSPATH . '.user.ini' );
		$r      = $this->here();
		[ $id ] = $r->prepare( $backup );
		[ , $done ] = $r->apply( $id );
		$this->assert_restored( $done );
		$this->assertSame( "; Wordfence WAF\n; Managed Word: the next line named a folder on this site's previous server, so it is left out here.\n; auto_prepend_file = '/home/olduser/example.org/public/not-in-this-site.php'\n; END Wordfence WAF\n", file_get_contents( ABSPATH . '.user.ini' ) );
		$this->assertSame( array( array( 'root' => 'wordpress', 'path' => '.user.ini', 'setting' => 'auto_prepend_file', 'action' => 'left_out' ) ), $this->recorded( $id )['host_settings'] ?? null );
	}

	private function clean_kept(): void {
		$base = PrivateDir::path( false );
		'' === $base || \ManagedWord\Plugin\Pull\PrivateDir::remove_tree( $base . '/' . \ManagedWord\Plugin\Restore\HostFiles::KEEP );
	}

	/** A page from the web server, as a visitor asks for it. @return array{0: int, 1: string} */
	private function page( string $path ): array {
		$origin = self::origin();
		$r      = wp_remote_get( 'http://wordpress' . $path, array( 'headers' => array( 'Host' => substr( $origin, strpos( $origin, '//' ) + 2 ) ), 'redirection' => 0, 'timeout' => 60 ) );
		$this->assertNotWPError( $r );
		return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
	}

	/** wp-config.php with its database settings and table prefix as literals (wp-env's reads them from the environment). */
	private function literal_config(): void {
		global $wpdb;
		$file = ABSPATH . 'wp-config.php';
		$was  = (string) file_get_contents( $file );
		$this->saved[ $file ] = $was;
		$now = $was;
		foreach ( array( 'DB_NAME' => DB_NAME, 'DB_USER' => DB_USER, 'DB_PASSWORD' => DB_PASSWORD, 'DB_HOST' => DB_HOST ) as $name => $value ) {
			$now = (string) preg_replace( "/define\\(\\s*'{$name}',.*\\);/", "define( '{$name}', " . var_export( $value, true ) . ' );', $now, 1 );
		}
		$now = (string) preg_replace( '/^\$table_prefix\s*=.*;$/m', '$table_prefix = ' . var_export( $wpdb->prefix, true ) . ';', $now, 1 );
		file_put_contents( $file, $now );
		$this->assertStringContainsString( "define( 'DB_NAME', " . var_export( DB_NAME, true ), (string) file_get_contents( $file ) );
	}
}
