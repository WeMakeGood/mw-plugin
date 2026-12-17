<?php
namespace ManagedWord\Tests\Support;

use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Restore\Env;
use ManagedWord\Plugin\Restore\Lists;
use ManagedWord\Plugin\Stream\Push;

/**
 * Plays Backups for the tests: a backup made from a real pull of the site (its dump, its file list with each file's
 * SHA-256 and a copy of its bytes, its layout), and a restore of it driven through any transport (in this process, or
 * over HTTP to restore.php), pushing only what the site no longer holds exactly, as Backups would.
 */
final class Restorer {

	/**
	 * @param \Closure $call fn( string $op, array $args ): array{0: int, 1: array}, a signed request as Backups sends it.
	 * @param \Closure $push fn( string $body, string $token ): array{0: int, 1: string}, a push, its raw answer.
	 * @param int      $max  The largest push body sent.
	 */
	public function __construct( private \Closure $call, private \Closure $push, private int $max = 4000000 ) {}

	/**
	 * A backup of the site from a ready pull: its lists in a restore's order, each file's bytes kept by SHA-256 in $cas
	 * (but the plugin's own folder, which a restore never touches, listed with its sizes only).
	 *
	 * @return array{dump: string, lists: array<string, array>, layout: array, cas: string, prefix: string}
	 */
	public static function backup( string $pull, string $cas ): array {
		$dir      = Pull::dir( $pull, false );
		$manifest = json_decode( (string) file_get_contents( "{$dir}/manifest.json" ), true );
		$layout   = json_decode( (string) file_get_contents( "{$dir}/manifest.json" ), false )->roots; // its empty objects kept
		$roots    = json_decode( (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT root FROM ' . $GLOBALS['wpdb']->prefix . 'mw_pulls WHERE pull_id = %s', $pull ) ), true );
		$plugin   = Env::plugin_dir();
		is_dir( $cas ) || mkdir( $cas, 0700, true );
		$lists = array();
		foreach ( json_decode( (string) file_get_contents( "{$dir}/files.json" ), true ) as $e ) {
			[ $role, $path, $size, , $mode ] = $e;
			$rel = (string) FileList::bytes( $path );
			if ( str_ends_with( $rel, '/' ) ) {
				$lists[ $role ][] = array( $path, $mode );
				continue;
			}
			$abs = $roots[ $role ] . '/' . $rel;
			if ( str_starts_with( $abs, $plugin . '/' ) ) {
				$lists[ $role ][] = array( $path, (int) $size, str_repeat( '0', 64 ), $mode ); // never touched: never read
				continue;
			}
			$sha = hash_file( 'sha256', $abs );
			if ( ! is_file( "{$cas}/{$sha}" ) ) {
				copy( $abs, "{$cas}/{$sha}" );
			}
			$lists[ $role ][] = array( $path, (int) filesize( "{$cas}/{$sha}" ), $sha, $mode );
		}
		foreach ( $lists as $role => &$l ) {
			usort( $l, static fn( $a, $b ) => strcmp( self::key( $a ), self::key( $b ) ) );
		}
		unset( $l );
		$dump = "{$cas}/dump-{$pull}.sql.gz";
		copy( "{$dir}/database.sql.gz", $dump );
		return array( 'dump' => $dump, 'lists' => $lists, 'layout' => $layout, 'cas' => $cas, 'prefix' => (string) $manifest['prefix'], 'roots' => $roots, 'leave_alone' => (array) $manifest['leave_out_files'], 'not_walked' => (array) ( $manifest['not_walked'] ?? array() ) );
	}

	/** An entry's place in a restore list's order (Lists::entry's key). */
	public static function key( array $e ): string {
		$p = (string) FileList::bytes( $e[0] );
		return 2 === count( $e ) ? strtr( substr( $p, 0, -1 ), '/', "\0" ) . "\0" : strtr( $p, '/', "\0" );
	}

	/** A list as restore-list lines. */
	public static function jsonl( array $entries ): string {
		$out = '';
		foreach ( $entries as $e ) {
			$out .= json_encode( $e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		}
		return $out;
	}

	/** The backup's manifest for restore $id, and its lists' bytes by role. @return array{0: string, 1: array<string, string>} */
	public static function manifest( array $backup, string $id ): array {
		$lists = array();
		$bytes = array();
		foreach ( $backup['lists'] as $role => $entries ) {
			$bytes[ $role ] = self::jsonl( $entries );
			$lists[ $role ] = array( 'size' => strlen( $bytes[ $role ] ), 'sha256' => hash( 'sha256', $bytes[ $role ] ), 'entries' => count( $entries ) );
		}
		$m = array(
			'format'      => 'mw-restore-1',
			'restore'     => $id,
			'prefix'      => $backup['prefix'],
			'database'    => array( 'size' => filesize( $backup['dump'] ), 'sha256' => hash_file( 'sha256', $backup['dump'] ) ),
			'layout'      => $backup['layout'],
			'lists'       => (object) $lists,
			'leave_alone' => $backup['leave_alone'],
		) + ( empty( $backup['not_walked'] ) ? array() : array( 'not_walked' => $backup['not_walked'] ) );
		return array( json_encode( $m, JSON_UNESCAPED_SLASHES ), $bytes );
	}

	/**
	 * restore.create, and every unit pushed that's needed; returns [ id, restore.get's last answer, the push token ].
	 * $skip: files ("root:path") never pushed, as a pusher that sent them before and finds them unchanged leaves them.
	 */
	public function prepare( array $backup, ?string $id = null, bool $all = false, array $skip = array() ): array {
		$id                  = $id ?? \ManagedWord\Plugin\Ids::make( 'rst' );
		[ $manifest, $lists ] = self::manifest( $backup, $id );
		[ $status, $made ]   = ( $this->call )( 'restore.create', array( 'restore' => $id, 'summary' => array( 'size' => strlen( $manifest ), 'sha256' => hash( 'sha256', $manifest ) ) ) );
		if ( 200 !== $status ) {
			throw new \RuntimeException( 'restore.create answered ' . $status . ': ' . json_encode( $made ) );
		}
		$token = (string) $made['result']['token'];
		$this->send( $id, $token, array( array( 0, null, $manifest ) ) );
		$this->get( $id ); // checks the manifest: the database and lists are units now
		$units = array( array( 1, null, (string) file_get_contents( $backup['dump'] ) ) );
		$roles = array( 'wordpress' => 2, 'content' => 3, 'uploads' => 4 );
		foreach ( $lists as $role => $b ) {
			$units[] = array( $roles[ $role ], null, $b );
		}
		$this->send( $id, $token, $units );
		$got = $this->get( $id ); // checks the lists: each file is a unit now
		if ( true !== ( $got['manifest']['checked'] ?? null ) || 'created' !== $got['state'] ) {
			throw new \RuntimeException( 'The restore\'s lists were not checked: ' . json_encode( $got ) );
		}
		// Each file the site no longer holds exactly (or every one, $all), from the backup's copies.
		$files = array();
		foreach ( $backup['lists'] as $role => $entries ) {
			foreach ( $entries as $f => $e ) {
				if ( 4 !== count( $e ) || 0 === $e[1] || str_repeat( '0', 64 ) === $e[2] ) {
					continue;
				}
				$abs = $backup['roots'][ $role ] . '/' . FileList::bytes( $e[0] );
				if ( in_array( $role . ':' . FileList::bytes( $e[0] ), $skip, true ) ) {
					continue;
				}
				if ( ! $all && is_file( $abs ) && ! is_link( $abs ) && filesize( $abs ) === $e[1] && hash_file( 'sha256', $abs ) === $e[2] ) {
					continue;
				}
				$files[] = array( $roles[ $role ] + 3, $f, (string) file_get_contents( $backup['cas'] . '/' . $e[2] ) );
			}
		}
		$this->send( $id, $token, $files );
		return array( $id, $this->get( $id ), $token );
	}

	/** A signed request as Backups sends it: [ status, answer ]. */
	public function call( string $op, array $args ): array {
		return ( $this->call )( $op, $args );
	}

	/** restore.get's answer (asserting it answered). */
	public function get( string $id ): array {
		[ $status, $got ] = ( $this->call )( 'restore.get', array( 'restore' => $id ) );
		if ( 200 !== $status ) {
			throw new \RuntimeException( 'restore.get answered ' . $status . ': ' . json_encode( $got ) );
		}
		return $got['result'];
	}

	/** restore.apply: [ status, answer ]. */
	public function apply( string $id ): array {
		return ( $this->call )( 'restore.apply', array( 'restore' => $id ) );
	}

	/** Units pushed in bodies of at most $max bytes, each answer checked. @param array<int, array{0: int, 1: ?int, 2: string}> $units */
	public function send( string $id, string $token, array $units ): void {
		$bodies = array();
		$body   = '';
		foreach ( $units as [ $n, $f, $bytes ] ) {
			$size = $this->max - 4096;
			for ( $at = 0; $at < max( 1, strlen( $bytes ) ); $at += $size ) {
				$piece = (string) substr( $bytes, $at, $size );
				$part  = json_encode( array( 'part' => array( 'n' => $n ) + ( null === $f ? array() : array( 'f' => $f ) ) + array( 'offset' => $at, 'length' => strlen( $piece ) ) ) ) . "\n" . $piece . json_encode( array( 'sum' => array( 'crc32' => hash( 'crc32b', $piece ) ) ) ) . "\n";
				if ( '' !== $body && strlen( $body ) + strlen( $part ) > $this->max - 64 ) {
					$bodies[] = $body;
					$body     = '';
				}
				$body .= $part;
			}
		}
		if ( '' !== $body ) {
			$bodies[] = $body;
		}
		foreach ( $bodies as $b ) {
			[ $status, $out ] = ( $this->push )( Push::MAGIC . json_encode( array( 'push' => array( 'release' => $id ) ) ) . "\n" . $b . "{\"end\":{}}\n", $token );
			if ( 200 !== $status || str_contains( $out, '"rejected"' ) ) {
				throw new \RuntimeException( "A push answered {$status}: " . substr( $out, 0, 600 ) );
			}
		}
	}

	/** Lists the entries of a backup's lists as they'd be checked: Lists::entry on each line (for assertions). */
	public static function entries( array $backup, string $role ): \Generator {
		foreach ( $backup['lists'][ $role ] as $f => $e ) {
			yield Lists::entry( json_encode( $e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n", $f );
		}
	}
}
