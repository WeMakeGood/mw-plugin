<?php
namespace ManagedWord\Tests\WordPress;

use ManagedWord\Plugin\Contracts;
use ManagedWord\Plugin\History\History;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Pause\Pause;
use ManagedWord\Plugin\Pull\Export;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Update\Maintenance;
use ManagedWord\Tests\Support\StreamReader;

/**
 * Pausing the site for a move's final copy, against the test site served by wp-env's own web server (Apache) and its
 * WP-CLI: what a visitor gets, what still answers, what's held. What a pause writes is committed (the web server and
 * WP-CLI must see it), so the test's own rows and files are removed by hand afterwards.
 */
final class PauseTest extends \WP_UnitTestCase {

	use Signing;

	const BY = 'person_01JDX4A9R2T6Y8B3N5C7D1E0FH';

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
		$this->clean();
		update_option( 'active_plugins', array( 'managedword/managedword.php' ) ); // for the web server and WP-CLI
		$this->link_hosting();
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', static fn() => 'wordpress@example.org' ); // the test site's own (wordpress@localhost) isn't an address PHPMailer takes
	}

	public function tear_down(): void {
		$this->clean();
		parent::tear_down();
	}

	private function clean(): void {
		global $wpdb;
		\ManagedWord\Plugin\History\Journal::forget(); // nothing of an earlier test's left to be written into this one's history
		$c = $this->db();
		$p = $wpdb->prefix;
		foreach ( array( 'mw_journal', 'mw_keys', 'mw_release_list', 'mw_reservations' ) as $t ) {
			$c->query( "DELETE FROM {$p}{$t}" );
		}
		$c->query( $wpdb->prepare( "DELETE FROM {$p}options WHERE option_name IN (%s, %s, %s, %s, %s, %s, %s) OR option_name LIKE %s", '_transient_doing_cron', Pause::OPTION, Lease::OPTION, 'mw_link', 'mw_link_code', 'mw_test_pause_cron_ran', Releases::ACTIVE, 'mw\\_nonce\\_%' ) );
		$c->close();
		wp_clear_scheduled_hook( 'mw_test_pause_cron' );
		wp_cache_flush();
		clearstatcache();
		foreach ( array( Maintenance::path(), ABSPATH . '.mw-maintenance' ) as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
		}
		$base = PrivateDir::path( false );
		foreach ( '' === $base ? array() : ( glob( "{$base}/pull-*" ) ?: array() ) as $d ) {
			PrivateDir::remove_tree( $d );
		}
	}

	private function db(): \mysqli {
		$c = new \mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		Export::prepare( $c );
		return $c;
	}

	/** Links the site for a move: hosting's key, and Staging's and Backups' keys asking for the pause too (never given it). */
	private function link_hosting(): void {
		$ids  = array( 'hosting' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WT', 'staging' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', 'backups' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV' );
		$ops  = array(
			'hosting' => array( 'site.link', 'site.get', 'site.pause', 'site.resume', 'pull.create', 'pull.get', 'pull.delete', 'key.delete' ),
			'staging' => array( 'site.get', 'site.pause', 'site.resume', 'reservation.create', 'release.apply', 'update.apply' ),
			'backups' => array( 'pull.create', 'site.pause', 'site.resume' ),
		);
		$keys = array();
		foreach ( $ids as $caller => $id ) {
			$this->callers[ $caller ] = array( 'key' => $id ) + $this->pair();
			$keys[] = array( 'key' => $id, 'caller' => $caller, 'public' => $this->callers[ $caller ]['public'], 'ops' => $ops[ $caller ] );
		}
		$r = $this->send( 'site.link', array( 'code' => Link::new_code( time() ), 'for' => 'hosting', 'keys' => $keys ), $ids['hosting'], $this->callers['hosting']['secret'] );
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		wp_cache_flush();
	}

	/** Calls an operation in this process, its answer checked against its contract: [ status, result or refusal ]. */
	private function op( string $caller, string $op, array $args, ?string $by = null ): array {
		$r      = $this->send( $op, $args, $this->callers[ $caller ]['key'], $this->callers[ $caller ]['secret'], null, null, null, $by );
		$json   = (string) wp_json_encode( $r->get_data() );
		$data   = json_decode( $json, true );
		$status = $r->get_status();
		if ( 200 === $status ) {
			$check = Contracts::get()->check( "roles/live/{$op}.response", json_decode( $json )->result );
			$this->assertTrue( $check['ok'], "{$op}: " . $check['errors'] . ' ' . $json );
			return array( 200, $data['result'] );
		}
		$this->assertTrue( Contracts::get()->check( 'roles/live/refusal', $data )['ok'], $json );
		return array( $status, $data );
	}

	private function ok( string $caller, string $op, array $args, ?string $by = null ): array {
		[ $status, $data ] = $this->op( $caller, $op, $args, $by );
		$this->assertSame( 200, $status, "{$op}: " . wp_json_encode( $data ) );
		return $data;
	}

	private static function host(): string {
		$h = wp_parse_url( home_url( '/' ) );
		return $h['host'] . ( isset( $h['port'] ) ? ":{$h['port']}" : '' );
	}

	/** An HTTP request to the web server, as a visitor (or a caller) sends it: [ status, body, headers ]. */
	private function http( string $path, array $headers = array(), string $method = 'GET', ?string $body = null ): array {
		$r = wp_remote_request( 'http://wordpress' . $path, array( 'method' => $method, 'headers' => array( 'Host' => self::host() ) + $headers, 'body' => $body, 'redirection' => 0, 'timeout' => 60 ) );
		$this->assertNotWPError( $r );
		return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ), wp_remote_retrieve_headers( $r ) );
	}

	/** A signed request over HTTP, as a caller sends one: [ status, decoded answer ]. */
	private function signed( string $caller, string $op, array $args ): array {
		$body = (string) wp_json_encode( array( 'site' => self::$site, 'op' => $op, 'args' => (object) $args, 'at' => time(), 'nonce' => bin2hex( random_bytes( 16 ) ) ) );
		[ $status, $out ] = $this->http( '/?rest_route=/managedword/v1/request', array( 'Content-Type' => 'application/json', 'X-MW-Key' => $this->callers[ $caller ]['key'], 'X-MW-Signature' => base64_encode( sodium_crypto_sign_detached( $body, $this->callers[ $caller ]['secret'] ) ) ), 'POST', $body );
		return array( $status, json_decode( $out, true ) );
	}

	/** WP-CLI on the test site, as a host's system cron runs it: [ exit code, output ]. */
	private static function wp( string $args ): array {
		exec( 'wp --path=' . escapeshellarg( ABSPATH ) . ' ' . $args . ' 2>&1', $out, $code );
		return array( $code, implode( "\n", $out ) );
	}

	/** An option as the database holds it now (another process may have written it). */
	private static function stored( string $name ): ?string {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		return is_string( $v ) ? $v : null;
	}

	/** The history's entries for the site itself. */
	private function site_entries(): array {
		\ManagedWord\Plugin\History\Journal::flush();
		[ $rows ] = History::rows( array( 'entity' => 'site' ), false, 0, 50 );
		$out = array_map( static fn( $r ) => History::entry( $r ), $rows );
		usort( $out, static fn( $a, $b ) => strcmp( $a['first_at'], $b['first_at'] ) ); // by when, whichever process wrote first
		return $out;
	}

	/* ------------------------------------------------------------------------------------------ the tests */

	public function test_a_paused_site_answers_visitors_503_and_lets_the_signed_route_site_get_and_a_move_pull_through(): void {
		$got = $this->ok( 'hosting', 'site.pause', array( 'until' => 1800, 'reason' => 'move' ), self::BY );
		$this->assertSame( 'move', $got['paused']['reason'] );
		$until = Pause::state( true )['until'];
		$this->assertEqualsWithDelta( time() + 1800, $until, 2 );
		$this->assertSame( Maintenance::PAUSE, Maintenance::current() );
		$this->assertSame( $until - Maintenance::LIFE, filemtime( Maintenance::path() ), 'WordPress honours it until the pause ends, and not after' );

		[ $status, $body, $headers ] = $this->http( '/' );
		$this->assertSame( 503, $status, 'a visitor' );
		$this->assertNotEmpty( $headers['retry-after'] ?? '', 'with Retry-After' );
		$this->assertStringContainsString( 'maintenance', strtolower( $body ) );
		$this->assertSame( 503, $this->http( '/wp-admin/' )[0], 'the admin too' );
		$this->assertSame( 503, $this->http( '/wp-cron.php' )[0], 'and WordPress\'s cron' );

		[ $status, $site ] = $this->signed( 'hosting', 'site.get', array() );
		$this->assertSame( 200, $status, wp_json_encode( $site ) );
		$this->assertTrue( Contracts::get()->check( 'roles/live/site.get.response', json_decode( (string) wp_json_encode( $site['result'] ) ) )['ok'] );
		$this->assertSame( $got['paused'], $site['result']['paused'], 'site.get says so' );

		// The final pull, over HTTP, as the destination takes it.
		[ $status, $made ] = $this->signed( 'hosting', 'pull.create', array( 'level' => 'move' ) );
		$this->assertSame( 200, $status, wp_json_encode( $made ) );
		for ( $i = 0; $i < 60 && 'running' === ( $made['result']['state'] ?? '' ); $i++ ) {
			sleep( 1 );
			[ , $made ] = $this->signed( 'hosting', 'pull.get', array( 'pull' => $made['result']['pull'] ) );
		}
		[ $status, $pull ] = $this->signed( 'hosting', 'pull.get', array( 'pull' => $made['result']['pull'] ) );
		$this->assertSame( 200, $status );
		$pull = $pull['result'];
		$this->assertSame( 'ready', $pull['state'], wp_json_encode( $pull ) );
		$this->assertTrue( Contracts::get()->check( 'roles/live/pull.get.response', json_decode( (string) wp_json_encode( $pull ) ) )['ok'] );
		$this->assertArrayHasKey( 'config.json', $pull['files'], 'a move pull carries the site\'s settings' );
		$token = $pull['token'] ?? null;
		if ( null === $token ) {
			[ , $renew ] = $this->signed( 'hosting', 'pull.get', array( 'pull' => $pull['pull'], 'renew_token' => true ) );
			$token       = $renew['result']['token'];
		}

		foreach ( array( '/wp-content/plugins/managedword/stream.php', '/?rest_route=/managedword/v1/stream' ) as $where ) {
			[ $status, $answer ] = $this->http( $where, array( 'X-MW-Token' => $token ), 'POST', (string) wp_json_encode( array( 'pull' => $pull['pull'], 'list' => 'pull', 'want' => array( array( 2, 4 ) ) ) ) );
			$this->assertSame( 200, $status, "{$where}: " . substr( $answer, 0, 300 ) );
			$r = new StreamReader();
			$this->assertSame( array( 'end' ), $r->read( $answer ), $where );
			$this->assertSame( $pull['files']['config.json']['sha256'], hash( 'sha256', $r->files['config.json'] ), $where );
			$this->assertSame( $pull['files']['manifest.json']['sha256'], hash( 'sha256', $r->files['manifest.json'] ), $where );
		}
		$config = json_decode( $r->files['config.json'] );
		$this->assertTrue( Contracts::get()->check( 'files/config', $config )['ok'], Contracts::get()->check( 'files/config', $config )['errors'] );
		$this->assertSame( 'read', $config->wp_config );
		$this->assertSame( 'local', $config->constants->WP_ENVIRONMENT_TYPE ?? null, 'a literal define is carried' );
		$this->assertContains( 'FS_METHOD', $config->left_out, "the old host's filesystem access is left out" );
		foreach ( (array) $config->constants as $name => $v ) {
			$this->assertDoesNotMatchRegularExpression( '/^(DB_|ABSPATH$|WP_HOME$|WP_SITEURL$)/', $name );
		}
		$this->assertContains( 'AUTH_KEY', array_column( (array) json_decode( (string) wp_json_encode( $config->not_literal ), true ), 'name' ), "wp-env's salts come from getenv: named, not carried" );
		$this->assertContains( 'DB_PASSWORD', $config->left_out );
		$this->assertStringNotContainsString( ABSPATH, $r->files['config.json'], 'no path' );

		[ $status, $refusal ] = $this->op( 'staging', 'reservation.create', array( 'release' => \ManagedWord\Plugin\Ids::make( 'rel' ), 'counters' => array( 'posts' => 1 ) ) );
		$this->assertSame( array( 409, 'busy', true ), array( $status, $refusal['refused'], $refusal['passes'] ) );
		$this->assertSame( $got['paused'], $refusal['paused'], 'the pause named' );
		$this->assertNull( Lease::wordpress()->held( time() ), 'and the lease given back' );

		$this->ok( 'hosting', 'pull.delete', array( 'pull' => $pull['pull'] ) );
		$done = $this->ok( 'hosting', 'site.resume', array(), self::BY );
		$this->assertArrayNotHasKey( 'paused', $done );
		$this->assertFileDoesNotExist( Maintenance::path() );
		$this->assertSame( 200, $this->http( '/' )[0], 'open again' );
		$this->assertArrayNotHasKey( 'paused', $this->ok( 'hosting', 'site.get', array() ) );

		$entries = $this->site_entries();
		$this->assertSame( array( 'pause', 'resume' ), array_column( $entries, 'action' ) );
		$this->assertSame( array( 'person', 'person' ), array_column( $entries, 'actor_type' ) );
		$this->assertSame( array( self::BY, self::BY ), array_column( $entries, 'actor' ) );
		$this->assertSame( array( 'plugin:managedword', 'plugin:managedword' ), array_column( $entries, 'source' ) );
	}

	public function test_no_scheduled_task_or_background_job_runs_while_paused_by_wp_cron_or_wp_cli(): void {
		wp_schedule_single_event( time() - 60, 'mw_test_pause_cron' );
		// The test event's work, in a must-use plugin of its own so WP-CLI's WordPress has it too.
		$mu = WPMU_PLUGIN_DIR . '/mw-test-pause-cron.php';
		wp_mkdir_p( WPMU_PLUGIN_DIR );
		file_put_contents( $mu, "<?php\nadd_action( 'mw_test_pause_cron', static fn() => update_option( 'mw_test_pause_cron_ran', (string) time() ) );\n" );
		try {
			$this->assertNotEmpty( wp_get_ready_cron_jobs(), 'due before the pause' );
			$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
			$this->assertSame( array(), wp_get_ready_cron_jobs(), 'nothing is ready while paused, for any runner that asks' );
			$this->assertSame( 0, apply_filters( 'action_scheduler_queue_runner_concurrent_batches', 5 ), 'no Action Scheduler batch' );
			$this->assertFalse( apply_filters( 'action_scheduler_allow_async_request_runner', true ), 'nor its async runner' );

			foreach ( array( 'cron event run --due-now', 'cron event run mw_test_pause_cron', 'cron event run --all' ) as $cmd ) {
				[ $code, $out ] = self::wp( $cmd );
				$this->assertNotSame( 0, $code, "wp {$cmd}: {$out}" );
				$this->assertStringContainsString( 'paused', $out, "wp {$cmd}" );
				$this->assertNull( self::stored( 'mw_test_pause_cron_ran' ), "wp {$cmd} ran nothing" );
			}
			[ $code, $out ] = self::wp( 'option get blogname' );
			$this->assertSame( 0, $code, 'other WP-CLI commands still work: ' . $out );

			$this->ok( 'hosting', 'site.resume', array() );
			[ $code, $out ] = self::wp( 'cron event run mw_test_pause_cron' );
			$this->assertSame( 0, $code, $out );
			$this->assertNotNull( self::stored( 'mw_test_pause_cron_ran' ), 'and it runs once the site resumes' );
		} finally {
			unlink( $mu );
		}
	}

	public function test_mail_is_never_held_while_paused(): void {
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600, 'reason' => 'move' ) );
		$this->assertTrue( wp_mail( 'owner@example.org', 'Your invoice', 'Thanks' ) );
		$this->assertSame( array( 'Your invoice' ), array_column( tests_retrieve_phpmailer_instance()->mock_sent, 'subject' ), 'mail writes nothing to the copy, so it goes as ever' );
	}

	public function test_a_pause_past_wordpress_ten_minutes_stays_until_its_end_and_then_ends_itself(): void {
		global $wpdb;
		// A pause that began twenty minutes ago and ends in twenty: nothing has renewed its maintenance meanwhile.
		$this->ok( 'hosting', 'site.pause', array( 'until' => 1200, 'reason' => 'move' ) );
		$s = Pause::state( true );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", wp_json_encode( array( 'until' => $s['until'], 'since' => time() - 1200, 'reason' => 'move' ) ), Pause::OPTION ) );
		$this->assertGreaterThan( time() + Maintenance::LIFE - 5, filemtime( Maintenance::path() ), "its time is still ahead, so WordPress's ten minutes haven't begun" );
		$this->assertSame( 503, $this->http( '/' )[0], 'still paused twenty minutes in' );

		// The same pause, moments before its end: it ends then, by itself, with no request in between.
		$this->ok( 'hosting', 'site.pause', array( 'until' => 60 ) );
		$until = time() + 3;
		Maintenance::pause( $until );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", wp_json_encode( array( 'until' => $until, 'since' => time() - 1200, 'reason' => 'move' ) ), Pause::OPTION ) );
		$this->assertSame( 503, $this->http( '/' )[0] );
		sleep( 5 );
		$this->assertSame( 200, $this->http( '/' )[0], 'open once its end has passed: WordPress ignores the file' );
		wp_cache_flush();
		$this->assertNull( self::stored( Pause::OPTION ), 'and the visitor\'s request ended the pause' );
		clearstatcache();
		$this->assertFileDoesNotExist( Maintenance::path() );
		$entries = $this->site_entries();
		$this->assertSame( 'resume', end( $entries )['action'] );
		$this->assertSame( 'managedword', end( $entries )['actor_type'], 'ended by itself' );
	}

	public function test_a_pause_is_extended_or_shortened_and_resuming_a_site_that_isnt_paused_answers_its_state(): void {
		$first = $this->ok( 'hosting', 'site.pause', array( 'until' => 3600, 'reason' => 'move' ) );
		sleep( 1 );
		$short = $this->ok( 'hosting', 'site.pause', array( 'until' => 120 ) );
		$this->assertSame( $first['paused']['since'], $short['paused']['since'], 'when it began is kept' );
		$this->assertSame( 'move', $short['paused']['reason'], 'and what it\'s for' );
		$this->assertLessThan( strtotime( $first['paused']['until'] ), strtotime( $short['paused']['until'] ) );
		clearstatcache();
		$this->assertSame( strtotime( $short['paused']['until'] ) - Maintenance::LIFE, filemtime( Maintenance::path() ) );
		$long = $this->ok( 'hosting', 'site.pause', array( 'until' => 86400 ) );
		$this->assertEqualsWithDelta( time() + 86400, strtotime( $long['paused']['until'] ), 2 );
		[ $status, $over ] = $this->op( 'hosting', 'site.pause', array( 'until' => 86401 ) );
		$this->assertSame( array( 400, 'malformed' ), array( $status, $over['refused'] ), 'never longer than a day' );

		$this->assertArrayNotHasKey( 'paused', $this->ok( 'hosting', 'site.resume', array() ) );
		$again = $this->ok( 'hosting', 'site.resume', array() );
		$this->assertSame( array( 'resumed' => false ), $again, 'resuming again answers the state' );
		$this->assertSame( array( 'pause', 'resume' ), array_column( $this->site_entries(), 'action' ), 'and records nothing more' );
	}

	public function test_only_hosting_may_pause_or_resume(): void {
		foreach ( array( 'staging', 'backups' ) as $caller ) {
			foreach ( array( 'site.pause' => array( 'until' => 600 ), 'site.resume' => array() ) as $op => $args ) {
				[ $status, $r ] = $this->op( $caller, $op, $args );
				$this->assertSame( array( 403, 'not_allowed' ), array( $status, $r['refused'] ), "{$caller} {$op}" );
			}
		}
		$this->assertNull( Pause::state( true ) );
		$this->assertFileDoesNotExist( Maintenance::path() );
	}

	public function test_a_pause_waits_for_a_change_holding_the_site_or_an_updates_maintenance_but_not_for_a_pull(): void {
		$lease = Lease::wordpress();
		$lease->take( 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG:x', 'update.apply', 60, time() );
		[ $status, $r ] = $this->op( 'hosting', 'site.pause', array( 'until' => 600 ) );
		$this->assertSame( array( 409, 'busy', true ), array( $status, $r['refused'], $r['passes'] ) );
		$this->assertNull( Pause::state( true ), 'nothing paused' );
		$this->assertFileDoesNotExist( Maintenance::path() );
		$lease->release( 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG:x' );

		$lease->take( 'pull_01JDX4A9R2T6Y8B3N5C7D1E0FG', 'pull.create', 60, time() );
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		$lease->release( 'pull_01JDX4A9R2T6Y8B3N5C7D1E0FG' );
		$this->ok( 'hosting', 'site.resume', array() );

		$m    = new Maintenance( 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG' );
		$pass = $m->on();
		[ $status, $r ] = $this->op( 'hosting', 'site.pause', array( 'until' => 600 ) );
		$this->assertSame( array( 409, 'busy' ), array( $status, $r['refused'] ) );
		$this->assertSame( 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG', Maintenance::current(), "the update's maintenance left alone" );
		$m->off();
		$this->assertNotEmpty( $pass );

		$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		try {
			( new Maintenance( 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG' ) )->on();
			$this->fail( "an update's maintenance never replaces a pause's" );
		} catch ( \ManagedWord\Plugin\Refusal $e ) {
			$this->assertSame( 'busy', $e->refused );
		}
		$this->assertSame( Maintenance::PAUSE, Maintenance::current() );
	}

	/** An update that takes the lease and puts its maintenance on just as the pause is written: the pause gives way, its files untouched. */
	public function test_a_pause_racing_an_update_that_got_there_first_touches_none_of_its_maintenance(): void {
		$lease = Lease::wordpress();
		$id    = 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG';
		$m     = new Maintenance( $id );
		add_action( 'mw_pause_written', static function () use ( $lease, $m, $id ): void {
			$lease->take( "{$id}:x", 'update.apply', 60, time() );
			$m->on();
		} );
		$pass = ABSPATH . '.mw-maintenance';
		[ $status, $r ] = $this->op( 'hosting', 'site.pause', array( 'until' => 600 ) );
		remove_all_actions( 'mw_pause_written' );
		$this->assertSame( array( 409, 'busy' ), array( $status, $r['refused'] ), wp_json_encode( $r ) );
		$this->assertNull( Pause::state( true ), 'the pause taken back' );
		$this->assertSame( $id, Maintenance::current(), "the update's maintenance left as it was" );
		$this->assertSame( $m->hash(), trim( (string) file_get_contents( $pass ) ), 'and its pass' );
		$m->off();
		$lease->release( "{$id}:x" );
	}

	/** The pause written first: an update that takes the lease after sees it, and waits; the pause goes on. */
	public function test_a_pause_written_first_is_seen_by_an_update_that_takes_the_lease_after(): void {
		$lease = Lease::wordpress();
		$seen  = null;
		add_action( 'mw_pause_written', static function () use ( $lease, &$seen ): void {
			try {
				Pause::refuse( 'update.apply' ); // what update.apply asks right after taking the lease
			} catch ( \ManagedWord\Plugin\Refusal $e ) {
				$seen = $e->refused;
			}
		} );
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		remove_all_actions( 'mw_pause_written' );
		$this->assertSame( 'busy', $seen );
		$this->assertSame( Maintenance::PAUSE, Maintenance::current() );
	}

	/** Removing a pause's maintenance never takes an update's pass with it. */
	public function test_removing_a_pause_never_removes_an_updates_pass(): void {
		$m = new Maintenance( 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG' );
		$m->on();
		Maintenance::remove( Maintenance::PAUSE );
		$this->assertSame( 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG', Maintenance::current() );
		$this->assertFileExists( ABSPATH . '.mw-maintenance', "the update's pass is still there" );
		$m->off();
		$this->assertFileDoesNotExist( ABSPATH . '.mw-maintenance', 'and goes with its own maintenance' );
	}

	/** A release or update stopped part-way, held or still being put back: no pause until it's dealt with. */
	public function test_a_pause_waits_for_a_release_or_update_stopped_part_way_and_recovery_waits_for_the_pause(): void {
		global $wpdb;
		$id = 'upd_01JDX4A9R2T6Y8B3N5C7D1E0FG';
		foreach ( array( 'held', 'applying', 'reversing' ) as $state ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}mw_release_list" );
			$wpdb->insert( $wpdb->prefix . 'mw_release_list', array( 'release_id' => $id, 'owner_key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX', 'state' => $state, 'manifest_hash' => str_repeat( '0', 64 ), 'units' => '[]', 'created' => gmdate( 'Y-m-d H:i:s' ), 'kind' => 'update', 'why' => 'It stopped part-way.' ) );
			update_option( Releases::ACTIVE, $id, true );
			[ $status, $r ] = $this->op( 'hosting', 'site.pause', array( 'until' => 600 ) );
			$this->assertSame( array( 409, 'busy' ), array( $status, $r['refused'] ), "{$state}: " . wp_json_encode( $r ) );
			$this->assertSame( $id, $r['blocked_by']['release'] ?? null, "{$state}: the release named" );
			$this->assertNull( Pause::state( true ) );
			$this->assertFileDoesNotExist( Maintenance::path() );
		}

		// Paused first (as if it had stopped since): Recovery leaves it until the pause ends.
		delete_option( Releases::ACTIVE );
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		update_option( Releases::ACTIVE, $id, true );
		$this->assertSame( '', \ManagedWord\Plugin\Release\Recovery::run(), 'nothing put back while paused' );
		$this->assertNull( Lease::wordpress()->held( time() ), 'nor the lease taken' );
		$this->assertSame( 'reversing', $wpdb->get_var( "SELECT state FROM {$wpdb->prefix}mw_release_list" ) );
		delete_option( Releases::ACTIVE );
	}

	/** A pause whose end can't be set in the file keeps the end it had, and says it failed; a new one isn't made. */
	public function test_a_pause_whose_maintenance_time_cant_be_set_keeps_its_end_and_boot_repairs_a_mismatch(): void {
		$first = $this->ok( 'hosting', 'site.pause', array( 'until' => 1800 ) );
		$until = Pause::state( true )['until'];
		add_filter( 'mw_pause_touch', '__return_false' );
		[ $status, $r ] = $this->op( 'hosting', 'site.pause', array( 'until' => 120 ) );
		$this->assertSame( array( 409, 'failed' ), array( $status, $r['refused'] ), wp_json_encode( $r ) );
		$this->assertSame( $until, Pause::state( true )['until'], 'the end it had' );
		clearstatcache();
		$this->assertSame( $until - Maintenance::LIFE, filemtime( Maintenance::path() ), 'and the file agrees' );
		$this->assertSame( $first['paused'], $this->ok( 'hosting', 'site.get', array() )['paused'] );
		$this->ok( 'hosting', 'site.resume', array() );
		[ $status, $r ] = $this->op( 'hosting', 'site.pause', array( 'until' => 120 ) );
		$this->assertSame( array( 409, 'failed' ), array( $status, $r['refused'] ) );
		$this->assertNull( Pause::state( true ), 'a new pause not made' );
		$this->assertFileDoesNotExist( Maintenance::path() );
		remove_all_filters( 'mw_pause_touch' );

		// The file's time no longer the pause's (set back by a restore, a copy, a clock): the next run puts it right.
		$this->ok( 'hosting', 'site.pause', array( 'until' => 1800 ) );
		touch( Maintenance::path(), time() - 3600 );
		$this->assertSame( 200, $this->http( '/' )[0], 'WordPress no longer honours it' );
		Pause::boot();
		clearstatcache();
		$this->assertSame( Pause::state( true )['until'] - Maintenance::LIFE, filemtime( Maintenance::path() ) );
		$this->assertSame( 503, $this->http( '/' )[0], 'closed again' );
	}

	/** What's still running when the pause begins, so hosting can wait for it before the final pull. */
	public function test_the_pause_and_site_get_say_what_is_still_running(): void {
		global $wpdb;
		$got = $this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		$this->assertSame( array( 'cron' => false, 'queue' => 0 ), $got['running'], 'nothing, and no Action Scheduler here' );
		$this->assertArrayNotHasKey( 'running', $this->ok( 'hosting', 'site.resume', array() ) );
		$this->assertArrayNotHasKey( 'running', $this->ok( 'hosting', 'site.get', array() ), 'only while paused' );

		$wpdb->query( "CREATE TABLE {$wpdb->prefix}actionscheduler_actions ( action_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, status varchar(20) NOT NULL )" ); // phpcs:ignore
		try {
			$wpdb->query( "INSERT INTO {$wpdb->prefix}actionscheduler_actions (status) VALUES ('in-progress'), ('in-progress'), ('pending'), ('complete')" ); // phpcs:ignore
			set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) ) ); // a cron run that began a moment ago
			$got = $this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
			$this->assertSame( array( 'cron' => true, 'queue' => 2 ), $got['running'] );
			$this->assertSame( $got['running'], $this->ok( 'hosting', 'site.get', array() )['running'] );
			set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) - 120 ) ); // a lock WordPress no longer honours
			$wpdb->query( "UPDATE {$wpdb->prefix}actionscheduler_actions SET status = 'complete'" ); // phpcs:ignore
			$this->assertSame( array( 'cron' => false, 'queue' => 0 ), $this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) )['running'], 'done: the final pull can begin' );
		} finally {
			delete_transient( 'doing_cron' );
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}actionscheduler_actions" ); // phpcs:ignore
		}
	}

	/** Once the move has succeeded, the old site stays closed for good, whatever comes after, until site.resume. */
	public function test_a_moved_sites_pause_has_no_end_survives_every_run_and_only_resume_ends_it(): void {
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600, 'reason' => 'move' ) );
		$got = $this->ok( 'hosting', 'site.pause', array( 'moved' => true ), self::BY );
		$this->assertTrue( $got['paused']['moved'] );
		$this->assertArrayNotHasKey( 'until', $got['paused'], 'no end' );
		$this->assertSame( 'move', $got['paused']['reason'] );
		clearstatcache();
		$this->assertSame( 2147483647, filemtime( Maintenance::path() ), "the file's time the latest every filesystem holds: WordPress honours it until then" );
		[ $status, $r ] = $this->op( 'hosting', 'site.pause', array( 'moved' => true, 'until' => 600 ) );
		$this->assertSame( array( 400, 'malformed' ), array( $status, $r['refused'] ), 'until has no place beside moved' );

		$again = $this->ok( 'hosting', 'site.pause', array( 'until' => 60 ) );
		$this->assertSame( $got['paused'], $again['paused'], 'a later pause never gives it an end' );
		Pause::end_if_over();
		Pause::boot();
		Maintenance::sweep();
		clearstatcache();
		$this->assertSame( 2147483647, filemtime( Maintenance::path() ), 'nothing that runs ends or moves it' );
		$this->assertSame( 503, $this->http( '/' )[0] );
		$this->assertSame( $got['paused'], $this->ok( 'hosting', 'site.get', array() )['paused'] );
		[ $status, $r ] = $this->op( 'staging', 'reservation.create', array( 'release' => \ManagedWord\Plugin\Ids::make( 'rel' ), 'counters' => array( 'posts' => 1 ) ) );
		$this->assertSame( array( 409, true ), array( $status, $r['paused']['moved'] ?? null ) );

		$entries = $this->site_entries();
		$this->assertSame( 'pause', end( $entries )['action'] );
		$this->assertContains( 'moved', end( $entries )['parts'], 'the history says it moved' );

		$this->assertSame( array( 'resumed' => true ), $this->ok( 'hosting', 'site.resume', array() ), 'resume still ends it while the keys exist' );
		$this->assertFileDoesNotExist( Maintenance::path() );
		$this->assertSame( 200, $this->http( '/' )[0] );
	}

	/** WordPress 6.5 autoloads only 'yes' (6.6 added on and auto-on): the pause must be among them on both. */
	public function test_the_pause_is_autoloaded_as_wordpress_6_5_reads_it(): void {
		global $wpdb;
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		$this->assertSame( 'yes', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Pause::OPTION ) ) );
		$this->ok( 'hosting', 'site.pause', array( 'until' => 900 ) );
		$this->assertSame( 'yes', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Pause::OPTION ) ), 'and stays so' );
	}

	/** A request that loaded the pause before another ended it never puts its maintenance back. */
	public function test_boot_never_undoes_a_pause_another_request_just_ended(): void {
		global $wpdb;
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		$this->assertNotNull( Pause::stored(), 'this request has the pause among its loaded options' );
		$c = $this->db(); // another request resumes the site meanwhile
		$c->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", Pause::OPTION ) );
		$c->close();
		Maintenance::remove( Maintenance::PAUSE );
		$this->assertNotNull( Pause::stored(), 'still loaded here' );
		Pause::boot();
		$this->assertFileDoesNotExist( Maintenance::path(), 'and its maintenance stays off' );

		// Moved on by another request: the file is set to the end the database holds, never the one loaded here.
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		Pause::stored(); // loaded
		$later = time() + 1200;
		$c     = $this->db();
		$c->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", wp_json_encode( array( 'until' => $later, 'since' => time() ) ), Pause::OPTION ) );
		$c->close();
		touch( Maintenance::path(), time() - 3600 );
		Pause::boot();
		clearstatcache();
		$this->assertSame( $later - Maintenance::LIFE, filemtime( Maintenance::path() ) );
	}

	/** How long hosting waits for what the plugin can't see: the longest a web request can still run. */
	public function test_the_pause_says_how_long_to_let_work_from_before_it_settle(): void {
		$was = ini_get( 'max_execution_time' );
		try {
			ini_set( 'max_execution_time', '0' );
			$this->assertNull( $this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) )['settle'], 'no limit: unbounded' );
			ini_set( 'max_execution_time', '30' );
			$this->assertSame( 60, $this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) )['settle'], "WordPress's cron lock, the longer" );
			ini_set( 'max_execution_time', '300' );
			$this->assertSame( 300, $this->ok( 'hosting', 'site.get', array() )['settle'], "PHP's limit, the longer" );
			add_filter( 'action_scheduler_queue_runner_time_limit', static fn() => 900 );
			eval( 'function as_schedule_single_action() {}' ); // Action Scheduler, as far as the pause can tell
			$this->assertSame( 900, $this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) )['settle'], "Action Scheduler's, the longest" );
			$this->ok( 'hosting', 'site.resume', array() );
			$this->assertArrayNotHasKey( 'settle', $this->ok( 'hosting', 'site.get', array() ), 'only while paused' );
		} finally {
			ini_set( 'max_execution_time', (string) $was );
			remove_all_filters( 'action_scheduler_queue_runner_time_limit' );
		}
	}

	public function test_a_pause_never_travels_in_a_pull_and_a_staging_copy_is_never_paused(): void {
		$this->ok( 'hosting', 'site.pause', array( 'until' => 600 ) );
		$this->assertTrue( \ManagedWord\Plugin\Release\Rows::own_name( Pause::OPTION ) );
		$this->assertMatchesRegularExpression( Export::OWN_OPTIONS, Pause::OPTION );
	}
}
