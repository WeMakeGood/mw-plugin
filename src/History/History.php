<?php
/**
 * The site's history, read and kept (the agreed design: Design/System.md, Managed Word Plugin: "Keeps a 90-day history
 * of every change on the site and who made it: the person behind a change made through us is sent with the request,
 * and a change made directly on live is recorded with the site's own user"). Journal writes it; Hooks hears it.
 *
 *   history.list  care reads it, a page at a time, to post it to the customer's account (care only)
 *   latest()      drift.get's: the latest entry that touched a row, so a rebase can prefer a person's edit
 *   releases      a release or update applied records each change it made (record_release()), with its ID and the
 *                 person behind it, as the plugin's own source; an update rolled back has its entries removed
 *   retention     90 days, pruned daily a batch at a time; past CAP entries the oldest go first, and that is recorded
 *
 * Entries are read in the order they were begun (their id), never by their latest write, which moves while an entry is
 * within its ten minutes: so a page's next is stable however the history grows meanwhile.
 */

namespace ManagedWord\Plugin\History;

use ManagedWord\Plugin\Ops;
use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Store;

final class History {

	const KEEP_DAYS = 90;

	/** The most entries kept: past it, the oldest go first. */
	const CAP = 2000000;

	/** Below about this many entries, they're counted exactly: a COUNT of so few costs next to nothing. */
	const EXACT_BELOW = 100000;

	/** Entries removed at a time, and the most batches in one run (the rest the next run, an hour later). */
	const BATCH   = 5000;
	const BATCHES = 40;

	const CRON  = 'mw_history_prune';
	const AGAIN = 'mw_history_prune_again';

	const PAGE     = 100;
	const MAX_PAGE = 500;

	/** Changes of a release read at a time when it's recorded. */
	const CHANGES = 50;

	/** The columns an entry is read with. */
	const COLUMNS = 'id, entry, first_at, `at`, count, entity, parts, parts_more, action, actor_type, actor, login, source, release_id';

	public static function register( Ops $ops ): void {
		$ops->add( 'history.list', array( 'care' ), static fn( array $a, array $r ): array => self::list( $a ) );
		Hooks::register();
		Screen::register();
		add_action( self::CRON, array( self::class, 'prune' ) );
		add_action( self::AGAIN, array( self::class, 'prune' ) );
		add_action( 'init', static function (): void {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
			}
		} );
	}

	/* ------------------------------------------------------------------------------------------ reading */

	/**
	 * Entries matching the filters, in the order asked, after the entry named (by its row): a page and whether more
	 * follow. Filters: since, until (stored times), entity, kind, actor_type, source, release, login.
	 *
	 * @param array<string, string> $filters
	 * @return array{0: array<int, array<string,mixed>>, 1: ?int} [ rows, the row to read after for the next page ]
	 */
	public static function rows( array $filters, bool $newest, int $after, int $limit ): array {
		return self::read( static fn( Db $db ): array => self::rows_on( $db, $filters, $newest, $after, $limit ) );
	}

	/** Runs $fn on the history's own connection (it reads what's committed now, whatever the site's connection holds). */
	public static function read( callable $fn ) {
		try {
			$db = Journal::db();
		} catch ( \Throwable $e ) {
			throw new \ManagedWord\Plugin\Refusal( 'failed', "The site's history couldn't be read: " . $e->getMessage() );
		}
		try {
			return $fn( $db );
		} catch ( \ManagedWord\Plugin\Pull\Failure $e ) {
			throw new \ManagedWord\Plugin\Refusal( 'failed', "The site's history couldn't be read: " . $e->getMessage() );
		} finally {
			$db->close();
		}
	}

	/** rows(), on a connection given. */
	public static function rows_on( Db $db, array $filters, bool $newest, int $after, int $limit ): array {
		$t     = Journal::table();
		$where = array( '1=1' );
		foreach ( array( 'entity' => 'entity', 'kind' => 'kind', 'actor_type' => 'actor_type', 'source' => 'source', 'release' => 'release_id', 'login' => 'login' ) as $k => $col ) {
			if ( isset( $filters[ $k ] ) && '' !== $filters[ $k ] ) {
				$where[] = "{$col} = " . $db->str( (string) $filters[ $k ] );
			}
		}
		if ( isset( $filters['since'] ) ) {
			// An entry's writes span at most the window from its first, and entries are begun in id order: so only ids
			// from the first entry begun a window before since (and a little more, for clocks) can match.
			$from = $db->one( "SELECT MIN(id) FROM `{$t}` WHERE first_at >= " . $db->str( Entry::now( Entry::seconds( $filters['since'] ) - 2 * Entry::WINDOW ) ) );
			if ( null === $from ) {
				return array( array(), null );
			}
			$where[] = 'id >= ' . (int) $from . ' AND `at` >= ' . $db->str( $filters['since'] );
		}
		if ( isset( $filters['until'] ) ) {
			$to = $db->one( "SELECT MAX(id) FROM `{$t}` WHERE first_at < " . $db->str( Entry::now( Entry::seconds( $filters['until'] ) + 2 * Entry::WINDOW ) ) );
			if ( null === $to ) {
				return array( array(), null );
			}
			$where[] = 'id <= ' . (int) $to . ' AND first_at < ' . $db->str( $filters['until'] );
		}
		if ( $after > 0 ) {
			$where[] = $newest ? "id < {$after}" : "id > {$after}";
		}
		$limit = max( 1, min( self::MAX_PAGE, $limit ) );
		$rows  = $db->all( 'SELECT ' . self::COLUMNS . " FROM `{$t}` WHERE " . implode( ' AND ', $where ) . ' ORDER BY id ' . ( $newest ? 'DESC' : 'ASC' ) . ' LIMIT ' . ( $limit + 1 ) );
		$more  = count( $rows ) > $limit;
		$rows  = array_slice( $rows, 0, $limit );
		return array( $rows, $more && $rows ? (int) end( $rows )['id'] : null );
	}

	/** A row as history.list gives it (history.list.response's entry). */
	public static function entry( array $r ): array {
		$parts = json_decode( (string) $r['parts'], true );
		return array(
			'id'       => (string) $r['entry'],
			'first_at' => Entry::iso( (string) $r['first_at'] ),
			'at'       => Entry::iso( (string) $r['at'] ),
			'count'    => max( 1, (int) $r['count'] ),
			'entity'   => (string) $r['entity'],
			'parts'    => is_array( $parts ) ? array_values( array_map( 'strval', $parts ) ) : array(),
		) + ( (int) $r['parts_more'] > 0 ? array( 'parts_more' => (int) $r['parts_more'] ) : array() ) + array(
			'action'     => (string) $r['action'],
			'actor_type' => (string) $r['actor_type'],
		) + ( '' !== (string) $r['actor'] ? array( 'actor' => (string) $r['actor'] ) : array() )
			+ ( '' !== (string) $r['login'] ? array( 'login' => (string) $r['login'] ) : array() )
			+ array( 'source' => (string) $r['source'] )
			+ ( '' !== (string) $r['release_id'] ? array( 'release' => (string) $r['release_id'] ) : array() );
	}

	/** history.list (roles/live/history.list). */
	public static function list( array $args ): array {
		$filters = array_intersect_key( $args, array_flip( array( 'entity', 'kind', 'actor_type', 'source', 'release' ) ) );
		foreach ( array( 'since', 'until' ) as $k ) {
			if ( isset( $args[ $k ] ) ) {
				$at = Entry::stored( (string) $args[ $k ] );
				if ( null === $at ) {
					throw new \ManagedWord\Plugin\Refusal( 'malformed', "{$k} isn't a time." );
				}
				$filters[ $k ] = $at;
			}
		}
		[ $rows, $next ] = self::rows( $filters, 'oldest' !== ( $args['order'] ?? 'newest' ), (int) ( $args['after'] ?? 0 ), (int) ( $args['limit'] ?? self::PAGE ) );
		return array( 'entries' => array_map( array( self::class, 'entry' ), $rows ) ) + ( null === $next ? array() : array( 'next' => (string) $next ) );
	}

	/**
	 * The latest entry that touched a row of a table (without the prefix), as Entity::row() names it; null when none
	 * did, or the row's object can't be told.
	 *
	 * @param ?array<string, ?string> $values
	 */
	public static function latest( string $table, string $key, ?array $values, ?Db $db = null ): ?array {
		if ( null === $db ) {
			return self::read( static fn( Db $db ): ?array => self::latest( $table, $key, $values, $db ) );
		}
		$t   = Journal::table();
		$row = Entity::row( $table, $key, $values );
		$own = null;
		if ( null !== $row ) {
			$found = $db->all( 'SELECT ' . self::COLUMNS . " FROM `{$t}` WHERE entity = " . $db->str( $row[0] ) . ' AND ' . self::touches( $db, $row[1] ) . ' ORDER BY id DESC LIMIT 1' );
			$own   = $found[0] ?? null;
		}
		if ( in_array( $table, Entity::HOOKED, true ) ) {
			// A write to the row's table made around WordPress's functions, since: no one knows which rows it touched.
			$direct = $db->all( 'SELECT ' . self::COLUMNS . " FROM `{$t}` WHERE entity = " . $db->str( "table:{$table}" ) . ' AND id > ' . (int) ( $own['id'] ?? 0 ) . ' ORDER BY id DESC LIMIT 1' );
			if ( $direct ) {
				return self::entry( $direct[0] ) + array( 'direct' => true );
			}
		}
		return null === $own ? null : self::entry( $own );
	}

	/**
	 * SQL for an entry that touched a row matched as Entity::row() says (Entity::matches(), in SQL): made or removed it,
	 * or wrote more parts than it kept, or wrote one of its columns (cols), its meta key, or its terms.
	 */
	private static function touches( Db $db, ?string $match ): string {
		if ( null === $match ) {
			return '1=1';
		}
		$any = "(action <> 'update' OR parts_more > 0 OR ";
		if ( 'columns' === $match ) {
			return $any . 'cols = 1)';
		}
		$needle = (string) wp_json_encode( $match ); // the part as the parts column holds it, quotes and all
		if ( str_ends_with( $match, ':' ) ) {
			$needle = substr( $needle, 0, -1 ); // a part's start: terms:
		}
		return $any . 'parts LIKE ' . $db->str( '%' . addcslashes( $needle, '\\%_' ) . '%' ) . ')';
	}

	/* ------------------------------------------------------------------------------------------ releases */

	/**
	 * A release or update applied: each change it made recorded, a page of changes at a time, with its ID, the person
	 * behind it (Entry::ours), and the plugin as its source. A row as the object it belongs to (Entity::row), with the
	 * columns that changed; a file or code folder as Entity names it. Changes not left applied aren't recorded.
	 */
	public static function record_release( Store $store, string $id, ?string $by ): void {
		$who  = array_merge( Entry::ours( $by ), array( '', $id ) );
		$from = 0;
		do {
			$page = $store->changes( $id, $from, self::CHANGES );
			foreach ( $page as $n => $c ) {
				$from = $n + 1;
				if ( Journal::held() >= Journal::CAP - 1 ) {
					Journal::flush(); // a release's own changes are never dropped: written as they fill a request's share
				}
				if ( 'applied' !== $c['state'] ) {
					continue;
				}
				$before = is_array( $c['before'] ) ? $c['before'] : array();
				$after  = is_array( $c['after'] ) ? $c['after'] : array();
				$action = ! empty( $before['absent'] ) ? 'insert' : ( ! empty( $after['absent'] ) ? 'delete' : 'update' );
				if ( 'row' === $c['kind'] ) {
					[ $table, $key ] = array_pad( explode( ':', (string) $c['target'], 2 ), 2, '' );
					$bv              = (array) ( $before['values'] ?? array() );
					$av              = (array) ( $after['values'] ?? array() );
					$named           = Entity::row( $table, $key, $av ?: $bv );
					if ( null === $named ) {
						$named = array( Entity::fit( "table:{$table}" ), null );
					}
					$parts = self::row_parts( $table, $named[1], $bv, $av );
					// A meta row, an option, a term relationship: one part of its object, which is updated, not made.
					$act = null !== $named[1] && 'columns' !== $named[1] ? 'update' : $action;
					Journal::record( $named[0], $act, $parts, 'plugin:managedword', $who );
				} elseif ( 'file' === $c['kind'] ) {
					[ $entity, $part ] = Entity::file( (string) $c['target'] );
					$code              = ! str_starts_with( $entity, 'file:' );
					Journal::record( $entity, $code ? 'update' : ( ! empty( $before['folder'] ) ? 'delete' : $action ), null === $part ? array() : array( $part ), 'plugin:managedword', $who );
				} else {
					[ $entity, $part ] = Entity::code( (string) $c['target'] );
					Journal::record( $entity, null === $part ? $action : 'update', null === $part ? array() : array( $part ), 'plugin:managedword', $who );
				}
			}
		} while ( count( $page ) === self::CHANGES );
		Journal::flush();
	}

	/** What a release's row change wrote: the columns of an object's row that differ, or its part of the object. */
	private static function row_parts( string $table, ?string $match, array $before, array $after ): array {
		if ( 'columns' === $match ) {
			return 'term_taxonomy' === $table ? array() : Entity::changed( $before, $after );
		}
		if ( 'terms:' === $match ) {
			global $wpdb;
			$tt  = (string) ( $after['term_taxonomy_id'] ?? $before['term_taxonomy_id'] ?? '' );
			$tax = ctype_digit( $tt ) ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", (int) $tt ) ) : '';
			return array( 'terms:' . ( '' === $tax ? '?' : $tax ) );
		}
		return null === $match ? array() : array( $match );
	}

	/** An update rolled back: what it changed is undone, so its entries go (the site is as it was before it). */
	public static function forget_release( string $id ): void {
		Journal::flush();
		try {
			self::read( static fn( Db $db ): int => $db->q( 'DELETE FROM `' . Journal::table() . '` WHERE release_id = ' . $db->str( $id ) ) );
		} catch ( \Throwable $e ) {
			Journal::problem( "An update's entries couldn't be removed from the site's history after it was rolled back: " . $e->getMessage() );
		}
	}

	/* ------------------------------------------------------------------------------------------ retention */

	/**
	 * Removes entries older than KEEP_DAYS, then the oldest past CAP (recording that it did), a batch at a time, at most
	 * BATCHES batches; when more remain, runs again an hour later. Returns how many it removed.
	 */
	public static function prune( ?int $now = null, int $cap = self::CAP ): int {
		$now     = $now ?? time();
		$cut     = gmdate( 'Y-m-d H:i:s', $now - self::KEEP_DAYS * DAY_IN_SECONDS );
		$removed = 0;
		$batches = 0;
		try {
			self::read( static function ( Db $db ) use ( $cut, $cap, &$removed, &$batches ): void {
				$upto = (int) $db->one( self::prune_upto_sql( $cut ) );
				while ( $upto > 0 && $batches < self::BATCHES ) {
					++$batches;
					$n        = $db->q( self::prune_sql( $upto ) );
					$removed += $n;
					if ( $n < self::BATCH ) {
						break;
					}
				}
				$over = 0;
				while ( $batches < self::BATCHES && ( $excess = self::count( $cap, $db ) - $cap ) > 0 ) {
					++$batches;
					$n = $db->q( 'DELETE FROM `' . Journal::table() . '` ORDER BY id LIMIT ' . min( self::BATCH, $excess ) );
					if ( 0 === $n ) {
						break;
					}
					$over += $n;
				}
				if ( $over > 0 ) {
					$removed += $over;
					self::record_over( $db, $over );
				}
			} );
		} catch ( \Throwable $e ) {
			Journal::problem( "The site's history couldn't be pruned: " . $e->getMessage() );
		}
		$problem = get_option( Journal::PROBLEM );
		if ( is_array( $problem ) && strtotime( (string) ( $problem['at'] ?? '' ) ) < $now - 7 * DAY_IN_SECONDS ) {
			delete_option( Journal::PROBLEM ); // a week without another: shown no longer
		}
		if ( $batches >= self::BATCHES && ! wp_next_scheduled( self::AGAIN ) ) {
			wp_schedule_single_event( $now + HOUR_IN_SECONDS, self::AGAIN );
		}
		return $removed;
	}

	/**
	 * The newest entry begun before a cut-off, read by the first_at index: entries are begun in id order, so everything
	 * up to it is older. (An entry spans at most ten minutes from its first write, so one begun just before the cut-off
	 * may have been written to just after it: it goes with the rest.)
	 */
	public static function prune_upto_sql( string $cut ): string {
		return 'SELECT MAX(id) FROM `' . Journal::table() . "` WHERE first_at < '" . preg_replace( '/[^0-9: .-]/', '', $cut ) . "'";
	}

	public static function prune_upto( string $cut ): int {
		return (int) self::read( static fn( Db $db ) => $db->one( self::prune_upto_sql( $cut ) ) );
	}

	/** A batch of the oldest entries up to an id, by the primary key: only those rows are held, never the table's tail. */
	public static function prune_sql( int $upto ): string {
		return 'DELETE FROM `' . Journal::table() . '` WHERE id <= ' . $upto . ' ORDER BY id LIMIT ' . self::BATCH;
	}

	/**
	 * How many entries there are, as far as a cap of $cap needs to know: the database's own estimate (its table
	 * statistics, read for nothing, but perhaps hours old), counted exactly when the table is small (cheap then) or
	 * the estimate is within half of the cap, in the daily prune.
	 */
	public static function count( int $cap = self::CAP, ?Db $db = null ): int {
		if ( null === $db ) {
			return (int) self::read( static fn( Db $db ): int => self::count( $cap, $db ) );
		}
		$estimate = (int) $db->one( 'SELECT table_rows FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ' . $db->str( Journal::table() ) );
		if ( $estimate >= self::EXACT_BELOW && $estimate * 2 < $cap ) {
			return $estimate;
		}
		return (int) $db->one( 'SELECT COUNT(*) FROM `' . Journal::table() . '`' );
	}

	/** The plugin removing its own oldest entries past the cap: an entry of its own (history), its count how many. */
	private static function record_over( Db $db, int $n ): void {
		$now = Entry::now();
		$db->q( 'INSERT INTO `' . Journal::table() . '` (entry, first_at, `at`, kind, entity, parts, parts_more, count, action, actor_type, actor, login, source, release_id) VALUES ('
			. $db->str( \ManagedWord\Plugin\Ids::make( 'hist' ) ) . ', ' . $db->str( $now ) . ', ' . $db->str( $now ) . ", 'history', 'history', '[]', 0, {$n}, 'delete', 'cron', '', '', 'plugin:managedword', '')" );
	}
}
