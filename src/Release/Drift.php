<?php
/**
 * drift.get: what live holds now for the rows, files and own code a rebase needs, without any rule about what they
 * mean. Read-only, and without the lease.
 * - rows (a table without the prefix, a key as fingerprints.json writes it): each row's fingerprint, by the pull's own
 *   rule (so it compares with fingerprints.json; a pull that left a column out fingerprinted it at its stand-in, so
 *   only a column left in compares), and its stored values as a release carries them; or absent. With either, the
 *   latest entry of the site's history that touched it (who, when, which code), so a rebase can prefer a person's edit. All read in one
 *   snapshot, on the release's connection, so they're one moment's.
 * - files (a root and a path): each file's size, modification and change time, and SHA-256; absent; or other (a
 *   folder, a link, a pipe, something unreadable, or a link on the way).
 * - own ("root:path", as the pull's own): each folder's or file's own-code hash, as the pull's manifest gives it.
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\History\History;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\OwnCode;

final class Drift {

	private ?Db $history = null;

	public function __construct( private Db $db, private Rows $rows ) {}

	public function __destruct() {
		$this->history?->close();
	}

	/**
	 * @param array<string, ?string> $roots Layout::current()
	 * @param string[] $private Folders never hashed.
	 */
	public function get( array $args, array $roots, array $private ): array {
		$out = array( 'rows' => array(), 'files' => array(), 'own' => array() );
		if ( ! empty( $args['rows'] ) ) {
			$this->db->q( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' );
			try {
				foreach ( (array) $args['rows'] as $r ) {
					$out['rows'][] = $this->row( (string) $r['table'], (string) $r['key'] );
				}
			} finally {
				$this->db->rollback();
			}
		}
		$plan = Layout::plan( $roots, $private[0] ?? '' )['manifest'];
		foreach ( (array) ( $args['files'] ?? array() ) as $f ) {
			$role = (string) $f['root'];
			$path = (string) $f['path'];
			$base = array( 'root' => $role, 'path' => $path );
			$root = $roots[ $role ] ?? null;
			if ( ! is_string( $root ) || isset( $plan[ $role ]['refused'] ) || ! Manifest::path_ok( $path ) ) {
				$out['files'][] = $base + array( 'other' => true );
				continue;
			}
			$look = Files::look( $root, $path );
			if ( 'file' !== $look[0] ) {
				$out['files'][] = $base + array( $look[0] => true );
				continue;
			}
			$st             = @lstat( "{$root}/{$path}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$out['files'][] = $base + array( 'size' => $look[1], 'mtime' => (int) ( $st['mtime'] ?? 0 ), 'ctime' => (int) ( $st['ctime'] ?? 0 ), 'sha256' => $look[2] );
		}
		foreach ( (array) ( $args['own'] ?? array() ) as $spec ) {
			$p = Layout::parse( (string) $spec );
			if ( null !== $p && isset( $plan[ $p[0] ]['refused'] ) ) {
				$out['own'][ $spec ] = array( 'refused' => true );
				continue;
			}
			$abs                 = null !== $p && null !== ( $roots[ $p[0] ] ?? null ) ? Layout::resolve( (string) $roots[ $p[0] ], $p[1] ) : null;
			$out['own'][ $spec ] = null === $abs ? array( 'missing' => true ) : OwnCode::hash( $abs, null, $private );
		}
		$out['own'] = (object) $out['own'];
		return $out;
	}

	private function row( string $table, string $key ): array {
		$base = array( 'table' => $table, 'key' => $key );
		$t    = $this->rows->table( $table );
		if ( null === $t ) {
			return $base + array( 'refused' => 'no_table' );
		}
		if ( $t['own'] ) {
			return $base + array( 'refused' => 'own_table' );
		}
		if ( null === $t['key'] ) {
			return $base + array( 'refused' => 'no_key' );
		}
		if ( null === Rows::key_values( $key, $t['key'], $t['columns'] ) ) {
			return $base + array( 'refused' => 'bad_key' );
		}
		$now = $this->rows->read( $t, $key, false );
		if ( null === $now ) {
			return $base + array( 'absent' => true ) + $this->history( $table, $key, null );
		}
		if ( $this->rows->own_option( $t, $now[1] ) ) {
			return $base + array( 'refused' => 'own_option' );
		}
		return $base + array( 'fingerprint' => $now[0], 'values' => (object) $now[1] ) + $this->history( $table, $key, $now[1] );
	}

	/** The latest entry of the site's history that touched the row, when there is one (History::latest). */
	private function history( string $table, string $key, ?array $values ): array {
		if ( ! \ManagedWord\Plugin\Schema::current() ) {
			return array(); // the history's table is behind this code
		}
		// On the history's own connection (WordPress's character set, as the history's names are), opened once a request.
		$this->history ??= \ManagedWord\Plugin\History\Journal::db();
		$e               = History::latest( $table, $key, $values, $this->history );
		return null === $e ? array() : array( 'history' => $e );
	}
}
