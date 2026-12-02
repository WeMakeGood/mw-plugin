<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Pull\Config;
use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Restore\Lists;
use ManagedWord\Tests\Support\Restorer;
use PHPUnit\Framework\TestCase;

/** A restore's lists, read a line at a time; the fallback's reading of wp-config.php; DB_HOST read as wpdb reads it. */
final class RestoreTest extends TestCase {

	private function list( array $lines ): string {
		$f = tempnam( sys_get_temp_dir(), 'mw-rst-' );
		file_put_contents( $f, implode( '', array_map( static fn( $l ) => ( is_string( $l ) ? $l : json_encode( $l, JSON_UNESCAPED_SLASHES ) ) . "\n", $lines ) ) );
		return $f;
	}

	private function scan( array $lines, ?int $entries = null ): ?string {
		$f = $this->list( $lines );
		try {
			$p = Lists::scan( $f, 'content', $entries ?? count( $lines ), null );
			return null === $p ? null : $p['why'];
		} finally {
			unlink( $f );
		}
	}

	public function test_a_list_in_a_depth_first_walks_byte_order_is_taken_and_each_entry_read_as_the_contract_says(): void {
		$sha   = str_repeat( 'a', 64 );
		$lines = array(
			array( 'a/', '0755' ),
			array( 'b/c.txt', 3, $sha, '0644' ),
			array( 'b/d/e.txt', 0, hash( 'sha256', '' ), '0600' ),
			array( 'b-c.txt', 1, $sha, '0644' ), // after b/…: each / is lower than any other byte
			array( array( 'base64' => base64_encode( "caf\xe9" ) ), 2, $sha, '0644' ),
		);
		$this->assertNull( $this->scan( $lines ) );
		foreach ( $lines as $l ) {
			$this->assertTrue( Contracts::get()->check( 'files/restore-list', json_decode( json_encode( $l ) ) )['ok'], json_encode( $l ) );
		}
		$e = Lists::entry( json_encode( $lines[2] ) . "\n", 2 );
		$this->assertSame( array( 'kind' => 'file', 'path' => 'b/d/e.txt', 'key' => "b\0d\0e.txt", 'size' => 0, 'sha256' => hash( 'sha256', '' ), 'mode' => '0600', 'f' => 2 ), $e );
		$this->assertSame( array( 'folder', 'a', "a\0" ), array_slice( array_values( Lists::entry( "[\"a/\",\"0755\"]\n", 0 ) ), 0, 3 ) );
		$this->assertSame( "caf\xe9", Lists::entry( json_encode( $lines[4] ) . "\n", 4 )['path'] );
		// The tests' own Backups sorts the same way.
		$sorted = $lines;
		shuffle( $sorted );
		usort( $sorted, static fn( $x, $y ) => strcmp( Restorer::key( $x ), Restorer::key( $y ) ) );
		$this->assertSame( $lines, $sorted );
	}

	public function test_a_list_out_of_order_twice_inside_a_file_or_an_empty_folder_or_malformed_is_refused_naming_its_line(): void {
		$sha = str_repeat( 'a', 64 );
		foreach ( array(
			'out of order'     => array( array( 'b-c.txt', 1, $sha, '0644' ), array( 'b/c.txt', 1, $sha, '0644' ) ),
			'twice'            => array( array( 'x', 1, $sha, '0644' ), array( 'x', 1, $sha, '0644' ) ),
			'inside a file'    => array( array( 'x', 1, $sha, '0644' ), array( 'x/y', 1, $sha, '0644' ) ),
			'a folder listed empty' => array( array( 'x/', '0755' ), array( 'x/y', 1, $sha, '0644' ) ),
			'plain relative'   => array( array( '../etc/passwd', 1, $sha, '0644' ) ),
			'leading /'        => array( array( '/etc/passwd', 1, $sha, '0644' ) ),
			'empty part'       => array( array( 'a//b', 1, $sha, '0644' ) ),
			'folder or a file' => array( array( 'x/', 1, $sha, '0644' ) ),
			'permissions'      => array( array( 'x', 1, $sha, '644' ) ),
			'SHA-256'          => array( array( 'x', 1, 'nope', '0644' ) ),
			'an entry'         => array( '{"path":"x"}' ),
		) as $why => $lines ) {
			$got = $this->scan( $lines );
			$this->assertNotNull( $got, $why );
			$this->assertStringContainsString( 'line ', $got, $why );
		}
		$this->assertStringContainsString( 'holds 1 entries, and the manifest said 2', (string) $this->scan( array( array( 'x', 1, $sha, '0644' ) ), 2 ) );
		$f = tempnam( sys_get_temp_dir(), 'mw-rst-' );
		file_put_contents( $f, json_encode( array( 'x', 1, $sha, '0644' ) ) ); // no newline at its end
		$this->assertStringContainsString( 'newline', Lists::scan( $f, 'content', 1, null )['why'] );
		unlink( $f );
	}

	public function test_on_a_case_blind_root_a_list_with_names_colliding_by_case_is_refused(): void {
		$sha = str_repeat( 'a', 64 );
		foreach ( array(
			'two files'          => array( array( 'Readme.txt', 1, $sha, '0644' ), array( 'readme.txt', 1, $sha, '0644' ) ),
			'two folders'        => array( array( 'Dir/x', 1, $sha, '0644' ), array( 'dir/y', 1, $sha, '0644' ) ),
			'a file and a folder' => array( array( 'a/b/C', 1, $sha, '0644' ), array( 'a/b/c/', '0755' ) ),
		) as $what => $lines ) {
			$f = $this->list( $lines );
			$this->assertNull( Lists::scan( $f, 'content', count( $lines ), null ), "{$what}: a case-sensitive root holds both" );
			$p = Lists::scan( $f, 'content', count( $lines ), null, true );
			unlink( $f );
			$this->assertNotNull( $p, $what );
			$this->assertStringContainsString( 'differ only by case', $p['why'], $what );
		}
		$f = $this->list( array( array( 'a/X', 1, $sha, '0644' ), array( 'b/x', 1, $sha, '0644' ) ) );
		$this->assertNull( Lists::scan( $f, 'content', 2, null, true ), 'the same name in two folders is fine' );
		unlink( $f );
	}

	public function test_the_fallback_reads_the_databases_settings_only_as_literals(): void {
		$s = Config::settings( "<?php\ndefine( 'DB_NAME', 'site' );\ndefine( 'DB_USER', 'u' );\ndefine( 'DB_PASSWORD', 'p\\'w' );\ndefine( 'DB_HOST', 'db:3307' );\n\$table_prefix = 'wp_';\nrequire_once ABSPATH . 'wp-settings.php';\n", array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'WP_CONTENT_DIR' ) );
		$this->assertSame( array( 'values' => array( 'DB_NAME' => 'site', 'DB_USER' => 'u', 'DB_PASSWORD' => "p'w", 'DB_HOST' => 'db:3307' ), 'not_literal' => array(), 'table_prefix' => 'wp_', 'followed' => true ), $s );
		$s = Config::settings( "<?php\ndefine( 'DB_NAME', getenv( 'DB' ) );\nif ( \$x ) { define( 'DB_USER', 'a' ); }\n\$table_prefix = getenv( 'P' );\nrequire __DIR__ . '/secrets.php';\n", array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD' ) );
		$this->assertSame( array( 'DB_NAME' => 'expression', 'DB_USER' => 'conditional' ), $s['not_literal'] );
		$this->assertSame( array(), $s['values'] );
		$this->assertNull( $s['table_prefix'] );
		$this->assertFalse( $s['followed'], 'an included file may set what isn\'t here' );
	}

	public function test_with_wp_config_one_level_up_the_files_a_restore_never_touches_are_found_wherever_they_sit(): void {
		$site = sys_get_temp_dir() . '/mw-rst-config-' . bin2hex( random_bytes( 4 ) );
		mkdir( "{$site}/html/wp-includes", 0755, true );
		file_put_contents( "{$site}/wp-config.php", "<?php\nrequire __DIR__ . '/html/mw-secrets.php';\ninclude_once dirname( __FILE__ ) . '/keys.php';\nrequire ABSPATH . 'extra.php';\nrequire_once ABSPATH . 'wp-settings.php';\nrequire \$dynamic;\n" );
		$real = realpath( $site );
		try {
			$got = \ManagedWord\Plugin\Restore\Run::kept_files( "{$site}/html/" );
			foreach ( array( "{$real}/html/wp-config.php", "{$real}/html/.env", "{$real}/wp-config.php", "{$real}/.env", "{$real}/html/mw-secrets.php", "{$real}/keys.php", "{$real}/html/extra.php", "{$real}/html/.maintenance" ) as $want ) {
				$this->assertContains( $want, $got );
			}
			$this->assertNotContains( "{$real}/html/wp-settings.php", $got, "WordPress's own loader is the backup's to restore" );
		} finally {
			exec( 'rm -rf ' . escapeshellarg( $site ) );
		}
	}

	public function test_db_host_is_read_as_wpdb_reads_it(): void {
		$this->assertSame( array( 'db', 3307, null, false ), Export::host( 'db:3307' ) );
		$this->assertSame( array( 'localhost', null, '/tmp/mysql.sock', false ), Export::host( 'localhost:/tmp/mysql.sock' ) );
		$this->assertSame( array( '::1', 3306, null, true ), Export::host( '[::1]:3306' ) );
		$this->assertSame( array( 'mysql', null, null, false ), Export::host( 'mysql' ) );
	}
}
