<?php
/**
 * Applying a release, and reversing one, change by change (the agreed design: Design/System.md, Managed Word Plugin).
 *
 * rows(): one transaction on the release's connection. Every row the release touches is read with SELECT … FOR UPDATE,
 * in one order (table, then key), so a write on live to any of them waits for the release and lands after it instead
 * of being lost under it. Every expect is checked against what's there now: a row's fingerprint (any change, in any
 * column, refuses), an insert's key free, and still inside its reservation; each file's size and SHA-256, or its
 * absence; each code folder's own-code hash. Any problem refuses the release whole, and nothing is changed: the
 * transaction is rolled back and no file has moved. Otherwise the plan is written in the same transaction (every change,
 * planned, with what it found: a row's fingerprint and stored values, a file's size, SHA-256 and mode, a folder's hash),
 * the rows are written, each is read back for what it left (after), and all of it commits together: a release whose
 * process dies before the commit changed nothing and planned nothing.
 *
 * files(), then code(): each change checks its target again (it must still be as expected), keeps what it replaces in
 * the release's folder, puts the new file or folder in, and is marked applied. A failure here, or anything after the
 * commit, is reversed (reverse()); an apply that stops (its process dies, or its lease is lost) is reversed the next time
 * the plugin runs (Recovery).
 *
 * reverse(): code, then files, then rows (one transaction), each in reverse n order; an update's files (WordPress's
 * own at its top), which went in after its folders, come out before them. A change is undone only while its
 * target is still what the change left (a row's fingerprint, a file's SHA-256 or absence, a folder's hash); one that is
 * already as it was before is reversed already; anything else live changed since is left as it is, and reported
 * changed_since. So nothing live changed after the release is overwritten. A change still planned (the apply stopped
 * before it) is undone only if it was in fact made (its target is what it would have left); otherwise it stays planned.
 */

namespace ManagedWord\Plugin\Release;

use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\PrivateDir;

final class Apply {

	/** How long the lease is taken for; the work extends it every TICK seconds. */
	const LEASE = 300;
	const TICK  = 30;

	/** How many changes are read from their tables at a time. */
	const BATCH = 200;

	private int $last;

	/**
	 * @param array<string, ?string> $roots   Layout::current()
	 * @param string                 $dir     The release's folder (in/ what was pushed, kept/ what it replaced).
	 * @param string[]               $private Folders never hashed as code (the private folder).
	 * @param bool                   $update  An update's (Update\Updates): its top files go in after its folders.
	 */
	/** This process's own name for the lease (Lease::holder()): no other process can extend or take it as its own. */
	private string $holder;

	public function __construct(
		private string $id,
		private Db $db,
		private Store $store,
		private Rows $rows,
		private array $roots,
		private string $dir,
		private array $private,
		private ?Lease $lease = null,
		?string $holder = null,
		private bool $update = false
	) {
		$this->last   = time();
		$this->holder = $holder ?? $id;
	}

	/**
	 * Keeps the lease while the work goes on, every TICK seconds, or at once ($now) before each step that changes
	 * anything; a lease lost (run out, or taken by another holder) stops the work there.
	 */
	public function tick( bool $now = false ): void {
		if ( null === $this->lease || ( ! $now && time() - $this->last < self::TICK ) ) {
			return;
		}
		$this->last = time();
		if ( ! $this->lease->extend( $this->holder, self::LEASE, time() ) ) {
			throw new Failure( 'lease_lost', "The release lost the site's lease (it ran out, or another took it), so it stopped." );
		}
		if ( $now && ( $this->store->release( $this->id )['holder'] ?? null ) !== $this->holder ) {
			throw new Failure( 'lease_lost', 'Another process took the release over (Recovery), so this one stopped.' );
		}
	}

	/** tick(), as a closure for long reads and copies. */
	private function ticker(): \Closure {
		return fn() => $this->tick();
	}

	/**
	 * The release's changes of one kind (or all, null), in n order, read from its table a batch at a time: the whole
	 * manifest is never held. @return \Generator<int, array>
	 */
	private function of( ?string $kind ): \Generator {
		$at = -1;
		do {
			$batch = $this->store->items( $this->id, $kind, $at, self::BATCH );
			foreach ( $batch as $n => $c ) {
				$at = $n;
				yield $n => $c;
			}
		} while ( count( $batch ) === self::BATCH );
	}

	/** One change of the release, from its table. */
	private function change( int $n ): array {
		$c = $this->store->item( $this->id, $n );
		if ( null === $c ) {
			throw new Failure( 'internal', "Change {$n} isn't in the release's record." );
		}
		return $c;
	}

	private function root( string $role ): string {
		$r = $this->roots[ $role ] ?? null;
		if ( ! is_string( $r ) ) {
			throw new Failure( 'changed', "The {$role} root is missing on this site." );
		}
		return $r;
	}

	/* ---------------------------------------------------------------------------------------------- rows */

	/**
	 * Checks every change and, when all pass, writes the plan and the rows in one transaction. Returns the problems
	 * that refused it (nothing changed), or none when it committed.
	 *
	 * @return array<int, array{n?: int, why: string, code: string}>
	 */
	public function rows(): array {
		$problems = array();
		$no       = static function ( int $n, string $why, string $code ) use ( &$problems ): void {
			$problems[] = array( 'n' => $n, 'why' => "Change {$n}: {$why}", 'code' => $code );
		};
		// What locking and checking need of each row change (not its values), in one lock order: table, then key.
		$rows = array();
		foreach ( $this->of( 'row' ) as $n => $c ) {
			$rows[ $n ] = array( 'table' => (string) $c['table'], 'key' => (string) $c['key'], 'expect' => $c['expect'], 'option_name' => $c['values']['option_name'] ?? null, 'values' => null );
			if ( 'absent' === $c['expect'] ) {
				$t                    = $this->rows->table( (string) $c['table'] );
				$rows[ $n ]['values'] = null === $t || null === $t['auto'] ? array() : array( $t['auto'] => $c['values'][ $t['auto'] ] ?? null );
			}
		}
		uasort( $rows, static fn( $a, $b ) => array( $a['table'], $a['key'] ) <=> array( $b['table'], $b['key'] ) ); // one lock order
		$reserved = $this->store->reservations( $this->id );
		$found    = array();
		$tables   = array();
		// Files and code first, outside the transaction, so no row is held while they're hashed (each is checked
		// again just before it's moved).
		$file_before = array();
		$removed = array(); // what the release's earlier file changes remove, so a folder emptied by them may be removed after
		foreach ( $this->of( 'file' ) as $n => $c ) {
			$spec = "{$c['root']}:{$c['path']}";
			if ( 'rmdir' === $c['op'] ) {
				$names = Files::folder_names( $this->root( (string) $c['root'] ), (string) $c['path'] );
				$left  = null === $names ? null : array_filter( $names, static fn( $name ) => ! isset( $removed[ "{$spec}/{$name}" ] ) );
				if ( null === $left || $left ) {
					$no( $n, "the folder ({$spec}) isn't there to be emptied by this release: it holds what the release doesn't remove before it, or it's gone.", 'changed' );
					continue;
				}
				$removed[ $spec ]  = true;
				$file_before[ $n ] = array( 'folder' => true );
				continue;
			}
			if ( 'delete' === $c['op'] ) {
				$removed[ $spec ] = true;
			}
			$state = Files::state( $this->root( (string) $c['root'] ), (string) $c['path'], $this->ticker() );
			if ( ! self::is( $state, $c['expect'] ) ) {
				$no( $n, 'the file (' . $c['root'] . ':' . $c['path'] . ') ' . ( null === $state ? 'is no longer a file it can replace' : 'changed on live since the rebase' ) . '.', 'changed' );
				continue;
			}
			$file_before[ $n ] = 'absent' === $state ? array( 'absent' => true ) : $state + array( 'mode' => $this->mode( (string) $c['root'], (string) $c['path'] ), 'kept' => "kept/{$n}" );
		}
		foreach ( $this->of( 'code' ) as $n => $c ) {
			$now = Files::code_state( $this->root( (string) $c['root'] ), (string) $c['path'], $this->private, $this->ticker() );
			if ( $now !== $c['expect'] ) {
				$no( $n, 'the code folder (' . $c['root'] . ':' . $c['path'] . ') ' . ( null === $now ? "can't be read whole" : 'changed on live since the rebase' ) . '.', 'changed' );
			} elseif ( 'absent' !== $now && null !== ( $why = Files::uncovered( $this->root( (string) $c['root'] ) . '/' . $c['path'] ) ) ) {
				$no( $n, "the code folder ({$c['root']}:{$c['path']}): {$why}, which its hash doesn't cover and a swap would lose. A person handles it.", 'not_covered' );
			}
		}
		$this->db->begin();
		try {
			foreach ( $rows as $n => $c ) {
				$t = $this->rows->table( (string) $c['table'] );
				if ( null === $t || $t['own'] || 'InnoDB' !== $t['engine'] || null === $t['key'] || null === Rows::key_values( (string) $c['key'], $t['key'], $t['columns'] ) ) {
					$no( $n, "its table {$c['table']} is no longer one a release can change.", 'changed' );
					continue;
				}
				$tables[ $n ] = $t;
				$now          = $this->rows->read( $t, (string) $c['key'], true );
				$found[ $n ]  = null === $now ? null : $now[0]; // its fingerprint only: values are read again, a batch at a time
				if ( $this->rows->own_option( $t, $now[1] ?? null ) || ( null !== $c['option_name'] && $this->rows->own_option( $t, array( 'option_name' => $c['option_name'] ) ) ) ) {
					$no( $n, "it is one of the Managed Word plugin's own options.", 'bad_manifest' );
				} elseif ( 'absent' === $c['expect'] ) {
					if ( null !== $now ) {
						$no( $n, "a row with its key ({$t['short']} {$c['key']}) already exists on live.", 'key_taken' );
					}
					$r = $reserved[ $c['table'] ] ?? null;
					$v = (string) ( $c['values'][ $t['auto'] ?? '' ] ?? '' );
					if ( null !== $r && null !== $t['auto'] && ( ! ctype_digit( $v ) || (int) $v < $r['start'] || (int) $v >= $r['start'] + $r['count'] ) ) {
						$no( $n, "its {$t['auto']} is outside the IDs set aside for this release.", 'outside_reservation' );
					}
				} elseif ( null === $now ) {
					$no( $n, "the row ({$t['short']} {$c['key']}) is gone from live since the rebase.", 'changed' );
				} elseif ( ! hash_equals( (string) $c['expect'], $now[0] ) ) {
					$no( $n, "the row ({$t['short']} {$c['key']}) changed on live since the rebase.", 'changed' );
				}
			}
			if ( $problems ) {
				$this->db->rollback();
				usort( $problems, static fn( $a, $b ) => $a['n'] <=> $b['n'] );
				return $problems;
			}
			do_action( 'mw_release_checked', $this->id ); // every row it touches held, and every check passed; nothing written yet
			// The plan: every change, as it found its target, in the same transaction as the rows.
			foreach ( $this->of( null ) as $n => $c ) {
				if ( 'row' === $c['kind'] ) {
					$was    = null === $found[ $n ] ? null : $this->rows->read( $tables[ $n ], (string) $c['key'], false ); // held: as locked
					$before = null === $was ? array( 'absent' => true ) : array( 'fingerprint' => $was[0], 'values' => (object) $was[1] );
					$this->store->add_change( $this->id, $n, 'row', $tables[ $n ]['short'] . ':' . $c['key'], $before, 'planned' );
				} elseif ( 'file' === $c['kind'] ) {
					$this->store->add_change( $this->id, $n, 'file', "{$c['root']}:{$c['path']}", $file_before[ $n ], 'planned' );
				} else {
					$this->store->add_change( $this->id, $n, 'code', "{$c['root']}:{$c['path']}", 'absent' === $c['expect'] ? array( 'absent' => true ) : array( 'hash' => $c['expect'] ), 'planned' );
				}
			}
			foreach ( $this->of( 'row' ) as $n => $c ) {
				$t = $tables[ $n ];
				if ( 'insert' === $c['op'] ) {
					$this->rows->insert( $t, (array) $c['values'] );
				} elseif ( 'update' === $c['op'] ) {
					$this->rows->update( $t, (string) $c['key'], (array) $c['values'] );
				} else {
					$this->rows->delete( $t, (string) $c['key'] );
				}
				$left = $this->rows->read( $t, (string) $c['key'], false );
				if ( ( 'delete' === $c['op'] ) !== ( null === $left ) ) {
					throw new Failure( 'internal', "Change {$n}: the row isn't as the change left it." );
				}
				$this->store->mark( $this->id, $n, 'applied', null === $left ? array( 'absent' => true ) : array( 'fingerprint' => $left[0], 'values' => (object) $left[1] ) );
			}
			$this->tick( true ); // still the release's lease, or the commit would land under another's change
			$this->db->commit();
		} catch ( \Throwable $e ) {
			$this->db->rollback();
			throw $e;
		}
		return array();
	}

	/* ---------------------------------------------------------------------------------------------- files */

	/** Each file change, in n order: checked again, what it replaces kept, the new file put in place. */
	public function files(): void {
		foreach ( $this->of( 'file' ) as $n => $c ) {
			$this->tick();
			$root  = $this->root( (string) $c['root'] );
			$path  = (string) $c['path'];
			if ( 'rmdir' === $c['op'] ) {
				if ( 'empty' !== Files::folder_state( $root, $path ) ) {
					throw new Failure( 'changed', "Change {$n}: its folder isn't empty any more, or is gone." );
				}
				$this->tick( true );
				if ( ! @rmdir( "{$root}/{$path}" ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- only ever an empty folder
					throw new Failure( 'write_failed', "Change {$n}: its folder couldn't be removed." );
				}
				$this->mark( $n, 'applied', array( 'absent' => true ) );
				continue;
			}
			$state = Files::state( $root, $path, $this->ticker() );
			if ( ! self::is( $state, $c['expect'] ) ) {
				throw new Failure( 'changed', "Change {$n}: its file changed on live after the release was checked." );
			}
			if ( is_array( $state ) ) {
				Files::keep( "{$root}/{$path}", "{$this->dir}/kept/{$n}", $state['sha256'], $n, $this->ticker() );
			}
			$this->tick( true ); // still the release's, just before it changes the file
			if ( 'put' === $c['op'] ) {
				$made = Files::parents( $root, $path, $n );
				Files::place( $this->unit( $n, null ), $root, $path, (string) $c['sha256'], (string) $c['mode'], $n, $this->ticker() );
				$this->tick( true );
				$after = array( 'size' => (int) $c['size'], 'sha256' => (string) $c['sha256'], 'mode' => (string) $c['mode'], 'made' => $made );
			} else {
				Files::unlink( "{$root}/{$path}", $n );
				$after = array( 'absent' => true );
			}
			$this->mark( $n, 'applied', $after );
		}
	}

	/* ---------------------------------------------------------------------------------------------- code */

	/** Each code change, in n order: checked again, the new folder assembled beside its target and swapped in. */
	public function code(): void {
		$any = false;
		foreach ( $this->of( 'code' ) as $n => $c ) {
			$this->tick();
			$root = $this->root( (string) $c['root'] );
			$path = (string) $c['path'];
			$abs  = "{$root}/{$path}";
			$kept = null;
			$made = array();
			$new  = 'remove' === $c['op'] ? null : Files::assemble( $root, $path, $this->store->code_files( $this->id, $n ), fn( int $f ): string => $this->unit( $n, $f ), (string) $c['hash'], $this->private, $n, $this->ticker(), $made, $this->id, (array) ( $c['folders'] ?? array() ) );
			$any  = true;
			do_action( 'mw_release_assembled', $this->id, $n );
			try {
				// Checked just before the swap, after the (perhaps long) assembling: what it sets aside is what was expected.
				if ( Files::code_state( $root, $path, $this->private, $this->ticker() ) !== $c['expect'] ) {
					throw new Failure( 'changed', "Change {$n}: its code folder changed on live after the release was checked." );
				}
				if ( 'add' !== $c['op'] && null !== ( $why = Files::uncovered( $abs ) ) ) {
					throw new Failure( 'not_covered', "Change {$n}: its code folder: {$why}, which its hash doesn't cover and a swap would lose." );
				}
				$this->tick( true ); // still the release's, just before it swaps the folder
			} catch ( \Throwable $e ) {
				if ( null !== $new ) {
					PrivateDir::remove_tree( $new );
					Files::unmake( $root, $made );
				}
				throw $e;
			}
			if ( 'add' !== $c['op'] ) {
				$kept = Files::set_aside( $abs, "{$this->dir}/kept/{$n}", $n, $this->id );
			}
			if ( null !== $new ) {
				try {
					Files::move_in( $new, $abs, $n );
				} catch ( \Throwable $e ) {
					if ( null !== $kept ) {
						@rename( $kept, $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the old folder back where it was
					}
					PrivateDir::remove_tree( $new );
					Files::unmake( $root, $made );
					throw $e;
				}
			}
			$this->mark( $n, 'applied', array( 'hash' => 'remove' === $c['op'] ? 'absent' : (string) $c['hash'], 'kept' => null === $kept ? null : basename( $kept ), 'made' => $made ) );
		}
		if ( $any ) {
			Files::opcache();
		}
	}

	/* ---------------------------------------------------------------------------------------------- reverse */

	/**
	 * Reverses every change not reversed yet, in the opposite order to how they were made. Returns how many were
	 * reversed now, and how many are left because live changed them since.
	 *
	 * @return array{reversed: int, changed_since: int}
	 */
	public function reverse(): array {
		$count = array( 'reversed' => 0, 'changed_since' => 0 );
		$code  = function () use ( &$count ): void {
			$any = false;
			foreach ( $this->plan( 'code' ) as $n => $p ) {
				$this->tick( true );
				do_action( 'mw_release_reversing', $this->id, 'code', $n );
				$this->count( $count, $n, $this->undo_code( $n, $p ) );
				$any = true;
			}
			if ( $any ) {
				Files::opcache();
			}
		};
		$files = function () use ( &$count ): void {
			foreach ( $this->plan( 'file' ) as $n => $p ) {
				$this->tick( true );
				do_action( 'mw_release_reversing', $this->id, 'file', $n );
				$this->count( $count, $n, $this->undo_file( $n, $p ) );
			}
		};
		if ( $this->update ) { // an update's files (WordPress's own at its top) went in after its folders: out first
			$files();
			$code();
		} else {
			$code();
			$files();
		}
		$this->db->begin();
		try {
			$outcomes = array();
			foreach ( $this->plan( 'row' ) as $n => $p ) {
				$outcomes[ $n ] = $this->undo_row( $n, $p );
			}
			$this->tick( true );
			foreach ( $outcomes as $n => $o ) {
				$this->count( $count, $n, $o );
			}
			$this->db->commit();
		} catch ( \Throwable $e ) {
			$this->db->rollback();
			throw $e;
		}
		return $count;
	}

	/** A kind's planned changes not reversed yet, by n going down, read a batch at a time. @return \Generator<int, array> */
	private function plan( string $kind ): \Generator {
		$below = PHP_INT_MAX;
		do {
			$batch = $this->store->plan( $this->id, $kind, $below, self::BATCH );
			foreach ( $batch as $n => $p ) {
				$below = $n;
				if ( 'reversed' !== $p['state'] ) {
					yield $n => $p;
				}
			}
		} while ( count( $batch ) === self::BATCH );
	}

	/** Records a change's outcome: '' reversed; null never applied, so nothing to undo; otherwise why it was left. */
	private function count( array &$count, int $n, ?string $left ): void {
		if ( null === $left ) {
			return; // still planned: it was never made
		}
		if ( '' === $left ) {
			$this->mark( $n, 'reversed' );
			++$count['reversed'];
		} else {
			$this->mark( $n, 'changed_since', false, $left );
			++$count['changed_since'];
		}
	}

	/** Records a change's state, only while the lease is still this process's (outside the rows' transaction). */
	private function mark( int $n, string $state, $after = false, ?string $why = null ): void {
		$this->tick( true );
		$this->store->mark( $this->id, $n, $state, $after, $why );
	}

	private function undo_row( int $n, array $p ): ?string {
		$c = $this->store->item( $this->id, $n );
		$t = null === $c ? null : $this->rows->table( (string) $c['table'] );
		if ( null === $t || null === $t['key'] ) {
			return "Change {$n}: its table is gone or changed, so the row was left as it is.";
		}
		$now    = $this->rows->read( $t, (string) $c['key'], true );
		$before = (array) $p['before'];
		$after  = is_array( $p['after'] ) ? $p['after'] : null;
		$same   = static fn( ?array $row, array $s ): bool => isset( $s['absent'] ) ? null === $row : null !== $row && hash_equals( (string) $s['fingerprint'], $row[0] );
		$never  = 'planned' === $p['state'];
		if ( $same( $now, $before ) ) {
			return $never ? null : ''; // as it was before: never made, or already put back
		}
		if ( null === $after || ! $same( $now, $after ) ) {
			return $never ? null : "Change {$n}: the row changed on live since the release, so it was left as it is.";
		}
		if ( isset( $before['absent'] ) ) {
			$this->rows->delete( $t, (string) $c['key'] );
		} elseif ( null === $now ) {
			$this->rows->insert( $t, (array) $before['values'] );
		} else {
			$this->rows->update( $t, (string) $c['key'], (array) $before['values'] );
		}
		if ( ! $same( $this->rows->read( $t, (string) $c['key'], false ), $before ) ) {
			throw new Failure( 'internal', "Change {$n}: reversing it didn't bring back the row it replaced." );
		}
		return '';
	}

	private function undo_file( int $n, array $p ): ?string {
		$c      = $this->change( $n );
		$root   = $this->root( (string) $c['root'] );
		$path   = (string) $c['path'];
		if ( 'rmdir' === $c['op'] ) {
			$was = Files::folder_state( $root, $path );
			if ( 'empty' === $was ) {
				return 'planned' === $p['state'] ? null : '';
			}
			if ( 'absent' !== $was ) {
				return 'planned' === $p['state'] ? null : "Change {$n}: something is where its folder was, so it was left as it is.";
			}
			Files::parents( $root, $path . '/x', $n ); // the folder made again, with any parent it needs
			return '';
		}
		$now    = Files::state( $root, $path, $this->ticker() );
		$before = (array) $p['before'];
		// What it left: as recorded, or, when it stopped before recording it, as the manifest says.
		$after = is_array( $p['after'] ) ? $p['after'] : ( 'put' === $c['op'] ? array( 'size' => (int) $c['size'], 'sha256' => (string) $c['sha256'] ) : array( 'absent' => true ) );
		$never = 'planned' === $p['state'];
		if ( self::is( $now, isset( $before['absent'] ) ? 'absent' : $before ) ) {
			Files::unmake( $root, (array) ( $after['made'] ?? array() ) );
			return $never ? null : '';
		}
		if ( ! self::is( $now, isset( $after['absent'] ) ? 'absent' : $after ) ) {
			return $never ? null : "Change {$n}: the file changed on live since the release, so it was left as it is.";
		}
		if ( isset( $before['absent'] ) ) {
			Files::unlink( "{$root}/{$path}", $n );
			Files::unmake( $root, (array) ( $after['made'] ?? array() ) );
			return '';
		}
		Files::parents( $root, $path, $n );
		Files::place( "{$this->dir}/kept/{$n}", $root, $path, (string) $before['sha256'], (string) ( $before['mode'] ?? '0644' ), $n, $this->ticker() );
		return '';
	}

	private function undo_code( int $n, array $p ): ?string {
		$c      = $this->change( $n );
		$root   = $this->root( (string) $c['root'] );
		$path   = (string) $c['path'];
		$abs    = "{$root}/{$path}";
		$before = isset( $p['before']['absent'] ) ? 'absent' : (string) $p['before']['hash'];
		$after  = is_array( $p['after'] ) ? (string) $p['after']['hash'] : ( 'remove' === $c['op'] ? 'absent' : (string) $c['hash'] );
		foreach ( glob( dirname( $abs ) . '/.mw-new-' . Files::tag( $this->id, $n ) . '*', GLOB_ONLYDIR ) ?: array() as $half ) {
			PrivateDir::remove_tree( $half ); // a folder it was assembling when it stopped
		}
		$now   = Files::code_state( $root, $path, $this->private, $this->ticker() );
		$kept  = 'absent' === $before ? null : $this->kept_folder( $n, $abs, is_array( $p['after'] ) ? ( $p['after']['kept'] ?? null ) : null, $before );
		$never = 'planned' === $p['state'];
		if ( $now === $before ) {
			return $never ? null : '';
		}
		if ( $never && 'absent' === $now && 'absent' !== $before ) {
			// It stopped between moving the old folder aside and the new one in (never marked).
			if ( null === $kept ) {
				return "Change {$n}: it stopped while swapping the folder, and the folder it set aside can't be found as it was, so nothing was moved back.";
			}
			Files::move_in( $kept, $abs, $n );
			return Files::code_state( $root, $path, $this->private, $this->ticker() ) === $before ? '' : "Change {$n}: the code folder put back isn't the one it replaced.";
		}
		if ( $now !== $after ) {
			return $never ? null : "Change {$n}: the code folder changed on live since the release, so it was left as it is.";
		}
		if ( 'absent' !== $before && null === $kept ) {
			// Found and checked first: without the folder it replaced, the live one is left as it is.
			return "Change {$n}: the folder it replaced wasn't kept (or isn't as it was), so it can't be put back, and the live folder was left as it is.";
		}
		if ( 'absent' !== $now ) {
			$gone = Files::set_aside( $abs, "{$this->dir}/gone-{$n}-" . bin2hex( random_bytes( 4 ) ), $n, $this->id );
			PrivateDir::remove_tree( $gone );
		}
		if ( 'absent' !== $before ) {
			Files::move_in( (string) $kept, $abs, $n );
		} else {
			Files::unmake( $root, is_array( $p['after'] ) ? (array) ( $p['after']['made'] ?? array() ) : array() ); // the folders an add made, when empty
		}
		return Files::code_state( $root, $path, $this->private, $this->ticker() ) === $before ? '' : "Change {$n}: the code folder put back isn't the one it replaced.";
	}

	/**
	 * Where a code change's old folder was set aside, when it's still there and still the folder it replaced (its
	 * own-code hash is $hash): in the release's kept folder, or beside its place under this release's and change's name
	 * only (.mw-old-<release>-<n>-…), never another release's.
	 */
	private function kept_folder( int $n, string $abs, ?string $name, string $hash ): ?string {
		$tag        = '.mw-old-' . Files::tag( $this->id, $n );
		$candidates = array( "{$this->dir}/kept/{$n}" );
		if ( null !== $name && str_starts_with( basename( $name ), $tag ) ) {
			$candidates[] = dirname( $abs ) . '/' . basename( $name );
		}
		foreach ( glob( dirname( $abs ) . '/' . $tag . '*', GLOB_ONLYDIR ) ?: array() as $g ) {
			$candidates[] = $g;
		}
		foreach ( array_unique( $candidates ) as $k ) {
			if ( is_dir( $k ) && ! is_link( $k ) && Files::code_state( dirname( $k ), basename( $k ), $this->private, $this->ticker() ) === $hash ) {
				return $k;
			}
		}
		return null;
	}

	/* ---------------------------------------------------------------------------------------------- helpers */

	/** Where unit (n, f) was pushed, complete. */
	public function unit( int $n, ?int $f ): string {
		return "{$this->dir}/in/" . Manifest::unit_name( $n, $f );
	}

	private function mode( string $role, string $path ): string {
		$p = @fileperms( $this->root( $role ) . '/' . $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return sprintf( '%04o', false === $p ? 0644 : $p & 0777 );
	}

	/** Whether a file's state is the one expected: "absent", or {size, sha256}. */
	public static function is( $state, $expect ): bool {
		if ( 'absent' === $expect ) {
			return 'absent' === $state;
		}
		return is_array( $state ) && is_array( $expect ) && (int) $state['size'] === (int) $expect['size'] && hash_equals( (string) $expect['sha256'], (string) $state['sha256'] );
	}
}
