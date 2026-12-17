<?php
/**
 * One root of the site made exactly its restore list: what the list holds is put in place, and what it doesn't is
 * removed. The live folder is walked depth first with each folder's entries in byte order, the list's own order, so the
 * two are merged as they're read: memory holds one folder's names at a time and one line of the list, never either
 * whole.
 *
 * A file the list holds is left as it is when the site has it already (the same size and SHA-256), its permissions set
 * as listed; otherwise its unit (pushed whole) is copied beside it under a hidden name (.mw-restore-…), checked against
 * its SHA-256, given its permissions, and renamed over it, so a reader sees the old file or the new one, never part of
 * either. A file of 0 bytes is written empty. A folder the list holds is made (an empty one with its permissions).
 * Something in the way (a file where a folder goes, a folder where a file goes) is removed first.
 *
 * Never touched, neither written nor removed, and never walked into: the plugin's own folder; its private folder (and
 * any folder named as one); another root inside this one (walked as itself); wp-config.php wherever WordPress finds
 * it (Pull\Config::file()) and a .env beside it (they hold this host's database settings and keys, which a backup's
 * could only get wrong), and the maintenance files the restore itself is writing (.maintenance, .mw-maintenance); a folder holding another WordPress or on another device
 * than the root (FileList::apart: the pull never lists one); a restore's own hidden files; what the manifest's
 * leave_alone matches (what the backup's pull left out, so never held); and links: a link is never followed, nor
 * removed, unless the list holds a file at its very path (the link is then replaced by the file). Everything else
 * (.htaccess, drop-ins, mu-plugins, WordPress's own files) is the site's, and made as the backup held it.
 *
 * A listed .user.ini isn't put in place here: it names paths on the backup's server, and in byte order it comes before
 * the files it names. One already on the site is left as it is (a folder in its way is removed); HostFiles puts each in
 * place, adapted, once every root is made.
 *
 * Errors name the root and the path from it, never an absolute path.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Release\Files;
use ManagedWord\Plugin\Release\Manifest;

final class Tree {

	/** Maintenance's own hidden files as it writes them (Update\Maintenance::put), beside .maintenance. */
	const MAINTENANCE_TMP = '#^\.mw-maintenance-[0-9a-f]+\.tmp$#D';

	/** A restore's own hidden files. */
	const OWN_RE = '#^\.mw-restore-[0-9a-f]+\.tmp$#D';

	/** The list, read a line at a time; the next entry, not yet taken. */
	private \Generator $list;
	private ?array $next = null;

	/** Folders walked (device and inode), so a folder reached twice (a bind mount looping back) is walked once. */
	private array $seen = array();

	/** The folders passed over as another's ("root:path/"): another WordPress, a mount, or the backup's not_walked. */
	public array $passed_over = array();

	/** The path being made now, for a failure's record. */
	private string $at = '';

	/** How many of the site's files have been read to compare them (tests: a resume reads only what's left). */
	public static int $hashed = 0;

	/**
	 * @param string   $root     The root's real folder.
	 * @param string[] $kept     Absolute folders never touched (the plugin's, the private folder, roots inside this one).
	 * @param array    $patterns leave_alone's patterns for this root, as FileList::match takes them.
	 * @param string[] $files    Absolute files never touched, wherever they sit: wp-config.php (Pull\Config::file()) and a
	 *                           .env beside it, and the restore's own maintenance files (.maintenance, .mw-maintenance).
	 * @param \Closure $tick     Called often, so a long walk keeps the lease (and stops once it's lost).
	 * @param ?string  $cursor   Where an earlier walk of this root got to: the key (Lists::entry) of the last entry it
	 *                           made. Everything up to it is passed over, neither read nor written: it was done.
	 * @param ?\Closure $done    fn( int $f, string $key ): void, after each entry of the list is made (its record).
	 */
	public function __construct(
		private string $role,
		private string $root,
		string $list,
		private int $n,
		private string $in,
		private Units $units,
		private array $kept,
		private array $patterns,
		private array $files,
		private \Closure $tick,
		private ?string $cursor = null,
		private ?\Closure $done = null,
		private bool $blind = false,
		private array $own = array(),
		private array $not_walked = array()
	) {
		if ( $this->blind ) { // the root ignores case: what's kept is matched whatever its case
			$this->kept  = array_map( array( self::class, 'fold' ), $this->kept );
			$this->files = array_map( array( self::class, 'fold' ), $this->files );
		}
		$this->list = Lists::read( $list );
		$this->next = $this->list->valid() ? $this->list->current() : null;
	}

	/** Makes the root exactly its list. */
	public function sync(): void {
		$this->folder( '' );
		if ( null !== $this->next ) {
			throw new Failure( 'internal', "The {$this->role} list holds an entry the walk couldn't place (" . self::name( $this->next['path'] ) . ').' );
		}
	}

	/** The path being made when the walk stopped. */
	public function at(): string {
		return $this->at;
	}

	private function take( bool $record = true ): void {
		if ( $record && null !== $this->done && null !== $this->next ) {
			( $this->done )( (int) $this->next['f'], (string) $this->next['key'] );
		}
		$this->list->next();
		$this->next = $this->list->valid() ? $this->list->current() : null;
	}

	/** Whether the next entry is at $p or under it. */
	private function at_or_under( string $p ): bool {
		return null !== $this->next && ( $this->next['path'] === $p || str_starts_with( $this->next['path'], $p . '/' ) );
	}

	/** The next entry's name in folder $rel, when it's in that folder (at any depth), else null. */
	private function child( string $rel ): ?string {
		if ( null === $this->next ) {
			return null;
		}
		$path = $this->next['path'];
		if ( '' !== $rel ) {
			if ( ! str_starts_with( $path, $rel . '/' ) ) {
				return null;
			}
			$path = substr( $path, strlen( $rel ) + 1 );
		}
		$slash = strpos( $path, '/' );
		return false === $slash ? $path : substr( $path, 0, $slash );
	}

	private function abs( string $rel ): string {
		return '' === $rel ? $this->root : "{$this->root}/{$rel}";
	}

	private static function join( string $rel, string $name ): string {
		return '' === $rel ? $name : "{$rel}/{$name}";
	}

	/** A path as a filesystem that ignores case sees it. */
	public static function fold( string $p ): string {
		return preg_match( '//u', $p ) ? mb_strtolower( $p, 'UTF-8' ) : strtolower( $p );
	}

	/** A path as a reason may carry it. */
	public static function name( string $p ): string {
		return preg_match( '//u', $p ) ? $p : '(a name that isn\'t UTF-8)';
	}

	private function where( string $p ): string {
		return $this->role . ':' . self::name( $p );
	}

	/** Whether a path is one the restore never touches (see the top). */
	private function kept( string $p, bool $dir ): bool {
		$base = basename( $p );
		$abs  = $this->abs( $p );
		$cmp  = $this->blind ? self::fold( $abs ) : $abs;
		$i    = $this->blind ? 'i' : '';
		if ( preg_match( self::OWN_RE . $i, $base ) || in_array( $cmp, $this->files, true ) || ( preg_match( self::MAINTENANCE_TMP . $i, $base ) && in_array( dirname( $cmp ) . '/.maintenance', $this->files, true ) ) ) {
			return true;
		}
		if ( $dir && ( in_array( $cmp, $this->kept, true ) || preg_match( FileList::PRIVATE_RE . $i, $base ) ) ) {
			return true;
		}
		if ( $dir ) {
			$st = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( in_array( $p, $this->not_walked, true ) || ( false !== $st && 0040000 === ( $st['mode'] & 0170000 ) && FileList::apart( $abs, $st, $this->own ) ) ) {
				$this->passed_over[] = "{$this->role}:{$p}/"; // another WordPress, a mount, or left out as one by the backup: never the backup's to make
				return true;
			}
		}
		return null !== FileList::match( $this->patterns, $p, $dir );
	}

	/**
	 * Makes folder $rel (there on the site) hold exactly what the list holds under it: entries merged by name, in byte
	 * order, both sides read in that order.
	 */
	private function folder( string $rel ): void {
		( $this->tick )();
		$abs   = $this->abs( $rel );
		$names = @scandir( $abs, SCANDIR_SORT_NONE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $names ) {
			throw new Failure( 'write_failed', 'The folder ' . $this->where( $rel ?: '.' ) . " couldn't be read." );
		}
		$names = array_values( array_diff( $names, array( '.', '..' ) ) );
		sort( $names, SORT_STRING );
		$i = 0;
		while ( true ) {
			$x = $this->child( $rel );
			$c = $names[ $i ] ?? null;
			if ( null === $x && null === $c ) {
				return;
			}
			$cmp = null === $x ? 1 : ( null === $c ? -1 : strcmp( $x, $c ) );
			$p   = self::join( $rel, $cmp <= 0 ? (string) $x : (string) $c );
			if ( $this->finished( $p ) ) { // made by the walk before this one: passed over, and not recorded again
				if ( $cmp <= 0 ) {
					$this->skip( $p, false );
				}
				if ( $cmp >= 0 ) {
					++$i;
				}
				continue;
			}
			$this->at = $p;
			if ( $cmp < 0 ) {
				$this->absent( self::join( $rel, $x ) );
			} elseif ( $cmp > 0 ) {
				$this->unlisted( self::join( $rel, $c ) );
				++$i;
			} else {
				$this->both( self::join( $rel, $x ) );
				++$i;
			}
		}
	}

	/**
	 * Whether $p was made by an earlier walk: its key is at or before the cursor, and it doesn't hold the cursor (a folder
	 * holding it is walked again, for what comes after).
	 */
	private function finished( string $p ): bool {
		if ( null === $this->cursor ) {
			return false;
		}
		$key = strtr( $p, '/', "\0" );
		return strcmp( $key, $this->cursor ) <= 0 && ! str_starts_with( $this->cursor, $key . "\0" );
	}

	/** Passes over the list's entries at and under $p. */
	private function skip( string $p, bool $record = true ): void {
		while ( $this->at_or_under( $p ) ) {
			$this->take( $record );
		}
	}

	/** The list holds $p, and the site doesn't. */
	private function absent( string $p ): void {
		$file = 'file' === $this->next['kind'] && $this->next['path'] === $p;
		if ( $this->kept( $p, ! $file ) ) {
			$this->skip( $p );
			return;
		}
		if ( $file ) {
			$this->later( $p ) || $this->put( $p, $this->next, null );
			$this->take();
			return;
		}
		$abs = $this->abs( $p );
		if ( ! @mkdir( $abs ) && ! is_dir( $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', 'The folder ' . $this->where( $p ) . " couldn't be made." );
		}
		$this->descend( $p );
	}

	/** Both the list and the site hold $p. */
	private function both( string $p ): void {
		$abs  = $this->abs( $p );
		$st   = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$type = false === $st ? 0 : $st['mode'] & 0170000;
		$file = 'file' === $this->next['kind'] && $this->next['path'] === $p;
		if ( $this->kept( $p, ! $file ) || ( 0040000 === $type && $this->kept( $p, true ) ) ) {
			$this->skip( $p );
			return;
		}
		if ( $file ) {
			$this->later( $p ) ? $this->clear( $p, $st ) : $this->put( $p, $this->next, false === $st ? null : $st );
			$this->take();
			return;
		}
		if ( 0120000 === $type ) {
			throw new Failure( 'write_failed', 'A link on the site stands where the backup has the folder ' . $this->where( $p ) . ': it is never followed or removed, so a person handles it.' );
		}
		if ( 0040000 !== $type ) {
			if ( false !== $st ) {
				$this->remove_file( $p );
			}
			if ( ! @mkdir( $abs ) && ! is_dir( $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				throw new Failure( 'write_failed', 'The folder ' . $this->where( $p ) . " couldn't be made." );
			}
		}
		$this->descend( $p );
	}

	/** Into folder $p (there now): its own entry (an empty folder's permissions) taken, then what's in it. */
	private function descend( string $p ): void {
		$abs = $this->abs( $p );
		if ( null !== $this->next && 'folder' === $this->next['kind'] && $this->next['path'] === $p ) {
			$this->mode( $abs, $this->next['mode'] );
			$this->take();
		}
		$st  = @stat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$key = false === $st ? '' : $st['dev'] . ':' . $st['ino'];
		if ( '' === $key || isset( $this->seen[ $key ] ) ) {
			$this->skip( $p );
			return; // reached twice (a bind mount looping back): walked once
		}
		$this->seen[ $key ] = true;
		$this->folder( $p );
	}

	/** The site holds $p, and the list doesn't: removed, unless it's kept or a link. */
	private function unlisted( string $p ): void {
		$abs  = $this->abs( $p );
		$st   = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $st ) {
			return; // gone meanwhile
		}
		$type = $st['mode'] & 0170000;
		if ( 0120000 === $type || $this->kept( $p, 0040000 === $type ) ) {
			return;
		}
		if ( 0040000 !== $type ) {
			$this->remove_file( $p );
			return;
		}
		$this->remove_folder( $p );
	}

	/** A folder the list doesn't hold: everything in it removed but what's kept, then itself if that left it empty. */
	private function remove_folder( string $p ): void {
		$abs = $this->abs( $p );
		$st  = @stat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$key = false === $st ? '' : $st['dev'] . ':' . $st['ino'];
		if ( '' === $key || isset( $this->seen[ $key ] ) ) {
			return; // reached twice (a bind mount looping back): left as it is
		}
		$this->seen[ $key ] = true;
		$this->folder( $p ); // the list holds nothing under it: every entry is unlisted
		if ( ! @rmdir( $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$left = @scandir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $left || count( $left ) <= 2 ) {
				throw new Failure( 'write_failed', 'The folder ' . $this->where( $p ) . " couldn't be removed." );
			}
			// What's left in it is kept (the plugin's folder, a link): so is the folder.
		}
	}

	private function remove_file( string $p ): void {
		if ( ! @unlink( $this->abs( $p ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			clearstatcache( true, $this->abs( $p ) );
			if ( false !== @lstat( $this->abs( $p ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				throw new Failure( 'write_failed', 'The file ' . $this->where( $p ) . " couldn't be removed." );
			}
		}
	}

	/** Permissions set as listed, when they differ. */
	private function mode( string $abs, string $mode ): void {
		clearstatcache( true, $abs );
		$want = octdec( $mode );
		if ( ( (int) @fileperms( $abs ) & 0777 ) !== $want && ! @chmod( $abs, $want ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', 'The permissions of ' . $this->where( substr( $abs, strlen( $this->root ) + 1 ) ) . " couldn't be set." );
		}
	}

	/** Whether $p is a .user.ini, which HostFiles puts in place last. */
	private function later( string $p ): bool {
		return HostFiles::is( $p, $this->blind );
	}

	/** A folder standing where a .user.ini goes removed (HostFiles writes the file); anything else is left as it is. */
	private function clear( string $p, $st ): void {
		if ( false !== $st && 0040000 === ( $st['mode'] & 0170000 ) ) {
			$this->remove_folder( $p );
			clearstatcache( true, $this->abs( $p ) );
			if ( is_dir( $this->abs( $p ) ) ) {
				throw new Failure( 'write_failed', 'A folder on the site at ' . $this->where( $p ) . ', where the backup has a file, holds something a restore never removes, so a person handles it.' );
			}
		}
	}

	/**
	 * A file the list holds, put in place (see the top). $st: what's at its path now (lstat), or null for nothing.
	 */
	private function put( string $p, array $e, ?array $st ): void {
		( $this->tick )();
		$abs  = $this->abs( $p );
		$type = null === $st ? 0 : $st['mode'] & 0170000;
		if ( 0100000 === $type && (int) $st['size'] === (int) $e['size'] ) {
			if ( 0 !== (int) $e['size'] ) {
				++self::$hashed;
			}
			$sum = 0 === (int) $e['size'] ? array( hash( 'sha256', '' ), 0 ) : Files::sum( $abs, null, $this->tick );
			if ( null !== $sum && hash_equals( (string) $e['sha256'], $sum[0] ) ) {
				$this->mode( $abs, $e['mode'] );
				return; // the site holds it already
			}
		}
		$tmp = dirname( $abs ) . '/.mw-restore-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		if ( 0 === (int) $e['size'] ) {
			$fh = @fopen( $tmp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- x: made new, never through a link
			$ok = false !== $fh && @fclose( $fh ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		} else {
			if ( ! $this->units->complete( (int) $e['f'] ) ) {
				throw new Failure( 'push_incomplete', 'The file ' . $this->where( $p ) . " (unit {$this->n}.{$e['f']}) wasn't pushed, and the site no longer holds it as the backup does: push its unit, then send restore.apply again." );
			}
			$sum = Files::sum( $this->in . '/' . Manifest::unit_name( $this->n, (int) $e['f'] ), $tmp, $this->tick );
			$ok  = null !== $sum && hash_equals( (string) $e['sha256'], $sum[0] );
		}
		if ( ! $ok || ! @chmod( $tmp, octdec( $e['mode'] ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', 'The file ' . $this->where( $p ) . " couldn't be written (the disk may be full, or its pushed copy is no longer whole)." );
		}
		if ( 0040000 === $type ) {
			$this->remove_folder( $p );
			clearstatcache( true, $abs );
			if ( is_dir( $abs ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				throw new Failure( 'write_failed', 'A folder on the site at ' . $this->where( $p ) . ', where the backup has a file, holds something a restore never removes, so a person handles it.' );
			}
		}
		if ( ! @rename( $tmp, $abs ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new Failure( 'write_failed', 'The file ' . $this->where( $p ) . " couldn't be put in place." );
		}
	}
}
