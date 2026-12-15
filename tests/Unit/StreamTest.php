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
		exec( 'chmod -R u+rwx ' . escapeshellarg( $this->tmp ) . ' 2>/dev/null; rm -rf ' . escapeshellarg( $this->tmp . '/deep' ) ); // a tree deeper than PHP can walk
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
		$st = lstat( "{$this->root}/wp-content/uploads/big.bin" );
		$this->assertSame( array( 'uploads', 'big.bin', 5000, $st['mtime'], FileList::mode( $st['mode'] ), $st['ctime'], $st['ino'], $st['dev'] ), $list[2] );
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
		$entries = array( array( 'wordpress', '../outside.txt', 7, 0, '0644', 0, 0, 0 ), array( 'wordpress', 'link.txt', 7, 0, '0644', 0, 0, 0 ), array( 'shared', 'x', 1, 0, '0644', 0, 0, 0 ), FileList::entry( 'wordpress', 'index.php', lstat( "{$this->root}/index.php" ) ) );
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

	/** Rewritten and given its old modification time back (touch -r, rsync -t): the change time still shows it. */
	public function test_a_file_rewritten_with_its_old_mtime_is_changed_by_its_ctime(): void {
		$list = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$i    = array_search( 'index.php', array_column( $list, 1 ), true );
		$was  = $list[ $i ];
		sleep( 1 ); // change times are whole seconds
		file_put_contents( "{$this->root}/index.php", "<?php\n" ); // the same bytes, the same size
		exec( 'TZ=UTC touch -m -t ' . gmdate( 'YmdHi.s', $was[3] ) . ' ' . escapeshellarg( "{$this->root}/index.php" ) ); // and its old mtime, as touch -r or rsync -t would
		// Checked with the system's stat: under the unit suite's Patchwork stream wrapper, PHP's filemtime can be stale.
		// GNU's -c first: GNU takes BSD's -f too (filesystem status), so BSD's spelling first would answer wrongly on Linux.
		$this->assertSame( "{$was[2]} {$was[3]}", trim( (string) shell_exec( 'stat -c "%s %Y" ' . escapeshellarg( "{$this->root}/index.php" ) . ' 2>/dev/null || stat -f "%z %m" ' . escapeshellarg( "{$this->root}/index.php" ) ) ), 'the same size and modification time as listed' );
		$r = new StreamReader();
		$r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $i, $i ) ), 'seconds' => 100 ) ) );
		$this->assertSame( array( array( 'changed' => array( 'list' => 'files', 'i' => $i ) ), array( 'end' => array() ) ), $r->frames );
	}

	/** Written to while its last part was read: changed comes in place of the sum, so the read isn't delivered as whole. */
	public function test_a_file_written_while_its_part_is_read_is_changed_not_complete(): void {
		$list  = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$i     = array_search( 'big.bin', array_column( $list, 1 ), true );
		$big   = "{$this->root}/wp-content/uploads/big.bin";
		$out   = '';
		$wrote = false;
		$s     = new Stream( static fn() => null, static function ( string $b ) use ( &$out, &$wrote, $big ): void {
			$out .= $b;
			if ( ! $wrote && 5000 === strlen( $b ) ) { // the file's bytes, just read: now another writer changes it
				$wrote = true;
				sleep( 1 );
				$fh = fopen( $big, 'r+' );
				fwrite( $fh, 'X' );
				fclose( $fh );
			}
		} );
		$s->part_max = 1 << 20;
		$s->send( array( 'list' => 'files', 'want' => array( array( $i, $i ) ) ), $this->dir, $this->roots );
		$this->assertTrue( $wrote );
		$this->assertStringNotContainsString( '{"sum":', $out );
		$this->assertStringContainsString( '{"changed":{"list":"files","i":' . $i . '}}', $out );
	}

	public function test_the_caller_can_ask_for_smaller_parts(): void {
		file_put_contents( "{$this->root}/wp-content/uploads/large.bin", random_bytes( 600000 ) );
		$this->list( array( 'wordpress:wp-config.php', '*:**/*.log', '*:**/.git/' ) );
		$list = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$i    = array_search( 'large.bin', array_column( $list, 1 ), true );
		$r    = new StreamReader();
		$r->read( $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $i, $i ) ), 'seconds' => 100, 'part_max' => 262144 ), 1 << 24 ) );
		$this->assertSame( array( 262144, 262144, 75712 ), array_values( array_map( static fn( $f ) => $f['part']['length'], array_filter( $r->frames, static fn( $f ) => isset( $f['part'] ) ) ) ) );
		$this->assertSame( file_get_contents( "{$this->root}/wp-content/uploads/large.bin" ), $r->files['uploads:large.bin'] );
		$this->assertNotNull( Stream::invalid( array( 'pull' => self::PULL, 'list' => 'files', 'part_max' => 1024 ) ) );
		$this->assertNotNull( Stream::invalid( array( 'pull' => self::PULL, 'list' => 'files', 'part_max' => 32 << 20 ) ) );
	}

	public function test_the_list_never_holds_a_root_and_path_twice(): void {
		FileList::unique( FileList::walk( Layout::plan( $this->roots )['walk'] )[0] ); // the real walk passes
		$e = FileList::entry( 'uploads', 'a.jpg', lstat( "{$this->root}/index.php" ) );
		FileList::unique( array( $e, array( 'content' ) + $e ) ); // the same path in another root is another entry
		$this->expectException( \ManagedWord\Plugin\Pull\Failure::class );
		FileList::unique( array( $e, $e ) );
	}

	/** A pull made by an older plugin (five fields an entry): refused as one to make again, never every file gone. */
	public function test_a_file_list_from_an_older_version_is_refused_not_read_as_gone(): void {
		FilesIndex::write( "{$this->dir}/files.json", "{$this->dir}/files.idx", array( array( 'wordpress', 'index.php', 6, filemtime( "{$this->root}/index.php" ), '0644' ) ) );
		$this->assertFalse( FilesIndex::open( $this->dir )->current() );
		$out = $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'seconds' => 100 ) );
		$this->assertStringStartsWith( "MWSTREAM 1\n{\"refused\":{\"refused\":\"not_ready\",\"why\":\"This pull was made by an older version", $out );
		$this->assertStringNotContainsString( '"gone"', $out );
	}

	public function test_wanted_ranges_are_clipped_merged_and_capped(): void {
		$this->assertSame( array( array( 0, 5 ), array( 8, 9 ) ), Stream::ranges( array( array( 3, 5 ), array( 0, 2 ), array( 8, 100 ), array( 20, 30 ) ), 10 ) );
		$this->assertSame( array(), Stream::ranges( array( array( 0, 5 ) ), 0 ) );
		$this->assertNotNull( Stream::invalid( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array_fill( 0, 101, array( 0, 0 ) ) ) ) );
		$this->assertNull( Stream::invalid( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array_fill( 0, 100, array( 0, 0 ) ) ) ) );
	}

	/** The review's probe: a folder swapped back and forth for a link out of the root while files are streamed. */
	public function test_a_folder_swapped_for_a_link_never_serves_what_the_link_points_at(): void {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'Needs pcntl to swap the folder while streaming.' );
		}
		$t = "{$this->tmp}/race";
		mkdir( "{$t}/secret", 0755, true );
		mkdir( "{$t}/wp/a", 0755, true );
		mkdir( "{$t}/pd" );
		file_put_contents( "{$t}/secret/f.txt", 'OUTSIDE!' );
		file_put_contents( "{$t}/wp/a/f.txt", 'inside!!' );
		touch( "{$t}/secret/f.txt", 1700000000 );
		touch( "{$t}/wp/a/f.txt", 1700000000 );
		$roots = Layout::roots( "{$t}/wp", "{$t}/none", "{$t}/none" );
		FilesIndex::write( "{$t}/pd/files.json", "{$t}/pd/files.idx", FileList::walk( Layout::plan( $roots )['walk'] )[0] );
		symlink( "{$t}/secret", "{$t}/lnk" );
		$pid = pcntl_fork();
		if ( 0 === $pid ) {
			$end = microtime( true ) + 3;
			while ( microtime( true ) < $end ) {
				rename( "{$t}/wp/a", "{$t}/wp/a_real" );
				rename( "{$t}/lnk", "{$t}/wp/a" );
				rename( "{$t}/wp/a", "{$t}/lnk" );
				rename( "{$t}/wp/a_real", "{$t}/wp/a" );
			}
			exit( 0 );
		}
		$count = array( 'inside' => 0, 'outside' => 0, 'gone' => 0 );
		$end   = microtime( true ) + 2.5;
		for ( $n = 0; $n < 3000 && microtime( true ) < $end; $n++ ) { // bounded: the test suite's Patchwork wraps every file call
			$o = '';
			( new Stream( static fn() => null, static function ( string $s ) use ( &$o ) { $o .= $s; } ) )->send( array( 'list' => 'files' ), "{$t}/pd", $roots );
			$count[ str_contains( $o, 'OUTSIDE!' ) ? 'outside' : ( str_contains( $o, 'inside!!' ) ? 'inside' : 'gone' ) ]++;
		}
		pcntl_waitpid( $pid, $status );
		$this->assertSame( 0, $count['outside'], json_encode( $count ) );
		$this->assertGreaterThan( 0, $count['inside'], 'and the real file is still served when it\'s there: ' . json_encode( $count ) );
	}

	/** The review's churn: folders made and removed while the walk runs. */
	public function test_folders_removed_while_walking_never_fail_the_walk(): void {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'Needs pcntl to churn folders while walking.' );
		}
		$t = "{$this->tmp}/churn";
		mkdir( "{$t}/wp/wp-content/cache", 0755, true );
		for ( $i = 0; $i < 2000; $i++ ) {
			file_put_contents( "{$t}/wp/f{$i}", 'x' );
		}
		$pid = pcntl_fork();
		if ( 0 === $pid ) {
			$end = microtime( true ) + 3;
			while ( microtime( true ) < $end ) {
				for ( $j = 0; $j < 50; $j++ ) {
					@mkdir( "{$t}/wp/wp-content/cache/d{$j}" );
					@file_put_contents( "{$t}/wp/wp-content/cache/d{$j}/p", 'x' );
				}
				for ( $j = 0; $j < 50; $j++ ) {
					@unlink( "{$t}/wp/wp-content/cache/d{$j}/p" );
					@rmdir( "{$t}/wp/wp-content/cache/d{$j}" );
				}
			}
			exit( 0 );
		}
		$walks = 0;
		$fails = array();
		$end   = microtime( true ) + 2.5;
		while ( $walks < 40 && microtime( true ) < $end ) {
			++$walks;
			try {
				FileList::walk( Layout::plan( Layout::roots( "{$t}/wp", "{$t}/wp/wp-content", "{$t}/nope" ) )['walk'] );
			} catch ( \Throwable $e ) {
				$fails[] = get_class( $e );
			}
		}
		pcntl_waitpid( $pid, $status );
		$this->assertGreaterThan( 5, $walks );
		$this->assertSame( array(), $fails );
	}

	/** Roots the site's settings made wrong are refused; the rest is still listed. */
	public function test_a_root_that_can_only_be_wrong_is_refused_and_its_files_never_listed(): void {
		$b = "{$this->tmp}/home";
		foreach ( array( '.ssh/id_rsa', 'public_html/index.php', 'public_html/wp-content/plugins/p.php', 'private/pull-1/database.sql.gz' ) as $f ) {
			@mkdir( dirname( "{$b}/{$f}" ), 0755, true );
			file_put_contents( "{$b}/{$f}", $f );
		}
		$b    = realpath( $b );
		$wp   = "{$b}/public_html";
		$want = array(
			// upload_path = '..': uploads is the home folder, holding WordPress's
			'uploads holds wordpress' => array( array( $wp, "{$wp}/wp-content", "{$wp}/.." ), '', array( 'uploads' => "It holds WordPress's folder." ) ),
			// uploads set to the parent of a content folder beside WordPress
			'uploads holds content'   => array( array( "{$b}/public_html", "{$b}/private/..//public_html/wp-content", "{$b}/public_html/wp-content/.." ), '', array( 'uploads' => 'It holds the content folder.' ) ),
			// uploads pointed into the plugin's private folder
			'inside private'          => array( array( $wp, "{$wp}/wp-content", "{$b}/private/pull-1" ), "{$b}/private", array( 'uploads' => "It is the plugin's private folder, or inside it." ) ),
		);
		foreach ( $want as $name => [ $dirs, $private, $refused ] ) {
			$plan = Layout::plan( Layout::roots( ...$dirs ), $private );
			foreach ( $refused as $role => $why ) {
				$this->assertSame( array( 'refused' => $why ), $plan['manifest'][ $role ], $name );
				$this->assertArrayNotHasKey( $role, $plan['walk'], $name );
			}
			[ $list ] = FileList::walk( $plan['walk'] );
			$names    = $this->names( $list );
			$this->assertEmpty( preg_grep( '#id_rsa|database\.sql#', $names ), "{$name}: " . json_encode( $names ) );
		}
		$this->assertSame( array( 'refused' => "It is the filesystem's root." ), Layout::plan( Layout::roots( '/', "{$wp}/wp-content", "{$wp}/wp-content/uploads" ) )['manifest']['wordpress'] );
	}

	/** A repository's root as the content folder, with WordPress in a subfolder: a real layout, not refused. */
	public function test_a_content_folder_holding_wordpress_is_walked_with_wordpress_nested_in_it(): void {
		$repo = "{$this->tmp}/repo";
		foreach ( array( 'wp/index.php', 'plugins/p.php', 'uploads/u.jpg' ) as $f ) {
			@mkdir( dirname( "{$repo}/{$f}" ), 0755, true );
			file_put_contents( "{$repo}/{$f}", $f );
		}
		$plan = Layout::plan( Layout::roots( "{$repo}/wp", $repo, "{$repo}/uploads" ) );
		$this->assertSame( array( 'wordpress' => array( 'within' => array( 'root' => 'content', 'path' => 'wp/' ) ), 'content' => array(), 'uploads' => array( 'within' => array( 'root' => 'content', 'path' => 'uploads/' ) ) ), $plan['manifest'] );
		$this->assertSame( array( 'wordpress:index.php', 'content:plugins/p.php', 'uploads:u.jpg' ), $this->names( FileList::walk( $plan['walk'] )[0] ) );
	}

	public function test_a_root_or_own_folder_that_cant_be_opened_is_unreadable_never_empty(): void {
		mkdir( "{$this->tmp}/shut" );
		file_put_contents( "{$this->tmp}/shut/f", 'x' );
		chmod( "{$this->tmp}/shut", 0 );
		$walked = FileList::walk( array( 'uploads' => array( 'path' => "{$this->tmp}/shut", 'skip' => array() ) ) );
		$this->assertSame( array(), $walked[0] );
		$this->assertSame( array( 'uploads' => "It can't be read: the plugin's user may not open it." ), $walked[4] );
		$this->assertSame( array( 'unreadable' => true ), OwnCode::hash( "{$this->tmp}/shut" ), 'not the hash of nothing' );
		file_put_contents( "{$this->tmp}/one.php", 'x' );
		chmod( "{$this->tmp}/one.php", 0 );
		$this->assertSame( array( 'unreadable' => true ), OwnCode::hash( "{$this->tmp}/one.php" ) );
	}

	/** A name its folder lists but lstat can't see (here, a path longer than PHP allows) is unreadable, not gone. */
	public function test_an_entry_that_cant_be_looked_at_is_unreadable_and_its_folder_never_empty(): void {
		$here = getcwd();
		$deep = "{$this->tmp}/deep";
		mkdir( $deep );
		chdir( $deep );
		$path = $deep;
		while ( strlen( $path ) < PHP_MAXPATHLEN - 120 ) { // built relative to itself, as no absolute path could reach it
			$seg = str_repeat( 'd', 60 );
			mkdir( $seg );
			chdir( $seg );
			$path .= "/{$seg}";
		}
		touch( str_repeat( 'f', 200 ) ); // its absolute path is longer than PHP_MAXPATHLEN
		chdir( $here );
		[ $list, $skipped ] = FileList::walk( array( 'content' => array( 'path' => $deep, 'skip' => array() ) ) );
		$this->assertGreaterThanOrEqual( 1, $skipped['unreadable'] ?? 0, json_encode( $skipped ) );
		$this->assertEmpty( array_filter( $list, static fn( $e ) => str_ends_with( $e[1], '/' ) ), 'the folder holding it is not empty, and isn\'t listed as empty' );
	}

	public function test_a_fifo_swapped_in_for_a_listed_file_is_gone_at_once(): void {
		if ( ! function_exists( 'posix_mkfifo' ) || ! function_exists( 'pcntl_alarm' ) ) {
			$this->markTestSkipped( 'Needs posix and pcntl.' );
		}
		$list = json_decode( (string) file_get_contents( "{$this->dir}/files.json" ), true );
		$i    = array_search( 'zero.txt', array_column( $list, 1 ), true );
		unlink( "{$this->root}/wp-content/uploads/zero.txt" );
		posix_mkfifo( "{$this->root}/wp-content/uploads/zero.txt", 0644 );
		pcntl_alarm( 10 ); // the old code waited for a writer forever: end the run rather than hang
		$t   = microtime( true );
		$out = $this->answer( array( 'pull' => self::PULL, 'list' => 'files', 'want' => array( array( $i, $i ) ), 'seconds' => 100 ) );
		pcntl_alarm( 0 );
		$this->assertLessThan( 2, microtime( true ) - $t );
		$this->assertStringContainsString( '{"gone":{"list":"files","i":' . $i . '}}', $out );
	}

	/** The own-code walk too: a folder swapped for a link out of it is never hashed through the link. */
	public function test_own_code_never_hashes_through_a_folder_swapped_for_a_link(): void {
		if ( ! function_exists( 'pcntl_fork' ) ) {
			$this->markTestSkipped( 'Needs pcntl to swap the folder while hashing.' );
		}
		$t = "{$this->tmp}/ownrace";
		mkdir( "{$t}/own/sub", 0755, true );
		mkdir( "{$t}/secret" );
		file_put_contents( "{$t}/own/sub/f.php", 'inside' );
		file_put_contents( "{$t}/secret/f.php", 'OUTSIDE' );
		$inside  = OwnCode::hash( "{$t}/own" )['hash'];
		$outside = hash( 'sha256', "sub/f.php\0" . hash( 'sha256', 'OUTSIDE' ) . "\n" );
		symlink( "{$t}/secret", "{$t}/lnk" );
		$pid = pcntl_fork();
		if ( 0 === $pid ) {
			$end = microtime( true ) + 3;
			while ( microtime( true ) < $end ) {
				rename( "{$t}/own/sub", "{$t}/sub_real" );
				rename( "{$t}/lnk", "{$t}/own/sub" );
				rename( "{$t}/own/sub", "{$t}/lnk" );
				rename( "{$t}/sub_real", "{$t}/own/sub" );
			}
			exit( 0 );
		}
		$seen = array();
		$end  = microtime( true ) + 2.5;
		for ( $n = 0; $n < 2000 && microtime( true ) < $end; $n++ ) {
			$h          = OwnCode::hash( "{$t}/own" )['hash'] ?? 'unreadable';
			$seen[ $h ] = ( $seen[ $h ] ?? 0 ) + 1;
		}
		pcntl_waitpid( $pid, $status );
		$this->assertArrayNotHasKey( $outside, $seen, 'hashed through the link' );
		// While sub keeps changing, a hash is either the real folder's or the hash of no files: sub was a link (never
		// followed), renamed away, or turned into a link between being seen and being read (refused by the checks,
		// and counted unreadable). Measured over 600,000 hashes: almost all are the empty one, the real folder's is rare
		// (57), so whether it shows up at all in one run is chance; the test asserted it did and failed 1 run in 10-15.
		$this->assertSame( array(), array_diff( array_keys( $seen ), array( $inside, hash( 'sha256', '' ) ) ), 'only the real folder\'s hash, or no files' );
		// Once the swapping has stopped (the loop ends with sub real again), the real folder is hashed as itself.
		$this->assertDirectoryExists( "{$t}/own/sub" );
		$this->assertFalse( is_link( "{$t}/own/sub" ) );
		$this->assertSame( $inside, OwnCode::hash( "{$t}/own" )['hash'] );
	}

	/** A cache purged while the walk reads it: the folder is listed again once, not once per file. */
	public function test_a_folder_emptied_mid_walk_is_listed_again_once(): void {
		$cache = "{$this->tmp}/purge/cache";
		mkdir( $cache, 0755, true );
		for ( $i = 0; $i < 3000; $i++ ) {
			touch( "{$cache}/p{$i}" );
		}
		$purged = false;
		$purge  = static function () use ( $cache, &$purged ): void { // the walk's tick, every 1000 entries: purge once, part-way
			if ( ! $purged ) {
				$purged = true;
				foreach ( glob( "{$cache}/p*" ) as $f ) {
					unlink( $f );
				}
			}
		};
		$before = FileList::$relistings;
		$t      = microtime( true );
		[ $list, $skipped ] = FileList::walk( array( 'content' => array( 'path' => "{$this->tmp}/purge", 'skip' => array() ) ), array(), array(), \Closure::fromCallable( $purge ) );
		$this->assertTrue( $purged );
		$this->assertSame( 1, FileList::$relistings - $before, 'one listing for the ~2,000 names gone part-way' );
		$this->assertArrayNotHasKey( 'unreadable', $skipped, 'gone, not unreadable' );
		$this->assertLessThan( 5, microtime( true ) - $t );
	}

	public function test_a_single_own_file_that_cant_be_hashed_is_never_the_hash_of_nothing(): void {
		file_put_contents( "{$this->tmp}/real.php", 'x' );
		symlink( "{$this->tmp}/real.php", "{$this->tmp}/linked.php" ); // opens, but isn't the file at its path
		$this->assertSame( array( 'unreadable' => true ), OwnCode::hash( "{$this->tmp}/linked.php" ) );
		$this->assertSame( array( 'hash' => hash( 'sha256', "real.php\0" . hash( 'sha256', 'x' ) . "\n" ), 'files' => 1, 'bytes' => 1 ), OwnCode::hash( "{$this->tmp}/real.php" ) );
	}

	public function test_every_folder_named_as_a_private_folder_is_left_out_wherever_it_is(): void {
		foreach ( array( 'mw-private/pull-x/db', 'wp-content/mw-private-0a1b/pull-y/db', 'wp-content/plugins/own/mw-private-ff/z' ) as $f ) {
			@mkdir( dirname( "{$this->root}/{$f}" ), 0755, true );
			file_put_contents( "{$this->root}/{$f}", 'secret' );
		}
		[ $list, $skipped ] = FileList::walk( Layout::plan( $this->roots )['walk'] );
		$this->assertEmpty( preg_grep( '#mw-private#', $this->names( $list ) ) );
		$this->assertSame( 3, $skipped['private'] );
		$this->assertSame( OwnCode::hash( "{$this->root}/wp-content/plugins/own" )['files'], 1, 'nor hashed as own code' );
	}

	public function test_sockets_and_pipes_are_left_out(): void {
		if ( ! function_exists( 'posix_mkfifo' ) ) {
			$this->markTestSkipped( 'Needs posix to make a pipe.' );
		}
		posix_mkfifo( "{$this->root}/pipe", 0644 );
		[ $list, $skipped ] = FileList::walk( Layout::plan( $this->roots )['walk'] );
		$this->assertNotContains( 'wordpress:pipe', $this->names( $list ) );
		$this->assertSame( 1, $skipped['special'] );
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

	public function test_each_failure_code_says_whether_it_passes_and_anything_else_is_internal(): void {
		$f = \ManagedWord\Plugin\Pull\Failure::class;
		$this->assertSame( array( 'site_changed', 'lease_lost', 'stopped', 'read_cut_off' ), array_keys( array_filter( $f::PASSES ) ) );
		$this->assertSame( array( 'write_failed', 'database', 'internal' ), array_keys( array_filter( $f::PASSES, static fn( $p ) => ! $p ) ) );
		$this->assertSame( 'internal', $f::code( new \RuntimeException( 'x' ) ) );
		$this->assertSame( 'write_failed', $f::code( new $f( 'write_failed', 'x' ) ) );
		$enum = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/contracts/roles/live/pull.get.response.schema.json' ), true )['properties']['code']['enum'];
		$this->assertSame( array_keys( $f::PASSES ), $enum, 'the contract names every code' );
		try {
			Out::put( '/no/such/folder/files.json', 'x' );
			$this->fail( 'A write to nowhere passed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'write_failed', $f::code( $e ) );
		}
	}

	public function test_messages_name_what_failed_never_where(): void {
		$this->assertSame( 'Writing <pull>/files.json failed in <root>/wp', Out::scrub( 'Writing /srv/site/wp-content/mw-private-ab/pull-x/files.json failed in /srv/site/wp', array( 'root' => '/srv/site', 'pull' => '/srv/site/wp-content/mw-private-ab/pull-x' ) ) );
	}
}
