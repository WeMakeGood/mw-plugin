<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\OwnCode;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Pull\Sql;
use ManagedWord\Plugin\Release\Apply;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Release\Rows;
use ManagedWord\Plugin\Stream\Push;
use PHPUnit\Framework\TestCase;

/** A release's manifest checks, its values and keys, and the push's frames, without WordPress. */
final class ReleaseTest extends TestCase {

	private string $tmp = '';

	protected function setUp(): void {
		$this->tmp = realpath( sys_get_temp_dir() ) . '/mw-release-' . bin2hex( random_bytes( 4 ) );
		mkdir( "{$this->tmp}/in", 0700, true );
	}

	protected function tearDown(): void {
		PrivateDir::remove_tree( $this->tmp );
	}

	/** A site's tables as Rows::table describes them. */
	private static function tables(): \Closure {
		$col = static fn( string $type, bool $nullable = false, bool $generated = false ): array => array( 'type' => $type, 'nullable' => $nullable, 'generated' => $generated );
		$t   = array(
			'posts'     => array( 'name' => 'wp_posts', 'short' => 'posts', 'engine' => 'InnoDB', 'own' => false, 'auto' => 'ID', 'key' => array( 'ID' ), 'columns' => array( 'ID' => $col( 'bigint(20) unsigned' ), 'post_title' => $col( 'text' ), 'post_parent' => $col( 'bigint(20) unsigned' ), 'doubled' => $col( 'bigint', true, true ) ) ),
			'rel'       => array( 'name' => 'wp_rel', 'short' => 'rel', 'engine' => 'InnoDB', 'own' => false, 'auto' => null, 'key' => array( 'a', 'b' ), 'columns' => array( 'a' => $col( 'int' ), 'b' => $col( 'varbinary(4)' ), 'v' => $col( 'varchar(9)', true ), 'flags' => $col( 'bit(8)', true ) ) ),
			'myisam'    => array( 'name' => 'wp_myisam', 'short' => 'myisam', 'engine' => 'MyISAM', 'own' => false, 'auto' => null, 'key' => array( 'id' ), 'columns' => array( 'id' => $col( 'int' ) ) ),
			'cascade'   => array( 'name' => 'wp_cascade', 'short' => 'cascade', 'engine' => 'InnoDB', 'own' => false, 'auto' => null, 'key' => array( 'id' ), 'cascades' => 'it has a trigger', 'columns' => array( 'id' => $col( 'int' ) ) ),
			'keyless'   => array( 'name' => 'wp_keyless', 'short' => 'keyless', 'engine' => 'InnoDB', 'own' => false, 'auto' => null, 'key' => null, 'columns' => array( 'v' => $col( 'text', true ) ) ),
			'options'   => array( 'name' => 'wp_options', 'short' => 'options', 'engine' => 'InnoDB', 'own' => false, 'auto' => 'option_id', 'key' => array( 'option_id' ), 'columns' => array( 'option_id' => $col( 'bigint(20) unsigned' ), 'option_name' => $col( 'varchar(191)' ), 'option_value' => $col( 'longtext' ), 'autoload' => $col( 'varchar(20)' ) ) ),
			'mw_pulls'  => array( 'name' => 'wp_mw_pulls', 'short' => 'mw_pulls', 'engine' => 'InnoDB', 'own' => true, 'auto' => null, 'key' => array( 'pull_id' ), 'columns' => array( 'pull_id' => $col( 'varchar(40)' ) ) ),
		);
		return static fn( string $short ): ?array => $t[ $short ] ?? null;
	}

	/** What this site keeps out of a release: the plugin's own folder, and where code folders may be. */
	const GUARD = array( 'own' => array( 'content:plugins/managedword' ), 'code_parents' => array( 'content:plugins', 'content:themes', 'content:mu-plugins' ), 'case_blind' => array() );

	/** Each root as Layout::plan's manifest says it: wp-content inside WordPress's folder, uploads inside it. */
	const ROOTS = array( 'wordpress' => array(), 'content' => array( 'within' => array( 'root' => 'wordpress', 'path' => 'wp-content/' ) ), 'uploads' => array( 'within' => array( 'root' => 'content', 'path' => 'uploads/' ) ) );

	private static function problems( array $m, array $reserved = array() ): array {
		return Manifest::problems( $m, self::tables(), $reserved, self::ROOTS, self::GUARD );
	}

	/** The problems' change numbers and codes, for comparing. */
	private static function brief( array $problems ): array {
		return array_map( static fn( $p ) => array( $p['n'] ?? null, $p['code'] ), $problems );
	}

	private static function fp(): string {
		return str_repeat( 'a', 32 );
	}

	public function test_a_good_manifest_has_no_problems_and_its_changes_and_units_are_in_order(): void {
		$files = array( 'a.php' => hash( 'sha256', 'a' ), 'inc/b.php' => hash( 'sha256', 'b' ) );
		$m     = array(
			'rows'  => array(
				array( 'n' => 1, 'table' => 'posts', 'key' => '812', 'op' => 'update', 'expect' => self::fp(), 'values' => array( 'post_title' => 'x', 'ID' => '812' ) ),
				array( 'n' => 2, 'table' => 'posts', 'key' => '813', 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'ID' => '813', 'post_title' => 'y' ) ),
				array( 'n' => 3, 'table' => 'rel', 'key' => '["5","0x00ff"]', 'op' => 'update', 'expect' => self::fp(), 'values' => array( 'v' => null, 'flags' => '255' ) ),
			),
			'files' => array( array( 'n' => 5, 'root' => 'uploads', 'path' => '2026/12/a.jpg', 'op' => 'put', 'expect' => 'absent', 'size' => 1, 'sha256' => hash( 'sha256', 'x' ), 'mode' => '0644' ) ),
			'code'  => array( array( 'n' => 4, 'root' => 'content', 'path' => 'plugins/acme', 'op' => 'replace', 'expect' => str_repeat( 'b', 64 ), 'hash' => Manifest::hash( $files ), 'files' => array(
				array( 'path' => 'inc/b.php', 'size' => 1, 'sha256' => $files['inc/b.php'], 'mode' => '0644' ),
				array( 'path' => 'a.php', 'size' => 1, 'sha256' => $files['a.php'], 'mode' => '0644' ),
			) ) ),
		);
		$this->assertSame( array(), self::problems( $m, array( 'posts' => array( 'start' => 813, 'count' => 1 ) ) ) );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), array_keys( Manifest::changes( $m ) ) );
		$this->assertSame( array( 'row', 'row', 'row', 'code', 'file' ), array_column( Manifest::changes( $m ), 'kind' ) );
		$this->assertSame( array( array( 4, 0 ), array( 4, 1 ), array( 5, null ) ), array_map( static fn( $u ) => array( $u['n'], $u['f'] ?? null ), Manifest::units( $m ) ) );
		$this->assertSame( array( '4.0', '5' ), array( Manifest::unit_name( 4, 0 ), Manifest::unit_name( 5, null ) ) );
		$this->assertSame( Manifest::units( $m ), json_decode( Manifest::units_json( $m ), true ), 'the same units, written as JSON' );
		$this->assertSame( array_merge( array( array( 'n' => 0, 'size' => 9, 'sha256' => str_repeat( 'f', 64 ) ) ), Manifest::units( $m ) ), json_decode( Manifest::units_json( $m, array( array( 'n' => 0, 'size' => 9, 'sha256' => str_repeat( 'f', 64 ) ) ) ), true ) );
	}

	public function test_each_row_problem_is_named_with_its_change(): void {
		$fp = self::fp();
		$m  = array( 'rows' => array(
			array( 'n' => 1, 'table' => 'nope', 'key' => '1', 'op' => 'delete', 'expect' => $fp ),
			array( 'n' => 2, 'table' => 'mw_pulls', 'key' => 'x', 'op' => 'delete', 'expect' => $fp ),
			array( 'n' => 3, 'table' => 'myisam', 'key' => '1', 'op' => 'delete', 'expect' => $fp ),
			array( 'n' => 4, 'table' => 'keyless', 'key' => '1', 'op' => 'delete', 'expect' => $fp ),
			array( 'n' => 16, 'table' => 'cascade', 'key' => '1', 'op' => 'delete', 'expect' => $fp ),
			array( 'n' => 5, 'table' => 'posts', 'key' => '81x', 'op' => 'delete', 'expect' => $fp ),
			array( 'n' => 6, 'table' => 'rel', 'key' => '["5"]', 'op' => 'delete', 'expect' => $fp ),
			array( 'n' => 7, 'table' => 'posts', 'key' => '9', 'op' => 'update', 'expect' => $fp, 'values' => array( 'nope' => '1' ) ),
			array( 'n' => 8, 'table' => 'posts', 'key' => '10', 'op' => 'update', 'expect' => $fp, 'values' => array( 'doubled' => '2' ) ),
			array( 'n' => 9, 'table' => 'rel', 'key' => '["5","0x01"]', 'op' => 'update', 'expect' => $fp, 'values' => array( 'flags' => 'ff' ) ),
			array( 'n' => 10, 'table' => 'posts', 'key' => '11', 'op' => 'update', 'expect' => $fp, 'values' => array( 'post_title' => null ) ),
			array( 'n' => 11, 'table' => 'posts', 'key' => '12', 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'post_title' => 'no key' ) ),
			array( 'n' => 12, 'table' => 'posts', 'key' => '13', 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'ID' => '814' ) ),
			array( 'n' => 13, 'table' => 'posts', 'key' => '900', 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'ID' => '900' ) ),
			array( 'n' => 14, 'table' => 'posts', 'key' => '15', 'op' => 'update', 'expect' => $fp, 'values' => array( 'ID' => '16' ) ),
			array( 'n' => 15, 'table' => 'posts', 'key' => '15', 'op' => 'delete', 'expect' => $fp ),
			array( 'n' => 15, 'table' => 'rel', 'key' => '["1","zz"]', 'op' => 'delete', 'expect' => $fp ),
		) );
		$got = self::problems( $m, array( 'posts' => array( 'start' => 813, 'count' => 2 ) ) );
		$this->assertSame( array(
			array( 15, 'bad_manifest' ), // its number twice
			array( 1, 'bad_manifest' ), array( 2, 'bad_manifest' ), array( 3, 'not_transactional' ), array( 4, 'bad_manifest' ), array( 16, 'cascades' ),
			array( 5, 'bad_manifest' ), array( 6, 'bad_manifest' ), array( 7, 'bad_manifest' ), array( 8, 'bad_manifest' ),
			array( 9, 'bad_manifest' ), array( 10, 'bad_manifest' ), array( 11, 'bad_manifest' ), array( 12, 'bad_manifest' ),
			array( 13, 'outside_reservation' ), array( 14, 'bad_manifest' ), array( 15, 'bad_manifest' ), array( 15, 'bad_manifest' ),
		), self::brief( $got ) );
		$whys = array_column( $got, 'why' );
		$this->assertStringContainsString( 'Change 3: myisam is MyISAM, not InnoDB', $whys[3] );
		$this->assertStringContainsString( 'outside the IDs set aside for this release (813 to 814)', $whys[14] );
		$this->assertStringContainsString( 'the same row is changed by change 14', $whys[16] );
		$this->assertStringContainsString( 'cascade: it has a trigger', $whys[5] );
		$this->assertSame( array( array( null, 'bad_manifest' ) ), self::brief( self::problems( array( 'rows' => array() ) ) ), 'a release that changes nothing' );
	}

	public function test_each_file_and_code_problem_is_named_with_its_change(): void {
		$sha  = str_repeat( 'c', 64 );
		$put  = static fn( int $n, string $root, string $path ): array => array( 'n' => $n, 'root' => $root, 'path' => $path, 'op' => 'put', 'expect' => 'absent', 'size' => 1, 'sha256' => $sha, 'mode' => '0644' );
		$one  = array( 'x.php' => $sha );
		$code = static fn( int $n, string $path, array $extra = array() ): array => $extra + array( 'n' => $n, 'root' => 'content', 'path' => $path, 'op' => 'add', 'expect' => 'absent', 'hash' => Manifest::hash( $one ), 'files' => array( array( 'path' => 'x.php', 'size' => 1, 'sha256' => $sha, 'mode' => '0644' ) ) );
		$m    = array(
			'files' => array(
				$put( 1, 'wordpress', 'wp-content/uploads/a.jpg' ), // through a nested root
				$put( 2, 'content', 'plugins/acme/readme.txt' ),     // inside a code change's folder
				$put( 3, 'uploads', 'a.jpg' ),
				$put( 4, 'uploads', 'a.jpg' ),                       // the same file twice
				$put( 5, 'uploads', 'a//b.jpg' ),
				$put( 6, 'uploads', 'mw-private-00ff/x' ),
			),
			'code'  => array(
				$code( 10, 'plugins/acme' ),
				$code( 11, 'plugins/acme/inner' ),                   // inside another code change
				$code( 12, 'plugins/managedword' ),                  // the plugin itself
				$code( 13, 'plugins' ),                              // holds the plugin
				$code( 14, 'uploads' ),                              // is another root
				$code( 15, 'themes/acme', array( 'hash' => $sha ) ), // the hash isn't its files'
				$code( 16, 'themes/git', array( 'files' => array( array( 'path' => '.git/HEAD', 'size' => 1, 'sha256' => $sha, 'mode' => '0644' ) ) ) ),
			),
		);
		$this->assertSame( array(
			array( 11, 'bad_manifest' ), array( 12, 'bad_manifest' ), array( 13, 'bad_manifest' ), array( 14, 'bad_manifest' ), array( 15, 'bad_manifest' ), array( 16, 'bad_manifest' ),
			array( 1, 'bad_manifest' ), array( 2, 'bad_manifest' ), array( 4, 'bad_manifest' ), array( 5, 'bad_manifest' ), array( 6, 'bad_manifest' ),
		), self::brief( self::problems( $m ) ) );
		$refused = self::ROOTS;
		$refused['uploads'] = array( 'refused' => "It holds WordPress's folder." );
		$this->assertSame( array( array( 3, 'bad_manifest' ) ), self::brief( Manifest::problems( array( 'files' => array( $put( 3, 'uploads', 'a.jpg' ) ) ), self::tables(), array(), $refused, self::GUARD ) ), 'a refused root takes nothing' );
	}

	/** The review's cases (man.php), and the rest of what a release may never touch. */
	public function test_a_release_never_touches_the_plugin_core_or_its_own_places(): void {
		$sha  = str_repeat( 'a', 64 );
		$put  = static fn( int $n, string $root, string $path ): array => array( 'n' => $n, 'root' => $root, 'path' => $path, 'op' => 'put', 'expect' => 'absent', 'size' => 1, 'sha256' => $sha, 'mode' => '0644' );
		$opt  = static fn( int $n, string $name ): array => array( 'n' => $n, 'table' => 'options', 'key' => (string) ( 900 + $n ), 'op' => 'insert', 'expect' => 'absent', 'values' => array( 'option_id' => (string) ( 900 + $n ), 'option_name' => $name, 'option_value' => 'x', 'autoload' => 'no' ) );
		$one  = array( 'x.php' => $sha );
		$code = static fn( int $n, string $path ): array => array( 'n' => $n, 'root' => 'content', 'path' => $path, 'op' => 'add', 'expect' => 'absent', 'hash' => Manifest::hash( $one ), 'files' => array( array( 'path' => 'x.php', 'size' => 1, 'sha256' => $sha, 'mode' => '0644' ) ) );
		$m    = array(
			'rows'  => array( $opt( 1, 'MW_LINK_CODE' ), $opt( 2, 'mw_lease ' ), $opt( 3, 'Mw_Nonce_abc' ), $opt( 4, 'blogname' ) ),
			'files' => array(
				$put( 10, 'content', 'plugins/managedword/managedword.php' ),
				$put( 11, 'wordpress', 'wp-config.php' ),
				$put( 12, 'content', 'plugins/.mw-old-7-abcdef/x.php' ),
				$put( 13, 'wordpress', 'wp-includes/version.php' ),
				$put( 14, 'wordpress', 'wp-admin/index.php' ),
				$put( 15, 'wordpress', 'wp-login.php' ),
				$put( 16, 'wordpress', 'index.php' ),
				$put( 17, 'wordpress', 'xmlrpc.php' ),
				$put( 18, 'uploads', '2026/.mw-tmp' ),
				$put( 19, 'wordpress', '.htaccess' ),           // a site file: allowed
				$put( 20, 'wordpress', 'robots.txt' ),          // allowed
				$put( 21, 'content', 'themes/acme/style.css' ), // allowed
			),
			'code'  => array(
				$code( 30, 'plugins/acme' ),          // allowed
				$code( 31, 'themes/acme-child' ),     // allowed
				$code( 32, 'mu-plugins/acme-mu' ),    // allowed
				$code( 33, 'plugins/acme/vendor' ),   // not directly under a content folder
				$code( 34, 'languages/acme' ),        // not a plugins, themes or mu-plugins folder
				$code( 35, 'plugins/.mw-new-1-abc' ), // the plugin's working name
			),
		);
		$this->assertSame( array(
			array( 1, 'bad_manifest' ), array( 2, 'bad_manifest' ), array( 3, 'bad_manifest' ),
			array( 33, 'bad_manifest' ), array( 34, 'bad_manifest' ), array( 35, 'bad_manifest' ),
			array( 10, 'bad_manifest' ), array( 11, 'bad_manifest' ), array( 12, 'bad_manifest' ), array( 13, 'bad_manifest' ),
			array( 14, 'bad_manifest' ), array( 15, 'bad_manifest' ), array( 16, 'bad_manifest' ), array( 17, 'bad_manifest' ), array( 18, 'bad_manifest' ),
		), self::brief( self::problems( $m ) ) );
		$this->assertTrue( Rows::own_name( 'MW_LINK ' ) );
		$this->assertFalse( Rows::own_name( 'mw_linked_thing' ) );
	}

	/** On a filesystem that ignores case, ManagedWord and WP-CONTENT are the plugin's own folder and the content root. */
	public function test_names_are_compared_as_a_case_blind_filesystem_would(): void {
		$sha  = str_repeat( 'c', 64 );
		$put  = static fn( int $n, string $root, string $path ): array => array( 'n' => $n, 'root' => $root, 'path' => $path, 'op' => 'put', 'expect' => 'absent', 'size' => 1, 'sha256' => $sha, 'mode' => '0644' );
		$one  = array( 'a.php' => str_repeat( 'a', 64 ) );
		$m    = array(
			'code'  => array(
				array( 'n' => 1, 'root' => 'content', 'path' => 'plugins/ManagedWord', 'op' => 'replace', 'expect' => str_repeat( 'b', 64 ), 'hash' => Manifest::hash( $one ), 'files' => array( array( 'path' => 'a.php', 'sha256' => str_repeat( 'a', 64 ), 'size' => 1, 'mode' => '0644' ) ) ),
				array( 'n' => 5, 'root' => 'content', 'path' => 'Plugins/acme', 'op' => 'remove', 'expect' => str_repeat( 'b', 64 ) ), // Plugins is plugins
			),
			'files' => array(
				$put( 2, 'wordpress', 'WP-CONTENT/plugins/managedword/managedword.php' ), // through the content root, by another case
				$put( 3, 'content', 'mu-plugins/loader.php' ),                            // a single file: allowed, reviewed with the release
				$put( 4, 'content', 'plugins/akismet/evil.php' ),                         // allowed: the release's review is the boundary
				$put( 6, 'uploads', 'MW-Private-ABC/x' ),
				$put( 7, 'wordpress', 'WP-Includes/version.php' ),
				$put( 8, 'content', 'plugins/MANAGEDWORD/x.php' ),
			),
		);
		$blind = array( 'case_blind' => array( 'wordpress' => true, 'content' => true, 'uploads' => true ) ) + self::GUARD;
		$this->assertSame( array( array( 1, 'bad_manifest' ), array( 2, 'bad_manifest' ), array( 6, 'bad_manifest' ), array( 7, 'bad_manifest' ), array( 8, 'bad_manifest' ) ), self::brief( Manifest::problems( $m, self::tables(), array(), self::ROOTS, $blind ) ), 'on a case-blind filesystem' );
		// Where the filesystem tells case apart, the protected places are still compared case-blind; the rest exactly.
		$this->assertSame( array( array( 1, 'bad_manifest' ), array( 5, 'bad_manifest' ), array( 6, 'bad_manifest' ), array( 7, 'bad_manifest' ), array( 8, 'bad_manifest' ) ), self::brief( self::problems( $m ) ), 'Plugins/acme is not the plugins folder there; WP-CONTENT is not the content root' );
	}

	/** Two names that differ only by case are two files, or two folders, only where the filesystem tells them apart. */
	public function test_names_differing_by_case_are_one_target_only_on_a_case_blind_filesystem(): void {
		$sha  = str_repeat( 'c', 64 );
		$put  = static fn( int $n, string $path ): array => array( 'n' => $n, 'root' => 'uploads', 'path' => $path, 'op' => 'put', 'expect' => 'absent', 'size' => 1, 'sha256' => $sha, 'mode' => '0644' );
		$one  = array( 'a.php' => $sha );
		$add  = static fn( int $n, string $path ): array => array( 'n' => $n, 'root' => 'content', 'path' => $path, 'op' => 'add', 'expect' => 'absent', 'hash' => Manifest::hash( $one ), 'files' => array( array( 'path' => 'a.php', 'size' => 1, 'sha256' => $sha, 'mode' => '0644' ) ) );
		$m    = array( 'files' => array( $put( 1, '2026/Photo.jpg' ), $put( 2, '2026/photo.jpg' ) ), 'code' => array( $add( 3, 'plugins/Acme' ), $add( 4, 'plugins/acme' ) ) );
		$this->assertSame( array(), self::problems( $m ), 'two files and two folders' );
		$blind = array( 'case_blind' => array( 'content' => true, 'uploads' => true ) ) + self::GUARD;
		$this->assertSame( array( array( 4, 'bad_manifest' ), array( 2, 'bad_manifest' ) ), self::brief( Manifest::problems( $m, self::tables(), array(), self::ROOTS, $blind ) ), 'one file and one folder, twice' );
		$dir = "{$this->tmp}/probe";
		mkdir( $dir );
		file_put_contents( "{$dir}/Probe.txt", 'x' );
		$same = @stat( "{$dir}/PROBE.TXT" );
		$this->assertSame( false !== $same && $same['ino'] === stat( "{$dir}/Probe.txt" )['ino'], \ManagedWord\Plugin\Release\Files::case_blind( $dir ), 'as this filesystem is' );
		$this->assertTrue( \ManagedWord\Plugin\Release\Files::case_blind( "{$this->tmp}/in" ), 'nothing to tell by: taken as ignoring case, so two names are refused up front rather than collide after the commit' );
	}

	public function test_the_manifest_hash_is_the_own_code_hash_of_a_folder(): void {
		mkdir( "{$this->tmp}/acme/inc/.git", 0755, true );
		file_put_contents( "{$this->tmp}/acme/acme.php", 'a' );
		file_put_contents( "{$this->tmp}/acme/inc/b.php", 'bb' );
		file_put_contents( "{$this->tmp}/acme/inc/.git/HEAD", 'ref' );
		$this->assertSame( OwnCode::hash( "{$this->tmp}/acme" )['hash'], Manifest::hash( array( 'inc/b.php' => hash( 'sha256', 'bb' ), 'acme.php' => hash( 'sha256', 'a' ) ) ) );
	}

	public function test_empty_folders_are_part_of_the_own_code_hash(): void {
		mkdir( "{$this->tmp}/acme/languages", 0755, true );
		mkdir( "{$this->tmp}/acme/cache/pages", 0755, true );
		file_put_contents( "{$this->tmp}/acme/acme.php", 'a' );
		$files = array( 'acme.php' => hash( 'sha256', 'a' ) );
		$this->assertSame( hash( 'sha256', "acme.php\0" . hash( 'sha256', 'a' ) . "\ncache/pages/\0\nlanguages/\0\n" ), Manifest::hash( $files, array( 'languages', 'cache/pages' ) ), 'each empty folder as path/, NUL, nothing, in path order with the files' );
		$this->assertSame( Manifest::hash( $files, array( 'languages', 'cache/pages' ) ), OwnCode::hash( "{$this->tmp}/acme" )['hash'], 'a folder holding only an empty folder is that folder\'s path' );
		$this->assertNotSame( Manifest::hash( $files ), OwnCode::hash( "{$this->tmp}/acme" )['hash'], 'an empty folder added or taken away changes it' );
	}

	public function test_a_code_folder_is_assembled_with_its_empty_folders(): void {
		$root = "{$this->tmp}/content";
		mkdir( "{$root}/plugins", 0755, true );
		file_put_contents( "{$this->tmp}/in/1.0", 'a' );
		$made = null;
		$new  = \ManagedWord\Plugin\Release\Files::assemble( $root, 'plugins/acme', array( array( 'path' => 'a.php', 'sha256' => hash( 'sha256', 'a' ), 'mode' => '0644' ) ), fn( int $f ): string => "{$this->tmp}/in/1.{$f}", Manifest::hash( array( 'a.php' => hash( 'sha256', 'a' ) ), array( 'languages', 'cache/pages' ) ), array(), 1, null, $made, '', array( 'languages', 'cache/pages' ) );
		$this->assertDirectoryExists( "{$new}/languages" );
		$this->assertDirectoryExists( "{$new}/cache/pages" );
		$this->assertNull( \ManagedWord\Plugin\Release\Files::uncovered( $new ), 'an empty folder is covered by the hash now' );
	}

	public function test_keys_and_values_are_read_as_fingerprints_json_and_the_dump_write_them(): void {
		$cols = array( 'a' => array( 'type' => 'int' ), 'b' => array( 'type' => 'varbinary(4)' ), 's' => array( 'type' => 'varchar(9)' ) );
		$this->assertSame( array( '5', "\x00\xff" ), Rows::key_values( '["5","0x00ff"]', array( 'a', 'b' ), $cols ) );
		$this->assertSame( array( '-7' ), Rows::key_values( '-7', array( 'a' ), $cols ) );
		$this->assertSame( array( '["x"]' ), Rows::key_values( '["x"]', array( 's' ), $cols ), 'a one-column key is its value, whatever it looks like' );
		foreach ( array( '5', '["5"]', '[5,"0x00"]', '["5","00ff"]', '["5","0x0"]', '["5x","0x00"]', '{"a":"5"}', '["5",null]' ) as $bad ) {
			$this->assertNull( Rows::key_values( $bad, array( 'a', 'b' ), $cols ), $bad );
		}
		$this->assertNull( Rows::key_values( '812 OR 1=1', array( 'a' ), $cols ), 'a number\'s key is a number' );
		$this->assertSame( "\x89PNG", Rows::decode( '0x89504E47', 'blob' ) );
		$this->assertSame( '', Rows::decode( '', 'varbinary(4)' ) );
		$this->assertSame( '', Rows::decode( '0x', 'longblob' ) );
		$this->assertNull( Rows::decode( 'plain', 'varbinary(4)' ) );
		$this->assertNull( Rows::decode( 'b\'1\'', 'bit(1)' ) );
		$this->assertSame( '0x', Rows::decode( '0x', 'varchar(9)' ), 'text that looks like hex is text' );
		$this->assertSame( '0x0089', Rows::encode( "\x00\x89", 'geometry' ) );
		$this->assertSame( '255', Rows::encode( '255', 'bit(8)' ) );
		$this->assertNull( Rows::encode( null, 'blob' ) );
		$this->assertSame( hash( Export::HASH, Sql::serial( array( '1', null, '' ) ) ), Rows::fingerprint( array( '1', null, '' ) ), 'the pull\'s fingerprint' );
	}

	public function test_a_files_state_is_what_is_there_now_never_through_a_link(): void {
		mkdir( "{$this->tmp}/root/real", 0755, true );
		file_put_contents( "{$this->tmp}/root/real/a.txt", 'abc' );
		symlink( "{$this->tmp}/root/real", "{$this->tmp}/root/linked" );
		symlink( "{$this->tmp}/root/real/a.txt", "{$this->tmp}/root/l.txt" );
		file_put_contents( "{$this->tmp}/root/file", 'x' );
		$root = "{$this->tmp}/root";
		$this->assertSame( array( 'size' => 3, 'sha256' => hash( 'sha256', 'abc' ) ), \ManagedWord\Plugin\Release\Files::state( $root, 'real/a.txt' ) );
		$this->assertSame( 'absent', \ManagedWord\Plugin\Release\Files::state( $root, 'real/none.txt' ) );
		$this->assertSame( 'absent', \ManagedWord\Plugin\Release\Files::state( $root, 'none/none.txt' ) );
		$this->assertNull( \ManagedWord\Plugin\Release\Files::state( $root, 'linked/a.txt' ), 'a link on the way' );
		$this->assertNull( \ManagedWord\Plugin\Release\Files::state( $root, 'l.txt' ), 'a link' );
		$this->assertNull( \ManagedWord\Plugin\Release\Files::state( $root, 'real' ), 'a folder' );
		$this->assertNull( \ManagedWord\Plugin\Release\Files::state( $root, 'file/x.txt' ), 'a file where a folder should be' );
		$this->assertTrue( Apply::is( array( 'size' => 3, 'sha256' => hash( 'sha256', 'abc' ) ), array( 'size' => 3, 'sha256' => hash( 'sha256', 'abc' ) ) ) );
		$this->assertFalse( Apply::is( null, 'absent' ) );
		$this->assertFalse( Apply::is( 'absent', array( 'size' => 0, 'sha256' => hash( 'sha256', '' ) ) ) );
	}

	public function test_a_code_folder_is_assembled_beside_a_target_that_isnt_there_and_moved_in(): void {
		$root = "{$this->tmp}/content";
		mkdir( "{$root}/plugins", 0755, true );
		file_put_contents( "{$this->tmp}/in/1.0", 'a' );
		$made = null;
		$new  = \ManagedWord\Plugin\Release\Files::assemble( $root, 'mu-plugins/acme', array( array( 'path' => 'a.php', 'sha256' => hash( 'sha256', 'a' ), 'mode' => '0644' ) ), fn( int $f ): string => "{$this->tmp}/in/1.{$f}", Manifest::hash( array( 'a.php' => hash( 'sha256', 'a' ) ) ), array(), 1, null, $made );
		$this->assertSame( array( 'mu-plugins' ), $made, 'its parent made, never the target itself' );
		$this->assertDirectoryDoesNotExist( "{$root}/mu-plugins/acme" );
		\ManagedWord\Plugin\Release\Files::move_in( $new, "{$root}/mu-plugins/acme", 1 );
		$this->assertSame( 'a', file_get_contents( "{$root}/mu-plugins/acme/a.php" ) );
	}

	public function test_a_manifest_is_read_whole_only_within_a_sixteenth_of_memory_and_32_mib(): void {
		$this->assertSame( 8388608, \ManagedWord\Plugin\Release\Releases::manifest_limit( '128M', 20 * 1048576 ) );
		$this->assertSame( 6291456, \ManagedWord\Plugin\Release\Releases::manifest_limit( '128M', 80 * 1048576 ), 'an eighth of what is still free' );
		$this->assertSame( 33554432, \ManagedWord\Plugin\Release\Releases::manifest_limit( '1G', 20 * 1048576 ) );
		$this->assertSame( 33554432, \ManagedWord\Plugin\Release\Releases::manifest_limit( '-1' ) );
	}

	/**
	 * Decoded JSON (objects) is checked as it is, not copied through json_encode and json_decode again.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_contract_check_of_decoded_json_makes_no_copy(): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'PHP 8.2 or later measures peak memory afresh.' );
		}
		$sha  = str_repeat( 'a', 64 );
		$rows = array();
		for ( $i = 1; $i <= 6000; $i++ ) {
			$rows[] = array( 'n' => $i, 'table' => 'posts', 'key' => (string) $i, 'op' => 'update', 'expect' => str_repeat( 'b', 32 ), 'values' => array( 'post_content' => str_repeat( 'x', 300 ) ) );
		}
		$obj  = json_decode( (string) json_encode( array( 'rows' => $rows ) ) );
		unset( $rows );
		$c    = new \ManagedWord\Plugin\Contracts( dirname( __DIR__, 2 ) . '/contracts' );
		$c->check( 'files/release-manifest', json_decode( '{"rows":[]}' ) ); // the validator loaded
		gc_collect_cycles();
		$base = memory_get_usage();
		memory_reset_peak_usage();
		$this->assertTrue( $c->check( 'files/release-manifest', $obj )['ok'] );
		$grew = memory_get_peak_usage() - $base;
		$this->assertLessThan( 2 * 1048576, $grew, 'checking about 2.5 MiB of manifest needs no second copy of it (' . round( $grew / 1048576, 1 ) . ' MiB)' );
		unset( $sha );
	}

	/* ------------------------------------------------------------------------------------------ the push */

	const UNITS = array( array( 'n' => 1, 'size' => 10 ), array( 'n' => 2, 'f' => 0, 'size' => 3 ) );

	private function units(): array {
		return array(
			array( 'n' => 1, 'size' => 10, 'sha256' => hash( 'sha256', '0123456789' ) ),
			array( 'n' => 2, 'f' => 0, 'size' => 3, 'sha256' => hash( 'sha256', 'abc' ) ),
		);
	}

	private static function part( int $n, ?int $f, int $offset, string $bytes, ?string $crc = null ): string {
		$frame = array( 'part' => array( 'n' => $n ) + ( null === $f ? array() : array( 'f' => $f ) ) + array( 'offset' => $offset, 'length' => strlen( $bytes ) ) );
		return json_encode( $frame ) . "\n" . $bytes . json_encode( array( 'sum' => array( 'crc32' => $crc ?? hash( 'crc32b', $bytes ) ) ) ) . "\n";
	}

	/** Pushes a body's parts (after its push frame) into the test's folder; returns the answer's frames, each checked. */
	private function push( string $parts ): array {
		$out  = '';
		$push = new Push( static function ( int $s ): void {}, static function ( string $b ) use ( &$out ): void {
			$out .= $b;
		} );
		$body = Push::MAGIC . "{\"push\":{\"release\":\"rel_01JDX8B3K7M2Q8R4T6V0W2X4YZ\"}}\n";
		foreach ( preg_split( '/(?<=\n)/', $body . $parts ) as $line ) {
			$d = json_decode( trim( $line ) );
			if ( is_object( $d ) ) {
				$this->assertTrue( Contracts::get()->check( 'roles/live/stream.push.frame', $d )['ok'], $line );
			}
		}
		$units = array();
		foreach ( $this->units() as $u ) {
			$units[ $u['n'] . ':' . ( $u['f'] ?? -1 ) ] = $u;
		}
		$push->receive( $body . $parts, strlen( $body ), "{$this->tmp}/in", static function ( array $named ) use ( $units ): array {
			$out = array();
			foreach ( $named as [ $n, $f ] ) {
				$u = $units[ "{$n}:{$f}" ] ?? null;
				if ( null !== $u ) {
					$out[ Manifest::unit_name( $n, $f < 0 ? null : $f ) ] = "{$u['size']}:{$u['sha256']}";
				}
			}
			return $out;
		} );
		$this->assertStringStartsWith( Push::MAGIC, $out );
		$frames = array();
		foreach ( array_filter( explode( "\n", substr( $out, strlen( Push::MAGIC ) ) ) ) as $line ) {
			$this->assertTrue( Contracts::get()->check( 'roles/live/stream.push.answer', json_decode( $line ) )['ok'], $line );
			$frames[] = json_decode( $line, true );
		}
		$this->assertSame( array( 'end' => array() ), end( $frames ), 'every answer ends' );
		return $frames;
	}

	public function test_parts_are_kept_only_whole_in_order_and_a_unit_is_kept_only_when_its_sha256_matches(): void {
		$f = $this->push( self::part( 1, null, 0, '01234', '00000000' ) );
		$this->assertSame( array( array( 'rejected' => array( 'n' => 1, 'offset' => 0, 'why' => 'crc' ) ), array( 'have' => array( 'n' => 1, 'offset' => 0, 'size' => 10, 'complete' => false ) ) ), array_slice( $f, 0, 2 ) );
		$f = $this->push( self::part( 1, null, 0, '01234' ) . self::part( 1, null, 7, '789' ) . self::part( 2, 0, 0, 'abc' ) . self::part( 9, null, 0, 'x' ) );
		$this->assertSame( array(
			array( 'rejected' => array( 'n' => 1, 'offset' => 7, 'why' => 'gap' ) ),
			array( 'rejected' => array( 'n' => 9, 'offset' => 0, 'why' => 'unknown' ) ),
			array( 'have' => array( 'n' => 1, 'offset' => 5, 'size' => 10, 'complete' => false ) ),
			array( 'have' => array( 'n' => 2, 'f' => 0, 'offset' => 3, 'size' => 3, 'complete' => true ) ),
			array( 'end' => array() ),
		), $f );
		$this->assertSame( 'abc', file_get_contents( "{$this->tmp}/in/2.0" ), 'a complete unit is kept under its numbers' );
		$f = $this->push( self::part( 1, null, 3, '34567890' ) );
		$this->assertSame( 'too_long', $f[0]['rejected']['why'] );
		$f = $this->push( self::part( 1, null, 3, '34' ) . self::part( 1, null, 5, '56789' ) );
		$this->assertSame( array( 'have' => array( 'n' => 1, 'offset' => 10, 'size' => 10, 'complete' => true ) ), $f[0], 'a part held already is taken again in place' );
		$this->assertSame( '0123456789', file_get_contents( "{$this->tmp}/in/1" ) );
		$this->assertFileDoesNotExist( "{$this->tmp}/in/1.part" );
		$f = $this->push( self::part( 1, null, 0, 'xxxxxxxxxx' ) );
		$this->assertSame( array( 'n' => 1, 'offset' => 10, 'size' => 10, 'complete' => true ), $f[0]['have'], 'a complete unit is never written again' );
		$this->assertSame( '0123456789', file_get_contents( "{$this->tmp}/in/1" ) );
	}

	public function test_a_unit_whose_bytes_are_not_the_file_named_is_thrown_away_whole(): void {
		$f = $this->push( self::part( 2, 0, 0, 'abd' ) );
		$this->assertSame( array( 'rejected' => array( 'n' => 2, 'f' => 0, 'offset' => 0, 'why' => 'sha256' ) ), $f[0] );
		$this->assertSame( array( 'have' => array( 'n' => 2, 'f' => 0, 'offset' => 0, 'size' => 3, 'complete' => false ) ), $f[1] );
		$this->assertSame( array(), array_values( array_diff( scandir( "{$this->tmp}/in" ), array( '.', '..' ) ) ) );
	}

	public function test_a_body_cut_off_or_unreadable_stops_where_it_breaks(): void {
		$part = self::part( 1, null, 0, '0123456789' );
		$f    = $this->push( self::part( 2, 0, 0, 'abc' ) . substr( $part, 0, -20 ) );
		$this->assertSame( array( 'rejected' => array( 'n' => 1, 'offset' => 0, 'why' => 'cut_off' ) ), $f[0] );
		$this->assertTrue( $f[1]['have']['complete'], 'what came before it is kept' );
		$f = $this->push( "not json\n" . $part );
		$this->assertSame( array( array( 'rejected' => array( 'why' => 'malformed' ) ), array( 'end' => array() ) ), $f, 'nothing after a frame that can\'t be read' );
	}

	public function test_a_part_is_never_written_through_a_link_in_its_place(): void {
		file_put_contents( "{$this->tmp}/target", 'keep' );
		symlink( "{$this->tmp}/target", "{$this->tmp}/in/1.part" );
		$f = $this->push( self::part( 1, null, 0, '01234' ) );
		$this->assertSame( 'write_failed', $f[0]['rejected']['why'] );
		$this->assertSame( 'keep', file_get_contents( "{$this->tmp}/target" ) );
	}

	public function test_the_push_limit_follows_the_hosts_and_is_never_less_than_a_part(): void {
		$this->assertSame( 8 * 1048576 - Push::OVERHEAD, Push::limit( '8M', '256M' ) );
		$this->assertSame( 32 * 1048576 - Push::OVERHEAD, Push::limit( '0', '128M' ), 'no post limit: a quarter of memory' );
		$this->assertSame( Push::CAP - Push::OVERHEAD, Push::limit( '2G', '-1' ) );
		$this->assertSame( Push::OVERHEAD, Push::limit( '1K', '-1' ) );
		$this->assertSame( 1073741824, Push::bytes( '1g' ) );
		$this->assertTrue( Push::is_push( "MWSTREAM 1\n{}" ) );
		$this->assertFalse( Push::is_push( '{"pull":"x"}' ) );
	}
}
