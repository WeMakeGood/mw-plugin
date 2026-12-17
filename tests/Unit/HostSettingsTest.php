<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Restore\HostSettings;
use PHPUnit\Framework\TestCase;

/** A .user.ini from another server, adapted to this one: only what names a path that isn't here changes. */
final class HostSettingsTest extends TestCase {

	/** @param string[] $here paths that exist here; $found: old path => this server's file */
	private function adapt( string $text, array $here = array(), array $found = array() ): array {
		return HostSettings::adapt( $text, static fn( string $p ): bool => in_array( $p, $here, true ), static fn( string $p ): ?string => $found[ $p ] ?? null );
	}

	public function test_a_file_with_nothing_to_change_comes_back_exactly_with_its_comments_blank_lines_and_line_endings(): void {
		$text = "; a comment naming /old/path\r\n\r\nmemory_limit = 256M\r\n  upload_max_filesize = 64M ; /old/not/a/setting\r\ndate.timezone = America/New_York\r\n;open_basedir = /gone\r\n";
		$this->assertSame( array( $text, array() ), $this->adapt( $text ) );
	}

	public function test_a_wordfence_prepend_whose_file_is_in_the_site_keeps_its_line_and_only_the_path_changes(): void {
		$text = "; Wordfence WAF\nauto_prepend_file = '/home/olduser/example.org/public/wordfence-waf.php'\n; END Wordfence WAF\n";
		[ $out, $changes ] = $this->adapt( $text, array(), array( '/home/olduser/example.org/public/wordfence-waf.php' => '/var/www/site/wordfence-waf.php' ) );
		$this->assertSame( "; Wordfence WAF\nauto_prepend_file = '/var/www/site/wordfence-waf.php'\n; END Wordfence WAF\n", $out );
		$this->assertSame( array( array( 'setting' => 'auto_prepend_file', 'action' => 'moved' ) ), $changes );
	}

	public function test_a_path_that_exists_here_is_kept_even_for_a_prepend(): void {
		$text = "auto_prepend_file = '/var/www/site/wordfence-waf.php'\n";
		$this->assertSame( array( $text, array() ), $this->adapt( $text, array( '/var/www/site/wordfence-waf.php' ), array( '/var/www/site/wordfence-waf.php' => '/elsewhere.php' ) ) );
	}

	public function test_a_path_is_replaced_whether_quoted_with_either_quote_or_bare_and_what_follows_it_is_kept(): void {
		$to = array( '/old/w.php' => '/new/w.php' );
		$this->assertSame( array( "auto_prepend_file=\"/new/w.php\" ; keep\n", array( array( 'setting' => 'auto_prepend_file', 'action' => 'moved' ) ) ), $this->adapt( "auto_prepend_file=\"/old/w.php\" ; keep\n", array(), $to ) );
		$this->assertSame( array( "  Auto_Append_File = /new/w.php   ; keep\r\n", array( array( 'setting' => 'Auto_Append_File', 'action' => 'moved' ) ) ), $this->adapt( "  Auto_Append_File = /old/w.php   ; keep\r\n", array(), $to ) );
	}

	public function test_a_setting_naming_a_folder_that_isnt_here_is_commented_out_with_a_plain_line_above_it(): void {
		foreach ( array( 'open_basedir', 'error_log', 'session.save_path', 'upload_tmp_dir' ) as $name ) {
			[ $out, $changes ] = $this->adapt( "a=1\n{$name} = /home/old/site\nb=2\n" );
			$this->assertSame( "a=1\n; Managed Word: the next line named a folder on this site's previous server, so it is left out here.\n; {$name} = /home/old/site\nb=2\n", $out, $name );
			$this->assertSame( array( array( 'setting' => $name, 'action' => 'left_out' ) ), $changes );
		}
	}

	public function test_the_comment_line_uses_the_files_line_ending_also_after_a_last_line_without_one(): void {
		[ $out ] = $this->adapt( "a=1\r\nerror_log = /old/log" );
		$this->assertSame( "a=1\r\n; Managed Word: the next line named a folder on this site's previous server, so it is left out here.\r\n; error_log = /old/log", $out );
	}

	public function test_a_list_with_any_path_missing_is_commented_out_whole_and_a_list_all_here_is_kept(): void {
		$line = "include_path = .:/here/a:/old/b\n";
		[ $out, $changes ] = $this->adapt( $line, array( '/here/a' ) );
		$this->assertStringContainsString( "; include_path = .:/here/a:/old/b\n", $out );
		$this->assertSame( 'left_out', $changes[0]['action'] );
		$this->assertSame( array( $line, array() ), $this->adapt( $line, array( '/here/a', '/old/b' ) ) );
	}

	public function test_a_prepend_whose_file_isnt_in_the_site_is_commented_out(): void {
		[ $out, $changes ] = $this->adapt( "auto_prepend_file = '/old/gone.php'\n" );
		$this->assertStringEndsWith( "; auto_prepend_file = '/old/gone.php'\n", $out );
		$this->assertSame( array( array( 'setting' => 'auto_prepend_file', 'action' => 'left_out' ) ), $changes );
	}

	public function test_a_replacement_the_value_cant_hold_safely_is_commented_out_instead(): void {
		[ , $changes ] = $this->adapt( "auto_prepend_file = '/old/w.php'\n", array(), array( '/old/w.php' => "/new/it's.php" ) );
		$this->assertSame( 'left_out', $changes[0]['action'] );
		[ , $changes ] = $this->adapt( "auto_prepend_file = /old/w.php\n", array(), array( '/old/w.php' => '/new/a;b.php' ) );
		$this->assertSame( 'left_out', $changes[0]['action'] );
	}

	public function test_values_that_are_not_paths_are_not_looked_at(): void {
		$text = "auto_prepend_file = http://example.org/x.php\nfoo = '/^old\\/path$/i'\ndate = 2026/12/17\nrel = old/relative/path\nmixed = \"/a\" \"/b\"\nwin = C:\\old\\path\nauto_prepend_file =\nempty = ''\n";
		$this->assertSame( array( $text, array() ), $this->adapt( $text ) );
	}

	public function test_a_log_file_not_made_yet_is_kept_when_its_folder_is_here_and_commented_out_when_it_isnt(): void {
		$ini = "error_log = /home/here/logs/php.log\n";
		$this->assertSame( array( $ini, array() ), $this->adapt( $ini, array( '/home/here/logs' ) ) );
		$this->assertSame( 'left_out', $this->adapt( $ini )[1][0]['action'] );
	}

	public function test_a_commented_out_line_and_a_section_header_are_never_changed(): void {
		$text = "; open_basedir = /old\n[PATH=/old/site]\n#error_log = /old\n";
		$this->assertSame( array( $text, array() ), $this->adapt( $text ) );
	}

	/* ------------------------------------------------------------------------------- locate */

	private string $dir;

	protected function setUp(): void {
		$this->dir = realpath( sys_get_temp_dir() ) . '/mw-host-' . bin2hex( random_bytes( 4 ) );
		mkdir( "{$this->dir}/wp/wp-content/uploads/2026", 0777, true );
		mkdir( "{$this->dir}/wp/sub", 0777, true );
		mkdir( "{$this->dir}/outside", 0777, true );
		foreach ( array( 'wp/waf.php', 'wp/sub/waf.php', 'wp/wp-content/mu.php', 'wp/wp-content/uploads/2026/u.php', 'outside/secret.php' ) as $f ) {
			file_put_contents( "{$this->dir}/{$f}", '<?php' );
		}
	}

	protected function tearDown(): void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
	}

	private function bases(): array {
		return array( array( null, "{$this->dir}/wp" ), array( 'wp-content', "{$this->dir}/wp/wp-content" ), array( 'uploads', "{$this->dir}/wp/wp-content/uploads" ) );
	}

	public function test_the_longest_tail_that_is_a_file_in_the_site_wins(): void {
		$this->assertSame( "{$this->dir}/wp/sub/waf.php", HostSettings::locate( '/home/old/public/sub/waf.php', $this->bases() ) );
		$this->assertSame( "{$this->dir}/wp/waf.php", HostSettings::locate( '/home/old/public/other/waf.php', $this->bases() ) );
	}

	public function test_a_tail_after_the_content_or_uploads_folders_own_name_is_looked_for_under_it(): void {
		$bases = array( array( null, "{$this->dir}/wp" ), array( 'wp-content', "{$this->dir}/wp/wp-content" ), array( 'uploads', "{$this->dir}/wp/wp-content/uploads" ) );
		$this->assertSame( "{$this->dir}/wp/wp-content/mu.php", HostSettings::locate( '/old/htdocs/wp-content/mu.php', $bases ) );
		$this->assertSame( "{$this->dir}/wp/wp-content/uploads/2026/u.php", HostSettings::locate( '/old/data/uploads/2026/u.php', $bases ) );
		// A content folder outside WordPress's own folder, found only through its own name.
		$this->assertSame( "{$this->dir}/outside/secret.php", HostSettings::locate( '/old/content/secret.php', array( array( null, "{$this->dir}/wp" ), array( 'content', "{$this->dir}/outside" ) ) ) );
		$this->assertNull( HostSettings::locate( '/old/other/secret.php', array( array( null, "{$this->dir}/wp" ), array( 'content', "{$this->dir}/outside" ) ) ) );
	}

	public function test_nothing_outside_the_site_is_found_not_through_dotdot_and_not_through_a_link(): void {
		$this->assertNull( HostSettings::locate( '/old/../outside/secret.php', $this->bases() ) );
		$this->assertNull( HostSettings::locate( '/old/secret.php', $this->bases() ) );
		symlink( "{$this->dir}/outside", "{$this->dir}/wp/escape" );
		$this->assertNull( HostSettings::locate( '/old/escape/secret.php', $this->bases() ) );
		$this->assertNull( HostSettings::locate( '/old/sub', $this->bases() ), 'a folder is not a file' );
	}
}
