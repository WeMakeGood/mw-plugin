<?php
/**
 * A restore's .user.ini files, put in place last. A .user.ini names paths on the server it came from (Wordfence's
 * auto_prepend_file, open_basedir), and a PHP-FPM that reads one pointing at a file that isn't there fails every request,
 * the restore's own included. So Tree never puts one in place while it makes a root (an existing one stays as it is), and
 * once every root's files are made this pass goes through the lists again and puts each listed one in place, adapted
 * (HostSettings): by then every file it names is where it will be.
 *
 * Safe to run again after a stop at any point: each file's source is the backup's own bytes, checked against the list's
 * SHA-256, from (in this order) its pushed unit, the site's file when that is still exactly the backup's, or the copy kept
 * in the plugin's private folder; the result is written beside the file and renamed over it, and the file's own bytes
 * are the backup's whenever nothing needed changing (a restore on the same server gives the backup's file exactly).
 *
 * An adapted file differs from the list's SHA-256, so a later restore of the same backup (a move's final copy) would
 * find the site not holding it, and the pusher skips an unchanged file it sent before: the backup's bytes are kept
 * (private folder, restore-host/<root>-<SHA-256 of the path>) whenever a file was changed, and ready() counts the kept copy
 * as the site holding it (HostFiles::holds).
 *
 * What was changed is reported as { root, path, setting, action } (never an absolute path).
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Release\Manifest;

final class HostFiles {

	/** The file's name, and the folder of the private folder that keeps the backup's own bytes of the files changed. */
	const NAME = '.user.ini';
	const KEEP = 'restore-host';

	/** The largest file adapted. */
	const MAX = 8388608;

	/** What was changed: root, path, setting, action. @var array<int, array<string, string>> */
	public array $changes = array();

	/**
	 * @param \Closure   $kept   fn( string $path, bool $dir ): bool, Run::kept()'s test for the root.
	 * @param string     $keep   The private folder's folder for kept copies (made when a copy is first kept).
	 * @param array      $bases  HostSettings::locate()'s folders.
	 */
	public function __construct(
		private string $role,
		private string $root,
		private string $list,
		private int $n,
		private string $in,
		private Units $units,
		private \Closure $kept,
		private bool $blind,
		private string $keep,
		private array $bases,
		private \Closure $tick
	) {}

	/** Whether a path from a list is a .user.ini. */
	public static function is( string $path, bool $blind ): bool {
		$base = basename( $path );
		return $blind ? 0 === strcasecmp( $base, self::NAME ) : self::NAME === $base;
	}

	/** Where the backup's own bytes of a file changed are kept. */
	public static function copy( string $keep, string $role, string $path ): string {
		return "{$keep}/{$role}-" . hash( 'sha256', $path );
	}

	/** Whether the kept copy of a file is the backup's own, as the entry lists it. */
	public static function holds( string $keep, string $role, array $e ): bool {
		$f = self::copy( $keep, $role, $e['path'] );
		return '' !== $keep && is_file( $f ) && ! is_link( $f ) && filesize( $f ) === $e['size'] && hash_equals( $e['sha256'], (string) hash_file( 'sha256', $f ) );
	}

	/** Puts each listed .user.ini of the root in place, adapted. */
	public function make(): void {
		$exists = static fn( string $p ): bool => @file_exists( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir may hide it
		$find   = fn( string $p ): ?string => HostSettings::locate( $p, $this->bases );
		foreach ( Lists::read( $this->list ) as $e ) {
			( $this->tick )();
			if ( 'file' !== $e['kind'] || ! self::is( $e['path'], $this->blind ) || ( $this->kept )( $e['path'], false ) ) {
				continue;
			}
			$abs = "{$this->root}/{$e['path']}";
			$st  = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false !== $st && 0040000 === ( $st['mode'] & 0170000 ) ) {
				throw new Failure( 'write_failed', 'A folder on the site at ' . $this->where( $e['path'] ) . ', where the backup has a file, holds something a restore never removes, so a person handles it.' );
			}
			$was = $this->original( $e, $abs, $st );
			[ $text, $changes ] = HostSettings::adapt( $was, $exists, $find );
			if ( ! $this->holds_now( $abs, $st, $text ) ) {
				if ( $changes ) {
					$this->keep( $e, $was );
				}
				$this->write( $abs, $text, $e );
			}
			$this->mode( $abs, $e );
			foreach ( $changes as $c ) {
				$this->changes[] = array( 'root' => $this->role, 'path' => Tree::name( $e['path'] ) ) + $c;
			}
		}
	}

	private function where( string $p ): string {
		return $this->role . ':' . Tree::name( $p );
	}

	/** The backup's own bytes of a file, checked against the list: its pushed unit, else the site's file as the backup holds it, else the kept copy. */
	private function original( array $e, string $abs, $st ): string {
		if ( $e['size'] > self::MAX ) {
			throw new Failure( 'write_failed', 'The file ' . $this->where( $e['path'] ) . ' is too large to be adapted for this server, so a person handles it.' );
		}
		if ( 0 === $e['size'] ) {
			return '';
		}
		$from = array();
		if ( $this->units->complete( $e['f'] ) ) {
			$from[] = "{$this->in}/" . Manifest::unit_name( $this->n, $e['f'] );
		}
		if ( false !== $st && 0100000 === ( $st['mode'] & 0170000 ) ) {
			$from[] = $abs;
		}
		$from[] = self::copy( $this->keep, $this->role, $e['path'] );
		foreach ( $from as $f ) {
			$bytes = is_file( $f ) && ! is_link( $f ) ? @file_get_contents( $f ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( is_string( $bytes ) && strlen( $bytes ) === $e['size'] && hash_equals( $e['sha256'], hash( 'sha256', $bytes ) ) ) {
				return $bytes;
			}
		}
		throw new Failure( 'push_incomplete', 'The file ' . $this->where( $e['path'] ) . " (unit {$this->n}.{$e['f']}) wasn't pushed, and the backup's own copy of it is no longer here: push its unit, then send restore.apply again." );
	}

	/** Whether the file at the path already holds exactly these bytes. */
	private function holds_now( string $abs, $st, string $text ): bool {
		if ( false === $st || 0100000 !== ( $st['mode'] & 0170000 ) || (int) $st['size'] !== strlen( $text ) ) {
			return false;
		}
		return $text === ( @file_get_contents( $abs ) ?: '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/** The backup's own bytes kept in the private folder (written beside and renamed, so never half there). */
	private function keep( array $e, string $was ): void {
		$f = self::copy( $this->keep, $this->role, $e['path'] );
		if ( is_file( $f ) && ! is_link( $f ) && $was === @file_get_contents( $f ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return;
		}
		if ( ! is_dir( $this->keep ) && ! @mkdir( $this->keep, 0700, true ) && ! is_dir( $this->keep ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "The restore's folder for the files it adapts couldn't be made." );
		}
		$this->put( $f, $was, '0600', 'The backup\'s copy of ' . $this->where( $e['path'] ) );
	}

	/** The file written beside and renamed over, with its listed permissions. */
	private function write( string $abs, string $text, array $e ): void {
		$this->put( $abs, $text, $e['mode'], 'The file ' . $this->where( $e['path'] ) );
	}

	private function put( string $abs, string $text, string $mode, string $what ): void {
		$tmp = dirname( $abs ) . '/.mw-restore-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		$fh  = @fopen( $tmp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- x: made new, never through a link
		$ok  = false !== $fh && strlen( $text ) === (int) @fwrite( $fh, $text ) && @fclose( $fh ) && @chmod( $tmp, octdec( $mode ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $ok ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "{$what} couldn't be written (the disk may be full)." );
		}
		if ( ! @rename( $tmp, $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', "{$what} couldn't be put in place." );
		}
	}

	/** Permissions set as listed, when they differ. */
	private function mode( string $abs, array $e ): void {
		clearstatcache( true, $abs );
		$want = octdec( $e['mode'] );
		if ( ( (int) @fileperms( $abs ) & 0777 ) !== $want && ! @chmod( $abs, $want ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', 'The permissions of ' . $this->where( $e['path'] ) . " couldn't be set." );
		}
	}
}
