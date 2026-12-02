<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\History\Entry;
use ManagedWord\Plugin\History\History;
use ManagedWord\Plugin\History\Hooks;
use ManagedWord\Plugin\History\Journal;
use ManagedWord\Plugin\History\Screen;
use ManagedWord\Plugin\Ids;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Stream\Push;

/**
 * The site's history against a real WordPress: who and which code made each change, coalescing, what's left out, the
 * plugins' own tables, code, releases through the signed route, history.list, drift.get, retention and the admin
 * screen. What a test commits (a release, WP-CLI, a table made) is removed by hand afterwards, the history with it.
 */
final class HistoryTest extends \WP_UnitTestCase {

	use Signing;

	const PERSON = 'person_01JDX4A9R2T6Y8B3N5C7D1E0FG';
	const RUN    = 'run_01JDX9C4M4N6P8Q0R2S4T6V8WX';
	const PLUGIN = 'mw-test-tables';

	/** @var int[] posts the test committed */
	private array $committed = array();

	public function set_up(): void {
		$this->wipe();
		parent::set_up();
		Journal::reset();
	}

	public function tear_down(): void {
		global $wpdb;
		Journal::forget();
		remove_all_filters( 'wp_doing_cron' );
		remove_all_filters( 'mw_history_export_exits' );
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
		$c = $this->db();
		foreach ( $this->committed as $id ) {
			$c->query( "DELETE FROM {$wpdb->prefix}postmeta WHERE post_id = {$id}" );
			$c->query( "DELETE FROM {$wpdb->prefix}posts WHERE ID = {$id}" );
		}
		$c->query( "DROP TABLE IF EXISTS {$wpdb->prefix}acme_hist" );
		foreach ( array( 'mw_release_list', 'mw_releases', 'mw_reservations', 'mw_release_items', 'mw_release_units', 'mw_keys' ) as $t ) {
			$c->query( "DELETE FROM {$wpdb->prefix}{$t}" );
		}
		$c->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}options WHERE option_name IN (%s, %s, %s, %s) OR option_name LIKE %s OR option_name LIKE %s", Releases::ACTIVE, Lease::OPTION, 'mw_link', 'mw_link_code', 'mw\\_nonce\\_%', 'mw\\_test\\_%' ) );
		$c->query( "DELETE u, m FROM {$wpdb->users} u LEFT JOIN {$wpdb->usermeta} m ON m.user_id = u.ID WHERE u.user_login = 'eddie'" );
		// A test that set the schema version back may have had it committed by the DDL it ran: this code's again.
		$c->query( "UPDATE {$wpdb->options} SET option_value = '" . \ManagedWord\Plugin\Schema::VERSION . "' WHERE option_name = '" . \ManagedWord\Plugin\Schema::OPTION . "'" );
		$c->close();
		$this->wipe();
		exec( 'rm -rf ' . escapeshellarg( WP_CONTENT_DIR . '/plugins/' . self::PLUGIN ) );
		$base = PrivateDir::path( false );
		foreach ( '' === $base ? array() : ( glob( "{$base}/release-*" ) ?: array() ) as $d ) {
			PrivateDir::remove_tree( $d );
		}
		wp_cache_flush();
	}

	private function db(): \mysqli {
		$c = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		Export::prepare( $c );
		return $c;
	}

	/** The history emptied, committed (outside the test's transaction). */
	private function wipe(): void {
		$c = $this->db();
		$c->query( 'DELETE FROM ' . $GLOBALS['wpdb']->prefix . 'mw_journal' );
		$c->close();
	}

	/** Every entry, oldest first, as history.list gives them. */
	private function entries( array $filters = array() ): array {
		Journal::flush(); // what this request wrote, written as its end would (on WordPress's own connection: the test's)
		$GLOBALS['wpdb']->query( 'COMMIT' ); // the history is read on its own connection
		[ $rows ] = History::rows( $filters, false, 0, 500 );
		return array_map( array( History::class, 'entry' ), $rows );
	}

	/** The entries of one thing, in the order they began (one request's are written in no particular id order). */
	private function of( string $entity ): array {
		$all = array_values( array_filter( $this->entries(), static fn( $e ) => $e['entity'] === $entity ) );
		usort( $all, static fn( $a, $b ) => $a['first_at'] <=> $b['first_at'] );
		return $all;
	}

	private function editor(): \WP_User {
		$id = self::factory()->user->create( array( 'role' => 'editor', 'user_login' => 'eddie', 'user_email' => 'eddie@example.org', 'display_name' => 'Eddie Editor' ) );
		return get_userdata( $id );
	}

	/* ------------------------------------------------------------------------------------------ who and which code */

	public function test_a_signed_in_editors_post_save_is_theirs_with_the_columns_it_changed_and_wordpress_as_its_code(): void {
		$editor = $this->editor();
		$post   = self::factory()->post->create( array( 'post_title' => 'Our hours' ) );
		wp_set_current_user( $editor->ID );
		wp_update_post( array( 'ID' => $post, 'post_title' => 'Our winter hours' ) );
		$mine = array_values( array_filter( $this->of( "post:{$post}" ), static fn( $e ) => 'person' === $e['actor_type'] ) );
		$this->assertCount( 1, $mine, wp_json_encode( $this->of( "post:{$post}" ) ) );
		$e = $mine[0];
		$this->assertSame( array( 'update', "user:{$editor->ID}", 'eddie', 'wordpress' ), array( $e['action'], $e['actor'], $e['login'], $e['source'] ) );
		$this->assertContains( 'post_title', $e['parts'] );
		$this->assertNotContains( 'post_content', $e['parts'], 'only what changed' );
		$this->assertStringNotContainsString( 'eddie@example.org', (string) wp_json_encode( $this->entries() ), 'never an email' );
		$this->assertMatchesRegularExpression( '/^hist_[0-7][0-9A-HJKMNP-TV-Z]{25}$/', $e['id'] );
		$this->assertTrue( Contracts::get()->check( 'roles/live/history.list.response', array( 'entries' => $this->entries() ) )['ok'] );
	}

	public function test_a_save_is_one_entry_without_wordpress_bookkeeping(): void {
		$editor = $this->editor();
		wp_set_current_user( $editor->ID );
		$draft = wp_insert_post( array( 'post_title' => 'Auto Draft', 'post_status' => 'auto-draft' ) ); // the editor opened
		update_post_meta( $draft, '_edit_lock', time() . ':' . $editor->ID );
		Journal::flush();
		$this->assertSame( array(), $this->entries( array( 'actor_type' => 'person' ) ), 'an auto-draft and its edit lock are bookkeeping' );
		wp_update_post( array( 'ID' => $draft, 'post_title' => 'Our hours', 'post_name' => 'our-hours', 'post_status' => 'publish', 'post_content' => 'Open nine to five.' ) );
		update_post_meta( $draft, '_edit_last', $editor->ID );
		$saved = $this->entries( array( 'actor_type' => 'person', 'kind' => 'post' ) ); // (a fresh site's first post also turns its fresh_site option off: a real change)
		$this->assertSame( array( "post:{$draft}" ), array_column( $saved, 'entity' ), 'one entry: no revision, no bookkeeping: ' . wp_json_encode( $saved ) );
		$this->assertSame( 'insert', $saved[0]['action'], 'an auto-draft first saved is the post made' );
		Journal::reset();
		wp_update_post( array( 'ID' => $draft, 'post_name' => 'our-winter-hours', 'post_content' => 'Open ten to four.' ) ); // a revision, and _wp_old_slug
		wp_trash_post( $draft ); // _wp_trash_meta_status, _wp_trash_meta_time
		$all   = $this->entries( array( 'actor_type' => 'person', 'kind' => 'post' ) );
		$parts = array_merge( ...array_column( $all, 'parts' ) );
		$this->assertSame( array( "post:{$draft}" ), array_values( array_unique( array_column( $all, 'entity' ) ) ), wp_json_encode( $all ) );
		$this->assertContains( 'post_name', $parts );
		$this->assertContains( 'post_status', $parts );
		$this->assertEmpty( preg_grep( '/^meta:_(edit_lock|edit_last|wp_old_slug|wp_old_date|wp_trash_meta_.*|wp_desired_post_slug|encloseme|pingme)$/', $parts ), wp_json_encode( $parts ) );
	}

	public function test_a_status_changed_without_the_usual_hooks_is_recorded(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ) );
		Journal::flush();
		add_filter( 'wp_doing_cron', '__return_true' ); // as WordPress's cron publishes a scheduled post
		wp_publish_post( $post );
		remove_all_filters( 'wp_doing_cron' );
		$cron = array_values( array_filter( $this->of( "post:{$post}" ), static fn( $e ) => 'cron' === $e['actor_type'] ) );
		$this->assertCount( 1, $cron, wp_json_encode( $this->of( "post:{$post}" ) ) );
		$this->assertSame( array( 'update', array( 'post_status' ), 1 ), array( $cron[0]['action'], $cron[0]['parts'], $cron[0]['count'] ) );
		$editor = $this->editor();
		wp_set_current_user( $editor->ID );
		wp_update_post( array( 'ID' => $post, 'post_status' => 'draft' ) );
		$mine = array_values( array_filter( $this->of( "post:{$post}" ), static fn( $e ) => 'person' === $e['actor_type'] ) );
		$this->assertSame( 1, $mine[0]['count'], 'a status changed in a save is that save, counted once' );
		$this->assertContains( 'post_status', $mine[0]['parts'] );
	}

	public function test_a_write_while_wordpress_works_out_who_is_signed_in_never_asks_it_again(): void {
		$user  = self::factory()->user->create( array( 'role' => 'editor', 'user_login' => 'sam' ) );
		$calls = 0;
		add_filter( 'determine_current_user', static function ( $id ) use ( &$calls, $user ) {
			++$calls;
			if ( $calls <= 3 ) {
				update_option( 'mw_test_during_sign_in', $calls ); // a plugin writing as it signs someone in
			}
			return $user;
		}, 99 ); // after WordPress's own cookie checks, which would find no one here
		$GLOBALS['current_user'] = null; // a request whose user isn't settled yet
		$this->assertSame( $user, wp_get_current_user()->ID );
		$this->assertSame( 1, $calls, 'the history never asked WordPress who is signed in while it was working that out' );
		$e = $this->of( 'option:mw_test_during_sign_in' );
		$this->assertSame( array( 'person', "user:{$user}", 'sam' ), array( $e[0]['actor_type'] ?? null, $e[0]['actor'] ?? null, $e[0]['login'] ?? null ), 'decided when written: the user WordPress settled on' );
	}

	public function test_a_login_that_is_an_email_address_is_never_kept(): void {
		$user = self::factory()->user->create( array( 'role' => 'editor', 'user_login' => 'ann@example.org', 'user_email' => 'ann@example.org' ) );
		wp_set_current_user( $user );
		update_option( 'mw_test_by_ann', 1 );
		$e = $this->of( 'option:mw_test_by_ann' )[0];
		$this->assertSame( array( 'person', "user:{$user}" ), array( $e['actor_type'], $e['actor'] ) );
		$this->assertArrayNotHasKey( 'login', $e, 'an email address is personal data the history never keeps' );
		$this->assertStringNotContainsString( 'ann@example.org', (string) wp_json_encode( $this->entries() ) );
	}

	public function test_an_order_of_many_meta_writes_is_one_entry(): void {
		$post = self::factory()->post->create();
		wp_set_current_user( $this->editor()->ID );
		for ( $i = 1; $i <= 500; $i++ ) {
			update_post_meta( $post, "field_{$i}", $i );
		}
		wp_update_post( array( 'ID' => $post, 'post_excerpt' => 'Sold' ) );
		$mine = array_values( array_filter( $this->of( "post:{$post}" ), static fn( $e ) => 'person' === $e['actor_type'] ) );
		$this->assertCount( 1, $mine );
		$this->assertSame( 501, $mine[0]['count'] );
		$this->assertCount( Entry::MAX_PARTS, $mine[0]['parts'] );
		$this->assertSame( 'meta:field_1', $mine[0]['parts'][0] );
		$this->assertGreaterThanOrEqual( 500 + 1 - Entry::MAX_PARTS, $mine[0]['parts_more'], 'the other fields and the post columns past fifty are counted' );
	}

	public function test_a_later_request_joins_the_entry_within_ten_minutes_and_begins_a_new_one_after(): void {
		global $wpdb;
		wp_set_current_user( $this->editor()->ID );
		update_option( 'mw_test_joined', 'a' );
		Journal::flush();
		Journal::reset(); // a new request
		update_option( 'mw_test_joined', 'b' );
		Journal::flush();
		$this->assertCount( 1, $this->of( 'option:mw_test_joined' ) );
		$this->assertSame( 2, $this->of( 'option:mw_test_joined' )[0]['count'] );
		$c = $this->db(); // as the entry would be had it begun ten minutes ago
		$c->query( 'UPDATE ' . Journal::table() . " SET first_at = '" . Entry::now( microtime( true ) - Entry::WINDOW - 1 ) . "' WHERE entity = 'option:mw_test_joined'" );
		$c->close();
		update_option( 'mw_test_joined', 'c' );
		$this->assertCount( 2, $this->of( 'option:mw_test_joined' ), 'past ten minutes from its first write: a new entry' );
	}

	public function test_two_requests_joining_one_entry_at_once_keep_both_their_parts(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' ); // as a request runs: each statement its own, reading what's there now
		$post              = self::factory()->post->create();
		$this->committed[] = $post;
		wp_set_current_user( $this->editor()->ID );
		update_post_meta( $post, 'colour', 'blue' );
		Journal::flush();
		Journal::reset(); // this process plays a second request
		update_post_meta( $post, 'size', 'large' );
		$t    = Journal::table();
		$done = false;
		// Between this request reading the entry and writing it, a third request joins it with a part of its own.
		add_action( 'mw_history_joining', function ( $id ) use ( $t, &$done ) {
			if ( ! $done ) {
				$done = true;
				$c    = $this->db();
				$c->query( "UPDATE `{$t}` SET count = count + 1, parts = JSON_ARRAY_APPEND(parts, '$', 'meta:weight') WHERE id = " . (int) $id );
				$c->close();
			}
		} );
		Journal::flush();
		$this->assertTrue( $done );
		$mine = array_values( array_filter( $this->of( "post:{$post}" ), static fn( $e ) => 'person' === $e['actor_type'] ) );
		$this->assertCount( 1, $mine );
		$this->assertSame( array( 'meta:colour', 'meta:weight', 'meta:size' ), $mine[0]['parts'], 'no request lost a part' );
		$this->assertSame( 3, $mine[0]['count'] );
	}

	public function test_the_history_is_written_on_its_own_connection_and_only_when_asked(): void {
		global $wpdb;
		for ( $i = 1; $i <= 150; $i++ ) {
			update_option( "mw_test_held_{$i}", 1 );
		}
		$this->assertSame( 0, (int) $this->db()->query( 'SELECT COUNT(*) FROM `' . Journal::table() . "` WHERE entity LIKE 'option:mw\\_test\\_held\\_%'" )->fetch_row()[0], 'nothing written in the middle of the request' );
		$before = $wpdb->num_queries;
		Journal::flush();
		$this->assertSame( $before, $wpdb->num_queries, "not one query on the site's connection" );
		$this->assertCount( 150, array_filter( $this->entries(), static fn( $e ) => str_starts_with( $e['entity'], 'option:mw_test_held_' ) ) );
	}

	public function test_the_history_writes_through_wordpress_own_connection_without_opening_another(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' ); // as a request ends: nothing of the site's open on its connection
		update_option( 'mw_test_through', 1 );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 37' );
		$connections = static fn(): int => (int) $wpdb->dbh->query( "SHOW GLOBAL STATUS LIKE 'Connections'" )->fetch_row()[1];
		$before      = $connections();
		Journal::flush();
		$this->assertSame( $before, $connections(), 'no connection opened to write it' );
		$this->assertSame( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Journal::table() . " WHERE entity = 'option:mw_test_through'" ), 'written on it' );
		$this->assertSame( '37', (string) $wpdb->get_var( 'SELECT @@innodb_lock_wait_timeout' ), 'its session left as it was' );
	}

	public function test_a_site_connection_inside_a_transaction_is_never_written_on(): void {
		global $wpdb; // the test's own transaction is open, as a plugin's could be at the end of a request
		update_option( 'mw_test_in_trx', 1 );
		$connections = static fn(): int => (int) $wpdb->dbh->query( "SHOW GLOBAL STATUS LIKE 'Connections'" )->fetch_row()[1];
		$before      = $connections();
		Journal::flush();
		$this->assertSame( $before + 1, $connections(), 'the history\'s own connection, not one with a transaction open on it' );
		$wpdb->query( 'ROLLBACK' ); // the site's transaction undone: the history's entry stays
		$c = $this->db();
		$this->assertSame( '1', (string) $c->query( 'SELECT COUNT(*) FROM ' . Journal::table() . " WHERE entity = 'option:mw_test_in_trx'" )->fetch_row()[0] );
		$c->close();
	}

	public function test_on_a_utf8_install_a_name_it_cannot_store_is_recorded_replaced_and_nothing_fails(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$t = Journal::table();
		$c = $this->db();
		$c->query( "ALTER TABLE `{$t}` CONVERT TO CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci" ); // an older install: utf8, three bytes at most
		$was = array( $wpdb->charset, $wpdb->collate );
		$wpdb->set_charset( $wpdb->dbh, 'utf8', 'utf8_general_ci' );
		$wpdb->charset = 'utf8';
		$wpdb->collate = 'utf8_general_ci';
		try {
			Journal::reset();
			update_option( 'mw_test_café', 1 );
			update_option( 'mw_test_cake_🎂', 1 );
			update_option( 'mw_test_plain', 1 );
			$names = array_column( $this->entries(), 'entity' );
		} finally {
			$wpdb->query( 'COMMIT' );
			$wpdb->set_charset( $wpdb->dbh, $was[0], $was[1] );
			[ $wpdb->charset, $wpdb->collate ] = $was;
			$c->query( "ALTER TABLE `{$t}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci" );
			$c->close();
			Journal::reset();
		}
		$this->assertContains( 'option:mw_test_café', $names, 'a name utf8 holds is kept' );
		$this->assertContains( 'option:mw_test_plain', $names, 'the rest of the batch is written' );
		$this->assertCount( 1, preg_grep( '/^option:mw_test_cake_\?~[0-9a-f]{8}$/', $names ), wp_json_encode( $names ) );
	}

	public function test_no_open_transaction_on_wordpress_connection_takes_the_historys_writes(): void {
		global $wpdb;
		$cases = array(
			'$wpdb START TRANSACTION' => array( static fn() => $wpdb->query( 'START TRANSACTION' ), static fn() => $wpdb->query( 'ROLLBACK' ) ),
			'mysqli_begin_transaction' => array( static fn() => mysqli_begin_transaction( $wpdb->dbh ), static fn() => mysqli_rollback( $wpdb->dbh ) ),
			'a savepoint, rolled back to' => array( static function () use ( $wpdb ) {
				$wpdb->query( 'START TRANSACTION' );
				$wpdb->query( 'SAVEPOINT a' );
				$wpdb->query( 'ROLLBACK TO SAVEPOINT a' );
			}, static fn() => $wpdb->query( 'ROLLBACK' ) ),
			'a helper\'s nested START and COMMIT' => array( static function () use ( $wpdb ) {
				$wpdb->query( 'START TRANSACTION' );
				$wpdb->query( 'START TRANSACTION' );
				$wpdb->query( 'COMMIT' );
				$wpdb->query( 'START TRANSACTION' );
			}, static fn() => $wpdb->query( 'ROLLBACK' ) ),
			'XA START' => array( static fn() => $wpdb->query( "XA START 'mwx'" ), static function () use ( $wpdb ) {
				$wpdb->query( "XA END 'mwx'" );
				$wpdb->query( "XA ROLLBACK 'mwx'" );
			} ),
			'autocommit off with other settings' => array( static fn() => $wpdb->query( "SET sql_mode = 'NO_ENGINE_SUBSTITUTION', autocommit = 0" ), static fn() => $wpdb->query( 'ROLLBACK' ) ),
			'a comment before START TRANSACTION' => array( static fn() => $wpdb->query( '/* x */ START TRANSACTION' ), static fn() => $wpdb->query( 'ROLLBACK' ) ),
			'COMMIT AND CHAIN' => array( static function () use ( $wpdb ) {
				$wpdb->query( 'START TRANSACTION' );
				$wpdb->query( 'COMMIT AND CHAIN' );
			}, static fn() => $wpdb->query( 'ROLLBACK' ) ),
		);
		$lost = array();
		foreach ( $cases as $case => [ $open, $close ] ) {
			$wpdb->query( 'COMMIT' );
			$wpdb->query( 'SET autocommit = 1' );
			Journal::reset();
			$name = 'mw_test_trx_' . md5( $case );
			$open();
			update_option( $name, 1 );
			Journal::flush();
			$close();
			$wpdb->query( 'SET autocommit = 1' );
			$c = $this->db();
			if ( '1' !== (string) $c->query( 'SELECT COUNT(*) FROM ' . Journal::table() . " WHERE entity = 'option:{$name}'" )->fetch_row()[0] ) {
				$lost[] = $case;
			}
			$c->close();
		}
		$wpdb->query( 'START TRANSACTION' ); // as the test framework left it
		$this->assertSame( array(), $lost, 'entries lost with a transaction the history wrote into' );
	}

	public function test_a_problem_is_kept_on_the_historys_own_connection_when_wordpress_cannot_be_used(): void {
		update_option( 'mw_test_trx_open', 1 ); // the test's transaction is open: WordPress's connection isn't the history's to use
		Journal::problem( 'The test said so.' );
		$c   = $this->db();
		$got = $c->query( "SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name = '" . Journal::PROBLEM . "'" )->fetch_row()[0] ?? '';
		$c->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name = '" . Journal::PROBLEM . "'" );
		$c->close();
		$this->assertStringContainsString( 'The test said so.', (string) $got );
	}

	public function test_while_the_tables_are_behind_the_code_the_history_waits_and_releases_are_busy(): void {
		$this->link();
		$schema = \ManagedWord\Plugin\Schema::class;
		update_option( $schema::OPTION, $schema::VERSION - 1 ); // another request is bringing them up to date
		try {
			update_option( 'mw_test_behind', 1 );
			Journal::flush();
			[ $status, $r ] = $this->call( 'staging', 'release.apply', array( 'release' => Ids::make( 'rel' ) ) );
			$this->assertSame( 0, History::recover() );
		} finally {
			update_option( $schema::OPTION, $schema::VERSION );
		}
		$this->assertSame( array(), $this->of( 'option:mw_test_behind' ), 'nothing written into tables behind the code' );
		$this->assertSame( array( 409, 'busy', true ), array( $status, $r['refused'] ?? null, $r['passes'] ?? null ), wp_json_encode( $r ) );
	}

	public function test_on_a_latin1_install_a_name_is_one_thing_however_it_is_recorded_found_and_filtered(): void {
		global $wpdb;
		$this->link();
		$wpdb->query( 'COMMIT' );
		$c      = $this->db();
		$tables = array( $wpdb->options, Journal::table() );
		foreach ( $tables as $t ) {
			$c->query( "ALTER TABLE `{$t}` CONVERT TO CHARACTER SET latin1 COLLATE latin1_swedish_ci" );
		}
		$was = array( $wpdb->charset, $wpdb->collate );
		$wpdb->set_charset( $wpdb->dbh, 'latin1', 'latin1_swedish_ci' ); // a latin1 install: WordPress's connection latin1, its strings bytes
		$wpdb->charset = 'latin1';
		$wpdb->collate = 'latin1_swedish_ci';
		$names = array( 'mw_test_l1_café', 'mw_test_l1_日本' );
		try {
			Journal::reset();
			foreach ( $names as $n ) {
				update_option( $n, 'by a hook' );
			}
			Journal::flush();
			$wpdb->query( 'COMMIT' );
			// A release that changed them, its values as a release reads them (its own utf8mb4 connection).
			$ids  = array_map( static fn( $n ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $n ) ), $names );
			$rows = $this->staging( 'drift.get', array( 'rows' => array_map( static fn( $id ) => array( 'table' => 'options', 'key' => (string) $id ), $ids ) ) )['rows'];
			$id   = Ids::make( 'rel' );
			$db   = \ManagedWord\Plugin\Release\Db::open();
			$st   = new \ManagedWord\Plugin\Release\Store( $db, $wpdb->prefix );
			$db->q( 'INSERT INTO `' . $st->list_table() . "` (release_id, owner_key, state, manifest, manifest_hash, units, created, finished) VALUES ('{$id}', 'key_test', 'applied', '', '" . str_repeat( '0', 64 ) . "', '[]', UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
			foreach ( $rows as $i => $r ) {
				$v = (string) wp_json_encode( array( 'fingerprint' => $r['fingerprint'], 'values' => $r['values'] ) );
				$db->q( 'INSERT INTO `' . $st->changes_table() . "` (release_id, n, kind, target, before_value, after_value, state) VALUES ('{$id}', " . ( $i + 1 ) . ", 'row', 'options:{$r['key']}', " . $db->str( $v ) . ', ' . $db->str( $v ) . ", 'applied')" );
			}
			History::record_release( $st, $id, null );
			$db->q( 'DELETE FROM `' . $st->changes_table() . "` WHERE release_id = '{$id}'" );
			$db->q( 'DELETE FROM `' . $st->list_table() . "` WHERE release_id = '{$id}'" );
			$db->close();
			$found = $this->staging( 'drift.get', array( 'rows' => array_map( static fn( $id ) => array( 'table' => 'options', 'key' => (string) $id ), $ids ) ) )['rows'];
			$listed = array();
			foreach ( $names as $n ) {
				[ , $r ]       = $this->call( 'care', 'history.list', array( 'entity' => "option:{$n}" ) );
				$listed[ $n ] = array_column( $r['result']['entries'] ?? array(), 'actor_type' );
				sort( $listed[ $n ] );
			}
		} finally {
			$wpdb->query( 'COMMIT' ); // nothing of the test's holds the tables while they're put back
			$wpdb->set_charset( $wpdb->dbh, $was[0], $was[1] );
			[ $wpdb->charset, $wpdb->collate ] = $was;
			foreach ( $tables as $t ) {
				$c->query( "ALTER TABLE `{$t}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci" );
			}
			$c->close();
			Journal::reset();
		}
		foreach ( $names as $i => $n ) {
			$this->assertSame( array( 'managedword', 'visitor' ), $listed[ $n ], "{$n}: one thing, by the hook and by the release, filtered by its name" );
			$this->assertSame( array( "option:{$n}", 'managedword' ), array( $found[ $i ]['history']['entity'] ?? null, $found[ $i ]['history']['actor_type'] ?? null ), "{$n}: drift.get finds it" );
		}
	}

	public function test_past_its_cap_a_request_counts_what_it_cannot_hold(): void {
		for ( $i = 1; $i <= Journal::CAP + 25; $i++ ) {
			update_option( "mw_test_many_{$i}", 1 );
		}
		$this->assertSame( Journal::CAP, Journal::held() );
		$dropped = $this->entries( array( 'entity' => 'table:options' ) );
		$this->assertSame( array( array( 'dropped' ), 25 ), array( $dropped[0]['parts'] ?? null, $dropped[0]['count'] ?? null ), 'a marker on the table written past the cap: ' . wp_json_encode( $dropped ) );
	}

	public function test_automatic_writes_are_upserted_into_their_window_with_their_first_parts(): void {
		wp_set_current_user( $this->editor()->ID );
		$post = self::factory()->post->create(); // an editor's
		wp_set_current_user( 0 );
		Journal::flush();
		update_post_meta( $post, 'colour', 'blue' ); // a visitor's request
		Journal::flush();
		Journal::reset(); // another visitor's
		update_post_meta( $post, 'size', 'large' );
		$mine = array_values( array_filter( $this->of( "post:{$post}" ), static fn( $e ) => 'visitor' === $e['actor_type'] && 'update' === $e['action'] ) );
		$this->assertCount( 1, $mine, wp_json_encode( $this->of( "post:{$post}" ) ) );
		$this->assertSame( array( array( 'meta:colour' ), 2, 1 ), array( $mine[0]['parts'], $mine[0]['count'], $mine[0]['parts_more'] ?? 0 ), 'joined by one statement: counted, its parts the first writer\'s, the other writer\'s counted' );
	}

	public function test_an_automatic_entry_written_late_keeps_the_earliest_first_write(): void {
		update_option( 'mw_test_late', 1 ); // this request's write, held until it ends
		// Meanwhile another request in the same window wrote first, a second later than this one began.
		$e = array( 'entity' => 'option:mw_test_late', 'actor_type' => 'visitor', 'actor' => '', 'source' => 'wordpress', 'release' => '', 'action' => 'update', 'first_at' => Entry::now() );
		$c = $this->db();
		$later = Entry::now( microtime( true ) + 1 );
		$c->query( 'INSERT INTO ' . Journal::table() . " (entry, upsert_key, first_at, `at`, kind, entity, parts, action, actor_type, source) VALUES ('" . Ids::make( 'hist' ) . "', '" . Journal::upsert_key( $e ) . "', '{$later}', '{$later}', 'option', 'option:mw_test_late', '[]', 'update', 'visitor', 'wordpress')" );
		$c->close();
		$GLOBALS['wpdb']->query( 'COMMIT' ); // a request of its own: nothing read before its write
		$got = $this->of( 'option:mw_test_late' );
		$this->assertCount( 1, $got );
		$this->assertLessThan( Entry::iso( $later ), $got[0]['first_at'], 'first_at is the earliest of them' );
		$this->assertSame( 2, $got[0]['count'] );
	}

	public function test_automatic_entries_with_one_key_in_a_batch_are_merged_not_overwritten(): void {
		$now  = Entry::now();
		$base = array( 'entity' => 'option:mw_test_twice', 'actor_type' => 'cron', 'actor' => '', 'login' => '', 'source' => 'wordpress', 'release' => '', 'action' => 'update', 'first_at' => $now, 'at' => $now, 'more' => 0 );
		$db   = Journal::db();
		Journal::upsert( $db, array( $base + array( 'count' => 2, 'parts' => array( 'a' ) ), $base + array( 'count' => 3, 'parts' => array( 'b' ) ) ) );
		$db->close();
		$got = $this->of( 'option:mw_test_twice' );
		$this->assertSame( array( 5, array( 'a', 'b' ) ), array( $got[0]['count'] ?? null, $got[0]['parts'] ?? null ) );
	}

	public function test_scheduled_tasks_and_a_queue_running_a_job_are_recorded_as_such(): void {
		add_filter( 'wp_doing_cron', '__return_true' );
		update_option( 'mw_test_cron_wrote', 1 );
		remove_all_filters( 'wp_doing_cron' );
		do_action( 'action_scheduler_before_execute', 7, 'WP Cron' );
		update_option( 'mw_test_queue_wrote', 1 );
		do_action( 'action_scheduler_after_execute', 7, null, 'WP Cron' );
		update_option( 'mw_test_after_queue', 1 );
		do_action( 'action_scheduler_before_execute', 8, 'WP Cron' );
		do_action( 'action_scheduler_failed_execution', 8, new \Exception( 'x' ), 'WP Cron' );
		update_option( 'mw_test_after_failed', 1 );
		$this->assertSame( 'cron', $this->of( 'option:mw_test_cron_wrote' )[0]['actor_type'] );
		$this->assertSame( 'queue', $this->of( 'option:mw_test_queue_wrote' )[0]['actor_type'] );
		$this->assertSame( 'visitor', $this->of( 'option:mw_test_after_queue' )[0]['actor_type'], 'after the job, the request is its own again' );
		$this->assertSame( 'visitor', $this->of( 'option:mw_test_after_failed' )[0]['actor_type'], 'a failed job ends too' );
		do_action( 'action_scheduler_before_process_queue' );
		update_option( 'mw_test_queue_batch', 1 ); // the queue runner's own work between its actions (claiming, cleaning up)
		do_action( 'action_scheduler_after_process_queue' );
		update_option( 'mw_test_after_batch', 1 );
		$this->assertSame( 'queue', $this->of( 'option:mw_test_queue_batch' )[0]['actor_type'] );
		$this->assertSame( 'visitor', $this->of( 'option:mw_test_after_batch' )[0]['actor_type'] );
	}

	public function test_a_write_through_wp_cli_is_the_command_lines(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		exec( 'wp plugin is-active managedword 2>/dev/null', $o, $active );
		if ( 0 !== $active ) {
			exec( 'wp plugin activate managedword 2>&1', $o, $code );
			$this->assertSame( 0, $code, implode( "\n", $o ) );
		}
		exec( 'wp option update mw_test_cli "from the command line" 2>&1', $out, $code );
		if ( 0 !== $active ) {
			exec( 'wp plugin deactivate managedword 2>&1' );
		}
		$this->assertSame( 0, $code, implode( "\n", $out ) );
		$wpdb->query( 'COMMIT' ); // a fresh snapshot: the command's process committed its own
		$e = $this->of( 'option:mw_test_cli' );
		$this->assertCount( 1, $e, wp_json_encode( $this->entries() ) );
		$this->assertSame( array( 'cli', 'insert', 'wordpress' ), array( $e[0]['actor_type'], $e[0]['action'], $e[0]['source'] ) );
	}

	/* ------------------------------------------------------------------------------------------ what's recorded, and what isn't */

	public function test_a_write_by_a_later_shutdown_function_is_caught(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		exec( 'wp plugin is-active managedword 2>/dev/null', $o, $active );
		if ( 0 !== $active ) {
			exec( 'wp plugin activate managedword 2>&1' );
		}
		exec( 'wp eval ' . escapeshellarg( 'update_option( "mw_test_first", 1 ); register_shutdown_function( static function () { update_option( "mw_test_at_shutdown", 1 ); } );' ) . ' 2>&1', $out, $code );
		if ( 0 !== $active ) {
			exec( 'wp plugin deactivate managedword 2>&1' );
		}
		$this->assertSame( 0, $code, implode( "\n", $out ) );
		$this->assertCount( 1, $this->of( 'option:mw_test_first' ) );
		$this->assertCount( 1, $this->of( 'option:mw_test_at_shutdown' ), 'written by a shutdown function registered after the history\'s first' );
	}

	public function test_a_plugins_own_table_is_recorded_as_a_whole_with_the_plugin_as_its_code(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		wp_mkdir_p( WP_CONTENT_DIR . '/plugins/' . self::PLUGIN );
		$file = WP_CONTENT_DIR . '/plugins/' . self::PLUGIN . '/' . self::PLUGIN . '.php';
		file_put_contents( $file, "<?php\n// Plugin Name: Tables (test)\nfunction mw_test_tables_write() {\n\tglobal \$wpdb;\n\t\$wpdb->query( \"CREATE TABLE IF NOT EXISTS {\$wpdb->prefix}acme_hist ( id int NOT NULL AUTO_INCREMENT PRIMARY KEY, v varchar(20) )\" );\n\t\$wpdb->insert( \$wpdb->prefix . 'acme_hist', array( 'v' => 'secret value' ) );\n\t\$wpdb->query( \"UPDATE {\$wpdb->prefix}acme_hist SET v = 'other' WHERE id = 1\" );\n\t\$wpdb->get_results( \"SELECT * FROM {\$wpdb->prefix}acme_hist\" );\n}\n" );
		require_once $file;
		\mw_test_tables_write();
		$wpdb->query( 'INSERT INTO ' . $wpdb->prefix . 'acme_hist (v) VALUES (\'from the test\')' );
		$e = $this->of( 'table:acme_hist' );
		$this->assertCount( 2, $e, wp_json_encode( $e ) );
		$this->assertSame( array( 'insert', 'plugin:' . self::PLUGIN, 3 ), array( $e[0]['action'], $e[0]['source'], $e[0]['count'] ), 'made, written to and changed by the plugin: one entry (its update after an insert stays insert); its read not counted' );
		$this->assertSame( 'wordpress', $e[1]['source'], 'the same table written by other code: an entry of its own' );
		$this->assertStringNotContainsString( 'secret value', (string) wp_json_encode( $this->entries() ), 'never a value' );
		$this->assertEmpty( array_filter( $this->entries(), static fn( $x ) => str_starts_with( $x['entity'], 'table:mw_' ) ), "the plugin's own tables never" );
	}

	/** A plugin of the test's (removed after it) with these functions. */
	private function plugin( string $php ): void {
		wp_mkdir_p( WP_CONTENT_DIR . '/plugins/' . self::PLUGIN );
		$file = WP_CONTENT_DIR . '/plugins/' . self::PLUGIN . '/direct-' . md5( $php ) . '.php'; // one file a set of functions
		file_put_contents( $file, "<?php\n{$php}\n" );
		require_once $file;
	}

	public function test_a_plugins_direct_sql_to_wordpress_tables_is_recorded_as_the_table_and_wordpress_own_writes_are_not(): void {
		$post = self::factory()->post->create();
		$meta = (int) add_post_meta( $post, '_price', '12.00' );
		Journal::flush();
		$this->plugin( "function mw_test_direct( \$meta ) {\n\tglobal \$wpdb;\n\t\$wpdb->update( \$wpdb->postmeta, array( 'meta_value' => '9.00' ), array( 'meta_id' => \$meta ) );\n}\nfunction mw_test_api( \$post ) {\n\tupdate_post_meta( \$post, '_sku', 'A1' );\n}" );
		\mw_test_direct( $meta );
		\mw_test_api( $post );
		$table = $this->of( 'table:postmeta' );
		$this->assertCount( 1, $table, wp_json_encode( $this->entries() ) );
		$this->assertSame( array( 'update', 'plugin:' . self::PLUGIN, 'visitor', 1 ), array( $table[0]['action'], $table[0]['source'], $table[0]['actor_type'], $table[0]['count'] ), 'the direct write only: the API\'s own UPDATE is WordPress\'s' );
		$this->assertSame( array( 'table:postmeta' ), array_values( array_filter( array_column( $this->entries(), 'entity' ), static fn( $e ) => str_starts_with( $e, 'table:' ) ) ), 'nothing else at table level' );
	}

	public function test_a_direct_write_naming_its_row_is_recorded_as_that_thing_and_one_to_transients_not_at_all(): void {
		$post = self::factory()->post->create();
		Journal::flush();
		$this->plugin( "function mw_test_named( \$post ) {\n\tglobal \$wpdb;\n\t\$wpdb->update( \$wpdb->postmeta, array( 'meta_value' => '9' ), array( 'post_id' => \$post, 'meta_key' => '_price' ) );\n\t\$wpdb->update( \$wpdb->options, array( 'option_value' => 'x' ), array( 'option_name' => 'blogdescription' ) );\n\t\$wpdb->query( \"DELETE FROM {\$wpdb->options} WHERE option_name LIKE '\\\\_transient\\\\_%'\" );\n}" );
		\mw_test_named( $post );
		$this->assertSame( array( 'meta:_price' ), $this->of( "post:{$post}" )[1]['parts'] ?? null, wp_json_encode( $this->entries() ) );
		$this->assertSame( 'plugin:' . self::PLUGIN, $this->of( "post:{$post}" )[1]['source'] );
		$this->assertSame( 'plugin:' . self::PLUGIN, $this->of( 'option:blogdescription' )[0]['source'] ?? null );
		$this->assertSame( array(), $this->of( 'table:options' ), 'clearing transients is no change' );
		$this->assertSame( array(), $this->of( 'table:postmeta' ) );
	}

	public function test_a_direct_write_older_than_a_rows_own_entry_is_not_given_for_it(): void {
		$this->link();
		$post              = (int) wp_insert_post( array( 'post_title' => 'Prices', 'post_status' => 'publish' ) );
		$this->committed[] = $post;
		wp_set_current_user( $this->editor()->ID );
		$meta = (int) add_post_meta( $post, '_price', '12.00' );
		wp_set_current_user( 0 );
		Journal::flush();
		$c = $this->db(); // a direct write recorded later (a late flush: a newer id) but made a minute before
		$c->query( 'INSERT INTO ' . Journal::table() . " (entry, first_at, `at`, kind, entity, parts, action, actor_type, source) VALUES ('" . Ids::make( 'hist' ) . "', NOW(6) - INTERVAL 1 MINUTE, NOW(6) - INTERVAL 1 MINUTE, 'table', 'table:postmeta', '[]', 'update', 'cron', 'plugin:x')" );
		$c->close();
		$rows = $this->staging( 'drift.get', array( 'rows' => array( array( 'table' => 'postmeta', 'key' => (string) $meta ) ) ) )['rows'];
		$this->assertSame( array( 'person', null ), array( $rows[0]['history']['actor_type'] ?? null, $rows[0]['history']['direct'] ?? null ), 'the person\'s edit is the newer' );
	}

	public function test_drift_finds_a_rows_latest_entry_however_many_others_came_after_and_a_direct_write_since(): void {
		global $wpdb;
		$this->link();
		$post              = (int) wp_insert_post( array( 'post_title' => 'Prices', 'post_status' => 'publish' ) );
		$this->committed[] = $post;
		wp_set_current_user( $this->editor()->ID );
		$meta = (int) add_post_meta( $post, '_price', '12.00' );
		wp_set_current_user( 0 );
		Journal::flush();
		$c = $this->db();
		for ( $i = 1; $i <= 60; $i++ ) { // sixty later entries of the post that never touched _price
			$c->query( 'INSERT INTO ' . Journal::table() . " (entry, first_at, `at`, kind, entity, parts, cols, action, actor_type, source) VALUES ('" . Ids::make( 'hist' ) . "', NOW(6), NOW(6), 'post', 'post:{$post}', '[\"meta:other_{$i}\"]', 0, 'update', 'cron', 'plugin:x{$i}')" );
		}
		$c->close();
		$rows = $this->staging( 'drift.get', array( 'rows' => array( array( 'table' => 'postmeta', 'key' => (string) $meta ) ) ) )['rows'];
		$this->assertSame( array( 'person', 'eddie' ), array( $rows[0]['history']['actor_type'] ?? null, $rows[0]['history']['login'] ?? null ), wp_json_encode( $rows[0] ) );
		$this->assertArrayNotHasKey( 'direct', $rows[0]['history'] );
		$this->plugin( "function mw_test_direct_2( \$meta ) {\n\tglobal \$wpdb;\n\t\$wpdb->query( \"UPDATE {\$wpdb->postmeta} SET meta_value = '9.00' WHERE meta_id = \" . (int) \$meta );\n}" );
		\mw_test_direct_2( $meta );
		Journal::flush();
		$rows = $this->staging( 'drift.get', array( 'rows' => array( array( 'table' => 'postmeta', 'key' => (string) $meta ) ) ) )['rows'];
		$this->assertSame( array( 'table:postmeta', true, 'visitor' ), array( $rows[0]['history']['entity'] ?? null, $rows[0]['history']['direct'] ?? null, $rows[0]['history']['actor_type'] ?? null ), 'a direct write to its table since: never a person\'s edit to prefer' );
	}

	public function test_scratch_data_and_the_plugins_own_options_are_left_out(): void {
		$user = $this->editor();
		set_transient( 'mw_test_t', 1 );
		set_site_transient( 'mw_test_st', 1 );
		wp_schedule_single_event( time() + 3600, 'mw_test_hook' );
		update_option( 'rewrite_rules', array( 'x' => 'y' ) );
		update_user_meta( $user->ID, 'session_tokens', array( 'x' => array() ) );
		Link::new_code( time() );
		update_option( 'mw_test_kept', 1 );
		$entities = array_column( $this->entries(), 'entity' );
		$this->assertContains( 'option:mw_test_kept', $entities );
		foreach ( $entities as $entity ) {
			$this->assertDoesNotMatchRegularExpression( '/^option:(_transient_|_site_transient_|cron$|rewrite_rules$|mw_link_code$)/', $entity );
		}
		$user_entries = $this->of( "user:{$user->ID}" );
		$this->assertEmpty( array_filter( $user_entries, static fn( $e ) => in_array( 'meta:session_tokens', $e['parts'], true ) ) );
	}

	public function test_terms_users_comments_and_links_are_recorded(): void {
		$post = self::factory()->post->create();
		wp_set_current_user( $this->editor()->ID ); // what follows is theirs, apart from the post's making
		$term = wp_insert_term( 'Winter', 'category' );
		wp_set_object_terms( $post, array( (int) $term['term_id'] ), 'category' );
		wp_set_object_terms( $post, array( (int) $term['term_id'] ), 'category' ); // the same again: no change
		update_term_meta( (int) $term['term_id'], 'colour', 'blue' );
		$user = self::factory()->user->create();
		wp_update_user( array( 'ID' => $user, 'display_name' => 'Someone Else' ) );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		wp_set_comment_status( $comment, 'hold' );
		$link = wp_insert_link( array( 'link_url' => 'https://example.org', 'link_name' => 'Example' ) );
		$theirs = array_values( array_filter( $this->of( "post:{$post}" ), static fn( $e ) => 'person' === $e['actor_type'] ) );
		$this->assertSame( array( 'terms:category' ), $theirs[0]['parts'] ?? array(), wp_json_encode( $this->of( "post:{$post}" ) ) );
		$this->assertSame( 2, $theirs[0]['count'], 'its category set (the old one removed, the new one added); set to the same again is no change' );
		$this->assertSame( array( 'insert' ), array_column( $this->of( "term:{$term['term_id']}" ), 'action' ) );
		$this->assertContains( 'meta:colour', $this->of( "term:{$term['term_id']}" )[0]['parts'] );
		$this->assertContains( 'display_name', $this->of( "user:{$user}" )[0]['parts'] );
		$this->assertContains( 'comment_approved', $this->of( "comment:{$comment}" )[0]['parts'] );
		$this->assertSame( 'insert', $this->of( "link:{$link}" )[0]['action'] );
	}

	public function test_plugins_activated_and_deactivated_and_the_theme_switched_are_recorded(): void {
		$was = get_stylesheet();
		activate_plugin( 'hello.php' );
		deactivate_plugins( 'hello.php' );
		$to = 'twentytwentyfour' === $was ? 'twentytwentyfive' : 'twentytwentyfour';
		switch_theme( $to );
		$this->assertSame( array( 'activate', 'deactivate' ), array_column( $this->of( 'plugin:hello' ), 'action' ), 'activated, then deactivated: each its own entry' );
		$this->assertSame( 'activate', $this->of( "theme:{$to}" )[0]['action'] );
		$this->assertSame( 'deactivate', $this->of( "theme:{$was}" )[0]['action'] );
		switch_theme( $was );
	}

	/* ------------------------------------------------------------------------------------------ through Managed Word */

	public function test_a_release_applied_through_the_signed_route_records_its_rows_with_its_id_and_the_person_behind_it(): void {
		global $wpdb;
		$post              = (int) wp_insert_post( array( 'post_title' => 'Our hours', 'post_status' => 'publish' ) );
		$this->committed[] = $post;
		$this->link();
		$wpdb->query( 'COMMIT' );
		Journal::flush(); // the post was made in an earlier request
		$row  = $this->staging( 'drift.get', array( 'rows' => array( array( 'table' => 'posts', 'key' => (string) $post ) ) ) )['rows'][0];
		$id   = Ids::make( 'rel' );
		$this->release( $id, array( 'rows' => array( array( 'n' => 1, 'table' => 'posts', 'key' => (string) $post, 'op' => 'update', 'expect' => $row['fingerprint'], 'values' => array( 'post_title' => 'Our winter hours' ) ) ) ) );
		$wpdb->query( 'COMMIT' );
		$r    = $this->send( 'release.apply', array( 'release' => $id ), $this->callers['staging']['key'], $this->callers['staging']['secret'], null, null, null, self::PERSON );
		$got  = json_decode( (string) wp_json_encode( $r->get_data() ), true );
		$this->assertSame( 'applied', $got['result']['state'] ?? null, wp_json_encode( $got ) );
		$e = array_values( array_filter( $this->of( "post:{$post}" ), static fn( $x ) => 'plugin:managedword' === $x['source'] ) );
		$this->assertCount( 1, $e, wp_json_encode( $this->of( "post:{$post}" ) ) );
		$this->assertSame( array( 'person', self::PERSON, $id, 'update', array( 'post_title' ) ), array( $e[0]['actor_type'], $e[0]['actor'], $e[0]['release'], $e[0]['action'], $e[0]['parts'] ) );
		$drift = $this->staging( 'drift.get', array( 'rows' => array( array( 'table' => 'posts', 'key' => (string) $post ) ) ) )['rows'][0];
		$this->assertSame( $e[0]['id'], $drift['history']['id'] ?? null, "drift.get gives the row's latest entry: the release's" );
		$this->assertSame( $id, $this->entries( array( 'release' => $id ) )[0]['release'] );
	}

	public function test_a_release_is_recorded_once_at_its_applied_time_and_again_whole_after_a_crash(): void {
		global $wpdb;
		$this->link();
		$posts = array();
		$rows  = array();
		foreach ( array( 1, 2, 3 ) as $n ) {
			$posts[ $n ]       = (int) wp_insert_post( array( 'post_title' => "Hours {$n}", 'post_status' => 'publish' ) );
			$this->committed[] = $posts[ $n ];
		}
		$wpdb->query( 'COMMIT' );
		foreach ( $posts as $n => $post ) {
			$row    = $this->staging( 'drift.get', array( 'rows' => array( array( 'table' => 'posts', 'key' => (string) $post ) ) ) )['rows'][0];
			$rows[] = array( 'n' => $n, 'table' => 'posts', 'key' => (string) $post, 'op' => 'update', 'expect' => $row['fingerprint'], 'values' => array( 'post_title' => "Hours {$n}, changed" ) );
		}
		$id = Ids::make( 'rel' );
		$this->release( $id, array( 'rows' => $rows ) );
		$wpdb->query( 'COMMIT' );
		$r = $this->send( 'release.apply', array( 'release' => $id ), $this->callers['staging']['key'], $this->callers['staging']['secret'], null, null, null, self::PERSON );
		$this->assertSame( 200, $r->get_status() );
		$c        = $this->db();
		$record   = $c->query( "SELECT finished, history_recorded FROM {$wpdb->prefix}mw_release_list WHERE release_id = '{$id}'" )->fetch_assoc();
		$entries  = $this->entries( array( 'release' => $id ) );
		$this->assertNotNull( $record['history_recorded'] ?? null, 'the release says its history is recorded' );
		$this->assertCount( 3, $entries );
		$this->assertSame( array( str_replace( '.000000Z', '.999999Z', Entry::iso( (string) $record['finished'] ) ) ), array_values( array_unique( array_column( $entries, 'first_at' ) ) ), 'each at the time the release was applied (the end of its second)' );
		// A crash part-way through recording: one entry written, and the release not marked.
		$c->query( 'DELETE FROM ' . Journal::table() . " WHERE release_id = '{$id}' AND entity <> 'post:{$posts[1]}'" );
		$c->query( "UPDATE {$wpdb->prefix}mw_release_list SET history_recorded = NULL WHERE release_id = '{$id}'" );
		$c->close();
		History::recover();
		$again = $this->entries( array( 'release' => $id ) );
		$this->assertSame( array_column( $entries, 'entity' ), array_column( $again, 'entity' ), 'recorded again whole, nothing twice' );
		$c = $this->db();
		$this->assertNotNull( $c->query( "SELECT history_recorded FROM {$wpdb->prefix}mw_release_list WHERE release_id = '{$id}'" )->fetch_row()[0] );
		$c->close();
	}

	public function test_a_visitors_write_during_a_release_recording_is_never_kept_waiting(): void {
		$id    = Ids::make( 'rel' ); // the first release on an empty history
		$db    = \ManagedWord\Plugin\Release\Db::open();
		$store = new \ManagedWord\Plugin\Release\Store( $db, $GLOBALS['wpdb']->prefix );
		$db->q( 'INSERT INTO `' . $store->list_table() . "` (release_id, owner_key, state, manifest, manifest_hash, units, created, finished) VALUES ('{$id}', 'key_test', 'applied', '', '" . str_repeat( '0', 64 ) . "', '[]', UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
		$db->q( 'INSERT INTO `' . $store->changes_table() . "` (release_id, n, kind, target, before_value, after_value, state) VALUES ('{$id}', 1, 'row', 'options:999999', '{\"fingerprint\":\"" . str_repeat( 'a', 32 ) . "\",\"values\":{\"option_name\":\"mw_test_rel\"}}', '{\"fingerprint\":\"" . str_repeat( 'b', 32 ) . "\",\"values\":{\"option_name\":\"mw_test_rel\"}}', 'applied')" );
		$took = null;
		add_action( 'mw_history_recording', static function () use ( &$took ): void {
			update_option( 'mw_test_visitor_meanwhile', 1 ); // a visitor's request ending while the recording goes on
			$t = microtime( true );
			Journal::flush();
			$took = microtime( true ) - $t;
		} );
		try {
			History::record_release( $store, $id, null );
		} finally {
			$db->q( 'DELETE FROM `' . $store->changes_table() . "` WHERE release_id = '{$id}'" );
			$db->q( 'DELETE FROM `' . $store->list_table() . "` WHERE release_id = '{$id}'" );
			$db->close();
		}
		$this->assertLessThan( 2.0, $took, 'not kept waiting by the recording' );
		$this->assertCount( 1, $this->of( 'option:mw_test_visitor_meanwhile' ) );
		$this->assertCount( 1, $this->of( 'option:mw_test_rel' ) );
	}

	public function test_a_release_by_an_agent_run_is_the_agents_and_one_by_no_one_is_managed_words(): void {
		global $wpdb;
		$this->link();
		$who = array();
		foreach ( array( 'run' => self::RUN, 'none' => null ) as $k => $by ) {
			$post              = (int) wp_insert_post( array( 'post_title' => "Hours {$k}", 'post_status' => 'publish' ) );
			$this->committed[] = $post;
			$wpdb->query( 'COMMIT' );
			$row = $this->staging( 'drift.get', array( 'rows' => array( array( 'table' => 'posts', 'key' => (string) $post ) ) ) )['rows'][0];
			$id  = Ids::make( 'rel' );
			$this->release( $id, array( 'rows' => array( array( 'n' => 1, 'table' => 'posts', 'key' => (string) $post, 'op' => 'update', 'expect' => $row['fingerprint'], 'values' => array( 'post_title' => "Hours {$k}, changed" ) ) ) ) );
			$wpdb->query( 'COMMIT' );
			$r = $this->send( 'release.apply', array( 'release' => $id ), $this->callers['staging']['key'], $this->callers['staging']['secret'], null, null, null, $by );
			$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
			$e         = $this->entries( array( 'release' => $id ) );
			$who[ $k ] = array( $e[0]['actor_type'] ?? null, $e[0]['actor'] ?? null );
		}
		$this->assertSame( array( 'run' => array( 'agent', self::RUN ), 'none' => array( 'managedword', null ) ), $who );
		$this->assertTrue( Contracts::get()->check( 'roles/live/history.list.response', array( 'entries' => $this->entries() ) )['ok'] );
	}

	public function test_recording_a_63360_change_release_stays_within_a_128m_site(): void {
		$GLOBALS['wpdb']->query( 'COMMIT' );
		exec( 'php -d memory_limit=128M "$(command -v wp)" eval-file ' . escapeshellarg( dirname( __DIR__ ) . '/Measure/history-release.php' ) . ' 63360 48 2>&1', $out, $code );
		$this->assertSame( 0, $code, implode( "\n", $out ) );
		$got = json_decode( (string) end( $out ), true );
		$this->assertSame( array( 63360, 1320, 63360 ), array( $got['changes'] ?? null, $got['entries'] ?? null, $got['writes_counted'] ?? null ) );
		$this->assertLessThan( 128, $got['peak_mb'] );
		$out = array();
		exec( 'php -d memory_limit=128M "$(command -v wp)" eval-file ' . escapeshellarg( dirname( __DIR__ ) . '/Measure/history-release.php' ) . ' 24000 1 8000 2>&1', $out, $code );
		$this->assertSame( 0, $code, 'things changed again after their entries were written (more than are held at once) are merged into them: ' . implode( "\n", $out ) );
	}

	/** Calls an operation as Staging; returns its result, checked against its contract. */
	private function staging( string $op, array $args ): array {
		$GLOBALS['wpdb']->query( 'COMMIT' );
		$r    = $this->send( $op, $args, $this->callers['staging']['key'], $this->callers['staging']['secret'] );
		$json = (string) wp_json_encode( $r->get_data() );
		$this->assertSame( 200, $r->get_status(), "{$op}: {$json}" );
		$check = Contracts::get()->check( "roles/live/{$op}.response", json_decode( $json )->result );
		$this->assertTrue( $check['ok'], $check['errors'] . ' ' . $json );
		return json_decode( $json, true )['result'];
	}

	/** A release made and its manifest pushed (a manifest of rows only: no files). */
	private function release( string $id, array $manifest ): void {
		$bytes = (string) wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES );
		$made  = $this->staging( 'release.create', array( 'release' => $id, 'summary' => array( 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ), 'rows' => count( $manifest['rows'] ), 'files' => 0, 'code' => 0 ) ) );
		$body  = Push::MAGIC . wp_json_encode( array( 'push' => array( 'release' => $id ) ) ) . "\n"
			. wp_json_encode( array( 'part' => array( 'n' => 0, 'offset' => 0, 'length' => strlen( $bytes ) ) ) ) . "\n" . $bytes
			. wp_json_encode( array( 'sum' => array( 'crc32' => hash( 'crc32b', $bytes ) ) ) ) . "\n{\"end\":{}}\n";
		$status = 0;
		$GLOBALS['wpdb']->query( 'COMMIT' ); // the push reads the release through wpdb, as stream.php does
		( new Push( static function ( int $s ) use ( &$status ): void {
			$status = $s;
		}, static function ( string $b ): void {} ) )->serve( $body, $made['token'] );
		$this->assertSame( 200, $status );
		$got = $this->staging( 'release.get', array( 'release' => $id ) );
		$this->assertSame( 'created', $got['state'], wp_json_encode( $got ) );
	}

	public function test_drift_gives_each_row_the_latest_entry_that_touched_it(): void {
		global $wpdb;
		$this->link();
		$post              = (int) wp_insert_post( array( 'post_title' => 'Prices', 'post_status' => 'publish' ) ); // a visitor's, here
		$this->committed[] = $post;
		$editor            = $this->editor();
		wp_set_current_user( $editor->ID );
		$meta = (int) add_post_meta( $post, '_price', '12.00' );
		update_post_meta( $post, '_edit_lock', time() . ':' . $editor->ID );
		wp_set_current_user( 0 );
		Journal::flush();
		$rows = $this->staging( 'drift.get', array( 'rows' => array( array( 'table' => 'posts', 'key' => (string) $post ), array( 'table' => 'postmeta', 'key' => (string) $meta ), array( 'table' => 'posts', 'key' => '999999999' ) ) ) )['rows'];
		$this->assertSame( array( 'visitor', 'insert' ), array( $rows[0]['history']['actor_type'], $rows[0]['history']['action'] ), "the post's own columns were last written when it was made: the editor wrote only its meta" );
		$this->assertSame( array( 'person', 'eddie' ), array( $rows[1]['history']['actor_type'], $rows[1]['history']['login'] ), "the meta row: the editor's" );
		$this->assertArrayNotHasKey( 'history', $rows[2], 'nothing in the history touched it' );
	}

	/* ------------------------------------------------------------------------------------------ history.list */

	public function test_history_list_filters_and_pages_stably_while_the_history_grows(): void {
		$this->link();
		for ( $i = 1; $i <= 7; $i++ ) {
			update_option( "mw_test_page_{$i}", $i );
		}
		$editor = $this->editor();
		wp_set_current_user( $editor->ID );
		$post = self::factory()->post->create();
		wp_set_current_user( 0 );
		Journal::flush();
		$all  = array_column( $this->entries(), 'id' );
		$seen = array();
		$args = array( 'limit' => 2 );
		$page = 0;
		do {
			[ $status, $r ] = $this->call( 'care', 'history.list', $args );
			$this->assertSame( 200, $status, wp_json_encode( $r ) );
			$this->assertTrue( Contracts::get()->check( 'roles/live/history.list.response', json_decode( (string) wp_json_encode( $r['result'] ) ) )['ok'] );
			foreach ( $r['result']['entries'] as $e ) {
				$seen[] = $e['id'];
			}
			// Meanwhile: a new entry, and one already read written to again.
			update_option( 'mw_test_page_new_' . ( ++$page ), 1 );
			update_option( 'mw_test_page_1', 100 + $page );
			Journal::flush();
			$args = array( 'limit' => 2, 'after' => $r['result']['next'] ?? '' );
		} while ( isset( $r['result']['next'] ) );
		$this->assertSame( array_reverse( $all ), array_slice( $seen, 0, count( $all ) ), 'every entry once, newest first, none missed or repeated' );
		$this->assertSame( count( array_unique( $seen ) ), count( $seen ) );
		$by_kind = $this->call( 'care', 'history.list', array( 'kind' => 'post' ) )[1]['result']['entries'];
		$this->assertSame( array( 'post' ), array_values( array_unique( array_map( static fn( $e ) => explode( ':', $e['entity'] )[0], $by_kind ) ) ) );
		$people = $this->call( 'care', 'history.list', array( 'actor_type' => 'person' ) )[1]['result']['entries'];
		$this->assertNotEmpty( $people );
		$this->assertSame( array( 'eddie' ), array_values( array_unique( array_column( $people, 'login' ) ) ) );
		$one = $this->call( 'care', 'history.list', array( 'entity' => 'option:mw_test_page_3', 'order' => 'oldest' ) )[1]['result']['entries'];
		$this->assertSame( array( 'option:mw_test_page_3' ), array_column( $one, 'entity' ) );
		$this->assertSame( array(), $this->call( 'care', 'history.list', array( 'since' => gmdate( 'c', time() + 3600 ) ) )[1]['result']['entries'] );
		$this->assertSame( array(), $this->call( 'care', 'history.list', array( 'until' => '2001-01-01T00:00:00Z' ) )[1]['result']['entries'] );
		$this->assertCount( count( $this->entries() ), $this->call( 'care', 'history.list', array( 'since' => gmdate( 'c', time() - 60 ), 'limit' => 500 ) )[1]['result']['entries'] );
		$this->assertSame( array(), $this->call( 'care', 'history.list', array( 'source' => 'plugin:nothing' ) )[1]['result']['entries'] );
		[ $status ] = $this->call( 'staging', 'history.list', array() );
		$this->assertSame( 403, $status, 'care only' );
	}

	/* ------------------------------------------------------------------------------------------ retention */

	public function test_entries_older_than_90_days_go_and_past_the_cap_the_oldest_go_and_that_is_recorded(): void {
		global $wpdb;
		$old = Entry::now( microtime( true ) - 91 * DAY_IN_SECONDS );
		foreach ( array( 'option:old_a', 'option:old_b' ) as $entity ) {
			$wpdb->insert( Journal::table(), array( 'entry' => Ids::make( 'hist' ), 'first_at' => $old, 'at' => $old, 'kind' => 'option', 'entity' => $entity, 'parts' => '[]', 'action' => 'update', 'actor_type' => 'cron', 'source' => 'wordpress' ) );
		}
		$wpdb->query( 'COMMIT' );
		for ( $i = 1; $i <= 5; $i++ ) {
			update_option( "mw_test_keep_{$i}", 1 );
		}
		Journal::flush();
		$GLOBALS['wpdb']->query( 'COMMIT' ); // the history is read on its own connection
		$this->assertSame( 2, History::prune() );
		$kept = array_values( array_filter( array_column( $this->entries(), 'entity' ), static fn( $e ) => str_starts_with( $e, 'option:mw_test_keep_' ) || str_starts_with( $e, 'option:old_' ) ) );
		sort( $kept );
		$this->assertSame( array( 'option:mw_test_keep_1', 'option:mw_test_keep_2', 'option:mw_test_keep_3', 'option:mw_test_keep_4', 'option:mw_test_keep_5' ), $kept );
		$this->assertSame( 0, History::prune() );
		$before = count( $this->entries() );
		$this->assertSame( $before - 3, History::prune( null, 3 ) );
		$left = $this->entries();
		$this->assertCount( 4, $left, 'three kept, and the pruning recorded' );
		$this->assertSame( array( 'history', 'delete', $before - 3 ), array( $left[3]['entity'], $left[3]['action'], $left[3]['count'] ) );
	}

	public function test_the_cap_counts_entries_not_the_ids_between_them(): void {
		global $wpdb;
		$t = Journal::table();
		foreach ( range( 1, 6 ) as $i ) {
			update_option( "mw_test_gap_{$i}", 1 );
		}
		Journal::flush();
		$c = $this->db();
		$c->query( "DELETE FROM `{$t}` WHERE entity IN ('option:mw_test_gap_2', 'option:mw_test_gap_3', 'option:mw_test_gap_4', 'option:mw_test_gap_5')" ); // ids with gaps between them
		$have = (int) $c->query( "SELECT COUNT(*) FROM `{$t}`" )->fetch_row()[0];
		$c->close();
		$this->assertSame( 0, History::prune( null, $have ), 'as many entries as the cap: nothing goes, however far apart their ids' );
		$this->assertSame( $have, History::count( $have ) );
	}

	public function test_the_screens_filters_have_indexes(): void {
		global $wpdb;
		$have = array_column( (array) $wpdb->get_results( 'SHOW INDEX FROM `' . Journal::table() . '`', ARRAY_A ), 'Column_name', 'Key_name' );
		foreach ( array( 'actor_type', 'source', 'login' ) as $col ) {
			$this->assertArrayHasKey( $col, $have, "the {$col} filter has an index" );
		}
	}

	public function test_a_file_saved_in_the_editor_is_recorded_only_for_someone_wordpress_lets_save_it(): void {
		$file = WP_CONTENT_DIR . '/plugins/hello.php';
		$was  = (string) file_get_contents( $file );
		$_POST = array( 'plugin' => 'hello.php', 'file' => 'hello.php' );
		try {
			foreach ( array( 'editor' => false, 'administrator' => true ) as $role => $recorded ) {
				wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
				Hooks::editing();
				file_put_contents( $file, $was . "\n// {$role}\n" );
				Hooks::edited();
				$this->assertSame( $recorded, array() !== $this->of( 'plugin:hello' ), $role );
			}
		} finally {
			file_put_contents( $file, $was );
			$_POST = array();
		}
	}

	public function test_the_history_table_is_innodb_and_made_so_if_it_isnt(): void {
		$c = $this->db();
		$t = Journal::table();
		$c->query( "ALTER TABLE `{$t}` ENGINE=MyISAM" );
		\ManagedWord\Plugin\Schema::install();
		$engine = $c->query( "SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '{$t}'" )->fetch_row()[0];
		$c->close();
		$this->assertSame( 'InnoDB', $engine );
		$this->assertNull( \ManagedWord\Plugin\Schema::problem() );
	}

	public function test_only_one_request_upgrades_the_tables_at_a_time(): void {
		global $wpdb;
		$schema = \ManagedWord\Plugin\Schema::class;
		$c      = $this->db();
		$this->assertSame( '1', (string) $c->query( "SELECT GET_LOCK('" . $schema::lock() . "', 0)" )->fetch_row()[0] ); // another request upgrading now
		update_option( $schema::OPTION, $schema::VERSION - 1 );
		$schema::upgrade();
		$this->assertSame( $schema::VERSION - 1, (int) get_option( $schema::OPTION ), 'it left the upgrade to the request holding the lock' );
		$c->query( "SELECT RELEASE_LOCK('" . $schema::lock() . "')" );
		$c->close();
		$schema::upgrade();
		$this->assertSame( $schema::VERSION, (int) get_option( $schema::OPTION ) );
	}

	public function test_a_release_whose_recording_fails_three_times_is_given_up_and_said(): void {
		$id    = Ids::make( 'rel' );
		$db    = \ManagedWord\Plugin\Release\Db::open();
		$store = new \ManagedWord\Plugin\Release\Store( $db, $GLOBALS['wpdb']->prefix );
		$db->q( 'INSERT INTO `' . $store->list_table() . "` (release_id, owner_key, state, manifest, manifest_hash, units, created, finished) VALUES ('{$id}', 'key_test', 'applied', '', '" . str_repeat( '0', 64 ) . "', '[]', UTC_TIMESTAMP(), UTC_TIMESTAMP())" );
		add_action( 'mw_history_recording', static function (): void {
			throw new \RuntimeException( 'The test made the recording fail.' );
		} );
		$tried = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$tried[] = History::recover(); // each a cron run of its own
			$GLOBALS['wpdb']->query( 'COMMIT' );
			Journal::reset();
		}
		$tries = (int) $db->one( 'SELECT history_tries FROM `' . $store->list_table() . "` WHERE release_id = '{$id}'" );
		$db->q( 'DELETE FROM `' . $store->list_table() . "` WHERE release_id = '{$id}'" );
		$db->close();
		$this->assertSame( array( 1, 1, 1, 0 ), $tried, 'three tries, then its place in recover() is free' );
		$this->assertSame( 3, $tries );
		$said = $this->entries( array( 'release' => $id ) );
		$this->assertSame( array( 'history', array( 'not_recorded' ), 'managedword' ), array( $said[0]['entity'] ?? null, $said[0]['parts'] ?? null, $said[0]['actor_type'] ?? null ), wp_json_encode( $said ) );
		$this->assertStringContainsString( $id, (string) ( get_option( Journal::PROBLEM )['why'] ?? '' ) );
	}

	public function test_pruning_goes_by_when_entries_began_never_by_their_ids(): void {
		update_option( 'mw_test_recent', 1 ); // recent, with a lower id than what follows
		Journal::flush();
		$GLOBALS['wpdb']->query( 'COMMIT' ); // the history is read on its own connection
		// A release applied 91 days ago, recorded only now (a recording redone): old entries with the newest ids.
		$id    = Ids::make( 'rel' );
		$db    = \ManagedWord\Plugin\Release\Db::open();
		$store = new \ManagedWord\Plugin\Release\Store( $db, $GLOBALS['wpdb']->prefix );
		$old   = gmdate( 'Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS );
		$db->q( 'INSERT INTO `' . $store->list_table() . "` (release_id, owner_key, state, manifest, manifest_hash, units, created, finished) VALUES ('{$id}', 'key_test', 'applied', '', '" . str_repeat( '0', 64 ) . "', '[]', '{$old}', '{$old}')" );
		$db->q( 'INSERT INTO `' . $store->changes_table() . "` (release_id, n, kind, target, before_value, after_value, state) VALUES ('{$id}', 1, 'row', 'options:999999', '{\"fingerprint\":\"" . str_repeat( 'a', 32 ) . "\",\"values\":{\"option_name\":\"mw_test_old\"}}', '{\"fingerprint\":\"" . str_repeat( 'b', 32 ) . "\",\"values\":{\"option_name\":\"mw_test_old\"}}', 'applied')" );
		History::record_release( $store, $id, null );
		$db->q( 'DELETE FROM `' . $store->changes_table() . "` WHERE release_id = '{$id}'" );
		$db->q( 'DELETE FROM `' . $store->list_table() . "` WHERE release_id = '{$id}'" );
		$db->close();
		$this->assertSame( 1, History::prune() );
		$left = array_column( $this->entries(), 'entity' );
		$this->assertContains( 'option:mw_test_recent', $left, 'what was written recently stays, whatever its id' );
		$this->assertNotContains( 'option:mw_test_old', $left );
	}

	public function test_pruning_reads_by_the_first_at_index(): void {
		global $wpdb;
		foreach ( array( History::prune_sql( gmdate( 'Y-m-d H:i:s' ) ) ) as $sql ) {
			$plan = $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A );
			$this->assertNotEmpty( $plan, $sql );
			$this->assertNotSame( 'ALL', $plan[0]['type'], "never a scan of the whole table: {$sql} " . wp_json_encode( $plan ) );
			$this->assertNotSame( 'index', $plan[0]['type'], "never a scan of a whole index: {$sql} " . wp_json_encode( $plan ) );
		}
	}

	/* ------------------------------------------------------------------------------------------ the admin screen */

	public function test_the_screen_shows_the_history_to_an_administrator_and_exports_it(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator', 'user_login' => 'ada', 'user_email' => 'ada@example.org', 'display_name' => 'Ada Admin' ) );
		wp_set_current_user( $admin );
		update_option( 'blogdescription', 'Fresh' );
		update_option( 'mw_test_formula', '=1' );
		Journal::flush();
		$GLOBALS['wpdb']->query( 'COMMIT' ); // the history is read on its own connection
		ob_start();
		Screen::page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'option:blogdescription', $html );
		$this->assertStringContainsString( 'Ada Admin (ada)', $html );
		$this->assertStringNotContainsString( 'ada@example.org', $html );
		$_GET = array( 'who' => 'person', 'kind' => 'option' );
		ob_start();
		Screen::page();
		$filtered = (string) ob_get_clean();
		$this->assertStringContainsString( 'option:blogdescription', $filtered );
		$this->assertStringNotContainsString( "user:{$admin}<", $filtered );

		$_GET      = array( 'kind' => 'option', 'action' => Screen::EXPORT, '_wpnonce' => wp_create_nonce( Screen::EXPORT ) );
		$_REQUEST  = $_GET;
		add_filter( 'mw_history_export_exits', '__return_false' );
		ob_start();
		Screen::export_request();
		$csv  = (string) ob_get_clean();
		$rows = array_map( static fn( $l ) => str_getcsv( $l, ',', '"', '' ), array_filter( explode( "\n", $csv ) ) );
		$this->assertSame( Screen::CSV, $rows[0] );
		$entities = array_column( array_slice( $rows, 1 ), 4 );
		$this->assertContains( 'option:blogdescription', $entities );
		$this->assertSame( array( 'option' ), array_values( array_unique( array_map( static fn( $e ) => explode( ':', $e )[0], $entities ) ) ), 'as filtered' );
		$this->assertStringNotContainsString( 'ada@example.org', $csv );
		$this->assertSame( "'=1", Screen::cell( '=1' ), 'a cell a spreadsheet would take as a formula is quoted' );
	}

	public function test_the_screen_and_its_export_are_refused_to_an_editor(): void {
		wp_set_current_user( $this->editor()->ID );
		try {
			ob_start();
			Screen::page();
			$this->fail( 'shown to an editor' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		} finally {
			ob_end_clean();
		}
		$_GET     = array( '_wpnonce' => wp_create_nonce( Screen::EXPORT ) );
		$_REQUEST = $_GET;
		$this->expectException( \WPDieException::class );
		Screen::export_request();
	}

	public function test_the_export_needs_its_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET     = array( '_wpnonce' => 'nope' );
		$_REQUEST = $_GET;
		$this->expectException( \WPDieException::class );
		Screen::export_request();
	}
}
