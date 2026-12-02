<?php
/**
 * The pull: a copy of the site as one moment's database and its file list, for Staging, Backups or hosting
 * (pull.create, pull.get, pull.delete). The caller polls pull.get until the pull is ready, then reads its outputs and
 * the files it lists through the stream (stream.php) with the pull's token.
 *
 * Each caller pulls at its own level: Staging at staging, Backups at backup, hosting at move. backup and move take
 * the whole database, and a move also its site's own settings from wp-config.php (config.json, Config); staging takes it but for what the caller's leave_out names (tables as structure only, columns
 * at their stand-in value). Every level takes the files of the site's three roots (Layout: wordpress, content,
 * uploads) but for what leave_out_files names, and hashes the site's own code at the paths own names. The plugin
 * holds no rules of its own about a site's data or files: the caller sends what each pull needs.
 *
 * A pull belongs to the key that made it: pull.get and pull.delete answer only that key, and answer any other exactly
 * as for a pull that isn't there.
 *
 * pull.create is idempotent when the caller names the request (its own key for it, 16-64 characters): the same
 * request from the same caller's key within REQUEST_TTL answers with the pull it already made and that pull's state
 * (running, ready or failed), never a second pull and never busy for its own pull. A unique index on the caller's key
 * and the request key keeps two at once from both making one. The key compares exactly (ascii_bin), and names the
 * arguments it was first sent with (a hash of their canonical form): the same key with other arguments is refused as
 * request_reused, never answered with a pull made for something else.
 *
 * A pull takes the site's lease (holder the pull's ID, op pull.create) before it starts and keeps it until its outputs
 * are written, so no release, update or restore changes the site mid-copy; a pull asked for while the lease is held is
 * refused as busy, which passes with time. The lease is extended as the export, the file walk and the hashing go, but
 * only while it's still the pull's (Lease::extend): a pull that outlived its lease fails rather than taking it back.
 * A pull that dies leaves the site locked for at most LEASE seconds, and pull.get then reports it failed.
 *
 * Under PHP-FPM, pull.create answers "running" at once and the work carries on after the answer is sent; under the
 * CLI or mod_php it runs before answering. Running after the answer isn't proof against every host limit: PHP-FPM's
 * request_terminate_timeout still applies, and LiteSpeed has no fastcgi_finish_request, so the pull runs before its
 * answer there and the proxy's timeout applies. A pull cut off that way fails when its lease expires.
 *
 * Each pull's record is a row in {prefix}mw_pulls. Its token (64 hex) is made when pull.get first finds the pull
 * ready, or when the pull's own key asks for a new one (renew_token, when a token was lost); only its SHA-256 is kept.
 * The outputs are recorded ready only while the pull is still running, its lease still held and the site's change
 * mark still the one it recorded: a pull deleted part-way stays deleted, and a failed pull leaves no partial outputs. Pull folders older than a day, and their records, are
 * removed by an hourly cron.
 */

namespace ManagedWord\Plugin\Pull;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\Ids;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Schema;

final class Pull {

	const ID_RE = '/^pull_[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

	/** The pull's outputs, in the stream's order for list "pull". config.json is a move pull's only (Config). */
	const OUTPUTS = array( 'database.sql.gz', 'fingerprints.json', 'manifest.json', 'files.json', 'config.json' );

	/** The outputs only a move pull has. */
	const MOVE_ONLY = array( 'config.json' );

	/** How long the lease is taken for; the work extends it every TICK seconds. */
	const LEASE = 300;
	const TICK  = 30;

	const CRON = 'mw_pull_cleanup';

	/** How long a request key names its pull: a retry within it gets the same pull. */
	const REQUEST_TTL = 86400;

	/** Each caller's level. */
	const LEVELS = array( 'staging' => 'staging', 'backups' => 'backup', 'hosting' => 'move' );

	public static function register( Ops $ops ): void {
		$callers = array_keys( self::LEVELS );
		$ops->add( 'pull.create', $callers, static fn( array $args, array $request ): array => self::create( $args, (string) $request['key'], (string) $request['caller'] ) );
		$ops->add( 'pull.get', $callers, static fn( array $args, array $request ): array => self::get( (string) $args['pull'], (string) $request['key'], ! empty( $args['renew_token'] ) ) );
		$ops->add( 'pull.delete', $callers, static fn( array $args, array $request ): array => self::delete( (string) $args['pull'], (string) $request['key'] ) );
		add_action( self::CRON, array( self::class, 'cleanup' ) );
		add_action( 'init', static function (): void {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
			}
		} );
	}

	/* ------------------------------------------------------------------------------------------ operations */

	/** pull.create: checks the level and what's left out, takes the lease, records the pull, and runs it. */
	public static function create( array $args, string $key, string $caller, ?bool $background = null ): array {
		global $wpdb;
		$level = (string) $args['level'];
		if ( ( self::LEVELS[ $caller ] ?? null ) !== $level ) {
			throw new Refusal( 'not_allowed', ucfirst( $caller ) . ' pulls at level ' . ( self::LEVELS[ $caller ] ?? 'none' ) . " only, not {$level}." );
		}
		$leave_out = (array) ( $args['leave_out'] ?? array() );
		if ( $leave_out ) {
			$db  = Export::connect();
			$why = ( new Export( $db, $wpdb->prefix, $leave_out ) )->check_leave_out();
			$db->close();
			if ( null !== $why ) {
				throw new Refusal( 'bad_leave_out', $why );
			}
		}
		$request = isset( $args['request'] ) ? (string) $args['request'] : null;
		$hash    = self::args_hash( $args );
		if ( null !== $request ) {
			$made = self::requested( $key, $request, $hash );
			if ( null !== $made ) {
				return self::answer( $made ); // a retry: the pull this request already made
			}
		}
		$roots = Layout::current();
		$id    = Ids::make( 'pull' );
		$lease = Lease::wordpress();
		try {
			$lease->take( $id, 'pull.create', self::LEASE, time() ); // busy, if another holds it
		} catch ( Refusal $busy ) {
			// Perhaps its own pull: one made by this same request a moment ago holds the lease, and its record isn't
			// written yet. Only then is it worth waiting (a moment, for the record); anything else is busy at once.
			for ( $n = 0; null !== $request && $n < 10 && self::record_pending( $lease ); $n++ ) {
				usleep( 100000 );
				$made = self::requested( $key, $request, $hash );
				if ( null !== $made ) {
					return self::answer( $made );
				}
			}
			$made = null === $request ? null : self::requested( $key, $request, $hash );
			if ( null !== $made ) {
				return self::answer( $made );
			}
			throw $busy;
		}
		// A restore stopped part-way: the site is neither the backup nor what it was, so nothing is copied until it ends.
		\ManagedWord\Plugin\Restore\Restores::refuse( 'pull.create', static fn() => $lease->release( $id ) );
		try {
			$mark = Changes::current();
			// A duplicate request key is expected here (two retries at once) and handled below, so wpdb mustn't print
			// it into the answer (under WP_DEBUG_DISPLAY) or log it as if something were wrong.
			$quiet = $wpdb->suppress_errors( true );
			$made  = $wpdb->insert( Schema::pulls(), array(
				'pull_id'     => $id,
				'owner_key'   => $key,
				'level'       => $level,
				'state'       => 'running',
				'created'     => gmdate( 'Y-m-d H:i:s' ),
				'root'        => Out::json( $roots ),
				'change_mark' => $mark,
				'request_key' => $request,
				'request_hash' => null === $request ? null : $hash,
			) );
			$wpdb->suppress_errors( $quiet );
			if ( 1 !== $made ) {
				$other = null === $request ? null : self::requested( $key, $request, $hash );
				if ( null !== $other ) { // the same request made its pull meanwhile: that one is the answer
					$lease->release( $id );
					return self::answer( $other );
				}
				throw new Failure( 'database', "The pull's record couldn't be written: " . $wpdb->last_error );
			}
		} catch ( \Throwable $e ) {
			$lease->release( $id );
			$code = Failure::code( $e );
			return array( 'pull' => $id, 'state' => 'failed', 'why' => self::why( $e, '' ), 'code' => $code, 'passes' => Failure::passes( $code ) );
		}
		$background ??= function_exists( 'fastcgi_finish_request' ) && 'cli' !== PHP_SAPI;
		if ( $background ) {
			register_shutdown_function( static function () use ( $id, $level, $args, $roots, $mark ): void {
				fastcgi_finish_request(); // the answer has been written: send it, then work
				ignore_user_abort( true );
				try {
					self::run( $id, $level, $args, $roots, $mark );
				} catch ( \Throwable $e ) { // nothing may escape into the site's logs with its paths
					self::fail( $id, self::why( $e, '' ), Failure::code( $e ) );
					Lease::wordpress()->release( $id );
				}
			} );
			return array( 'pull' => $id, 'state' => 'running' );
		}
		$state = self::run( $id, $level, $args, $roots, $mark );
		$out   = array( 'pull' => $id, 'state' => 'ready' === $state ? 'ready' : 'failed' );
		if ( 'ready' !== $state ) {
			$record      = 'deleted' === $state ? null : self::record( $id );
			$out['why']  = null === $record ? 'The pull was deleted, or lost its record, before it finished.' : (string) ( $record['why'] ?? 'The pull failed.' );
			$out['code'] = null === $record ? 'internal' : ( (string) ( $record['code'] ?? '' ) ?: 'internal' );
			$out['passes'] = Failure::passes( $out['code'] );
		}
		return $out;
	}

	/**
	 * The pull a caller's key made for a request key within REQUEST_TTL, or null. A record that old or older keeps its
	 * pull but lets go of the request key, so the key can name a new pull.
	 */
	private static function requested( string $key, string $request, string $hash ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::pulls() . ' WHERE owner_key = %s AND request_key = %s', $key, $request ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! is_array( $row ) ) {
			return null;
		}
		if ( strtotime( $row['created'] . ' UTC' ) < time() - self::REQUEST_TTL ) {
			$wpdb->update( Schema::pulls(), array( 'request_key' => null ), array( 'pull_id' => $row['pull_id'] ) );
			return null;
		}
		if ( ! hash_equals( (string) $row['request_hash'], $hash ) ) {
			throw new Refusal( 'request_reused', 'This request key already named a pull with other arguments: send a new key for a new pull.' );
		}
		return $row;
	}

	/**
	 * A hash of pull.create's arguments (all but the request key) in a canonical form: objects by key, and lists of
	 * names in order, since leave_out's tables, leave_out_files and own are sets. The same arguments sent in another
	 * order are the same request.
	 */
	public static function args_hash( array $args ): string {
		unset( $args['request'] );
		$canon = static function ( $v ) use ( &$canon ) {
			if ( ! is_array( $v ) ) {
				return $v;
			}
			$v = array_map( $canon, $v );
			if ( array_is_list( $v ) ) {
				if ( ! array_filter( $v, 'is_array' ) ) {
					sort( $v, SORT_STRING );
				}
				return $v;
			}
			ksort( $v, SORT_STRING );
			return $v;
		};
		return hash( 'sha256', Out::json( $canon( $args ) ) );
	}

	/** Whether the lease is held by a pull being made whose record isn't written yet: the moment a retry may wait out. */
	private static function record_pending( Lease $lease ): bool {
		$held = $lease->held( time() );
		return null !== $held && 'pull.create' === $held['op'] && null === self::record( (string) $held['holder'] );
	}

	/**
	 * pull.create's answer for a pull that already exists: its state as pull.get would say it, never its token (that
	 * comes from pull.get, once).
	 */
	private static function answer( array $p ): array {
		global $wpdb;
		$id = (string) $p['pull_id'];
		if ( 'running' === $p['state'] && ! self::holds_lease( $id ) ) { // a running pull without its lease has stopped
			$wpdb->update( Schema::pulls(), array( 'state' => 'failed', 'why' => 'The pull stopped before it finished.', 'code' => 'stopped', 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pull_id' => $id, 'state' => 'running' ) );
			$p = self::record( $id ) ?? $p;
		}
		$out = array( 'pull' => $id, 'state' => (string) $p['state'] );
		if ( 'failed' === $p['state'] ) {
			$code = (string) ( $p['code'] ?? '' ) ?: 'internal';
			$out += array( 'why' => (string) $p['why'], 'code' => $code, 'passes' => Failure::passes( $code ) );
		}
		return $out;
	}

	/** pull.get: running, ready (with a token when one is made now), or failed with why. */
	public static function get( string $id, string $key, bool $renew = false ): array {
		global $wpdb;
		$p = self::mine( $id, $key );
		if ( 'running' === $p['state'] && ! self::holds_lease( $id ) ) {
			// The lease is released only after the state is written, so a running pull without it has stopped.
			$wpdb->update( Schema::pulls(), array( 'state' => 'failed', 'why' => 'The pull stopped before it finished.', 'code' => 'stopped', 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pull_id' => $id, 'state' => 'running' ) );
			$p = self::mine( $id, $key );
		}
		$out = array( 'pull' => $id, 'level' => $p['level'], 'state' => $p['state'] );
		if ( 'failed' === $p['state'] ) {
			$code = (string) ( $p['code'] ?? '' ) ?: 'internal';
			return $out + array( 'why' => (string) $p['why'], 'code' => $code, 'passes' => Failure::passes( $code ) );
		}
		if ( 'ready' !== $p['state'] ) {
			return $out;
		}
		if ( null === $p['token_hash'] || $renew ) {
			$token = self::issue( $id, $p['token_hash'] );
			if ( null !== $token ) {
				$out['token'] = $token;
			}
		}
		return $out + array( 'files' => json_decode( (string) $p['files'], true ), 'not_consistent' => json_decode( (string) $p['not_consistent'], true ) ?: array(), 'stream' => self::stream_urls() );
	}

	/**
	 * Where the stream answers, so a caller never has to guess where the plugin lives (Bedrock and others move it):
	 * stream.php itself, and the fallback REST route as ?rest_route=, which works without pretty permalinks.
	 *
	 * Each takes the scheme the site's stored address gives (siteurl for stream.php, home for the route), never the
	 * scheme of the request that asked: behind a proxy that ends TLS, is_ssl() is false and plugins_url() and home_url()
	 * would answer http://, and the token would then travel in clear.
	 *
	 * @return array{direct: string, fallback: string}
	 */
	public static function stream_urls(): array {
		$scheme = static fn( string $option ): string => 'https' === strtolower( (string) wp_parse_url( (string) get_option( $option ), PHP_URL_SCHEME ) ) ? 'https' : 'http';
		return array(
			'direct'   => set_url_scheme( plugins_url( 'stream.php', \ManagedWord\Plugin\Plugin::dir() . '/managedword.php' ), $scheme( 'siteurl' ) ),
			'fallback' => add_query_arg( 'rest_route', '/managedword/v1/stream', home_url( '/', $scheme( 'home' ) ) ),
		);
	}

	/**
	 * A new token for a ready pull, replacing the one whose hash was read ($was, null for none yet), or null when
	 * another pull.get replaced it first. The swap is one conditional UPDATE on the hash that was read, so of two
	 * pull.gets at once only one gets a token that works; the other gets none and may ask again.
	 */
	public static function issue( string $id, ?string $was ): ?string {
		global $wpdb;
		$token = bin2hex( random_bytes( 32 ) );
		$sql   = null === $was
			? $wpdb->prepare( 'UPDATE ' . Schema::pulls() . " SET token_hash = %s WHERE pull_id = %s AND state = 'ready' AND token_hash IS NULL", hash( 'sha256', $token ), $id ) // phpcs:ignore WordPress.DB.PreparedSQL
			: $wpdb->prepare( 'UPDATE ' . Schema::pulls() . " SET token_hash = %s WHERE pull_id = %s AND state = 'ready' AND token_hash = %s", hash( 'sha256', $token ), $id, $was ); // phpcs:ignore WordPress.DB.PreparedSQL
		return 1 === (int) $wpdb->query( $sql ) ? $token : null;
	}

	/** pull.delete: the pull's folder and record removed. A pull still running is busy until it ends. */
	public static function delete( string $id, string $key ): array {
		global $wpdb;
		$p = self::record( $id );
		if ( null === $p || ! hash_equals( (string) $p['owner_key'], $key ) ) {
			return array( 'pull' => $id, 'outcome' => 'already_gone' ); // another key's pull is answered as one that isn't there
		}
		if ( 'running' === $p['state'] && self::holds_lease( $id ) ) {
			throw new Refusal( 'busy', 'The pull is still running; delete it once pull.get says it has ended.' );
		}
		// The record goes first: a run that outlived its lease finds no running record and writes nothing more.
		$wpdb->delete( Schema::pulls(), array( 'pull_id' => $id ) );
		Out::quietly( static fn() => PrivateDir::remove_tree( self::dir( $id, false ) ) );
		return array( 'pull' => $id, 'outcome' => 'removed' );
	}

	/* ------------------------------------------------------------------------------------------ the work */

	/** Writes the pull's outputs and records the outcome; the lease is given up after. Returns ready, failed or deleted. */
	public static function run( string $id, string $level, array $args, array $roots, string $mark ): string {
		return Out::quietly( static fn(): string => self::work( $id, $level, $args, $roots, $mark ) );
	}

	private static function work( string $id, string $level, array $args, array $roots, string $mark ): string {
		global $wpdb;
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		$lease = Lease::wordpress();
		$keep  = static function () use ( $lease, $id ): void {
			if ( ! $lease->extend( $id, self::LEASE, time() ) ) {
				throw new Failure( 'lease_lost', "The pull lost the site's lease (it ran out, or another took it), so its copy may not be one moment's." );
			}
		};
		$last  = time();
		$tick  = static function () use ( $keep, &$last ): void {
			if ( time() - $last >= self::TICK ) {
				$last = time();
				$keep();
			}
		};
		$dir   = '';
		$state = 'failed';
		try {
			$dir = self::dir( $id, true );
			$db  = Export::connect();
			try {
				$export = new Export( $db, $wpdb->prefix, (array) ( $args['leave_out'] ?? array() ), $tick );
				$at     = gmdate( 'c' );
				$report = $export->run( "{$dir}/database.sql.gz", "{$dir}/fingerprints.json", "Managed Word pull {$id}, {$at}, level {$level}" );
			} finally {
				$db->close();
			}
			$private = array( PrivateDir::path( false ) );
			$plan    = Layout::plan( $roots, $private[0] );
			[ $list, $skipped, $bytes, $unmatched, $unread, $not_walked ] = FileList::walk( $plan['walk'], (array) ( $args['leave_out_files'] ?? array() ), $private, $tick );
			foreach ( $unread as $role => $why ) {
				$plan['manifest'][ $role ] = array( 'unreadable' => $why ); // never read as an empty root
			}
			FilesIndex::write( "{$dir}/files.json", "{$dir}/files.idx", $list );
			$own = array();
			foreach ( (array) ( $args['own'] ?? array() ) as $spec ) {
				$p = Layout::parse( (string) $spec );
				if ( null !== $p && isset( $plan['manifest'][ $p[0] ]['refused'] ) ) {
					$own[ $spec ] = array( 'refused' => true ); // its root is refused, so nothing under it is read
					continue;
				}
				$abs          = null !== $p && null !== ( $roots[ $p[0] ] ?? null ) ? Layout::resolve( $roots[ $p[0] ], $p[1] ) : null;
				$own[ $spec ] = null === $abs ? array( 'missing' => true ) : OwnCode::hash( $abs, $tick, $private );
			}
			$manifest = array(
				'format'                    => 'mw-pull-1',
				'pull'                      => $id,
				'site'                      => Link::site(),
				'home'                      => home_url(),
				'level'                     => $level,
				'at'                        => $at,
				'prefix'                    => $wpdb->prefix,
				'roots'                     => (object) array_map( static fn( $r ) => (object) $r, $plan['manifest'] ),
				'tables'                    => (object) $report['tables'],
				'not_consistent'            => $report['not_consistent'],
				'not_fingerprinted'         => $report['not_fingerprinted'],
				'left_out'                  => $report['left_out'],
				'leave_out'                 => (object) ( $args['leave_out'] ?? array() ),
				'leave_out_files'           => array_values( (array) ( $args['leave_out_files'] ?? array() ) ),
				'leave_out_files_unmatched' => $unmatched,
				'files'                     => array( 'count' => count( $list ), 'bytes' => $bytes, 'left_out' => (object) $skipped ),
				'not_walked'                => array_values( array_map( array( FileList::class, 'path' ), $not_walked ) ),
				'own'                       => (object) $own,
			);
			Out::put( "{$dir}/manifest.json", Out::json( $manifest, JSON_PRETTY_PRINT ) );
			if ( 'move' === $level ) {
				Out::put( "{$dir}/config.json", Out::json( Config::read( Config::file() ), JSON_PRETTY_PRINT ) ); // the site's own settings, for its new install
			}
			$files = array();
			foreach ( self::OUTPUTS as $f ) {
				if ( 'move' !== $level && in_array( $f, self::MOVE_ONLY, true ) ) {
					continue;
				}
				$files[ $f ] = array( 'size' => (int) filesize( "{$dir}/{$f}" ), 'sha256' => Out::sha256( "{$dir}/{$f}", $tick ) );
			}
			$keep(); // still the pull's lease, or the outputs may not be one moment's
			if ( ! Changes::unchanged( $mark ) ) {
				throw new Failure( 'site_changed', 'The site changed while the pull ran: make a new pull.' );
			}
			$set = $wpdb->update(
				Schema::pulls(),
				array( 'state' => 'ready', 'files' => Out::json( $files ), 'not_consistent' => Out::json( $report['not_consistent'] ), 'finished' => gmdate( 'Y-m-d H:i:s' ) ),
				array( 'pull_id' => $id, 'state' => 'running' )
			);
			if ( false === $set ) {
				throw new Failure( 'database', "The pull's record couldn't be updated: " . $wpdb->last_error );
			}
			$state = 1 === $set ? 'ready' : 'deleted';
		} catch ( \Throwable $e ) {
			$state = self::fail( $id, self::why( $e, $dir ), Failure::code( $e ) ) ? 'failed' : 'deleted';
		} finally {
			if ( 'ready' !== $state && '' !== $dir ) {
				PrivateDir::remove_tree( $dir ); // no partial outputs, and nothing written for a pull deleted meanwhile
			}
			$lease->release( $id );
		}
		return $state;
	}

	/** Records a running pull as failed; false when there's no running record left (deleted meanwhile). */
	private static function fail( string $id, string $why, string $code ): bool {
		global $wpdb;
		return 1 === $wpdb->update( Schema::pulls(), array( 'state' => 'failed', 'why' => substr( $why, 0, 900 ), 'code' => $code, 'finished' => gmdate( 'Y-m-d H:i:s' ) ), array( 'pull_id' => $id, 'state' => 'running' ) );
	}

	/** A failure's reason, without any of the site's or the plugin's paths. */
	private static function why( \Throwable $e, string $dir ): string {
		$paths = array( 'pull' => $dir, 'private' => PrivateDir::path( false ), 'wordpress' => ABSPATH, 'content' => WP_CONTENT_DIR );
		if ( function_exists( 'wp_upload_dir' ) ) {
			$paths['uploads'] = (string) ( wp_upload_dir( null, false )['basedir'] ?? '' );
		}
		foreach ( $paths as $label => $path ) { // and each as it resolves, when a link leads there
			$real = '' === $path ? false : realpath( $path );
			if ( false !== $real && $real !== rtrim( $path, '/' ) ) {
				$paths[ "{$label} " ] = $real;
			}
		}
		$paths['wordpress parent'] = dirname( rtrim( ABSPATH, '/' ) );
		return trim( str_replace( ' >', '>', Out::scrub( $e->getMessage(), $paths ) ) );
	}

	/* ------------------------------------------------------------------------------------------ records */

	/** @return ?array<string,?string> */
	public static function record( string $id ): ?array {
		global $wpdb;
		if ( ! preg_match( self::ID_RE, $id ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::pulls() . ' WHERE pull_id = %s', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return is_array( $row ) ? $row : null;
	}

	/** The pull's record when it's this key's; otherwise, as when there's none, unknown_pull. */
	private static function mine( string $id, string $key ): array {
		$p = self::record( $id );
		if ( null === $p || ! hash_equals( (string) $p['owner_key'], $key ) ) {
			throw new Refusal( 'unknown_pull', 'No such pull: it was never made here, was deleted, or is another key\'s.' );
		}
		return $p;
	}

	/** The pull's folder inside the private folder; its ID is checked before it names a path. */
	public static function dir( string $id, bool $make ): string {
		if ( ! preg_match( self::ID_RE, $id ) ) {
			throw new \InvalidArgumentException( 'Not a pull ID.' );
		}
		$dir = PrivateDir::path( $make ) . "/pull-{$id}";
		if ( $make && ! is_dir( $dir ) && ! @mkdir( $dir, 0700, true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "The pull's folder couldn't be made." );
		}
		return $dir;
	}

	private static function holds_lease( string $id ): bool {
		$held = Lease::wordpress()->held( time() );
		return null !== $held && $held['holder'] === $id;
	}

	/** Pull folders older than a day, and records older than a day, removed. */
	public static function cleanup( int $age = DAY_IN_SECONDS ): int {
		global $wpdb;
		$n    = 0;
		$base = PrivateDir::path( false );
		foreach ( '' === $base ? array() : ( glob( "{$base}/pull-*", GLOB_ONLYDIR ) ?: array() ) as $d ) {
			if ( filemtime( $d ) < time() - $age ) {
				Out::quietly( static fn() => PrivateDir::remove_tree( $d ) );
				++$n;
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::pulls() . ' WHERE created < %s', gmdate( 'Y-m-d H:i:s', time() - $age ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $n;
	}
}
