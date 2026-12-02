<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\Pull;

/**
 * Real pulls of a site with the columns and tables that broke earlier exports, loaded back into a fresh database and
 * compared row for row. The test tables are real and committed: the export reads on a connection of its own, which
 * can't see the test's own open transaction.
 */
final class PullTest extends \WP_UnitTestCase {

	use Signing;

	const TABLES = array( 'mw_t_cols', 'mw_t_composite', 'mw_t_keyless', 'mw_t_myisam', 'mw_t_secret', 'mw_t_bigkey', 'mw_t_enum', 'mw_t_broken', 'mw_t_gone' );

	private static string $copy = '';

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->make_tables();
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // the test's own writes go before the DROPs below commit anything
		foreach ( self::TABLES as $t ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" ); // phpcs:ignore
		}
		if ( '' !== self::$copy ) {
			$db = $this->connect();
			$db->query( 'DROP DATABASE IF EXISTS `' . self::$copy . '`' );
			self::$copy = '';
		}
		parent::tear_down();
	}

	private function make_tables(): void {
		global $wpdb;
		$p = $wpdb->prefix;
		foreach ( self::TABLES as $t ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$p}{$t}" ); // phpcs:ignore
		}
		$wpdb->query( "CREATE TABLE {$p}mw_t_cols ( id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, flags bit(8) NULL, wide bit(64) NULL, one bit(1) NOT NULL DEFAULT b'0', price int NOT NULL, doubled int AS (price * 2) VIRTUAL, label varchar(20) AS (CONCAT('p', price)) STORED, data varbinary(16) NULL, img blob NULL, note varchar(40) NOT NULL, email varchar(80) NULL, made datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, txt text NULL, fl float NULL ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_cols (flags, wide, one, price, data, img, note, email, made, txt, fl) VALUES
			(b'00100010', b'1000000000000000000000000000000000000000000000000000000000000001', b'1', 21, 0x00FF10, 0x89504E470D0A1A0A00, 'first', 'a@example.org', '2026-11-22 10:00:00', 'it''s a \"quote\"\\nnew line \\\\ back, ünïcødé 🙂', 1.2345678),
			(NULL, NULL, b'0', 5, '', NULL, 'second', NULL, '2026-11-22 11:00:00', NULL, 16777217),
			(NULL, NULL, b'0', 6, '', NULL, 'third', NULL, '2026-11-22 12:00:00', NULL, 3.4028235e38)" ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE {$p}mw_t_composite ( a int NOT NULL, b varchar(10) NOT NULL, v varchar(20) NULL, PRIMARY KEY (a, b) ) ENGINE=InnoDB" ); // phpcs:ignore
		$rows = array();
		foreach ( range( 1, 401 ) as $a ) {
			foreach ( array( 'x', "y''q", 'z' ) as $b ) {
				$rows[] = "({$a}, '{$b}', 'v{$a}')";
			}
		}
		$wpdb->query( "INSERT INTO {$p}mw_t_composite VALUES " . implode( ',', $rows ) ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE {$p}mw_t_keyless ( v varchar(20) NULL, n int NULL ) ENGINE=InnoDB" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_keyless VALUES " . implode( ',', array_map( static fn( $i ) => "('k" . ( $i % 50 ) . "', " . ( $i % 7 ) . ')', range( 1, 1203 ) ) ) ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE {$p}mw_t_myisam ( id int NOT NULL PRIMARY KEY, v varchar(10) ) ENGINE=MyISAM" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_myisam VALUES (1, 'm1'), (2, 'm2')" ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE {$p}mw_t_secret ( id int NOT NULL PRIMARY KEY, s varchar(40) NOT NULL ) ENGINE=InnoDB" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_secret VALUES (1, 'personal'), (2, 'data')" ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE {$p}mw_t_enum ( kind enum('zeta','alpha') NOT NULL, id int NOT NULL, PRIMARY KEY (kind, id) ) ENGINE=InnoDB" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_enum VALUES " . implode( ',', array_map( static fn( $i ) => "('zeta', {$i}),('alpha', {$i})", range( 1, 600 ) ) ) ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE {$p}mw_t_bigkey ( id bigint unsigned NOT NULL PRIMARY KEY ) ENGINE=InnoDB" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_bigkey VALUES " . implode( ',', array_map( static fn( $i ) => '(' . ( 9007199254740993 + 2 * $i ) . ')', range( 0, 1100 ) ) ) ); // phpcs:ignore
		// Rows an earlier run left committed (the keys and pulls tables aren't WordPress's, so its install leaves them).
		$wpdb->query( "DELETE FROM {$p}mw_keys" ); // phpcs:ignore
		$wpdb->query( "DELETE FROM {$p}mw_pulls" ); // phpcs:ignore
		$wpdb->query( 'COMMIT' );
	}

	private function connect( ?string $db = null ): \mysqli {
		$c = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, $db ?? DB_NAME );
		Export::prepare( $c );
		return $c;
	}

	/** Loads a pull's dump into a database of its own. */
	private function load( string $dir ): \mysqli {
		self::$copy = 'mw_copy_' . bin2hex( random_bytes( 4 ) );
		$root       = $this->connect();
		$this->assertTrue( $root->query( 'CREATE DATABASE `' . self::$copy . '` DEFAULT CHARACTER SET utf8mb4' ) );
		$copy = $this->connect( self::$copy );
		$copy->multi_query( (string) gzdecode( (string) file_get_contents( "{$dir}/database.sql.gz" ) ) );
		do {
			if ( $r = $copy->store_result() ) {
				$r->free();
			}
		} while ( $copy->more_results() && $copy->next_result() );
		$this->assertSame( 0, $copy->errno, 'The dump loads: ' . $copy->error );
		return $copy;
	}

	/** Every row of a table, sorted, generated columns included (the copy computes them again). */
	private function rows( \mysqli $db, string $table ): array {
		$rows = array_map( 'serialize', $db->query( 'SELECT * FROM `' . $table . '`' )->fetch_all( MYSQLI_ASSOC ) );
		sort( $rows );
		return $rows;
	}

	private function create( string $caller, array $args ): array {
		[ $status, $data ] = $this->call( $caller, 'pull.create', $args );
		$this->assertSame( 200, $status, wp_json_encode( $data ) );
		$this->assertSame( 'ready', $data['result']['state'], 'under the CLI the pull runs before answering: ' . ( Pull::record( $data['result']['pull'] )['why'] ?? '' ) );
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.create.response', $data['result'] )['ok'] );
		return $data['result'];
	}

	/** Every table of this install, as its rows read now. */
	private function all_rows( \mysqli $db ): array {
		$out = array();
		foreach ( $db->query( "SHOW TABLES LIKE '" . $db->real_escape_string( $GLOBALS['wpdb']->esc_like( $GLOBALS['wpdb']->prefix ) ) . "%'" )->fetch_all() as [ $t ] ) {
			$out[ $t ] = $this->rows( $db, $t );
		}
		return $out;
	}

	public function test_a_backup_pull_loads_into_a_fresh_database_row_for_row_and_its_fingerprints_match(): void {
		global $wpdb;
		$this->link();
		// The test database is wp-env's own site's: a request to it while the pull runs (WordPress rewrites a transient's
		// timeout on a page view) changes a row between the pull's moment and the read below. The live rows are read
		// before the pull too, so a row another writer changed meanwhile may hold either value; every other row must
		// be exactly live's.
		$was  = $this->all_rows( $this->connect() );
		$pull = $this->create( 'backups', array( 'level' => 'backup' ) );
		[ , $got ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$got = $got['result'];
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.get.response', $got )['ok'], wp_json_encode( $got ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $got['token'] );
		$this->assertSame( plugins_url( 'stream.php', WP_PLUGIN_DIR . '/managedword/managedword.php' ), $got['stream']['direct'], 'stream.php wherever the plugin is' );
		$this->assertStringEndsWith( '/wp-content/plugins/managedword/stream.php', $got['stream']['direct'] );
		$this->assertSame( home_url( '/' ) . '?rest_route=/managedword/v1/stream', $got['stream']['fallback'], 'the route without pretty permalinks' );
		$this->assertSame( hash( 'sha256', $got['token'] ), Pull::record( $pull['pull'] )['token_hash'], 'only the token\'s SHA-256 is kept' );
		$this->assertSame( array( $wpdb->prefix . 'mw_t_myisam' ), $got['not_consistent'] );
		[ , $again ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$this->assertArrayNotHasKey( 'token', $again['result'], 'the token is returned once' );

		$dir = Pull::dir( $pull['pull'], false );
		foreach ( array_diff( Pull::OUTPUTS, Pull::MOVE_ONLY ) as $f ) {
			$this->assertSame( hash_file( 'sha256', "{$dir}/{$f}" ), $got['files'][ $f ]['sha256'], $f );
		}
		$this->assertArrayNotHasKey( 'config.json', $got['files'], 'only a move pull carries the site\'s settings' );
		$this->assertFileDoesNotExist( "{$dir}/config.json" );
		$manifest = json_decode( (string) file_get_contents( "{$dir}/manifest.json" ) );
		$this->assertTrue( Contracts::get()->check( 'files/manifest', $manifest )['ok'], Contracts::get()->check( 'files/manifest', $manifest )['errors'] );
		$fp = json_decode( (string) file_get_contents( "{$dir}/fingerprints.json" ) );
		$this->assertTrue( Contracts::get()->check( 'files/fingerprints', $fp )['ok'], Contracts::get()->check( 'files/fingerprints', $fp )['errors'] );
		$this->assertSame( 1203, $manifest->tables->{$wpdb->prefix . 'mw_t_composite'}->rows );
		$this->assertSame( array( 'a', 'b' ), $fp->tables->{$wpdb->prefix . 'mw_t_composite'}->key );
		$this->assertCount( 1203, (array) $fp->tables->{$wpdb->prefix . 'mw_t_composite'}->rows );
		$this->assertCount( 1101, (array) $fp->tables->{$wpdb->prefix . 'mw_t_bigkey'}->rows, 'keyset bounds on a BIGINT past 2^53 skip and repeat nothing' );
		$this->assertContains( $wpdb->prefix . 'mw_t_keyless', $fp->not_fingerprinted );

		$sql = (string) gzdecode( (string) file_get_contents( "{$dir}/database.sql.gz" ) );
		$t   = $wpdb->prefix . 'mw_t_cols';
		$this->assertSame( 1, preg_match( '/^INSERT INTO `' . preg_quote( $t, '/' ) . '` \(([^)]*)\) VALUES\n(.*?);$/ms', $sql, $insert ) );
		$this->assertSame( '`id`,`flags`,`wide`,`one`,`price`,`data`,`img`,`note`,`email`,`made`,`txt`,`fl`', $insert[1], "a generated column's value is MySQL's to compute" );
		$this->assertStringContainsString( "('1',34,9223372036854775809,1,'21',0x00ff10,0x89504e470d0a1a0a00,", $insert[2], 'BIT as an unquoted number, binary as hex' );
		$this->assertStringContainsString( ",'1.2345677614212036')", $insert[2], 'a FLOAT with every digit its double needs' );
		$this->assertStringNotContainsString( 'mw_lease', $sql, 'the plugin\'s lease never travels' );

		$copy = $this->load( $dir );
		$live = $this->connect();
		$own  = static fn( array $rows ): array => array_values( array_filter( $rows, static fn( $r ) => ! preg_match( Export::OWN_OPTIONS, unserialize( $r )['option_name'] ) ) );
		foreach ( array_keys( (array) $manifest->tables ) as $table ) {
			if ( in_array( substr( $table, strlen( $wpdb->prefix ) ), Export::OWN_TABLES, true ) ) {
				$this->assertSame( array(), $this->rows( $copy, $table ), "{$table}: the plugin's own records never travel" );
				continue;
			}
			$now    = $this->rows( $live, $table );
			$before = $was[ $table ] ?? array();
			if ( $wpdb->prefix . 'options' === $table ) {
				$now    = $own( $now );
				$before = $own( $before );
			}
			$got = $this->rows( $copy, $table );
			if ( $got === $now ) {
				continue;
			}
			// Only rows another writer changed while the pull ran may differ, and each holds the value from before.
			$moved = array_merge( array_diff( $now, $before ), array_diff( $before, $now ) );
			$this->assertNotEmpty( $moved, "{$table}: the copy isn't live's, and nothing on live changed meanwhile" );
			$this->assertSame( array(), array_values( array_diff( $got, $now, $before ) ), "{$table}: a row in the copy that live never held" );
			$this->assertSame( array(), array_values( array_diff( array_diff( $now, $got ), $moved ) ), "{$table}: a row of live's, unchanged meanwhile, missing from the copy" );
			$this->assertSame( array(), array_values( array_diff( array_diff( $got, $now ), $moved ) ), "{$table}: a row in the copy that live didn't change, but differs" );
		}
		$this->assertSame( '100010', $copy->query( "SELECT BIN(flags) FROM `{$t}` WHERE id = 1" )->fetch_row()[0], 'the same bits' );
		$floats = "SELECT id, fl + 0e0 FROM `{$t}` ORDER BY id";
		$this->assertSame( $live->query( $floats )->fetch_all(), $copy->query( $floats )->fetch_all(), 'a FLOAT loads back as the same stored value' );
		$this->assertSame( 1200, $manifest->tables->{$wpdb->prefix . 'mw_t_enum'}->rows, 'an ENUM key isn\'t paged by, so no row is skipped' );

		$again = tempnam( sys_get_temp_dir(), 'fp' );
		( new Export( $copy, $wpdb->prefix ) )->run( null, $again );
		$this->assertSame( file_get_contents( "{$dir}/fingerprints.json" ), file_get_contents( $again ), "the copy's fingerprints are live's, exactly" );
		unlink( $again );

		[ , $del ] = $this->call( 'backups', 'pull.delete', array( 'pull' => $pull['pull'] ) );
		$this->assertSame( 'removed', $del['result']['outcome'] );
		$this->assertDirectoryDoesNotExist( $dir );
		[ $status, $gone ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$this->assertSame( array( 409, 'unknown_pull' ), array( $status, $gone['refused'] ) );
	}

	public function test_a_staging_pull_leaves_out_a_tables_rows_and_a_columns_values(): void {
		global $wpdb;
		$this->link();
		$pull = $this->create( 'staging', array( 'level' => 'staging', 'leave_out' => array( 'tables' => array( 'mw_t_secret' ), 'columns' => array( 'mw_t_cols' => array( 'note', 'email', 'made' ) ) ) ) );
		$dir      = Pull::dir( $pull['pull'], false );
		$manifest = json_decode( (string) file_get_contents( "{$dir}/manifest.json" ), true );
		$this->assertSame( array( 'rows' => 0, 'structure_only' => true ), $manifest['tables'][ $wpdb->prefix . 'mw_t_secret' ] );
		$this->assertSame( array( 'note', 'email', 'made' ), $manifest['tables'][ $wpdb->prefix . 'mw_t_cols' ]['columns_left_out'] );
		$this->assertFileDoesNotExist( "{$dir}/config.json", "a staging pull never carries the site's settings" );
		[ , $got ] = $this->call( 'staging', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$this->assertArrayNotHasKey( 'config.json', $got['result']['files'] );

		$copy = $this->load( $dir );
		$live = $this->connect();
		$t    = $wpdb->prefix . 'mw_t_cols';
		$this->assertSame( '0', $copy->query( "SELECT COUNT(*) FROM `{$wpdb->prefix}mw_t_secret`" )->fetch_row()[0], 'a left-out table comes as structure only' );
		$rows = $copy->query( "SELECT note, email, made FROM `{$t}` ORDER BY id" )->fetch_all( MYSQLI_ASSOC );
		$this->assertSame( '', $rows[0]['note'], 'NOT NULL with no default: the type\'s implicit default' );
		$this->assertNull( $rows[0]['email'], 'nullable with no default: NULL' );
		$this->assertNotSame( '2026-11-22 10:00:00', $rows[0]['made'], 'an expression default, evaluated once at the pull' );
		$this->assertSame( $rows[0]['made'], $rows[1]['made'], 'and the same for every row' );
		$other = 'SELECT id, BIN(flags), wide + 0, one + 0, price, doubled, label, HEX(data), HEX(img), txt FROM `' . $t . '` ORDER BY id';
		$this->assertSame( $live->query( $other )->fetch_all(), $copy->query( $other )->fetch_all(), 'the other columns as live holds them' );
		$this->assertSame( $this->rows( $live, $wpdb->prefix . 'mw_t_composite' ), $this->rows( $copy, $wpdb->prefix . 'mw_t_composite' ) );

		$again = tempnam( sys_get_temp_dir(), 'fp' );
		( new Export( $copy, $wpdb->prefix, array( 'tables' => array( 'mw_t_secret' ) ) ) )->run( null, $again );
		$this->assertSame( file_get_contents( "{$dir}/fingerprints.json" ), file_get_contents( $again ), 'left-out data is fingerprinted as exported, so the copy and live agree' );
		unlink( $again );
		Pull::delete( $pull['pull'], $this->callers['staging']['key'] );
	}

	public function test_what_a_pull_can_leave_out_is_checked(): void {
		$this->link();
		$bad = array(
			array( 'tables' => array( 'no_such_table' ) ),
			array( 'columns' => array( 'mw_t_cols' => array( 'no_such_column' ) ) ),
			array( 'columns' => array( 'mw_t_cols' => array( 'doubled' ) ) ),
			array( 'columns' => array( 'mw_t_composite' => array( 'b' ) ) ),
		);
		foreach ( $bad as $leave_out ) {
			[ $status, $data ] = $this->call( 'staging', 'pull.create', array( 'level' => 'staging', 'leave_out' => $leave_out ) );
			$this->assertSame( array( 409, 'bad_leave_out' ), array( $status, $data['refused'] ), wp_json_encode( $leave_out ) );
		}
		[ $status, $data ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'leave_out' => array( 'tables' => array( 'mw_t_secret' ) ) ) );
		$this->assertSame( array( 400, 'malformed' ), array( $status, $data['refused'] ), 'only a staging pull leaves anything out' );
		[ $status, $data ] = $this->call( 'care', 'pull.create', array( 'level' => 'backup' ) );
		$this->assertSame( 'not_allowed', $data['refused'], 'care is never allowed a pull' );
	}

	public function test_a_pull_while_the_lease_is_held_is_busy_and_a_pull_takes_and_releases_it(): void {
		$this->link();
		Lease::wordpress()->take( 'rel_1', 'release.apply', 600, time() );
		[ $status, $data ] = $this->call( 'staging', 'pull.create', array( 'level' => 'staging' ) );
		$this->assertSame( array( 409, 'busy', true ), array( $status, $data['refused'], $data['passes'] ) );
		Lease::wordpress()->release( 'rel_1' );

		$pull = $this->create( 'staging', array( 'level' => 'staging' ) );
		$this->assertNull( Lease::wordpress()->held( time() ), 'released once the pull is written' );
		Pull::delete( $pull['pull'], $this->callers['staging']['key'] );
	}

	public function test_a_running_pull_whose_lease_is_gone_has_stopped_and_cleanup_removes_old_pulls(): void {
		global $wpdb;
		$this->link();
		$wpdb->insert( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ', 'owner_key' => $this->callers['backups']['key'], 'level' => 'backup', 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ) );
		[ , $got ] = $this->call( 'backups', 'pull.get', array( 'pull' => 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ' ) );
		$this->assertSame( 'failed', $got['result']['state'] );
		$this->assertSame( array( 'stopped', true ), array( $got['result']['code'], $got['result']['passes'] ), 'a pull that died passes with time' );
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.get.response', $got['result'] )['ok'] );
		$dir = Pull::dir( 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ', true );
		touch( $dir, time() - 2 * DAY_IN_SECONDS );
		$this->assertSame( 1, Pull::cleanup() );
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertNull( Pull::record( 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ' ) );
	}

	public function test_a_pull_belongs_to_its_key_and_each_caller_pulls_at_its_own_level(): void {
		$this->link();
		[ $status, $data ] = $this->call( 'staging', 'pull.create', array( 'level' => 'backup' ) );
		$this->assertSame( array( 409, 'not_allowed' ), array( $status, $data['refused'] ) );
		[ , $data ] = $this->call( 'hosting', 'pull.create', array( 'level' => 'staging' ) );
		$this->assertSame( 'not_allowed', $data['refused'] );
		$pull = $this->create( 'backups', array( 'level' => 'backup' ) );
		[ $status, $data ] = $this->call( 'staging', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$this->assertSame( array( 409, 'unknown_pull' ), array( $status, $data['refused'] ), 'another key is told there is no such pull' );
		[ $status, $data ] = $this->call( 'staging', 'pull.delete', array( 'pull' => $pull['pull'] ) );
		[ , $none ]         = $this->call( 'staging', 'pull.delete', array( 'pull' => 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ' ) );
		$this->assertSame( array( 200, 'already_gone' ), array( $status, $data['result']['outcome'] ), 'another key\'s pull is answered as one that isn\'t there' );
		$this->assertSame( $none['result']['outcome'], $data['result']['outcome'] );
		$this->assertNotNull( Pull::record( $pull['pull'] ), 'and left as it is' );
		[ , $data ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$this->assertSame( 'ready', $data['result']['state'] );
		Pull::delete( $pull['pull'], $this->callers['backups']['key'] );
	}

	public function test_a_lost_token_is_replaced_and_of_two_renewals_at_once_one_wins(): void {
		$this->link();
		$pull       = $this->create( 'backups', array( 'level' => 'backup' ) );
		[ , $first ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'] ) );
		[ , $plain ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$this->assertArrayNotHasKey( 'token', $plain['result'] );
		[ , $renewed ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'], 'renew_token' => true ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $renewed['result']['token'] );
		$this->assertNotSame( $first['result']['token'], $renewed['result']['token'] );
		$this->assertSame( hash( 'sha256', $renewed['result']['token'] ), Pull::record( $pull['pull'] )['token_hash'], 'the old token\'s hash is gone' );
		// Two renewals that both read the hash before either wrote: only the first swap takes.
		$read = Pull::record( $pull['pull'] )['token_hash'];
		$this->assertNotNull( Pull::issue( $pull['pull'], $read ) );
		$this->assertNull( Pull::issue( $pull['pull'], $read ) );
		Pull::delete( $pull['pull'], $this->callers['backups']['key'] );
	}

	public function test_a_pull_deleted_while_it_runs_stays_deleted_and_a_pull_that_lost_its_lease_writes_nothing(): void {
		global $wpdb;
		$roots  = \ManagedWord\Plugin\Pull\Layout::current();
		$mark   = \ManagedWord\Plugin\Changes::current();
		$id     = 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ';
		// Deleted part-way: the record is gone when the run ends, so its outputs go too.
		$wpdb->insert( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => $id, 'owner_key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV', 'level' => 'backup', 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertSame( 'removed', Pull::delete( $id, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV' )['outcome'], 'its lease is gone, so it can be deleted' );
		$this->assertSame( 'deleted', Pull::run( $id, 'backup', array(), $roots, $mark ) );
		$this->assertDirectoryDoesNotExist( Pull::dir( $id, false ) );
		$this->assertNull( Pull::record( $id ) );
		// Another holder has the lease by the end: the pull fails and leaves nothing.
		$wpdb->insert( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => $id, 'owner_key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV', 'level' => 'backup', 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s' ) ) );
		Lease::wordpress()->take( 'rel_1', 'release.apply', 600, time() );
		$this->assertSame( 'failed', Pull::run( $id, 'backup', array(), $roots, $mark ) );
		$this->assertStringContainsString( 'lost the site\'s lease', Pull::record( $id )['why'] );
		$this->assertDirectoryDoesNotExist( Pull::dir( $id, false ) );
		Lease::wordpress()->release( 'rel_1' );
		// A running pull whose lease is still held can't be deleted.
		Lease::wordpress()->take( $id, 'pull.create', 600, time() );
		$wpdb->update( $wpdb->prefix . 'mw_pulls', array( 'state' => 'running' ), array( 'pull_id' => $id ) );
		try {
			Pull::delete( $id, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV' );
			$this->fail( 'A running pull was deleted.' );
		} catch ( \ManagedWord\Plugin\Refusal $r ) {
			$this->assertSame( 'busy', $r->refused );
		}
		Lease::wordpress()->release( $id );
	}

	public function test_a_failed_pull_leaves_no_partial_outputs_and_names_no_paths(): void {
		global $wpdb;
		if ( ! $wpdb->get_var( "SELECT 1 FROM information_schema.engines WHERE engine = 'MRG_MyISAM' AND support IN ('YES','DEFAULT')" ) ) {
			$this->markTestSkipped( 'This server has no MERGE engine to make a table that fails to read.' );
		}
		$p = $wpdb->prefix;
		$wpdb->query( "CREATE TABLE {$p}mw_t_gone ( id int ) ENGINE=MyISAM" ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE {$p}mw_t_broken ( id int ) ENGINE=MRG_MyISAM UNION=({$p}mw_t_gone)" ); // phpcs:ignore
		$wpdb->query( "DROP TABLE {$p}mw_t_gone" ); // phpcs:ignore: a table that exists but can't be read
		$this->link();
		[ , $data ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup' ) );
		$this->assertSame( 'failed', $data['result']['state'] );
		$this->assertSame( array( 'database', false ), array( $data['result']['code'], $data['result']['passes'] ), 'a table MySQL won\'t read' );
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.create.response', $data['result'] )['ok'] );
		$this->assertDirectoryDoesNotExist( Pull::dir( $data['result']['pull'], false ), 'the partial dump is removed' );
		$why = Pull::record( $data['result']['pull'] )['why'];
		$this->assertStringContainsString( 'mw_t_broken', $why );
		$this->assertStringNotContainsString( '/', $why, 'no path in the reason' );
	}

	public function test_a_disk_that_fills_up_fails_the_export(): void {
		$db = $this->connect();
		try {
			( new Export( $db, $GLOBALS['wpdb']->prefix ) )->run( '/dev/full', tempnam( sys_get_temp_dir(), 'fp' ) );
			$this->fail( 'A dump written to a full disk passed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'database.sql.gz', $e->getMessage() );
			$this->assertSame( 'write_failed', \ManagedWord\Plugin\Pull\Failure::code( $e ) );
		}
		try {
			( new Export( $this->connect(), $GLOBALS['wpdb']->prefix ) )->run( null, '/dev/full' );
			$this->fail( 'Fingerprints written to a full disk passed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'fingerprints.json', $e->getMessage() );
		}
	}

	public function test_a_read_cut_off_part_way_fails_the_export(): void {
		$root = $this->connect();
		$name = 'mw_kill_' . bin2hex( random_bytes( 4 ) );
		$root->query( "CREATE DATABASE `{$name}`" );
		try {
			$db = $this->connect( $name );
			$db->query( 'CREATE TABLE wp_wide ( v text ) ENGINE=InnoDB' );
			$row = "('" . str_repeat( 'x', 2000 ) . "')";
			for ( $i = 0; $i < 20; $i++ ) {
				$db->query( 'INSERT INTO wp_wide VALUES ' . implode( ',', array_fill( 0, 1000, $row ) ) );
			}
			$thread = $db->thread_id;
			$killed = false;
			$kill   = static function () use ( $root, $thread, &$killed ): void {
				if ( ! $killed ) {
					$killed = true;
					$root->query( "KILL QUERY {$thread}" );
				}
			};
			try {
				( new Export( $db, 'wp_', array(), \Closure::fromCallable( $kill ) ) )->run( null, tempnam( sys_get_temp_dir(), 'fp' ) );
				$this->fail( 'A read cut off part-way ended as if the table were done.' );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( 'stopped part-way', $e->getMessage() );
				$this->assertSame( 'read_cut_off', \ManagedWord\Plugin\Pull\Failure::code( $e ) );
			}
		} finally {
			$root->query( "DROP DATABASE IF EXISTS `{$name}`" );
		}
	}

	public function test_own_code_and_file_leave_outs_come_from_the_caller(): void {
		$this->link();
		$own  = array( 'content:plugins/managedword/src', 'content:themes/no-such-theme', 'wordpress:wp-content/plugins/managedword/src' );
		$pull = $this->create( 'backups', array( 'level' => 'backup', 'own' => $own, 'leave_out_files' => array( 'wordpress:wp-config.php', 'content:plugins/managedword/node_modules/', 'uploads:nothing-here/' ) ) );
		$dir  = Pull::dir( $pull['pull'], false );
		$m    = json_decode( (string) file_get_contents( "{$dir}/manifest.json" ), true );
		$this->assertSame( \ManagedWord\Plugin\Pull\OwnCode::hash( WP_CONTENT_DIR . '/plugins/managedword/src' ), $m['own']['content:plugins/managedword/src'] );
		$this->assertSame( array( 'missing' => true ), $m['own']['content:themes/no-such-theme'] );
		$this->assertSame( $m['own']['content:plugins/managedword/src'], $m['own']['wordpress:wp-content/plugins/managedword/src'] );
		$this->assertSame( array( 'wordpress' => array(), 'content' => array( 'within' => array( 'root' => 'wordpress', 'path' => 'wp-content/' ) ), 'uploads' => array( 'within' => array( 'root' => 'content', 'path' => 'uploads/' ) ) ), $m['roots'] );
		$this->assertSame( 2, $m['files']['left_out']['leave_out_files'] );
		$this->assertSame( array( 'uploads:nothing-here/' ), $m['leave_out_files_unmatched'] );
		$names = array_map( static fn( $e ) => "{$e[0]}:{$e[1]}", json_decode( (string) file_get_contents( "{$dir}/files.json" ), true ) );
		$this->assertNotContains( 'wordpress:wp-config.php', $names );
		$this->assertContains( 'content:plugins/managedword/stream.php', $names );
		$this->assertEmpty( preg_grep( '#^wordpress:wp-content/#', $names ), 'the content root is listed as itself, not inside WordPress\'s' );
		Pull::delete( $pull['pull'], $this->callers['backups']['key'] );
	}

	public function test_a_pull_that_outlives_its_lease_or_sees_the_site_change_is_never_ready(): void {
		global $wpdb;
		$roots = \ManagedWord\Plugin\Pull\Layout::current();
		$id    = 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ';
		$mark  = \ManagedWord\Plugin\Changes::current();
		$row   = array( 'pull_id' => $id, 'owner_key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV', 'level' => 'backup', 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s' ) );
		// Its lease ran out before it finished: it may not take it back.
		$wpdb->insert( $wpdb->prefix . 'mw_pulls', $row );
		Lease::wordpress()->take( $id, 'pull.create', 1, time() - 100 );
		$this->assertSame( 'failed', Pull::run( $id, 'backup', array(), $roots, $mark ) );
		$this->assertStringContainsString( 'lost the site\'s lease', Pull::record( $id )['why'] );
		$this->assertSame( 'lease_lost', Pull::record( $id )['code'] );
		$this->assertNull( Lease::wordpress()->held( time() ) );
		// The site changed while it ran.
		$wpdb->delete( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => $id ) );
		$wpdb->insert( $wpdb->prefix . 'mw_pulls', $row );
		Lease::wordpress()->take( $id, 'pull.create', 300, time() );
		do_action( \ManagedWord\Plugin\Changes::ACTION );
		$this->assertSame( 'failed', Pull::run( $id, 'backup', array(), $roots, $mark ) );
		$this->assertStringContainsString( 'changed while the pull ran', Pull::record( $id )['why'] );
		$this->assertSame( 'site_changed', Pull::record( $id )['code'] );
		$got = Pull::get( $id, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV' );
		$this->assertSame( array( 'site_changed', true ), array( $got['code'], $got['passes'] ) );
		$this->assertDirectoryDoesNotExist( Pull::dir( $id, false ) );
	}

	public function test_the_change_mark_is_never_empty_for_a_pull_and_an_empty_one_matches_nothing(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", \ManagedWord\Plugin\Changes::OPTION ) ); // as after a restore from a pull
		$this->assertSame( '', \ManagedWord\Plugin\Changes::mark() );
		$this->assertFalse( \ManagedWord\Plugin\Changes::unchanged( '' ), 'an empty mark matches nothing' );
		$this->link();
		$pull = $this->create( 'backups', array( 'level' => 'backup' ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', Pull::record( $pull['pull'] )['change_mark'] );
		$this->assertSame( \ManagedWord\Plugin\Changes::mark(), Pull::record( $pull['pull'] )['change_mark'] );
		$was = \ManagedWord\Plugin\Changes::mark();
		get_option( \ManagedWord\Plugin\Changes::OPTION ); // cached
		\ManagedWord\Plugin\Changes::raise();
		$this->assertNotSame( $was, get_option( \ManagedWord\Plugin\Changes::OPTION ), 'the cache is cleared too' );
		Pull::delete( $pull['pull'], $this->callers['backups']['key'] );
	}

	public function test_pull_create_answers_failed_with_a_reason_when_the_database_refuses(): void {
		$this->link();
		$GLOBALS['wpdb']->suppress_errors( true ); // the errors below are the test's own
		$break = static fn( string $q ): string => str_starts_with( $q, 'INSERT INTO `' . $GLOBALS['wpdb']->prefix . 'mw_pulls`' ) ? 'INSERT INTO mw_no_such_table VALUES (1)' : $q;
		add_filter( 'query', $break );
		[ $status, $data ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup' ) );
		remove_filter( 'query', $break );
		$this->assertSame( array( 200, 'failed' ), array( $status, $data['result']['state'] ) );
		$this->assertStringContainsString( "record couldn't be written", $data['result']['why'] );
		$this->assertSame( array( 'database', false ), array( $data['result']['code'], $data['result']['passes'] ) );
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.create.response', $data['result'] )['ok'] );
		$this->assertNull( Lease::wordpress()->held( time() ), 'the lease is given back' );

		$break = static fn( string $q ): string => str_contains( $q, "SET `state` = 'ready'" ) ? 'UPDATE mw_no_such_table SET x = 1' : $q;
		add_filter( 'query', $break );
		[ $status, $data ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup' ) );
		remove_filter( 'query', $break );
		$this->assertSame( array( 200, 'failed' ), array( $status, $data['result']['state'] ) );
		$this->assertStringContainsString( "record couldn't be updated", $data['result']['why'] );
		$this->assertSame( 'database', $data['result']['code'] );
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.create.response', $data['result'] )['ok'] );
		$this->assertDirectoryDoesNotExist( Pull::dir( $data['result']['pull'], false ) );
		$GLOBALS['wpdb']->suppress_errors( false );
	}

	public function test_a_retried_request_gets_its_own_pull_never_a_second_or_busy(): void {
		global $wpdb;
		$this->link();
		$count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mw_pulls" ); // phpcs:ignore
		// While the first is still running (under FPM a retry can arrive mid-pull): the same pull, running, not busy.
		$id = 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ';
		$wpdb->insert( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => $id, 'owner_key' => $this->callers['backups']['key'], 'level' => 'backup', 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s' ), 'request_key' => 'retry-while-running-01', 'request_hash' => Pull::args_hash( array( 'level' => 'backup' ) ) ) );
		Lease::wordpress()->take( $id, 'pull.create', 300, time() );
		$before = $count();
		[ $status, $data ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'retry-while-running-01' ) );
		$this->assertSame( array( 200, array( 'pull' => $id, 'state' => 'running' ) ), array( $status, $data['result'] ) );
		$this->assertSame( $before, $count(), 'no second pull' );
		[ , $other ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'another-request-0001' ) );
		$this->assertSame( 'busy', $other['refused'], 'another request still finds the site busy' );
		Lease::wordpress()->release( $id );
		$wpdb->delete( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => $id ) );

		// After it's ready: the same pull, ready, and its token still waiting for pull.get.
		[ , $first ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'retry-after-ready-001' ) );
		$this->assertSame( 'ready', $first['result']['state'] );
		$before = $count();
		[ , $again ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'retry-after-ready-001' ) );
		$this->assertSame( $first['result'], $again['result'] );
		$this->assertSame( $before, $count() );
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.create.response', $again['result'] )['ok'] );
		[ , $got ] = $this->call( 'backups', 'pull.get', array( 'pull' => $first['result']['pull'] ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $got['result']['token'] ?? '', 'a retry never takes the token' );

		// Another caller's key with the same request key: its own pull.
		[ , $theirs ] = $this->call( 'staging', 'pull.create', array( 'level' => 'staging', 'request' => 'retry-after-ready-001' ) );
		$this->assertNotSame( $first['result']['pull'], $theirs['result']['pull'] );

		// After a day the request key names a new pull.
		$wpdb->update( $wpdb->prefix . 'mw_pulls', array( 'created' => gmdate( 'Y-m-d H:i:s', time() - 86401 ) ), array( 'pull_id' => $first['result']['pull'] ) );
		[ , $later ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'retry-after-ready-001' ) );
		$this->assertNotSame( $first['result']['pull'], $later['result']['pull'] );
		foreach ( array( $first, $later ) as $p ) {
			Pull::delete( $p['result']['pull'], $this->callers['backups']['key'] );
		}
		Pull::delete( $theirs['result']['pull'], $this->callers['staging']['key'] );
	}

	/** Behind a proxy that ends TLS, is_ssl() is false; the stream's addresses still take the site's https. */
	public function test_the_stream_addresses_take_the_sites_scheme_not_the_requests(): void {
		// wp-env defines WP_SITEURL and WP_HOME, which win over the options; filter what the site reads instead.
		$https = static fn( $v ) => preg_replace( '#^http://#', 'https://', (string) $v );
		add_filter( 'option_siteurl', $https, 99 );
		add_filter( 'option_home', $https, 99 );
		unset( $_SERVER['HTTPS'] );
		$_SERVER['SERVER_PORT'] = '80';
		try {
			$this->assertFalse( is_ssl() );
			$this->assertStringStartsWith( 'http://', plugins_url( 'stream.php', WP_PLUGIN_DIR . '/managedword/managedword.php' ), 'what the request alone would give' );
			$urls = Pull::stream_urls();
			$this->assertStringStartsWith( 'https://', $urls['direct'] );
			$this->assertStringEndsWith( '/wp-content/plugins/managedword/stream.php', $urls['direct'] );
			$this->assertSame( $https( get_option( 'home' ) ) . '/?rest_route=/managedword/v1/stream', $urls['fallback'] );
			$this->assertStringStartsWith( 'https://', $urls['fallback'] );
		} finally {
			remove_filter( 'option_siteurl', $https, 99 );
			remove_filter( 'option_home', $https, 99 );
		}
	}

	/** An upgrade retires every pull an older version made: its outputs go, and the caller is told to pull again. */
	public function test_an_upgrade_retires_the_pulls_an_older_version_made(): void {
		global $wpdb;
		$this->link();
		$ready = $this->create( 'backups', array( 'level' => 'backup' ) )['pull'];
		$this->call( 'backups', 'pull.get', array( 'pull' => $ready ) ); // its token issued
		$running = 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ';
		$wpdb->insert( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => $running, 'owner_key' => $this->callers['backups']['key'], 'level' => 'backup', 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertDirectoryExists( Pull::dir( $ready, false ) );
		update_option( \ManagedWord\Plugin\Schema::OPTION, 4 ); // as an older version left it
		\ManagedWord\Plugin\Schema::upgrade();
		$this->assertSame( \ManagedWord\Plugin\Schema::VERSION, (int) get_option( \ManagedWord\Plugin\Schema::OPTION ) );
		foreach ( array( $ready, $running ) as $id ) {
			$p = Pull::record( $id );
			$this->assertSame( array( 'failed', 'stopped', null ), array( $p['state'], $p['code'], $p['token_hash'] ), $id );
		}
		$this->assertDirectoryDoesNotExist( Pull::dir( $ready, false ) );
		[ , $got ] = $this->call( 'backups', 'pull.get', array( 'pull' => $ready ) );
		$this->assertSame( array( 'failed', 'stopped', true ), array( $got['result']['state'], $got['result']['code'], $got['result']['passes'] ) );
		// Activating the same version again retires nothing.
		$fresh = $this->create( 'backups', array( 'level' => 'backup' ) )['pull'];
		\ManagedWord\Plugin\Schema::install();
		$this->assertSame( 'ready', Pull::record( $fresh )['state'] );
		Pull::delete( $fresh, $this->callers['backups']['key'] );
	}

	/** An upgrade whose ALTER didn't take isn't marked done: it says why, and the next boot tries again. */
	public function test_an_upgrade_that_didnt_take_is_retried_and_says_why(): void {
		global $wpdb;
		$schema = \ManagedWord\Plugin\Schema::class;
		// Dropped by copying the table, not instantly: MariaDB keeps an instantly dropped column in the table's metadata
		// until it's rebuilt, so dropping and adding it back on every run (wp-env's database persists) builds up until
		// the drop is refused as "Row size too large".
		$this->assertNotFalse( $wpdb->query( "ALTER TABLE {$wpdb->prefix}mw_pulls DROP COLUMN code, ALGORITHM=COPY" ), $wpdb->last_error ); // phpcs:ignore
		add_filter( 'dbdelta_queries', '__return_empty_array' ); // as if the ALTER were refused
		try {
			update_option( $schema::OPTION, 4 );
			$schema::upgrade();
			$this->assertSame( 4, (int) get_option( $schema::OPTION ), 'not marked done' );
			$this->assertSame( "The table {$wpdb->prefix}mw_pulls lacks the column code.", get_option( $schema::PROBLEM ) );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			ob_start();
			\ManagedWord\Plugin\Admin::page();
			$page = (string) ob_get_clean();
			$this->assertStringContainsString( 'lacks the column code', $page );
			$this->assertStringNotContainsString( ABSPATH, $page );
		} finally {
			remove_filter( 'dbdelta_queries', '__return_empty_array' );
		}
		$schema::upgrade(); // the next boot
		// The DDL above committed the test's transaction part-way (the version set back to 4 among it); commit the repaired
		// state too, or the rollback at the end would leave 4 behind for every later test and the web container.
		$wpdb->query( 'COMMIT' );
		$this->assertSame( $schema::VERSION, (int) get_option( $schema::OPTION ) );
		$this->assertFalse( get_option( $schema::PROBLEM ) );
		$this->assertContains( 'code', $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}mw_pulls", 0 ) ); // phpcs:ignore
	}

	/** A request finding the site busy with something else is told so at once, without waiting for a pull of its own. */
	public function test_a_request_is_answered_busy_at_once_when_the_lease_isnt_its_own_pull(): void {
		global $wpdb;
		$this->link();
		foreach ( array( 'release' => array( 'rel_1', 'release.apply', false ), 'another pull' => array( 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ', 'pull.create', true ) ) as $what => [ $holder, $op, $record ] ) {
			if ( $record ) {
				$wpdb->insert( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => $holder, 'owner_key' => $this->callers['staging']['key'], 'level' => 'staging', 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s' ) ) );
			}
			Lease::wordpress()->take( $holder, $op, 300, time() );
			$t = microtime( true );
			[ $status, $data ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'busy-at-once-request-' . strlen( $what ) ) );
			$this->assertSame( array( 409, 'busy' ), array( $status, $data['refused'] ), $what );
			$this->assertLessThan( 0.3, microtime( true ) - $t, "{$what}: no wait" );
			Lease::wordpress()->release( $holder );
		}
	}

	public function test_a_request_key_names_its_arguments_and_compares_exactly(): void {
		$this->link();
		$args = array( 'level' => 'backup', 'leave_out_files' => array( 'wordpress:wp-config.php', 'content:cache/' ), 'request' => 'keyed-by-args-00001' );
		[ , $first ] = $this->call( 'backups', 'pull.create', $args );
		$this->assertSame( 'ready', $first['result']['state'] );
		// The same arguments in another order: the same request.
		[ , $same ] = $this->call( 'backups', 'pull.create', array( 'request' => 'keyed-by-args-00001', 'leave_out_files' => array( 'content:cache/', 'wordpress:wp-config.php' ), 'level' => 'backup' ) );
		$this->assertSame( $first['result']['pull'], $same['result']['pull'] );
		// The same key with other arguments: refused, never answered with the pull made for the first.
		[ $status, $other ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'keyed-by-args-00001' ) );
		$this->assertSame( array( 409, 'request_reused', false ), array( $status, $other['refused'], $other['passes'] ) );
		$this->assertTrue( Contracts::get()->check( 'roles/live/refusal', $other )['ok'] );
		// A key that differs only by case is another key.
		[ , $upper ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'KEYED-BY-ARGS-00001' ) );
		$this->assertSame( 'ready', $upper['result']['state'] );
		$this->assertNotSame( $first['result']['pull'], $upper['result']['pull'] );
		foreach ( array( $first, $upper ) as $p ) {
			Pull::delete( $p['result']['pull'], $this->callers['backups']['key'] );
		}
	}

	/** Two retries at once: the second's insert meets the unique key; that's handled, and wpdb prints nothing. */
	public function test_a_duplicate_request_key_is_handled_quietly(): void {
		global $wpdb;
		$this->link();
		[ , $first ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'two-at-once-000001' ) );
		// The second request's first lookup misses (as if the first's record weren't written yet), so it inserts.
		$missed = false;
		$miss   = static function ( string $q ) use ( &$missed ): string {
			if ( ! $missed && str_contains( $q, 'mw_pulls WHERE owner_key' ) && str_contains( $q, 'two-at-once-000001' ) ) {
				$missed = true;
				return $q . ' AND 1 = 0';
			}
			return $q;
		};
		add_filter( 'query', $miss );
		$shown = $wpdb->show_errors( true ); // as WP_DEBUG_DISPLAY has it
		ob_start();
		try {
			[ $status, $second ] = $this->call( 'backups', 'pull.create', array( 'level' => 'backup', 'request' => 'two-at-once-000001' ) );
		} finally {
			$printed = (string) ob_get_clean();
			$wpdb->show_errors( $shown );
			remove_filter( 'query', $miss );
		}
		$this->assertTrue( $missed );
		$this->assertSame( '', $printed, 'wpdb printed nothing' );
		$this->assertSame( array( 200, $first['result'] ), array( $status, $second['result'] ), 'the first request\'s pull, not a second' );
		Pull::delete( $first['result']['pull'], $this->callers['backups']['key'] );
	}

	public function test_the_keys_are_a_table_made_at_activation(): void {
		global $wpdb;
		$this->assertSame( $wpdb->prefix . 'mw_keys', $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'mw_keys' ) ) );
		$this->assertFalse( get_option( 'mw_keys' ) );
		$this->assertSame( \ManagedWord\Plugin\Schema::VERSION, (int) get_option( \ManagedWord\Plugin\Schema::OPTION ) );
	}
}
