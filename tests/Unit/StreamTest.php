<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Pull\FilesIndex;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\OwnCode;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Stream\Stream;
use ManagedWord\Tests\Support\StreamReader;
use PHPUnit\Framework\TestCase;

final class StreamTest extends TestCase {

	const PULL = 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ';

	private string $tmp;
	private string $root;
	private string $dir;
	private array $roots;

	protected function setUp(): void {
		$this->tmp  = realpath( sys_get_temp_dir() ) . '/mw-stream-' . bin2hex( random_bytes( 4 ) );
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
		$this->roots = Layout::roots( $this->root, "{$this->root}/wp-content", "{$this->root}/wp-content/uploads" );
		$this->list( array( 'wordpress:wp-config.php', '*:**/*.log', '*:**/.git/' ) );
		foreach ( array( 'database.sql.gz', 'fingerprints.json', 'manifest.json' ) as $f ) {
			file_put_contents( "{$this->dir}/{$f}", random_bytes( 300 ) );
		}
	}

	protected function tearDown(): void {
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->tmp, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST ) as $f ) {
			if ( ! $f->isLink() ) {
				@chmod( $f->getPathname(), $f->isDir() ? 0755 : 0644 );
			}
		}
		PrivateDir::remove_tree( $this->tmp );
	}

	/** Writes the pull's files.json and its index; returns [ entries, left out, bytes, unmatched ]. */
	private function list( array $leave_out = array(), ?array $roots = null ): array {
		$walked = FileList::walk( Layout::plan( $roots ?? $this->roots )['walk'], $leave_out );
		FilesIndex::write( "{$this->dir}/files.json", "{$this->dir}/files.idx", $walked[0] );
		return $walked;
	}

	private function names( array $entries ): array {
		return array_map( static fn( $e ) => $e[0] . ':' . ( is_array( $e[1] ) ? json_encode( $e[1] ) : $e[1] ), $entries );
	}

	/** A stream whose clock moves a second each time it's read, so a budget of n seconds allows about n parts. */
	private function answer( array $req, int $part_max = 1000, ?array $roots = null ): string {
		$out    = '';
		$t      = 0.0;
		$stream = new Stream( static function ( int $status ) {}, static function ( string $s ) use ( &$out ) { $out .= $s; }, static function () use ( &$t ) { return $t++; } );
		$stream->part_max = $part_max;
		$stream->send( $req, $this->dir, $roots ?? $this->roots );
		return $out;
	}

	public function test_each_root_is_listed_as_itself_and_nothing_is_left_out_unasked_but_links(): void {
		$list = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$this->assertSame( array( 'wordpress:index.php', 'content:plugins/own/own.php', 'uploads:big.bin', 'uploads:empty/', 'uploads:zero.txt' ), $this->names( $list ) );
		$this->assertSame( array( 'uploads', 'big.bin', 5000, filemtime( "{$this->root}/wp-content/uploads/big.bin" ), FileList::mode( fileperms( "{$this->root}/wp-content/uploads/big.bin" ) ) ), $list[2] );
		$this->assertTrue( ( new Contracts( dirname( __DIR__, 2 ) . '/contracts' ) )->check( 'files/files', json_decode( (string) file_get_contents( "{$this->dir}/files.json" ) ) )['ok'] );
		[ $all, $skipped ] = FileList::walk( Layout::plan( $this->roots )['walk'] );
		$this->assertContains( 'wordpress:wp-config.php', $this->names( $all ), 'the plugin leaves nothing out of its own but links, its private folder and what it can\'t read' );
		$this->assertContains( 'content:debug.log', $this->names( $all ) );
		$this->assertSame( array( 'link' => 1 ), $skipped );
	}

	/** The review's three layouts: the roots are walked where they are, and nothing beside them is listed. */
	public function test_nothing_outside_the_three_roots_is_ever_listed(): void {
		$b = "{$this->tmp}/fs";
		$tree = array(
			// Trellis or Deployer: current -> releases/5, uploads -> shared/uploads, beside other releases, .env and logs.
			'srv/www/site/releases/5/index.php', 'srv/www/site/releases/5/wp-content/plugins/p.php', 'srv/www/site/releases/4/old.php',
			'srv/www/site/shared/uploads/a.jpg', 'srv/www/site/shared/.env', 'srv/www/site/logs/x.log', 'srv/www/other/public/o.php',
			// cPanel: uploads in the home folder, beside .ssh and other sites.
			'home/u/public_html/index.php', 'home/u/public_html/wp-content/themes/t.css', 'home/u/uploads/b.jpg', 'home/u/.ssh/id_rsa', 'home/u/other_site/o.php',
			// uploads on another mount.
			'var/www/html/index.php', 'var/www/html/wp-content/plugins/q.php', 'mnt/uploads/site/c.jpg', 'mnt/uploads/othersite/d.jpg',
		);
		foreach ( $tree as $f ) {
			@mkdir( dirname( "{$b}/{$f}" ), 0755, true );
			file_put_contents( "{$b}/{$f}", $f );
		}
		symlink( "{$b}/srv/www/site/releases/5", "{$b}/srv/www/site/current" );
		symlink( '../../../shared/uploads', "{$b}/srv/www/site/releases/5/wp-content/uploads" );
		$cases = array(
			'trellis'  => array( array( "{$b}/srv/www/site/current/", "{$b}/srv/www/site/current/wp-content", "{$b}/srv/www/site/current/wp-content/uploads" ), array( 'wordpress:index.php', 'content:plugins/p.php', 'uploads:a.jpg' ) ),
			'home'     => array( array( "{$b}/home/u/public_html/", "{$b}/home/u/public_html/wp-content", "{$b}/home/u/uploads" ), array( 'wordpress:index.php', 'content:themes/t.css', 'uploads:b.jpg' ) ),
			'mount'    => array( array( "{$b}/var/www/html/", "{$b}/var/www/html/wp-content", "{$b}/mnt/uploads/site" ), array( 'wordpress:index.php', 'content:plugins/q.php', 'uploads:c.jpg' ) ),
		);
		foreach ( $cases as $name => [ $dirs, $want ] ) {
			$roots = Layout::roots( ...$dirs );
			$plan  = Layout::plan( $roots );
			[ $list ] = FileList::walk( $plan['walk'] );
			$this->assertSame( $want, $this->names( $list ), $name );
			foreach ( $plan['walk'] as $w ) {
				$this->assertStringStartsWith( $b, $w['path'] );
			}
			$this->assertStringNotContainsString( $b, json_encode( $plan['manifest'] ), "{$name}: the manifest names roles, never absolute paths" );
		}
		$this->assertSame( array( 'wordpress' => array(), 'content' => array( 'within' => array( 'root' => 'wordpress', 'path' => 'wp-content/' ) ), 'uploads' => array() ), Layout::plan( Layout::roots( ...$cases['trellis'][0] ) )['manifest'] );
		$this->assertSame( "{$b}/srv/www/site/releases/5", Layout::roots( ...$cases['trellis'][0] )['wordpress'], 'a root reached through a link is walked where it is' );
	}

	public function test_roots_that_are_one_folder_are_walked_once_and_a_missing_one_is_missing(): void {
		$plan = Layout::plan( Layout::roots( $this->root, $this->root, "{$this->root}/nowhere" ) );
		$this->assertSame( array( 'wordpress' => array(), 'content' => array( 'same_as' => 'wordpress' ), 'uploads' => array( 'missing' => true ) ), $plan['manifest'] );
		$this->assertSame( array( 'wordpress' ), array_keys( $plan['walk'] ) );
	}

	public function test_a_path_resolves_only_inside_its_root_and_through_no_link(): void {
		$root = realpath( $this->root );
		$this->assertSame( "{$root}/index.php", Layout::resolve( $root, 'index.php' ) );
		$this->assertNull( Layout::resolve( $root, 'link.txt' ), 'a link' );
		$this->assertNull( Layout::resolve( $root, '../outside.txt' ) );
		symlink( "{$root}/wp-content/plugins", "{$root}/via" );
		$this->assertNull( Layout::resolve( $root, 'via/own/own.php' ), 'a link part-way along' );
		$this->assertSame( array( 'content', 'plugins/acme' ), Layout::parse( 'content:plugins/acme' ) );
		$this->assertNull( Layout::parse( 'content:/etc' ) );
		$this->assertNull( Layout::parse( '*:x' ) );
		$this->assertSame( array( '*', '**/.git/' ), Layout::parse( '*:**/.git/', true ) );
	}

	public function test_leave_out_patterns_are_globs_on_a_root(): void {
		$m = static fn( string $glob, string $rel, bool $dir = false ) => null !== FileList::match( array( array( 'regex' => FileList::regex( $glob ), 'folder' => str_ends_with( $glob, '/' ) ) ), $rel, $dir );
		$this->assertTrue( $m( 'wp-config.php', 'wp-config.php' ) );
		$this->assertFalse( $m( 'wp-config.php', 'sub/wp-config.php' ), 'anchored at the root' );
		$this->assertTrue( $m( '**/*.log', 'debug.log' ) && $m( '**/*.log', 'a/b/debug.log' ) );
		$this->assertFalse( $m( '*.log', 'a/debug.log' ), '*.log is the top level only' );
		$this->assertTrue( $m( 'cache/', 'cache', true ) );
		$this->assertFalse( $m( 'cache/', 'cache' ), 'a pattern ending in / names a folder' );
		$this->assertFalse( $m( 'cache/*', 'cache', true ), 'and only such a pattern leaves a folder out' );
		$this->assertTrue( $m( 'cache/*', 'cache/f' ) );
		$this->assertFalse( $m( 'ab', "ab\n" ), 'a newline is no end of the path' );
		$this->assertTrue( $m( 'a*', "ab\n" ), 'and * takes any character of a name, a newline too' );
		$this->assertTrue( $m( 'a.b+c(d)', 'a.b+c(d)' ) && ! $m( 'a.b', 'axb' ), 'other characters are literal' );
	}

	public function test_dir_star_keeps_the_folder_and_patterns_that_matched_nothing_are_named(): void {
		mkdir( "{$this->root}/wp-content/cache/x", 0755, true );
		file_put_contents( "{$this->root}/wp-content/cache/x/f", 'f' );
		file_put_contents( "{$this->root}/wp-content/cache/top", 't' );
		[ $list, $skipped, , $unmatched ] = $this->list( array( 'content:cache/*', 'content:nothing/', 'uploads:*.none' ) );
		$names = $this->names( $list );
		$this->assertContains( 'content:cache/x/f', $names, 'cache/* leaves out the files at its top, not its folders' );
		$this->assertNotContains( 'content:cache/top', $names );
		$this->assertSame( 1, $skipped['leave_out_files'] );
		$this->assertSame( array( 'content:nothing/', 'uploads:*.none' ), $unmatched );
	}

	public function test_a_pattern_that_cant_be_matched_fails_and_too_many_wildcards_are_refused(): void {
		$was = ini_get( 'pcre.backtrack_limit' );
		$jit = ini_get( 'pcre.jit' );
		ini_set( 'pcre.backtrack_limit', '1' );
		ini_set( 'pcre.jit', '0' );
		try {
			FileList::match( array( array( 'regex' => FileList::regex( '*a*a*a' ), 'folder' => false ) ), str_repeat( 'a', 200 ) . 'x', false );
			$this->fail( 'A match PCRE gave up on passed as no match.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'could not be matched', $e->getMessage() );
		} finally {
			ini_set( 'pcre.backtrack_limit', (string) $was );
			ini_set( 'pcre.jit', (string) $jit );
		}
		$this->expectException( \InvalidArgumentException::class );
		FileList::walk( Layout::plan( $this->roots )['walk'], array( 'content:**a**a**a**a**a' ) );
	}

	public function test_unreadable_files_and_folders_are_counted_and_a_folder_of_them_is_never_empty(): void {
		mkdir( "{$this->root}/locked" );
		mkdir( "{$this->root}/onlyunread" );
		file_put_contents( "{$this->root}/locked/inside.txt", 'x' );
		file_put_contents( "{$this->root}/onlyunread/u", 'x' );
		file_put_contents( "{$this->root}/secret.txt", 'x' );
		chmod( "{$this->root}/locked", 0 );
		chmod( "{$this->root}/onlyunread/u", 0 );
		chmod( "{$this->root}/secret.txt", 0 );
		[ $list, $skipped ] = FileList::walk( Layout::plan( $this->roots )['walk'] );
		$names = $this->names( $list );
		$this->assertNotContains( 'wordpress:locked/', $names );
		$this->assertNotContains( 'wordpress:onlyunread/', $names, 'its file couldn\'t be read, so it isn\'t empty' );
		$this->assertNotContains( 'wordpress:secret.txt', $names );
		$this->assertSame( 4, $skipped['unreadable'], 'locked/, onlyunread/u, secret.txt, and onlyunread/ itself' );
	}

	public function test_the_walk_keeps_the_lease_as_it_goes(): void {
		mkdir( "{$this->root}/many" );
		for ( $i = 0; $i < 2100; $i++ ) {
			touch( "{$this->root}/many/f{$i}" );
		}
		$ticks = 0;
		FileList::walk( Layout::plan( $this->roots )['walk'], array(), array(), static function () use ( &$ticks ) { ++$ticks; } );
		$this->assertGreaterThanOrEqual( 2, $ticks );
	}

	public function test_the_index_gives_each_entry_of_files_json(): void {
		$list  = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$index = FilesIndex::open( $this->dir );
		$this->assertSame( count( $list ), $index->count() );
		foreach ( $list as $i => $e ) {
			$this->assertSame( $e, $index->entry( $i ) );
		}
		$this->assertNull( $index->entry( count( $list ) ) );
		$this->assertNull( $index->entry( -1 ) );
	}

	public function test_a_stream_read_across_budget_limited_answers_reassembles_every_file_byte_identical(): void {
		$r    = new StreamReader();
		$from = null;
		do {
			$req  = array( 'pull' => self::PULL, 'list' => 'files', 'seconds' => 2 ) + ( $from ? array( 'from' => $from ) : array() );
			$got  = $r->read( $this->answer( $req ) );
			$from = 'more' === $got[0] ? $got[1] : null;
		} while ( null !== $from );
		$this->assertGreaterThan( 3, $r->answers, 'the budget cut the stream into several answers' );
		$where = array( 'wordpress' => $this->root, 'content' => "{$this->root}/wp-content", 'uploads' => "{$this->root}/wp-content/uploads" );
		foreach ( json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true ) as $e ) {
			$this->assertSame( str_ends_with( $e[1], '/' ) ? '' : file_get_contents( "{$where[ $e[0] ]}/{$e[1]}" ), $r->files[ "{$e[0]}:{$e[1]}" ], $e[1] );
		}
		$parts = array_filter( $r->frames, static fn( $f ) => isset( $f['part'] ) && 'big.bin' === $f['part']['path'] );
		$this->assertSame( array( 0, 1000, 2000, 3000, 4000 ), array_values( array_map( static fn( $f ) => $f['part']['offset'], $parts ) ), 'a large file is split into parts by offset' );
		$this->assertSame( 'uploads', array_values( $parts )[0]['part']['root'] );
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

	public function test_an_entry_is_served_only_from_its_own_root_and_never_through_a_link(): void {
		// files.json changed on disk to point outside the site, through a link, and into another root's folder.
		$entries = array( array( 'wordpress', '../outside.txt', 7, 0, '0644' ), array( 'wordpress', 'link.txt', 7, 0, '0644' ), array( 'shared', 'x', 1, 0, '0644' ), array( 'wordpress', 'index.php', 6, filemtime( "{$this->root}/index.php" ), '0644' ) );
		FilesIndex::write( "{$this->dir}/files.json", "{$this->dir}/files.idx", $entries );
		$r = new StreamReader();
		$r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'seconds' => 100 ) ) );
		$this->assertSame( array( 'wordpress:index.php' ), array_keys( $r->files ) );
		foreach ( array( 0, 1, 2 ) as $i ) {
			$this->assertSame( array( 'gone' => array( 'list' => 'files', 'i' => $i ) ), $r->frames[ $i ] );
		}
	}

	public function test_a_file_rewritten_in_place_since_the_list_is_changed_in_an_answer_and_on_resume(): void {
		$list = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$big  = array_search( 'big.bin', array_column( $list, 1 ), true );
		$r    = new StreamReader();
		$got  = $r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $big, $big ) ), 'seconds' => 2 ) ) );
		$this->assertSame( 'more', $got[0] );
		// The same size, new bytes, a new modification time: the size alone wouldn't show it.
		file_put_contents( "{$this->root}/wp-content/uploads/big.bin", random_bytes( 5000 ) );
		touch( "{$this->root}/wp-content/uploads/big.bin", time() + 60 );
		$r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $big, $big ) ), 'from' => $got[1], 'seconds' => 2 ) ) );
		$this->assertSame( array( 'changed' => array( 'list' => 'files', 'i' => $big ) ), $r->frames[ count( $r->frames ) - 2 ] );
		$fresh = new StreamReader();
		$fresh->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $big, $big ) ), 'seconds' => 100 ) ) );
		$this->assertSame( array( array( 'changed' => array( 'list' => 'files', 'i' => $big ) ), array( 'end' => array() ) ), $fresh->frames, 'and from the start' );
	}

	public function test_wanted_ranges_are_clipped_merged_and_capped(): void {
		$this->assertSame( array( array( 0, 5 ), array( 8, 9 ) ), Stream::ranges( array( array( 3, 5 ), array( 0, 2 ), array( 8, 100 ), array( 20, 30 ) ), 10 ) );
		$this->assertSame( array(), Stream::ranges( array( array( 0, 5 ) ), 0 ) );
		$this->assertNotNull( Stream::invalid( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array_fill( 0, 101, array( 0, 0 ) ) ) ) );
		$this->assertNull( Stream::invalid( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array_fill( 0, 100, array( 0, 0 ) ) ) ) );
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

	public function test_the_own_code_hash_leaves_out_history_the_private_folder_and_counts_what_it_cant_read(): void {
		$own = "{$this->root}/wp-content/plugins/own";
		$h1  = OwnCode::hash( $own );
		$this->assertSame( hash( 'sha256', "own.php\0" . hash( 'sha256', "<?php // own\n" ) . "\n" ), $h1['hash'] );
		$this->assertSame( 1, $h1['files'] );
		touch( "{$own}/own.php", time() - 100 );
		file_put_contents( "{$own}/.git/HEAD", "changed\n" );
		mkdir( "{$own}/mw-private-ab12/pull-1", 0755, true );
		file_put_contents( "{$own}/mw-private-ab12/pull-1/db", 'dump' );
		$this->assertSame( $h1['hash'], OwnCode::hash( $own, null, array( "{$own}/mw-private-ab12" ) )['hash'], 'the private folder is never in it' );
		file_put_contents( "{$own}/locked.php", 'x' );
		chmod( "{$own}/locked.php", 0 );
		$h2 = OwnCode::hash( $own, null, array( "{$own}/mw-private-ab12" ) );
		$this->assertSame( array( $h1['hash'], 1 ), array( $h2['hash'], $h2['unreadable'] ), 'counted, not fatal' );
	}

	public function test_messages_name_what_failed_never_where(): void {
		$this->assertSame( 'Writing <pull>/files.json failed in <root>/wp', Out::scrub( 'Writing /srv/site/wp-content/mw-private-ab/pull-x/files.json failed in /srv/site/wp', array( 'root' => '/srv/site', 'pull' => '/srv/site/wp-content/mw-private-ab/pull-x' ) ) );
	}
}
