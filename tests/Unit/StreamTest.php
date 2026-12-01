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
		[ $list ] = FileList::walk( $this->root, array( 'wp-config.php', '**/*.log', '**/.git/' ), 'wp-content/uploads/' );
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

	public function test_the_file_list_leaves_out_what_the_caller_names_and_links_and_lists_empty_folders(): void {
		$list  = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$paths = array_column( $list, 0 );
		$this->assertSame( array( 'index.php', 'wp-content/plugins/own/own.php', 'wp-content/uploads/big.bin', 'wp-content/uploads/empty/', 'wp-content/uploads/zero.txt' ), $paths );
		$this->assertSame( array( 'wp-content/uploads/big.bin', 5000, filemtime( "{$this->root}/wp-content/uploads/big.bin" ), 'uploads', FileList::mode( fileperms( "{$this->root}/wp-content/uploads/big.bin" ) ) ), $list[2] );
		$this->assertMatchesRegularExpression( '/^0[0-7]{3}$/', $list[0][4] );
		$this->assertTrue( ( new Contracts( dirname( __DIR__, 2 ) . '/contracts' ) )->check( 'files/files', $list )['ok'] );
		[ $all, $skipped ] = FileList::walk( $this->root );
		$this->assertContains( 'wp-config.php', array_column( $all, 0 ), 'the plugin leaves nothing out of its own but links, its private folder and what it can\'t read' );
		$this->assertContains( 'wp-content/debug.log', array_column( $all, 0 ) );
		$this->assertSame( array( 'link' => 1 ), $skipped );
		$this->assertSame( 'code', $all[ array_search( 'wp-content/uploads/big.bin', array_column( $all, 0 ), true ) ][3], 'uploads only under the uploads folder named' );
	}

	public function test_leave_out_patterns_are_globs_on_the_path_from_the_root(): void {
		$m = static fn( string $glob, string $rel, bool $dir = false ) => FileList::matches( array( FileList::regex( $glob ) ), $rel, $dir );
		$this->assertTrue( $m( 'wp-config.php', 'wp-config.php' ) );
		$this->assertFalse( $m( 'wp-config.php', 'sub/wp-config.php' ), 'anchored at the root' );
		$this->assertTrue( $m( '**/*.log', 'debug.log' ) && $m( '**/*.log', 'a/b/debug.log' ) );
		$this->assertFalse( $m( '*.log', 'a/debug.log' ), '* stays within a folder name' );
		$this->assertTrue( $m( 'wp-content/cache/', 'wp-content/cache', true ) );
		$this->assertFalse( $m( 'wp-content/cache/', 'wp-content/cache' ), 'a pattern ending in / names a folder' );
		$this->assertTrue( $m( '**/.git/', 'wp-content/plugins/x/.git', true ) );
		$this->assertTrue( $m( 'wp-content/uploads/20??/', 'wp-content/uploads/2026', true ) );
		$this->assertTrue( $m( 'a.b+c(d)', 'a.b+c(d)' ) && ! $m( 'a.b', 'axb' ), 'other characters are literal' );
	}

	public function test_an_unreadable_file_or_folder_is_counted_not_listed(): void {
		mkdir( "{$this->root}/locked" );
		file_put_contents( "{$this->root}/locked/inside.txt", 'x' );
		file_put_contents( "{$this->root}/secret.txt", 'x' );
		chmod( "{$this->root}/locked", 0 );
		chmod( "{$this->root}/secret.txt", 0 );
		try {
			[ $list, $skipped ] = FileList::walk( $this->root );
		} finally {
			chmod( "{$this->root}/locked", 0755 );
			chmod( "{$this->root}/secret.txt", 0644 );
		}
		$paths = array_column( $list, 0 );
		$this->assertNotContains( 'locked/', $paths, 'never listed as an empty folder' );
		$this->assertNotContains( 'secret.txt', $paths );
		$this->assertSame( 2, $skipped['unreadable'] );
	}

	public function test_the_walk_keeps_the_lease_as_it_goes(): void {
		mkdir( "{$this->root}/many" );
		for ( $i = 0; $i < 2100; $i++ ) {
			touch( "{$this->root}/many/f{$i}" );
		}
		$ticks = 0;
		FileList::walk( $this->root, array(), '', array(), array(), static function () use ( &$ticks ) { ++$ticks; } );
		$this->assertGreaterThanOrEqual( 2, $ticks );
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
		file_put_contents( "{$this->dir}/files.json", json_encode( array( array( '../outside.txt', 7, 0, 'code', '0644' ), array( 'link.txt', 7, 0, 'code', '0644' ), array( 'index.php', 6, filemtime( "{$this->root}/index.php" ), 'code', '0644' ) ) ) );
		$r = new StreamReader();
		$r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'seconds' => 100 ) ) );
		$this->assertSame( array( 'index.php' ), array_keys( $r->files ) );
		$this->assertSame( array( 'gone' => array( 'list' => 'files', 'i' => 0 ) ), $r->frames[0] );
		$this->assertSame( array( 'gone' => array( 'list' => 'files', 'i' => 1 ) ), $r->frames[1] );
	}

	public function test_a_file_rewritten_in_place_since_the_list_is_changed_in_an_answer_and_on_resume(): void {
		$list = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$big  = array_search( 'wp-content/uploads/big.bin', array_column( $list, 0 ), true );
		// The same size, new bytes, a new modification time: the size alone wouldn't show it.
		$r = new StreamReader();
		$got = $r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $big, $big ) ), 'seconds' => 2 ) ) );
		$this->assertSame( 'more', $got[0] );
		file_put_contents( "{$this->root}/wp-content/uploads/big.bin", random_bytes( 5000 ) );
		touch( "{$this->root}/wp-content/uploads/big.bin", time() + 60 );
		$r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $big, $big ) ), 'from' => $got[1], 'seconds' => 2 ) ) );
		$this->assertSame( array( 'changed' => array( 'list' => 'files', 'i' => $big ) ), end( $r->frames ) === array( 'end' => array() ) ? $r->frames[ count( $r->frames ) - 2 ] : end( $r->frames ) );
		$fresh = new StreamReader();
		$fresh->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $big, $big ) ), 'seconds' => 100 ) ) );
		$this->assertSame( array( array( 'changed' => array( 'list' => 'files', 'i' => $big ) ), array( 'end' => array() ) ), $fresh->frames, 'and from the start' );
	}

	public function test_the_root_holds_wordpress_its_content_and_its_uploads_wherever_they_are(): void {
		mkdir( "{$this->tmp}/bedrock/web/wp", 0755, true );
		mkdir( "{$this->tmp}/bedrock/web/app/uploads", 0755, true );
		mkdir( "{$this->tmp}/bedrock/web/app/plugins/x/mw-private-abc", 0755, true );
		mkdir( "{$this->tmp}/bedrock/web/app/mw-private-0123abcd", 0755, true );
		mkdir( "{$this->tmp}/bedrock/web/mw-private", 0755, true );
		file_put_contents( "{$this->tmp}/bedrock/web/wp/wp-load.php", '<?php' );
		file_put_contents( "{$this->tmp}/bedrock/web/app/uploads/a.jpg", 'jpg' );
		file_put_contents( "{$this->tmp}/bedrock/web/app/mw-private-0123abcd/secret", 's' );
		$b = realpath( "{$this->tmp}/bedrock" );
		$l = \ManagedWord\Plugin\Pull\Layout::of( "{$b}/web/wp/", "{$b}/web/app", "{$b}/web/app/uploads" );
		$this->assertSame( array( 'root' => "{$b}/web", 'wordpress' => 'wp/', 'content' => 'app/', 'uploads' => 'app/uploads/' ), $l );
		$this->assertSame( array( 'root' => "{$b}/web/wp", 'wordpress' => '', 'content' => 'wp-content/', 'uploads' => 'wp-content/uploads/' ), \ManagedWord\Plugin\Pull\Layout::of( "{$b}/web/wp", "{$b}/web/wp/wp-content", "{$b}/web/wp/wp-content/uploads" ) );
		[ $list, $skipped ] = FileList::walk( $l['root'], array(), $l['uploads'], array( "{$b}/web/app/mw-private-0123abcd" ), array( "{$b}/web/app", "{$b}/web" ) );
		$this->assertSame( array( 'app/plugins/x/mw-private-abc/', 'app/uploads/a.jpg', 'wp/wp-load.php' ), array_column( $list, 0 ), 'a plugin\'s own folder of that name is listed; the private folders aren\'t' );
		$this->assertSame( 'uploads', $list[1][3] );
		$this->assertSame( 2, $skipped['private'] );
		$this->assertNull( \ManagedWord\Plugin\Pull\Layout::inside( $l['root'], '../etc' ) );
		$this->assertNull( \ManagedWord\Plugin\Pull\Layout::inside( $l['root'], '/etc' ) );
		$this->expectException( \RuntimeException::class );
		\ManagedWord\Plugin\Pull\Layout::of( "{$b}/web/wp", '/tmp', '/usr' );
	}

	public function test_messages_name_what_failed_never_where(): void {
		$this->assertSame( 'Writing <pull>/files.json failed in <root>/wp', \ManagedWord\Plugin\Pull\Out::scrub( "Writing /srv/site/wp-content/mw-private-ab/pull-x/files.json failed in /srv/site/wp", array( 'root' => '/srv/site', 'pull' => '/srv/site/wp-content/mw-private-ab/pull-x' ) ) );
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
