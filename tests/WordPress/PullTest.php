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

	const TABLES = array( 'mw_t_cols', 'mw_t_composite', 'mw_t_keyless', 'mw_t_myisam', 'mw_t_secret', 'mw_t_bigkey' );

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
		$wpdb->query( "CREATE TABLE {$p}mw_t_cols ( id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, flags bit(8) NULL, wide bit(64) NULL, one bit(1) NOT NULL DEFAULT b'0', price int NOT NULL, doubled int AS (price * 2) VIRTUAL, label varchar(20) AS (CONCAT('p', price)) STORED, data varbinary(16) NULL, img blob NULL, note varchar(40) NOT NULL, email varchar(80) NULL, made datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, txt text NULL ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$p}mw_t_cols (flags, wide, one, price, data, img, note, email, made, txt) VALUES
			(b'00100010', b'1000000000000000000000000000000000000000000000000000000000000001', b'1', 21, 0x00FF10, 0x89504E470D0A1A0A00, 'first', 'a@example.org', '2026-11-22 10:00:00', 'it''s a \"quote\"\\nnew line \\\\ back, ünïcødé 🙂'),
			(NULL, NULL, b'0', 5, '', NULL, 'second', NULL, '2026-11-22 11:00:00', NULL)" ); // phpcs:ignore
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

	public function test_a_backup_pull_loads_into_a_fresh_database_row_for_row_and_its_fingerprints_match(): void {
		global $wpdb;
		$this->link();
		$pull = $this->create( 'backups', array( 'level' => 'backup' ) );
		[ , $got ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$got = $got['result'];
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.get.response', $got )['ok'], wp_json_encode( $got ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $got['token'] );
		$this->assertSame( hash( 'sha256', $got['token'] ), Pull::record( $pull['pull'] )['token_hash'], 'only the token\'s SHA-256 is kept' );
		$this->assertSame( array( $wpdb->prefix . 'mw_t_myisam' ), $got['not_consistent'] );
		[ , $again ] = $this->call( 'backups', 'pull.get', array( 'pull' => $pull['pull'] ) );
		$this->assertArrayNotHasKey( 'token', $again['result'], 'the token is returned once' );

		$dir = Pull::dir( $pull['pull'], false );
		foreach ( Pull::OUTPUTS as $f ) {
			$this->assertSame( hash_file( 'sha256', "{$dir}/{$f}" ), $got['files'][ $f ]['sha256'], $f );
		}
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
		$this->assertSame( '`id`,`flags`,`wide`,`one`,`price`,`data`,`img`,`note`,`email`,`made`,`txt`', $insert[1], "a generated column's value is MySQL's to compute" );
		$this->assertStringContainsString( "('1',34,9223372036854775809,1,'21',0x00ff10,0x89504e470d0a1a0a00,", $insert[2], 'BIT as an unquoted number, binary as hex' );
		$this->assertStringNotContainsString( 'mw_lease', $sql, 'the plugin\'s lease never travels' );

		$copy = $this->load( $dir );
		$live = $this->connect();
		foreach ( array_keys( (array) $manifest->tables ) as $table ) {
			if ( $wpdb->prefix . 'mw_pulls' === $table ) {
				$this->assertSame( array(), $this->rows( $copy, $table ) );
				continue;
			}
			$want = $this->rows( $live, $table );
			if ( $wpdb->prefix . 'options' === $table ) {
				$want = array_values( array_filter( $want, static fn( $r ) => ! preg_match( Export::OWN_OPTIONS, unserialize( $r )['option_name'] ) ) );
			}
			$this->assertSame( $want, $this->rows( $copy, $table ), $table );
		}
		$this->assertSame( '100010', $copy->query( "SELECT BIN(flags) FROM `{$t}` WHERE id = 1" )->fetch_row()[0], 'the same bits' );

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
		Pull::delete( $pull['pull'] );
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
		[ $status, $data ] = $this->call( 'staging', 'pull.create', array( 'level' => 'backup' ) );
		$this->assertSame( array( 409, 'busy', true ), array( $status, $data['refused'], $data['passes'] ) );
		Lease::wordpress()->release( 'rel_1' );

		$pull = $this->create( 'staging', array( 'level' => 'backup' ) );
		$this->assertNull( Lease::wordpress()->held( time() ), 'released once the pull is written' );
		Pull::delete( $pull['pull'] );
	}

	public function test_a_running_pull_whose_lease_is_gone_has_stopped_and_cleanup_removes_old_pulls(): void {
		global $wpdb;
		$this->link();
		$wpdb->insert( $wpdb->prefix . 'mw_pulls', array( 'pull_id' => 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ', 'level' => 'backup', 'state' => 'running', 'created' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ) );
		[ , $got ] = $this->call( 'backups', 'pull.get', array( 'pull' => 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ' ) );
		$this->assertSame( 'failed', $got['result']['state'] );
		$dir = Pull::dir( 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ', true );
		touch( $dir, time() - 2 * DAY_IN_SECONDS );
		$this->assertSame( 1, Pull::cleanup() );
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertNull( Pull::record( 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ' ) );
	}

	public function test_the_keys_are_a_table_made_at_activation(): void {
		global $wpdb;
		$this->assertSame( $wpdb->prefix . 'mw_keys', $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'mw_keys' ) ) );
		$this->assertFalse( get_option( 'mw_keys' ) );
		$this->assertSame( \ManagedWord\Plugin\Schema::VERSION, (int) get_option( \ManagedWord\Plugin\Schema::OPTION ) );
	}
}
