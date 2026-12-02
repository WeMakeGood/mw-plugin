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

	/** Things a release changed held in memory at once while it's recorded; then written, and only their IDs kept. */
	const GATHER = 5000;

	/** The columns an entry is read with. */
	const COLUMNS = 'id, entry, first_at, `at`, count, entity, parts, parts_more, action, actor_type, actor, login, source, release_id';

	public static function register( Ops $ops ): void {
		$ops->add( 'history.list', array( 'care' ), static fn( array $a, array $r ): array => self::list( $a ) );
		Hooks::register();
		Screen::register();
		add_action( self::CRON, array( self::class, 'prune' ) );
		add_action( self::CRON, array( self::class, 'recover' ) );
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
				$v       = (string) $filters[ $k ];
				$where[] = "{$col} = " . $db->str( in_array( $k, array( 'entity', 'source', 'login' ), true ) ? Journal::storable( $v ) : $v ); // a name as it's stored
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
		$row = Entity::row( $table, $key, self::as_wordpress( $values ) );
		$own = null;
		if ( null !== $row ) {
			$found = $db->all( 'SELECT ' . self::COLUMNS . " FROM `{$t}` WHERE entity = " . $db->str( Journal::storable( $row[0] ) ) . ' AND ' . self::touches( $db, $row[1] ) . ' ORDER BY `at` DESC, id DESC LIMIT 1' );
			$own   = $found[0] ?? null;
		}
		if ( in_array( $table, Entity::HOOKED, true ) ) {
			// A write to the row's table made around WordPress's functions, since: no one knows which rows it touched.
			$direct = $db->all( 'SELECT ' . self::COLUMNS . " FROM `{$t}` WHERE entity = " . $db->str( "table:{$table}" ) . ( null === $own ? '' : ' AND `at` > ' . $db->str( (string) $own['at'] ) ) . ' ORDER BY `at` DESC, id DESC LIMIT 1' );
			if ( $direct ) {
				return self::entry( $direct[0] ) + array( 'direct' => true );
			}
		}
		return null === $own ? null : self::entry( $own );
	}

	/**
	 * A row's values as a release or drift.get read them (a utf8mb4 connection), as WordPress holds them.
	 *
	 * @param ?array<string, ?string> $values
	 * @return ?array<string, ?string>
	 */
	private static function as_wordpress( ?array $values ): ?array {
		return null === $values ? null : array_map( static fn( $v ) => is_string( $v ) ? Journal::as_wordpress( $v ) : $v, $values );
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
	 * A release or update applied: each change it made recorded, with its ID, the person behind it (Entry::ours), the
	 * plugin as its source, and the time it was applied. A row as the object it belongs to (Entity::row), with the
	 * columns that changed; a file or code folder as Entity names it; changes not left applied aren't recorded. Changes
	 * to one thing are one entry: gathered in memory (at most GATHER things at once, then written, only their IDs kept, and
	 * a thing changed again after merged into its entry), on the history's own connection, READ COMMITTED, each
	 * statement committed as it goes (many rows to a statement), after removing any of its entries a stopped recording
	 * left; then the release is marked recorded (history_recorded). A recording that
	 * stops is done again whole by recover().
	 */
	public static function record_release( Store $store, string $id, ?string $by ): void {
		$r = $store->release( $id );
		if ( null === $r ) {
			return;
		}
		// When it was applied: the end of the second it finished in (its record keeps whole seconds), so it comes after
		// anything written before it.
		$at               = null === $r['finished'] ? Entry::now() : substr( (string) $r['finished'], 0, 19 ) . '.999999';
		[ $type, $actor ] = Entry::ours( $by );
		$t                = Journal::table();
		$db               = Journal::db(); // failing here, no try is counted
		$tries            = 0;
		$map              = array(); // entity => what its changes wrote, not yet written
		$written          = array(); // entity => its entry's ID, once written (a few bytes each, however large the release)
		$late             = array(); // entity => what it wrote after its entry was written
		$write            = function () use ( &$map, &$written, $db, $at, $type, $actor, $id ): void {
			$rows = array();
			foreach ( $map as $entity => $e ) {
				$entry              = \ManagedWord\Plugin\Ids::make( 'hist', (int) floor( Entry::seconds( $at ) * 1000 ) );
				$written[ $entity ] = $entry;
				$rows[]             = '(' . implode( ',', array( $db->str( $entry ), $db->str( $at ), $db->str( $at ), $db->str( Entity::kind( (string) $entity ) ), $db->str( (string) $entity ), $db->str( (string) wp_json_encode( $e['parts'] ) ), (string) Journal::cols( $e['parts'] ), (string) (int) $e['more'], (string) (int) $e['count'], $db->str( (string) $e['action'] ), $db->str( $type ), $db->str( $actor ), "'plugin:managedword'", $db->str( $id ) ) ) . ')';
				if ( count( $rows ) >= Journal::ROWS ) {
					self::insert( $db, $rows );
					$rows = array();
				}
			}
			if ( $rows ) {
				self::insert( $db, $rows );
			}
			$map = array();
		};
		try {
			// Each statement its own, reading only what's committed: no long transaction, and no range held that would
			// keep a visitor's write waiting (history_recorded and the redo cover a stop part-way). A failure here, before
			// the try is counted, leaves it uncounted.
			$db->q( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' );
			$tries = $store->bump( $id, 'history_tries' ); // counted from here: a failure after it is a try, given up at TRIES
			$db->q( "DELETE FROM `{$t}` WHERE release_id = " . $db->str( $id ) . " AND source = 'plugin:managedword'" ); // what a stopped recording left
			do_action( 'mw_history_recording', $id ); // (tests: a recording that fails, or a visitor's write meanwhile)
			$from = 0;
			do {
				$page = $store->changes( $id, $from, self::CHANGES );
				foreach ( $page as $n => $c ) {
					$from = $n + 1;
					$what = 'applied' === $c['state'] ? self::change( $c ) : null;
					if ( null === $what ) {
						continue;
					}
					[ $entity, $action, $parts ] = $what;
					$entity                      = Journal::storable( $entity );
					$e                           = array( 'first_at' => $at, 'at' => $at, 'count' => 1, 'more' => 0, 'action' => $action );
					[ $e['parts'], $e['more'] ]  = Entry::parts( array(), 0, $parts );
					if ( isset( $written[ $entity ] ) ) {
						$late[ $entity ] = isset( $late[ $entity ] ) ? Entry::merge( $late[ $entity ], $e ) : $e;
					} else {
						$map[ $entity ] = isset( $map[ $entity ] ) ? Entry::merge( $map[ $entity ], $e ) : $e;
						if ( count( $map ) >= self::GATHER ) {
							$write();
						}
					}
				}
			} while ( count( $page ) === self::CHANGES );
			$write();
			foreach ( $late as $entity => $e ) { // a thing changed again after its entry was written: merged into it
				$was    = $db->all( "SELECT count, parts, parts_more, action FROM `{$t}` WHERE entry = " . $db->str( $written[ $entity ] ) )[0];
				$parts  = json_decode( (string) $was['parts'], true );
				$merged = Entry::merge( array( 'first_at' => $at, 'at' => $at, 'count' => (int) $was['count'], 'parts' => is_array( $parts ) ? $parts : array(), 'more' => (int) $was['parts_more'], 'action' => (string) $was['action'] ), $e );
				$db->q( "UPDATE `{$t}` SET count = " . (int) $merged['count'] . ', parts = ' . $db->str( (string) wp_json_encode( $merged['parts'] ) ) . ', cols = ' . Journal::cols( $merged['parts'] ) . ', parts_more = ' . (int) $merged['more'] . ', action = ' . $db->str( $merged['action'] ) . ' WHERE entry = ' . $db->str( $written[ $entity ] ) );
			}
		} catch ( \Throwable $e ) {
			if ( $tries >= self::TRIES ) {
				self::gave_up( $store, $id, $e );
			}
			throw $e;
		} finally {
			$db->close();
		}
		$store->set( $id, array( 'history_recorded' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	private static function insert( Db $db, array $rows ): void {
		$db->q( 'INSERT INTO `' . Journal::table() . '` (entry, first_at, `at`, kind, entity, parts, cols, parts_more, count, action, actor_type, actor, source, release_id) VALUES ' . implode( ',', $rows ) );
	}

	/**
	 * One applied change of a release as the history names it: [ entity, action, parts ], or null.
	 *
	 * @return ?array{0: string, 1: string, 2: string[]}
	 */
	private static function change( array $c ): ?array {
		$before = is_array( $c['before'] ) ? $c['before'] : array();
		$after  = is_array( $c['after'] ) ? $c['after'] : array();
		$action = ! empty( $before['absent'] ) ? 'insert' : ( ! empty( $after['absent'] ) ? 'delete' : 'update' );
		if ( 'row' === $c['kind'] ) {
			[ $table, $key ] = array_pad( explode( ':', (string) $c['target'], 2 ), 2, '' );
			$bv              = (array) self::as_wordpress( (array) ( $before['values'] ?? array() ) );
			$av              = (array) self::as_wordpress( (array) ( $after['values'] ?? array() ) );
			$named           = Entity::row( $table, $key, $av ?: $bv ) ?? array( Entity::fit( "table:{$table}" ), null );
			// A meta row, an option, a term relationship: one part of its object, which is updated, not made.
			return array( $named[0], null !== $named[1] && 'columns' !== $named[1] ? 'update' : $action, self::row_parts( $table, $named[1], $bv, $av ) );
		}
		if ( 'file' === $c['kind'] ) {
			[ $entity, $part ] = Entity::file( (string) $c['target'] );
			$code              = ! str_starts_with( $entity, 'file:' );
			return array( $entity, $code ? 'update' : ( ! empty( $before['folder'] ) ? 'delete' : $action ), null === $part ? array() : array( $part ) );
		}
		[ $entity, $part ] = Entity::code( (string) $c['target'] );
		return array( $entity, null === $part ? $action : 'update', null === $part ? array() : array( $part ) );
	}

	/** Times a release's recording is tried before it's given up, and said so. */
	const TRIES = 3;

	/**
	 * A release whose recording failed TRIES times: given up (recover() leaves it), and said, in the history (an entry
	 * history, part not_recorded, with its ID) and as the history's problem.
	 */
	private static function gave_up( Store $store, string $id, \Throwable $e ): void {
		$now = Entry::now();
		try {
			$db = Journal::db(); // a fresh attempt: the connection that failed may be what failed
		} catch ( \Throwable $none ) {
			$store->bump( $id, 'history_tries', -1 ); // it couldn't be said: the try isn't counted, and recover() tries again
			return;
		}
		try {
			$db->q( 'INSERT INTO `' . Journal::table() . '` (entry, first_at, `at`, kind, entity, parts, cols, action, actor_type, source, release_id) VALUES ('
				. $db->str( \ManagedWord\Plugin\Ids::make( 'hist' ) ) . ', ' . $db->str( $now ) . ', ' . $db->str( $now ) . ", 'history', 'history', '[\"not_recorded\"]', 0, 'update', 'managedword', 'plugin:managedword', " . $db->str( $id ) . ')' );
		} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			// the problem below still says it
		}
		Journal::problem( "The changes of {$id} couldn't be recorded in the site's history after " . self::TRIES . ' tries, so it was given up: ' . $e->getMessage(), $db, true );
		$db->close();
	}

	/** Releases applied whose recording stopped (a process that died part-way): recorded again whole, a few a run. */
	public static function recover(): int {
		$done = 0;
		if ( ! \ManagedWord\Plugin\Schema::current() ) {
			return 0; // the tables are behind this code: a later run records them
		}
		try {
			$db    = \ManagedWord\Plugin\Release\Db::open();
			$store = new Store( $db, $GLOBALS['wpdb']->prefix );
			try {
				$cut = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
				foreach ( $db->all( 'SELECT release_id, by_person FROM `' . $store->list_table() . "` WHERE state = 'applied' AND history_recorded IS NULL AND history_tries < " . self::TRIES . ' AND finished >= ' . $db->str( $cut ) . ' ORDER BY finished LIMIT 5' ) as $r ) {
					++$done;
					try {
						self::record_release( $store, (string) $r['release_id'], null === $r['by_person'] ? null : (string) $r['by_person'] );
					} catch ( \Throwable $e ) {
						Journal::problem( "A release's changes couldn't be recorded in the site's history: " . $e->getMessage() );
					}
				}
			} finally {
				$db->close();
			}
		} catch ( \Throwable $e ) {
			Journal::problem( "A release's changes couldn't be recorded in the site's history: " . $e->getMessage() );
		}
		return $done;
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
			self::read( static function ( Db $db ) use ( $id ): int {
				$db->q( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' ); // as recording: no gap held against others' writes
				return $db->q( 'DELETE FROM `' . Journal::table() . '` WHERE release_id = ' . $db->str( $id ) );
			} );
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
				while ( $batches < self::BATCHES ) {
					++$batches;
					$n        = $db->q( self::prune_sql( $cut ) );
					$removed += $n;
					if ( $n < self::BATCH ) {
						break;
					}
				}
				$over   = 0;
				$excess = self::count( $cap, $db ) - $cap; // counted once a run: each batch removed is taken off it
				while ( $batches < self::BATCHES && $excess > 0 ) {
					++$batches;
					$n = $db->q( 'DELETE FROM `' . Journal::table() . '` ORDER BY first_at LIMIT ' . min( self::BATCH, $excess ) ); // the earliest begun first
					if ( 0 === $n ) {
						break;
					}
					$over   += $n;
					$excess -= $n;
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
	 * A batch of the entries begun before a cut-off, by the first_at index (never by id: a recording redone, or a request
	 * written late, makes old entries with new ids). An entry spans at most ten minutes from its first write, so one
	 * begun just before the cut-off may have been written to just after it: it goes with the rest.
	 */
	public static function prune_sql( string $cut ): string {
		return 'DELETE FROM `' . Journal::table() . "` WHERE first_at < '" . preg_replace( '/[^0-9: .-]/', '', $cut ) . "' ORDER BY first_at LIMIT " . self::BATCH;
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
