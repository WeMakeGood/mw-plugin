<?php
/**
 * One process's work on a restore (restore.apply), under the site's lease (its own holder), in order:
 *
 *   1. refused, nothing changed, while the site can't be restored now: its tables behind this code, the site paused, a
 *      release or update stopped part-way and still named, another restore stopped part-way, another tool's or an
 *      update's maintenance on (busy);
 *   2. ready(): every unit it needs whole (the dump, and each file the site doesn't already hold exactly, read again),
 *      no link on the site where the backup has a folder, and a database the load can put back exactly (the update's
 *      preflight: no trigger, every table made under a working name; the dump's statements within max_allowed_packet);
 *      otherwise refused (push_incomplete, or failed: a person handles it), nothing changed;
 *   3. maintenance on (Update\Maintenance, with the restore's own pass), and ACTIVE names the restore;
 *   4. the database: the dump loaded beside the site's tables and swapped in by one RENAME (Update\RestorePoint's
 *      loader), the plugin's own tables and options kept as live holds them. A failure up to here changes nothing: the
 *      working tables are dropped, maintenance ends, and the restore is created again, code and why saying what failed;
 *   5. from the swap there's no going back: step swapped, recorded the moment it's done, and maintenance held on until
 *      the restore ends (Maintenance::forever);
 *   6. each root's files made exactly its list (Tree), wordpress, then content, then uploads, each recorded done
 *      (step files:<root>) as it ends, but for the .user.ini files; then those put in place, adapted to this server
 *      (HostFiles), the step staying the last root's: repeated, from the lists, by a restore taken up again; then PHP's
 *      compiled code reset;
 *   7. the checks (Checks): the site's home page and wp-login.php, which gate nothing;
 *   8. the change mark raised, the record restored (outcome restored, or checks_failed), ACTIVE let go, the lease given
 *      up, maintenance off, what was pushed removed, and the history told (entity site, action restore).
 *
 * A stop after the swap (a failure, or the process ending) leaves the restore applying: the site in maintenance, ACTIVE
 * naming it (blocked_by), code and why on its record, so our team is told. restore.apply sent again takes it up from its
 * step: the database is never loaded twice (repair() finishes what the swap left), and the roots already done are
 * passed over. The lease is kept through long work (loading, hashing, copying); one lost stops the work (lease_lost),
 * and whatever holds the lease then finishes it. PHP's time limit is lifted and a caller that hangs up doesn't stop it.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\Changes;
use ManagedWord\Plugin\History\Entry;
use ManagedWord\Plugin\Ids;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Pause\Pause;
use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\Out;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Release\Files;
use ManagedWord\Plugin\Release\Manifest;
use ManagedWord\Plugin\Release\Releases;
use ManagedWord\Plugin\Release\Store;
use ManagedWord\Plugin\Schema;
use ManagedWord\Plugin\Stream\Push;
use ManagedWord\Plugin\Update\Maintenance;
use ManagedWord\Plugin\Update\RestorePoint;

final class Run {

	/** How far an apply got, in order. */
	const STEPS = array( 'maintenance', 'database', 'swapped', 'files:wordpress', 'files:content', 'files:uploads', 'checking' );

	/** Steps from which the database is the backup's. */
	const SWAPPED = array( 'swapped', 'files:wordpress', 'files:content', 'files:uploads', 'checking' );

	/** The lease's length, and how often it's extended at most. */
	const LEASE = 300;
	const TICK  = 30;

	private Lease $lease;
	private string $holder;
	private Maintenance $maintenance;
	private string $dir;
	private string $in;
	private string $pass = '';
	private int $ticked  = 0;
	private bool $swapped = false;

	/** How far the files got within a root (the record's progress), and the walk under way. */
	private array $progress   = array();
	private ?Tree $tree       = null;
	private string $tree_role = '';

	public function __construct( private Env $env, private Store $store, private string $id, private ?string $by ) {
		$this->lease       = $env->lease();
		$this->holder      = Lease::holder( $id );
		$this->maintenance = new Maintenance( $id );
		$this->dir         = Restores::dir( $env, $id, false );
		$this->in          = "{$this->dir}/in";
	}

	/** Keeps the lease (and, before the swap, maintenance) through long work; stops once the lease is lost. */
	public function tick( bool $now = false ): void {
		if ( ! $now && time() - $this->ticked < self::TICK ) {
			return;
		}
		if ( ! $this->lease->extend( $this->holder, self::LEASE, time() ) ) {
			throw new Failure( 'lease_lost', "The restore lost the site's lease, so it stopped." );
		}
		$this->ticked = time();
		$this->maintenance->refresh();
	}

	/** Sets fields of the record while it's still this process's. */
	private function set( array $fields ): void {
		if ( ! $this->store->set( $this->id, $fields, array( 'applying' ), $this->holder ) ) {
			throw new Failure( 'lease_lost', 'Another process took the restore over, so this one stopped.' );
		}
	}

	/** Applies it, or takes up one that stopped. The record says how it ended. */
	public function apply(): void {
		$r      = (array) $this->store->release( $this->id );
		$resume = 'applying' === $r['state'];
		$step   = $resume ? (string) $r['step'] : '';
		$this->lease->take( $this->holder, 'restore.apply', self::LEASE, time() ); // busy, while anything else holds it
		$this->ticked = time();
		try {
			$this->refuse_now();
			if ( ! in_array( $step, self::SWAPPED, true ) && null === $this->marked() ) {
				$this->ready( $r );
			}
			// Its connection is recorded: Recovery takes a restore as dead only once that's gone (and its lease has lapsed).
			$connection = (string) $this->env->db->one( 'SELECT CONNECTION_ID()' );
			if ( ! $this->store->set( $this->id, array( 'state' => 'applying', 'holder' => $this->holder, 'by_person' => $this->by ?? $r['by_person'], 'code' => null, 'why' => null, 'finished' => null, 'connection_id' => $connection ), array( $resume ? 'applying' : 'created' ) ) ) {
				throw new Refusal( 'busy', 'The restore is being applied by another request.' );
			}
			$this->env->set_option( Restores::ACTIVE, $this->id, true ); // autoloaded: every boot reads it for nothing (Recovery)
		} catch ( \Throwable $e ) {
			$this->lease->release( $this->holder );
			throw $e;
		}
		$marked = $this->marked();
		if ( ! in_array( $step, self::SWAPPED, true ) && null !== $marked ) {
			// The tables went in, but the process stopped before it recorded so: the marker in live's options says it did.
			$step = 'swapped';
			$this->store->set( $this->id, array( 'step' => $step, 'restored_names' => Out::json( $marked ) ), array( 'applying' ) );
			$r['restored_names'] = Out::json( $marked );
		}
		$this->swapped  = in_array( $step, self::SWAPPED, true );
		$this->progress = $this->swapped ? (array) json_decode( (string) ( $r['progress'] ?? '' ), true ) : array();
		$this->work( $r, $step );
	}

	/** Refused as busy (nothing changed, the lease given back by the caller) while the site can't be restored now. */
	private function refuse_now(): void {
		if ( (int) $this->env->option( Schema::OPTION ) < Schema::VERSION ) {
			throw new Refusal( 'busy', "The plugin's tables are being brought up to date: try again shortly." );
		}
		$pause = json_decode( (string) $this->env->option( Pause::OPTION ), true );
		if ( is_array( $pause ) && is_int( $pause['until'] ?? null ) && is_int( $pause['since'] ?? null ) && $pause['until'] > time() ) {
			$s = array( 'until' => $pause['until'], 'since' => $pause['since'], 'reason' => isset( $pause['reason'] ) ? (string) $pause['reason'] : null, 'moved' => true === ( $pause['moved'] ?? null ) );
			throw new Refusal( 'busy', 'The site is paused' . ( null === $s['reason'] ? '' : " for a {$s['reason']}" ) . ', so restore.apply waits.', array( 'paused' => Pause::describe( $s ) ) );
		}
		$release = $this->env->option( Releases::ACTIVE );
		if ( null !== $release && preg_match( Releases::ID_RE, $release ) ) {
			$other = $this->store->release( $release );
			if ( null !== $other && in_array( $other['state'], array( 'applying', 'reversing', 'held' ), true ) ) {
				$why = (string) ( $other['why'] ?? '' );
				throw new Refusal( 'busy', ( str_starts_with( $release, 'upd_' ) ? 'An update' : 'A release' ) . " stopped part-way here and is {$other['state']}: it's dealt with before a restore.", array( 'blocked_by' => array( 'release' => $release, 'why' => '' !== $why ? substr( $why, 0, 900 ) : 'It stopped part-way, and is reversed the next time the plugin runs.' ) ) );
			}
		}
		$active = $this->env->option( Restores::ACTIVE );
		if ( null !== $active && $active !== $this->id && preg_match( Restores::ID_RE, $active ) && 'applying' === ( $this->store->release( $active )['state'] ?? '' ) ) {
			throw new Refusal( 'busy', 'Another restore stopped part-way here: it is finished first.', array( 'blocked_by' => array( 'release' => $active, 'why' => substr( (string) ( $this->store->release( $active )['why'] ?? 'Another restore stopped part-way.' ), 0, 900 ) ) ) );
		}
		$cur = Maintenance::current();
		if ( '' === $cur ) {
			throw new Refusal( 'busy', 'The site is in maintenance by another tool (WordPress updating itself, perhaps): try again later.' );
		}
		if ( null !== $cur && $cur !== $this->id ) {
			throw new Refusal( 'busy', Maintenance::PAUSE === $cur ? 'The site is paused: try again once it has resumed.' : 'An update is being applied to the site: try again once it has finished.' );
		}
		if ( Layout::plan( $this->env->roots(), $this->env->private_dir() )['manifest'] !== Layout::plan( $this->roots(), $this->env->private_dir() )['manifest'] || $this->env->roots() !== $this->roots() ) {
			throw new Refusal( 'failed', "The site's folders have moved since the restore was checked, so its files would land in the wrong places. A person handles it." );
		}
	}

	/** The roots the restore was checked against (Lists). @return array<string, ?string> */
	private function roots(): array {
		$r = (array) $this->store->release( $this->id );
		$roots = Lists::items( $r )['roots'];
		return array( 'wordpress' => $roots['wordpress'] ?? null, 'content' => $roots['content'] ?? null, 'uploads' => $roots['uploads'] ?? null );
	}

	/**
	 * Before anything changes: every unit the restore needs is whole (the dump; each file the site doesn't already hold
	 * exactly), each read again; and no link on the site stands where the backup has a folder (Tree never writes
	 * through one). Refused otherwise, each problem named (at most a few).
	 */
	private function ready( array $r ): void {
		$problems = array();
		$more     = 0;
		$add      = static function ( string $why ) use ( &$problems, &$more ): void {
			if ( count( $problems ) < 10 ) {
				$problems[] = $why;
			} else {
				++$more;
			}
		};
		$tick = fn() => $this->tick();
		if ( ! $this->whole( Restores::DATABASE, null, $tick ) ) {
			$add( 'The database dump (unit 1) hasn\'t been pushed whole.' );
		}
		$items   = Lists::items( $r );
		$roots   = $this->roots();
		$link    = false;
		$keep    = $this->kept_copies( false ); // a .user.ini an earlier restore adapted is held by the backup's own bytes kept here
		foreach ( $items['lists'] as $role => $l ) {
			$root  = (string) $roots[ $role ];
			$n     = Restores::LIST_UNIT[ $role ] + Restores::FILES;
			$units = new Units( $this->store, $this->id, $n );
			$tree  = $this->kept( $role );
			$state = array(); // folders looked at, from the root: dir, absent or other
			foreach ( Lists::read( "{$this->in}/" . Restores::LIST_UNIT[ $role ] ) as $e ) {
				$this->tick();
				if ( $tree['kept']( $e['path'], 'folder' === $e['kind'] ) ) {
					continue;
				}
				// The folders on its way, and a folder entry itself: never a link where the backup has a folder.
				$parts = explode( '/', $e['path'] );
				if ( 'file' === $e['kind'] ) {
					array_pop( $parts );
				}
				$at = '';
				foreach ( $parts as $part ) {
					$at = '' === $at ? $part : "{$at}/{$part}";
					if ( ! isset( $state[ $at ] ) ) {
						$st           = @lstat( "{$root}/{$at}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
						$state[ $at ] = false === $st ? 'absent' : ( 0040000 === ( $st['mode'] & 0170000 ) ? 'dir' : ( 0120000 === ( $st['mode'] & 0170000 ) ? 'link' : 'other' ) );
						if ( count( $state ) > 100000 ) {
							$state = array( $at => $state[ $at ] ); // bounded: the walk's order means the newest are what's asked next
						}
					}
					if ( 'link' === $state[ $at ] ) {
						if ( ! $link ) {
							$add( 'A link on the site stands where the backup has the folder ' . $role . ':' . Tree::name( $at ) . ': a restore never follows or removes one, so a person handles it.' );
						}
						$link = true;
						break;
					}
					if ( 'dir' !== $state[ $at ] ) {
						break; // nothing under it is there yet: it's made
					}
				}
				if ( 'file' !== $e['kind'] || 0 === $e['size'] ) {
					continue;
				}
				if ( $units->complete( $e['f'] ) ) {
					if ( ! $this->whole( $n, $e['f'], $tick ) ) {
						$add( 'The file ' . $role . ':' . Tree::name( $e['path'] ) . "'s unit was pushed, but is no longer whole." );
					}
					continue;
				}
				$look = Files::look( $root, $e['path'], $tick );
				if ( ( 'file' !== $look[0] || $look[1] !== $e['size'] || ! hash_equals( $e['sha256'], $look[2] ) ) && ! ( HostFiles::is( $e['path'], $tree['blind'] ) && HostFiles::holds( $keep, $role, $e ) ) ) {
					$add( 'The file ' . $role . ':' . Tree::name( $e['path'] ) . " (unit {$n}.{$e['f']}) hasn't been pushed, and the site doesn't hold it as the backup does." );
				}
			}
		}
		if ( $problems ) {
			$why = implode( ' ', $problems ) . ( $more ? " And {$more} more." : '' );
			throw new Refusal( $link ? 'failed' : 'push_incomplete', 'Nothing was changed: ' . substr( $why, 0, 900 ) );
		}
		// The database, as an update's restore point is checked: what the load couldn't put back exactly (a trigger,
		// which the swap would drop and the dump doesn't hold; a table the server won't make under a working name), and
		// the dump's longest statement within what the server takes (max_allowed_packet).
		$why = RestorePoint::preflight( $this->env->prefix, $this->id, $tick );
		if ( null === $why ) {
			$largest = 0;
			foreach ( \ManagedWord\Plugin\Update\Statements::read( "{$this->in}/" . Restores::DATABASE ) as $i => $sql ) {
				$largest = max( $largest, strlen( $sql ) );
				if ( 0 === $i % 200 ) {
					$this->tick();
				}
			}
			$why = RestorePoint::fits( $largest );
		}
		if ( null !== $why ) {
			throw new Refusal( 'failed', "Nothing was changed: the database: {$why}. A person handles it." );
		}
	}

	/** Whether a unit is complete, its size and its SHA-256 as listed, read again now. */
	private function whole( int $n, ?int $f, \Closure $tick ): bool {
		$u = null;
		foreach ( $this->store->units( $this->id, 0, 1, array( $n, ( $f ?? -1 ) - 1 ) ) as $row ) {
			$u = $row['n'] === $n && $row['f'] === $f ? $row : null;
		}
		if ( null === $u || ! $u['complete'] ) {
			return false;
		}
		$name             = Manifest::unit_name( $n, $f );
		[ $have, $done ] = Push::progress( $this->in, $name );
		$sum              = $done && $have === $u['size'] ? Files::sum( "{$this->in}/{$name}", null, $tick ) : null;
		return null !== $sum && hash_equals( $u['sha256'], $sum[0] );
	}

	/**
	 * What a root keeps (Tree's rules, as the walk and ready() apply them): its kept folders, leave_alone's patterns for
	 * it, the files kept wherever they sit; and kept(), the same test on a path from the list.
	 */
	private function kept( string $role ): array {
		$roots    = $this->roots();
		$root     = (string) $roots[ $role ];
		$items    = Lists::items( (array) $this->store->release( $this->id ) );
		$kept     = array_values( array_filter( array_merge( array( $this->env->plugin, $this->env->private_dir() ), $this->copies()[ $role ] ?? array() ) ) );
		foreach ( $roots as $other => $path ) {
			if ( $other !== $role && is_string( $path ) && str_starts_with( $path . '/', $root . '/' ) && $path !== $root ) {
				$kept[] = $path; // another root inside this one: walked as itself
			}
		}
		$patterns = array();
		foreach ( $items['leave_alone'] as $spec ) {
			$p = Layout::parse( (string) $spec, true );
			if ( null !== $p && ( '*' === $p[0] || $role === $p[0] ) ) {
				$patterns[] = array( 'root' => $p[0], 'regex' => FileList::regex( $p[1] ), 'folder' => str_ends_with( $p[1], '/' ) );
			}
		}
		$files = self::kept_files( $this->env->abspath );
		$own   = FileList::own_folders( $roots );
		$not   = (array) ( $items['not_walked'][ $role ] ?? array() );
		$apart = array(); // folders looked at: another WordPress's, or a mount
		$blind = Files::case_blind( $root );
		$fold  = static fn( string $x ): string => $blind ? Tree::fold( $x ) : $x;
		$fkept = array_map( $fold, $kept );
		$ffile = array_map( $fold, $files );
		$flags = $blind ? 'i' : ''; // a regex's flags: the root ignores case
		return array(
			'root'     => $root,
			'folders'  => $kept,
			'patterns' => $patterns,
			'files'    => $files,
			'blind'    => $blind,
			'own'      => $own,
			'not'      => $not,
			'kept'     => static function ( string $p, bool $dir ) use ( $root, $fkept, $patterns, $ffile, $own, $not, &$apart, $fold, $flags ): bool {
				$base  = basename( $p );
				$parts = explode( '/', $p );
				foreach ( $parts as $depth => $part ) { // a path under a kept folder is kept
					$at     = implode( '/', array_slice( $parts, 0, $depth + 1 ) );
					$folder = $at !== $p || $dir;
					if ( $folder && ( in_array( $fold( "{$root}/{$at}" ), $fkept, true ) || preg_match( FileList::PRIVATE_RE . $flags, $part ) ) ) {
						return true;
					}
					if ( null !== FileList::match( $patterns, $at, $folder ) ) {
						return true;
					}
					if ( $folder ) {
						if ( ! isset( $apart[ $at ] ) ) {
							$st           = @lstat( "{$root}/{$at}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
							$apart[ $at ] = in_array( $at, $not, true ) || ( false !== $st && 0040000 === ( $st['mode'] & 0170000 ) && FileList::apart( "{$root}/{$at}", $st, $own ) );
							if ( count( $apart ) > 100000 ) {
								$apart = array( $at => $apart[ $at ] ); // bounded: the list's order asks the newest next
							}
						}
						if ( $apart[ $at ] ) {
							return true;
						}
					}
				}
				return (bool) preg_match( Tree::OWN_RE . $flags, $base ) || in_array( $fold( "{$root}/{$p}" ), $ffile, true ) || ( preg_match( Tree::MAINTENANCE_TMP . $flags, $base ) && in_array( $fold( dirname( "{$root}/{$p}" ) . '/.maintenance' ), $ffile, true ) );
			},
		);
	}

	/** @var ?array<string, string[]> the backup's own copies of the plugin, by root (copies()) */
	private ?array $copies = null;

	/** The header that names this plugin, in a plugin's main file. */
	const OURS = '/^[ \t\/*#@]*Plugin Name:\s*Managed Word\s*$/mi';

	/**
	 * The backup's own copies of the Managed Word plugin, under any folder name (an older one, renamed): each folder
	 * beside the live plugin's whose managedword.php (as pushed, or as the site already holds it) names this plugin in its
	 * header. Never written: only the live plugin's own folder runs the site's restore and its link. By root, absolute.
	 *
	 * @return array<string, string[]>
	 */
	private function copies(): array {
		if ( null !== $this->copies ) {
			return $this->copies;
		}
		$this->copies = array();
		$parent       = dirname( $this->env->plugin );
		$items        = Lists::items( (array) $this->store->release( $this->id ) );
		foreach ( $this->roots() as $role => $root ) {
			if ( ! is_string( $root ) || ! isset( $items['lists'][ $role ] ) || ( $parent !== $root && ! str_starts_with( $parent . '/', $root . '/' ) ) ) {
				continue;
			}
			$rel   = $parent === $root ? '' : substr( $parent, strlen( $root ) + 1 ) . '/';
			$re    = '#^' . preg_quote( $rel, '#' ) . '([^/]+)/managedword\.php$#D';
			$n     = Restores::LIST_UNIT[ $role ] + Restores::FILES;
			$units = new Units( $this->store, $this->id, $n );
			foreach ( Lists::read( "{$this->in}/" . Restores::LIST_UNIT[ $role ] ) as $e ) {
				if ( 'file' !== $e['kind'] || ! preg_match( $re, $e['path'], $m ) || "{$parent}/{$m[1]}" === $this->env->plugin ) {
					continue;
				}
				$from = $units->complete( $e['f'] ) ? "{$this->in}/" . Manifest::unit_name( $n, $e['f'] ) : "{$root}/{$e['path']}";
				$head = is_file( $from ) && ! is_link( $from ) ? (string) @file_get_contents( $from, false, null, 0, 8192 ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( preg_match( self::OURS, $head ) ) {
					$this->copies[ $role ][] = "{$parent}/{$m[1]}";
				}
			}
		}
		return $this->copies;
	}

	/**
	 * After the swap: the plugin active under the live folder's name, never under a copy's the backup held (whose
	 * folder isn't written): active_plugins as the backup had it otherwise.
	 */
	private function keep_active(): void {
		$raw     = $this->env->option( 'active_plugins' );
		$active  = null === $raw ? array() : @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$active  = is_array( $active ) ? array_values( $active ) : array();
		$names   = array_map( 'basename', array_merge( array(), ...array_values( $this->copies() ) ) );
		$live    = basename( $this->env->plugin ) . '/managedword.php';
		$keep    = array_values( array_filter( $active, static fn( $p ) => ! ( is_string( $p ) && str_ends_with( $p, '/managedword.php' ) && in_array( dirname( $p ), $names, true ) ) ) );
		if ( ! in_array( $live, $keep, true ) ) {
			$keep[] = $live;
		}
		if ( $keep !== $active ) {
			$value = serialize( $keep );
			null === $raw
				? $this->env->set_option( 'active_plugins', $value, true )
				: $this->env->db->q( 'UPDATE `' . $this->env->options() . '` SET option_value = ' . $this->env->db->str( $value ) . " WHERE option_name = 'active_plugins'" );
		}
	}

	/**
	 * Files a restore never touches, wherever they sit, by their real paths: wp-config.php at WordPress's top always, and
	 * where WordPress finds it (one level up too), a .env beside either, each file it includes by a literal path
	 * (Config::includes), and the maintenance files the restore writes itself.
	 *
	 * @return string[]
	 */
	public static function kept_files( string $abspath ): array {
		$abs   = rtrim( realpath( $abspath ) ?: $abspath, '/' );
		$out   = array( "{$abs}/.maintenance", "{$abs}/" . Maintenance::PASS, "{$abs}/wp-config.php", "{$abs}/.env" ); // always, at WordPress's top
		$found = \ManagedWord\Plugin\Pull\Config::file( "{$abs}/" );
		if ( null !== $found ) {
			$cfg   = realpath( $found ) ?: $found;
			$out[] = $cfg;
			$out[] = dirname( $cfg ) . '/.env';
			$src   = @file_get_contents( $cfg, false, null, 0, \ManagedWord\Plugin\Pull\Config::MAX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			foreach ( is_string( $src ) ? \ManagedWord\Plugin\Pull\Config::includes( $src, dirname( $cfg ), "{$abs}/" ) : array() as $inc ) {
				$out[] = $inc; // a file it includes by a literal path: this host's settings too
			}
		}
		return array_values( array_unique( $out ) );
	}


	/** The work, from $step (where a stopped restore got to). */
	private function work( array $r, string $step ): void {
		try {
			$this->pass = $this->maintenance->on();
			$this->set( array( 'pass_hash' => $this->maintenance->hash() ) + ( $this->swapped ? array() : array( 'step' => 'maintenance' ) ) );
			if ( function_exists( 'do_action' ) ) {
				do_action( 'mw_restore_maintenance', $this->id );
			}
			$point = RestorePoint::backup( $this->dir, $this->env->prefix, "{$this->in}/" . Restores::DATABASE, $this->id );
			if ( ! $this->swapped ) {
				$this->set( array( 'step' => 'database' ) );
				$point->restore( fn( bool $now = false ) => $this->tick( $now ), function ( array $restored ): void {
					// The database is the backup's from here (the marker in live's options says so already): noted at
					// once, and maintenance held on until the end.
					$this->swapped = true;
					if ( function_exists( 'do_action' ) ) {
						do_action( 'mw_restore_renamed', $this->id );
					}
					$this->set( array( 'step' => 'swapped', 'restored_names' => Out::json( $restored ) ) );
					$this->maintenance->forever();
					if ( function_exists( 'do_action' ) ) {
						do_action( 'mw_restore_swapped', $this->id );
					}
				} );
			} else {
				$this->maintenance->forever();
				$this->tick( true );
				if ( 'swapped' === $step ) {
					$point->repair( (array) json_decode( (string) ( $r['restored_names'] ?? '' ), true ) );
				}
			}
			$this->keep_active();
			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush(); // what this process (and any object cache) held is from before
			}
			$done  = array_search( $step, self::STEPS, true );
			$items = Lists::items( (array) $this->store->release( $this->id ) );
			foreach ( Layout::ROLES as $role ) {
				if ( ! isset( $items['lists'][ $role ] ) || ( false !== $done && $done >= array_search( "files:{$role}", self::STEPS, true ) ) ) {
					continue;
				}
				$k      = $this->kept( $role );
				$n      = Restores::LIST_UNIT[ $role ] + Restores::FILES;
				$cursor = ( $this->progress['root'] ?? null ) === $role ? base64_decode( (string) ( $this->progress['key'] ?? '' ), true ) : null;
				$this->tree_role = $role;
				$this->tree      = new Tree( $role, $k['root'], "{$this->in}/" . Restores::LIST_UNIT[ $role ], $n, $this->in, new Units( $this->store, $this->id, $n ), $k['folders'], $k['patterns'], $k['files'], fn() => $this->tick(), false === $cursor ? null : $cursor, $this->recorder( $role ), $k['blind'], $k['own'], $k['not'] );
				try {
					$this->tree->sync();
				} finally {
					$this->passed_over( $this->tree->passed_over );
				}
				$this->tree     = null;
				$this->progress = array_intersect_key( $this->progress, array( 'failed' => 1, 'passed_over' => 1 ) );
				$this->set( array( 'step' => "files:{$role}", 'progress' => $this->progress ? Out::json( $this->progress ) : null ) );
				if ( function_exists( 'do_action' ) ) {
					do_action( 'mw_restore_root', $this->id, $role );
				}
			}
			if ( false === $done || $done < array_search( 'checking', self::STEPS, true ) ) {
				$this->host( $items );
			}
			Files::opcache();
			if ( 'checking' !== $step ) { // already recorded: an unchanged record would read as another process's
				$this->set( array( 'step' => 'checking' ) + ( $this->progress ? array( 'progress' => Out::json( $this->progress ) ) : array() ) );
			}
			if ( function_exists( 'do_action' ) ) {
				do_action( 'mw_restore_checking', $this->id ); // the site as the restore left it, before a page of it loads
			}
			$checks = Checks::run( $this->env, $this->pass, function ( int $timeout ): void {
				$this->tick( true );
				if ( ! $this->lease->extend( $this->holder, $timeout + 120, time() ) ) {
					throw new Failure( 'lease_lost', "The restore lost the site's lease, so it stopped." );
				}
			} );
			$this->env->set_option( Changes::OPTION, bin2hex( random_bytes( 8 ) ) ); // the change mark: no pull from before is streamed after
			$ok = $this->store->set( $this->id, array(
				'state'      => 'restored',
				'outcome'    => null === $checks['failed'] ? 'restored' : 'checks_failed',
				'checks'     => Out::json( array_filter( array( 'checks' => $checks['checks'], 'failed_check' => $checks['failed'], 'passed_over' => $this->progress['passed_over'] ?? null, 'host_settings' => $this->progress['host_settings'] ?? null ) ) ),
				'step'       => null,
				'progress'   => null,
				'finished'   => gmdate( 'Y-m-d H:i:s' ),
				'holder'     => null,
				'pass_hash'  => null,
				'token_hash' => null,
			), array( 'applying' ), $this->holder );
			if ( ! $ok ) {
				return; // another process has it now
			}
			$this->env->delete_option( Restores::ACTIVE, $this->id );
			$this->env->delete_option( RestorePoint::SWAPPED );
			$this->lease->release( $this->holder );
			$this->maintenance->off();
			PrivateDir::remove_tree( $this->in );
			$this->history();
			if ( function_exists( 'do_action' ) ) {
				do_action( 'mw_restore_restored', $this->id );
			}
		} catch ( \Throwable $e ) {
			$this->stopped( $e );
		}
	}

	/**
	 * restore.update's part when a stopped restore is abandoned (under its lease, before its maintenance ends): before
	 * the swap, its working tables dropped; after it, the swap finished (RestorePoint::repair: constraint names given
	 * back, the live tables moved aside dropped) and the plugin kept active (keep_active()), and the marker let go.
	 */
	public function abandon( array $r ): void {
		$marked  = $this->marked();
		$swapped = in_array( (string) $r['step'], self::SWAPPED, true ) || null !== $marked;
		$point   = RestorePoint::backup( $this->dir, $this->env->prefix, "{$this->in}/" . Restores::DATABASE, $this->id );
		if ( ! $swapped ) {
			$point->drop_working();
			return;
		}
		$restored = $marked ?? (array) json_decode( (string) ( $r['restored_names'] ?? '' ), true );
		$point->repair( $restored );
		$this->keep_active();
		$this->env->delete_option( RestorePoint::SWAPPED );
	}

	/** What the swap left to repair, when live's options say this restore's tables went in (RestorePoint::SWAPPED). */
	private function marked(): ?array {
		$v = json_decode( (string) $this->env->option( RestorePoint::SWAPPED ), true );
		return is_array( $v ) && ( $v['restore'] ?? null ) === $this->id ? (array) ( $v['restored'] ?? array() ) : null;
	}

	/** The most .user.ini settings changed that are recorded. */
	const HOST_SETTINGS = 100;

	/**
	 * The private folder's folder where the backup's own bytes of the .user.ini files adapted are kept (HostFiles); '' when
	 * the site has no private folder yet and $make is false.
	 */
	private function kept_copies( bool $make ): string {
		$base = $this->env->private_dir( $make );
		return '' === $base ? '' : $base . '/' . HostFiles::KEEP;
	}

	/**
	 * After every root's files are made: each listed .user.ini put in place, adapted to this server (HostFiles). What was
	 * changed is kept in the progress (host_settings), then in the record's checks; never in an answer (an older reader's
	 * contract refuses a field it doesn't know).
	 */
	private function host( array $items ): void {
		$keep  = $this->kept_copies( true );
		$bases = array();
		foreach ( array( array( null, $this->env->abspath ), array( basename( $this->env->content ), $this->env->content ), array( basename( $this->env->uploads() ), $this->env->uploads() ) ) as [ $name, $dir ] ) {
			$real = realpath( $dir );
			if ( false !== $real ) {
				$bases[] = array( $name, $real );
			}
		}
		$changes = array();
		foreach ( Layout::ROLES as $role ) {
			if ( ! isset( $items['lists'][ $role ] ) ) {
				continue;
			}
			$k    = $this->kept( $role );
			$n    = Restores::LIST_UNIT[ $role ] + Restores::FILES;
			$pass = new HostFiles( $role, $k['root'], "{$this->in}/" . Restores::LIST_UNIT[ $role ], $n, $this->in, new Units( $this->store, $this->id, $n ), $k['kept'], $k['blind'], $keep, $bases, fn() => $this->tick() );
			$pass->make();
			$changes = array_merge( $changes, $pass->changes );
		}
		unset( $this->progress['host_settings'] );
		if ( $changes ) {
			$this->progress['host_settings'] = array_slice( $changes, 0, self::HOST_SETTINGS );
		}
	}

	/** The most folders passed over that are named. */
	const PASSED_OVER = 100;

	/** Folders a root's walk passed over as another's, added to what the restore reports (progress, then checks). */
	private function passed_over( array $found ): void {
		$all = (array) ( $this->progress['passed_over'] ?? array() );
		foreach ( array_unique( $found ) as $f ) {
			$named = FileList::path( $f );
			if ( count( $all ) < self::PASSED_OVER && ! in_array( $named, $all, true ) ) {
				$all[] = $named;
			}
		}
		if ( $all ) {
			$this->progress['passed_over'] = $all;
		}
	}

	/** Entries made between records of how far a root's walk got, and seconds at most. */
	const RECORD_EVERY   = 500;
	const RECORD_SECONDS = 10;

	/**
	 * Records how far a root's walk got, in batches (every RECORD_EVERY entries, or RECORD_SECONDS): the last entry it
	 * made (its list line and key), so a restore taken up again passes over what was done, reading none of it again.
	 */
	private function recorder( string $role ): \Closure {
		$count = 0;
		$last  = time();
		return function ( int $f, string $key ) use ( $role, &$count, &$last ): void {
			if ( 0 !== ++$count % self::RECORD_EVERY && time() - $last < self::RECORD_SECONDS ) {
				return;
			}
			if ( ( $this->progress['root'] ?? null ) === $role && $f <= (int) ( $this->progress['f'] ?? -1 ) ) {
				return; // only ever forward (and an unchanged record would read as another process's)
			}
			$last           = time();
			$this->progress = array( 'root' => $role, 'f' => $f, 'key' => base64_encode( $key ) ) + array_intersect_key( $this->progress, array( 'failed' => 1, 'passed_over' => 1 ) );
			$this->set( array( 'progress' => Out::json( $this->progress ) ) );
			if ( function_exists( 'do_action' ) ) {
				do_action( 'mw_restore_progress', $this->id, $role, $f );
			}
		};
	}

	/**
	 * A failure: before the swap, nothing changed (working tables dropped by the loader), maintenance ends and the
	 * restore is created again, code and why saying what failed; after it, the restore stays applying, in maintenance,
	 * named (blocked_by), for restore.apply to take up again. A lease lost leaves everything to whoever holds it now.
	 */
	private function stopped( \Throwable $e ): void {
		$code = $e instanceof Refusal ? ( 'busy' === $e->refused ? 'lock_timeout' : 'internal' ) : Failure::code( $e );
		if ( 'lease_lost' === $code ) {
			return;
		}
		$why = Restores::why( $this->env, $e );
		try {
			if ( ! $this->swapped && null !== $this->marked() ) {
				$this->swapped = true; // stopped between the RENAME and its record: the marker says it happened
				$this->store->set( $this->id, array( 'step' => 'swapped', 'restored_names' => Out::json( $this->marked() ) ), array( 'applying' ), $this->holder );
				try {
					$this->maintenance->forever();
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				}
			}
			if ( ! $this->swapped ) {
				$this->maintenance->off();
				$this->store->set( $this->id, array( 'state' => 'created', 'step' => null, 'code' => $code, 'why' => substr( "Nothing was changed: {$why}", 0, 900 ), 'holder' => null, 'pass_hash' => null, 'by_person' => null ), array( 'applying' ), $this->holder );
				$this->env->delete_option( Restores::ACTIVE, $this->id );
			} else {
				$this->env->set_option( Changes::OPTION, bin2hex( random_bytes( 8 ) ) ); // the site has changed: no pull from before is streamed after
				// A failure on the entry the last one failed on is counted, so one that repeats is plain to see.
				$again = '';
				if ( null !== $this->tree ) {
					$entry = array( 'root' => $this->tree_role, 'path' => Tree::name( $this->tree->at() ) );
					$was   = (array) ( $this->progress['failed'] ?? array() );
					$times = array_intersect_key( $was, $entry ) === $entry ? (int) ( $was['times'] ?? 1 ) + 1 : 1;
					$this->progress['failed'] = $entry + array( 'times' => $times );
					$again = $times > 1 ? " It has failed {$times} times on {$entry['root']}:{$entry['path']}." : '';
				}
				$this->store->set( $this->id, array( 'code' => $code, 'why' => substr( "The restore stopped part-way after the database was swapped in: {$why}{$again} The site stays in maintenance; send restore.apply again to take it up from there.", 0, 900 ), 'holder' => null, 'progress' => $this->progress ? Out::json( $this->progress ) : null ), array( 'applying' ), $this->holder );
			}
		} finally {
			$this->lease->release( $this->holder );
		}
	}

	/** The restore in the site's history: entity site, action restore, by the request's person or Managed Word. */
	private function history(): void {
		try {
			[ $type, $actor ] = Entry::ours( $this->by ?? ( $this->store->release( $this->id )['by_person'] ?? null ) );
			$db               = $this->env->db;
			$now              = Entry::now();
			$db->q( 'INSERT INTO `' . $this->env->prefix . 'mw_journal` (entry, first_at, `at`, kind, entity, parts, cols, parts_more, count, action, actor_type, actor, login, source, release_id) VALUES ('
				. $db->str( Ids::make( 'hist' ) ) . ', ' . $db->str( $now ) . ', ' . $db->str( $now ) . ", 'site', 'site', '[\"database\",\"files\"]', 0, 0, 1, 'restore', " . $db->str( $type ) . ', ' . $db->str( $actor ) . ", '', 'plugin:managedword', " . $db->str( $this->id ) . ')' );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- the history's problem is never the restore's
		}
	}
}
