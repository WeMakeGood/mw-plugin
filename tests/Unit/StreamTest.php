<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Stream\Stream;
use ManagedWord\Tests\Support\StreamReader;
use PHPUnit\Framework\TestCase;

final class StreamTest extends TestCase {

	const PULL = 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ';

	private string $tmp;
	private string $root;
	private string $dir;

	protected function setUp(): void {
		$this->tmp  = sys_get_temp_dir() . '/mw-stream-' . bin2hex( random_bytes( 4 ) );
		$this->root = "{$this->tmp}/site";
		$this->dir  = "{$this->tmp}/private/pull-" . self::PULL;
		mkdir( "{$this->root}/wp-content/uploads/empty", 0755, true );
		mkdir( "{$this->root}/wp-content/plugins/own/.git", 0755, true );
		mkdir( $this->dir, 0700, true );
		file_put_contents( "{$this->root}/index.php", "<?php\n" );
		file_put_contents( "{$this->root}/wp-config.php", "<?php // secrets\n" );
		file_put_contents( "{$this->root}/wp-content/uploads/big.bin", random_bytes( 5000 ) );
		file_put_contents( "{$this->root}/wp-content/uploads/zero.txt", '' );
		file_put_contents( "{$this->root}/wp-content/plugins/own/own.php", "<?php // own\n" );
		file_put_contents( "{$this->root}/wp-content/plugins/own/.git/HEAD", "ref\n" );
		file_put_contents( "{$this->root}/wp-content/debug.log", "log\n" );
		file_put_contents( "{$this->tmp}/outside.txt", 'outside' );
		symlink( "{$this->tmp}/outside.txt", "{$this->root}/link.txt" );
		[ $list ] = FileList::walk( $this->root );
		file_put_contents( "{$this->dir}/files.json", json_encode( $list ) );
		foreach ( array( 'database.sql.gz', 'fingerprints.json', 'manifest.json' ) as $f ) {
			file_put_contents( "{$this->dir}/{$f}", random_bytes( 300 ) );
		}
	}

	protected function tearDown(): void {
		PrivateDir::remove_tree( $this->tmp );
	}

	/** A stream whose clock moves a second each time it's read, so a budget of n seconds allows about n parts. */
	private function answer( array $req, int $part_max = 1000 ): string {
		$out    = '';
		$t      = 0.0;
		$stream = new Stream( static function ( int $status ) {}, static function ( string $s ) use ( &$out ) { $out .= $s; }, static function () use ( &$t ) { return $t++; } );
		$stream->part_max = $part_max;
		$stream->send( $req, $this->dir, $this->root );
		return $out;
	}

	public function test_the_file_list_leaves_out_config_logs_history_links_and_lists_empty_folders(): void {
		$list  = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$paths = array_column( $list, 0 );
		$this->assertSame( array( 'index.php', 'wp-content/plugins/own/own.php', 'wp-content/uploads/big.bin', 'wp-content/uploads/empty/', 'wp-content/uploads/zero.txt' ), $paths );
		$this->assertSame( array( 'wp-content/uploads/big.bin', 5000, filemtime( "{$this->root}/wp-content/uploads/big.bin" ), 'uploads', FileList::mode( fileperms( "{$this->root}/wp-content/uploads/big.bin" ) ) ), $list[2] );
		$this->assertMatchesRegularExpression( '/^0[0-7]{3}$/', $list[0][4] );
		$this->assertTrue( ( new Contracts( dirname( __DIR__, 2 ) . '/contracts' ) )->check( 'files/files', $list )['ok'] );
		foreach ( array( 'wp-content/mw-private-0123abcd/pull-x/database.sql.gz', 'wp-content/cache/page.html', 'wp-content/updraft/b.zip', 'db.sql.gz', 'x/error_log', '.user.ini', 'wp-content/object-cache.php' ) as $p ) {
			$this->assertNotNull( FileList::why( $p ), $p );
		}
		$this->assertNull( FileList::why( 'wp-content/uploads/2026/photo.jpg' ) );
	}

	public function test_a_stream_read_across_budget_limited_answers_reassembles_every_file_byte_identical(): void {
		$r    = new StreamReader();
		$from = null;
		do {
			$req = array( 'pull' => self::PULL, 'list' => 'files', 'seconds' => 2 ) + ( $from ? array( 'from' => $from ) : array() );
			$got = $r->read( $this->answer( $req ) );
			$from = 'more' === $got[0] ? $got[1] : null;
		} while ( null !== $from );
		$this->assertGreaterThan( 3, $r->answers, 'the budget cut the stream into several answers' );
		foreach ( json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true ) as $e ) {
			if ( str_ends_with( $e[0], '/' ) ) {
				$this->assertSame( '', $r->files[ $e[0] ] );
				continue;
			}
			$this->assertSame( file_get_contents( "{$this->root}/{$e[0]}" ), $r->files[ $e[0] ], $e[0] );
		}
		$parts = array_filter( $r->frames, static fn( $f ) => isset( $f['part'] ) && 'wp-content/uploads/big.bin' === $f['part']['path'] );
		$this->assertSame( array( 0, 1000, 2000, 3000, 4000 ), array_values( array_map( static fn( $f ) => $f['part']['offset'], $parts ) ), 'a large file is split into parts by offset' );
		$c = new Contracts( dirname( __DIR__, 2 ) . '/contracts' );
		foreach ( $r->lines as $line ) {
			$this->assertTrue( $c->check( 'roles/live/stream.frame', json_decode( $line ) )['ok'], $line );
		}
	}

	public function test_the_pulls_outputs_stream_by_index_and_a_range_of_wanted_entries(): void {
		$r = new StreamReader();
		$this->assertSame( array( 'end' ), $r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'pull', 'want' => array( array( 0, 0 ), array( 2, 2 ) ), 'seconds' => 100 ), 1 << 20 ) ) );
		$this->assertSame( array( 'database.sql.gz', 'manifest.json' ), array_keys( $r->files ) );
		$this->assertSame( file_get_contents( "{$this->dir}/manifest.json" ), $r->files['manifest.json'] );
	}

	public function test_only_the_lists_own_entries_are_served_and_one_that_leaves_the_site_is_gone(): void {
		// A files.json changed on disk to point outside the site: the entry resolves outside, so it's gone.
		file_put_contents( "{$this->dir}/files.json", json_encode( array( array( '../outside.txt', 7, 0, 'code', '0644' ), array( 'link.txt', 7, 0, 'code', '0644' ), array( 'index.php', 6, 0, 'code', '0644' ) ) ) );
		$r = new StreamReader();
		$r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'seconds' => 100 ) ) );
		$this->assertSame( array( 'index.php' ), array_keys( $r->files ) );
		$this->assertSame( array( 'gone' => array( 'list' => 'files', 'i' => 0 ) ), $r->frames[0] );
		$this->assertSame( array( 'gone' => array( 'list' => 'files', 'i' => 1 ) ), $r->frames[1] );
	}

	public function test_the_crc_is_zlibs_crc32(): void {
		$this->assertSame( sprintf( '%08x', crc32( 'The quick brown fox' ) ), hash( 'crc32b', 'The quick brown fox' ) );
		$this->assertSame( '00000000', hash( 'crc32b', '' ) );
	}

	public function test_requests_are_checked_as_the_contract_says(): void {
		$c   = new Contracts( dirname( __DIR__, 2 ) . '/contracts' );
		$dir = dirname( __DIR__, 2 ) . '/contracts/roles/live/stream.request.examples';
		foreach ( glob( "{$dir}/*.json" ) as $f ) {
			$req = json_decode( (string) file_get_contents( $f ), true );
			$this->assertSame( $c->check( 'roles/live/stream.request', json_decode( (string) file_get_contents( $f ) ) )['ok'], null === Stream::invalid( $req ), basename( $f ) );
		}
		$this->assertNotNull( Stream::invalid( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( 3, 1 ) ) ) ) );
		$this->assertNotNull( Stream::invalid( '[]' ) );
		$this->assertSame( 120.0, Stream::budget( 9999 ) );
		$this->assertSame( 1.0, Stream::budget( 0.1 ) );
	}

	public function test_a_private_folder_beside_wordpress_is_used_only_when_its_outside_the_web_root(): void {
		$this->assertTrue( PrivateDir::outside_allowed( $this->tmp, $this->root, 'fpm-fcgi' ) );
		$this->assertFalse( PrivateDir::outside_allowed( $this->tmp, $this->tmp, 'fpm-fcgi' ), 'WordPress in a subfolder of the web root' );
		$this->assertFalse( PrivateDir::outside_allowed( $this->tmp, null, 'fpm-fcgi' ) );
		$this->assertFalse( PrivateDir::outside_allowed( $this->tmp, $this->root, 'cli' ) );
	}

	public function test_the_own_code_hash_is_over_paths_and_contents_without_history(): void {
		$own = "{$this->root}/wp-content/plugins/own";
		$h1  = \ManagedWord\Plugin\Pull\OwnCode::hash( $own );
		$this->assertSame( hash( 'sha256', "own.php\0" . hash( 'sha256', "<?php // own\n" ) . "\n" ), $h1['hash'] );
		$this->assertSame( 1, $h1['files'] );
		touch( "{$own}/own.php", time() - 100 );
		file_put_contents( "{$own}/.git/HEAD", "changed\n" );
		$this->assertSame( $h1['hash'], \ManagedWord\Plugin\Pull\OwnCode::hash( $own )['hash'] );
	}
}
