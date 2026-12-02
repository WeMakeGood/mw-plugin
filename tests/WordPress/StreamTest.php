<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Stream\Stream;
use ManagedWord\Tests\Support\StreamReader;

/** A real pull's files and outputs read through the stream: in this process, and over HTTP from the web container. */
final class StreamTest extends \WP_UnitTestCase {

	const KEY = 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV';

	private string $pull  = '';
	private string $token = '';
	private array $files  = array();

	public function set_up(): void {
		parent::set_up();
		$made = Pull::create( array( 'level' => 'backup' ), self::KEY, 'backups', false );
		$this->assertSame( 'ready', $made['state'], (string) ( Pull::record( $made['pull'] )['why'] ?? '' ) );
		$got         = Pull::get( $made['pull'], self::KEY );
		$this->pull  = $made['pull'];
		$this->token = $got['token'];
		$this->files = $got['files'];
	}

	public function tear_down(): void {
		Pull::delete( $this->pull, self::KEY );
		parent::tear_down();
	}

	/** One answer, in this process, with a clock that moves a second each time it's read. */
	private function answer( array $req, string $token, ?int &$status = null, int $part_max = 1048576 ): string {
		$out    = '';
		$t      = 0.0;
		$stream = new Stream(
			static function ( int $s ) use ( &$status ) { $status = $s; },
			static function ( string $s ) use ( &$out ) { $out .= $s; },
			static function () use ( &$t ) { return $t++; }
		);
		$stream->part_max = $part_max;
		$stream->serve( (string) wp_json_encode( $req ), $token );
		return $out;
	}

	/** Reads a whole list through as many answers as the budget makes. */
	private function read_all( callable $answer, array $req, StreamReader $r ): void {
		$from = null;
		do {
			$got  = $r->read( $answer( $req + ( $from ? array( 'from' => $from ) : array() ) ) );
			$from = 'more' === $got[0] ? $got[1] : null;
			$this->assertNotSame( 'refused', $got[0], wp_json_encode( $got ) );
		} while ( null !== $from );
	}

	public function test_a_stream_read_across_budget_limited_answers_reassembles_every_file_byte_identical(): void {
		$list = json_decode( (string) file_get_contents( Pull::dir( $this->pull, false ) . '/files.json' ), true );
		// Every file of the site, but the plugin repository's own node_modules (half a gigabyte of test tooling mapped in).
		$want = array();
		foreach ( $list as $i => $e ) {
			if ( ! str_contains( $e[1], '/node_modules/' ) ) {
				$want[] = array( $i, $i );
			}
		}
		$want  = Stream::ranges( $want, count( $list ) );
		$this->assertLessThanOrEqual( Stream::MAX_RANGES, count( $want ) );
		$roots = \ManagedWord\Plugin\Pull\Layout::current();
		$r = new StreamReader( false );
		$this->read_all( fn( $req ) => $this->answer( $req, $this->token, $status, 262144 ), array( 'pull' => $this->pull, 'list' => 'files', 'want' => $want, 'seconds' => 20 ), $r );
		$this->assertGreaterThan( 10, $r->answers, 'the budget cut the stream into many answers' );
		$got     = $r->sha256();
		$checked = 0;
		foreach ( $want as [ $a, $b ] ) {
			for ( $i = $a; $i <= $b; $i++ ) {
				[ $root, $path, $size, $mtime ] = $list[ $i ];
				$abs = $roots[ $root ] . '/' . $path;
				clearstatcache();
				if ( str_ends_with( $path, '/' ) || filemtime( $abs ) !== $mtime || filesize( $abs ) !== $size ) {
					continue; // an empty folder, or a file changed since it was listed
				}
				$this->assertSame( hash_file( 'sha256', $abs ), $got[ "{$root}:{$path}" ] ?? null, "{$root}:{$path}" );
				++$checked;
			}
		}
		$this->assertGreaterThan( 1000, $checked );

		$r = new StreamReader();
		$this->read_all( fn( $req ) => $this->answer( $req, $this->token, $status, 65536 ), array( 'pull' => $this->pull, 'list' => 'pull', 'seconds' => 3 ), $r );
		foreach ( array_keys( $this->files ) as $f ) {
			$this->assertSame( $this->files[ $f ]['sha256'], hash( 'sha256', $r->files[ $f ] ), $f );
		}
		$this->assertSame( array_diff( Pull::OUTPUTS, Pull::MOVE_ONLY ), array_keys( $this->files ) );
	}

	public function test_a_wrong_or_missing_token_is_refused(): void {
		$req = array( 'pull' => $this->pull, 'list' => 'pull' );
		foreach ( array( '' => 'bad_token', 'nope' => 'bad_token', str_repeat( 'a', 64 ) => 'bad_token' ) as $token => $code ) {
			$out = $this->answer( $req, (string) $token, $status );
			$this->assertSame( "MWSTREAM 1\n{\"refused\":{\"refused\":\"{$code}\"", substr( $out, 0, 35 + strlen( $code ) ) );
			$this->assertSame( 403, $status );
		}
		$this->assertSame( $this->answer( $req, str_repeat( 'a', 64 ) ), $this->answer( array( 'pull' => 'pull_01JDX9F3K7M2Q8R4T6V0W2X4YZ', 'list' => 'pull' ), $this->token ), 'a pull that isn\'t there and a token that isn\'t its are refused alike' );
		$this->assertStringContainsString( '"malformed"', $this->answer( array( 'pull' => $this->pull, 'list' => 'files', 'path' => 'wp-config.php' ), $this->token, $status ) );
		$this->assertSame( 400, $status );
	}

	public function test_once_the_site_changes_under_its_lease_the_pull_is_refused(): void {
		$req = array( 'pull' => $this->pull, 'list' => 'pull', 'want' => array( array( 2, 2 ) ) );
		$this->assertStringContainsString( '{"sum":', $this->answer( $req, $this->token ) );
		do_action( \ManagedWord\Plugin\Changes::ACTION ); // what a release, update, restore or resume will fire
		$out = $this->answer( $req, $this->token, $status );
		$this->assertSame( 409, $status );
		$this->assertStringStartsWith( "MWSTREAM 1\n{\"refused\":{\"refused\":\"site_changed\"", $out );
	}

	public function test_a_renewed_token_replaces_the_old_one(): void {
		$req     = array( 'pull' => $this->pull, 'list' => 'pull', 'want' => array( array( 2, 2 ) ) );
		$renewed = Pull::get( $this->pull, self::KEY, true )['token'];
		$this->assertStringContainsString( '"bad_token"', $this->answer( $req, $this->token ) );
		$this->assertStringContainsString( '{"end":{}}', $this->answer( $req, $renewed ) );
		$this->expectException( \ManagedWord\Plugin\Refusal::class );
		Pull::get( $this->pull, 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', true ); // another key gets nothing
	}

	public function test_a_file_name_that_isnt_utf8_is_listed_and_streamed_losslessly(): void {
		$root = sys_get_temp_dir() . '/mw-names-' . bin2hex( random_bytes( 4 ) );
		$dir  = "{$root}-pull";
		mkdir( $root );
		mkdir( $dir );
		$root = realpath( $root );
		$name = "caf\xe9.txt"; // Latin-1, as an old FTP upload might name it
		file_put_contents( "{$root}/{$name}", 'latin' );
		try {
			[ $list ] = \ManagedWord\Plugin\Pull\FileList::walk( array( 'uploads' => array( 'path' => $root, 'skip' => array() ) ) );
			\ManagedWord\Plugin\Pull\FilesIndex::write( "{$dir}/files.json", "{$dir}/files.idx", $list );
			$json = (string) file_get_contents( "{$dir}/files.json" );
			$this->assertSame( array( 'base64' => base64_encode( $name ) ), json_decode( $json, true )[0][1] );
			$this->assertTrue( \ManagedWord\Plugin\Contracts::get()->check( 'files/files', json_decode( $json ) )['ok'] );
			$out = '';
			( new Stream( static function () {}, static function ( string $b ) use ( &$out ) { $out .= $b; } ) )->send( array( 'list' => 'files' ), $dir, array( 'uploads' => $root ) );
			$r = new StreamReader();
			$this->assertSame( array( 'end' ), $r->read( $out ) );
			$this->assertSame( array( 'base64' => base64_encode( $name ) ), $r->frames[0]['part']['path'] );
			$this->assertSame( 'latin', $r->files[ 'uploads:' . json_encode( array( 'base64' => base64_encode( $name ) ) ) ] );
		} finally {
			\ManagedWord\Plugin\Pull\PrivateDir::remove_tree( $root );
			\ManagedWord\Plugin\Pull\PrivateDir::remove_tree( $dir );
		}
	}

	/** On a case-sensitive filesystem (Linux, here), names differing only by case are two files, listed as two. */
	public function test_names_differing_only_by_case_stay_distinct(): void {
		$root = sys_get_temp_dir() . '/mw-case-' . bin2hex( random_bytes( 4 ) );
		mkdir( $root );
		file_put_contents( "{$root}/Readme.txt", 'upper' );
		file_put_contents( "{$root}/readme.txt", 'lower' );
		try {
			[ $list ] = \ManagedWord\Plugin\Pull\FileList::walk( array( 'uploads' => array( 'path' => realpath( $root ), 'skip' => array() ) ) );
			$this->assertSame( array( 'Readme.txt', 'readme.txt' ), array_column( $list, 1 ) );
		} finally {
			\ManagedWord\Plugin\Pull\PrivateDir::remove_tree( $root );
		}
	}

	public function test_no_path_reaches_the_logs_when_a_file_cant_be_read(): void {
		$list = json_decode( (string) file_get_contents( Pull::dir( $this->pull, false ) . '/files.json' ), true );
		$i    = array_search( 'plugins/managedword/stream.php', array_column( $list, 1 ), true );
		$log  = tempnam( sys_get_temp_dir(), 'log' );
		$was  = array( ini_get( 'error_log' ), ini_get( 'log_errors' ) );
		ini_set( 'error_log', $log );
		ini_set( 'log_errors', '1' );
		$abs = ABSPATH . 'wp-content/plugins/managedword/stream.php';
		$copy = (string) file_get_contents( $abs );
		chmod( $abs, 0 );
		try {
			$out = $this->answer( array( 'pull' => $this->pull, 'list' => 'files', 'want' => array( array( $i, $i ) ) ), $this->token );
		} finally {
			chmod( $abs, 0644 );
			ini_set( 'error_log', (string) $was[0] );
			ini_set( 'log_errors', (string) $was[1] );
		}
		$this->assertSame( $copy, file_get_contents( $abs ) );
		$this->assertStringContainsString( '{"gone":{"list":"files","i":' . $i . '}}', $out );
		$this->assertStringNotContainsString( 'managedword', (string) file_get_contents( $log ), 'no warning with a path in the log' );
		unlink( $log );
	}

	public function test_stream_php_reached_directly_and_through_the_fallback_route(): void {
		global $wpdb;
		$active = get_option( 'active_plugins' );
		update_option( 'active_plugins', array( 'managedword/managedword.php' ) ); // the fallback route needs the plugin running in the web container
		$wpdb->query( 'COMMIT' ); // the web container reads the same database, on its own connection
		try {
			$direct   = 'http://wordpress/wp-content/plugins/managedword/stream.php';
			$fallback = 'http://wordpress/?rest_route=/managedword/v1/stream';
			$req      = array( 'pull' => $this->pull, 'list' => 'files', 'want' => array( array( 0, 40 ) ), 'seconds' => 30 );
			$answers  = array();
			foreach ( array( 'direct' => $direct, 'fallback' => $fallback ) as $how => $url ) {
				[ $status, $type, $body ] = $this->post( $url, $req, $this->token );
				$this->assertSame( 200, $status, "{$how}: " . substr( $body, 0, 300 ) );
				$this->assertSame( Stream::TYPE, $type, $how );
				$r = new StreamReader();
				$this->assertSame( array( 'end' ), $r->read( $body ), $how );
				$answers[ $how ] = $body;
				$r = new StreamReader();
				$this->read_all( fn( $q ) => $this->post( $url, $q, $this->token )[2], array( 'pull' => $this->pull, 'list' => 'pull', 'want' => array( array( 2, 2 ) ) ), $r );
				$this->assertSame( $this->files['manifest.json']['sha256'], hash( 'sha256', $r->files['manifest.json'] ), $how );

				[ $status, , $body ] = $this->post( $url, $req, str_repeat( 'b', 64 ) );
				$this->assertSame( 403, $status, $how );
				$this->assertStringStartsWith( "MWSTREAM 1\n{\"refused\":{\"refused\":\"bad_token\"", $body, $how );
				[ $status, , $body ] = $this->post( $url, $req, null );
				$this->assertSame( 403, $status, $how );
				$this->assertStringStartsWith( "MWSTREAM 1\n{\"refused\":{\"refused\":\"bad_token\"", $body, $how );
			}
			$this->assertSame( $answers['direct'], $answers['fallback'], 'both routes answer the same' );
		} finally {
			update_option( 'active_plugins', $active );
			Pull::delete( $this->pull, self::KEY );
			$wpdb->query( 'COMMIT' );
		}
	}

	/** @return array{0: int, 1: string, 2: string} status, content type, body */
	private function post( string $url, array $req, ?string $token ): array {
		$c = curl_init( $url );
		curl_setopt_array( $c, array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => (string) wp_json_encode( $req ),
			CURLOPT_HTTPHEADER     => array_merge( array( 'Content-Type: application/json' ), null === $token ? array() : array( "X-MW-Token: {$token}" ) ),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 120,
		) );
		$body = (string) curl_exec( $c );
		$out  = array( (int) curl_getinfo( $c, CURLINFO_RESPONSE_CODE ), (string) curl_getinfo( $c, CURLINFO_CONTENT_TYPE ), $body );
		curl_close( $c );
		return $out;
	}
}
