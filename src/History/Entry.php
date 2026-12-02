<?php
/**
 * How writes become one entry of the history (coalescing), with no WordPress in it: writes by the same actor and source
 * to the same thing within WINDOW seconds of the entry's first write are one entry. Its parts are the set of what was
 * written (at most MAX_PARTS names, each at most PART_LENGTH characters; any beyond are only counted, in more), its at
 * the latest write, its first_at the first, its count how many writes it holds, its action the last one's, except that
 * an update after an insert stays insert (the thing was made then, and written to since). Activating and
 * deactivating, and a pause and its end (pause, resume), are entries of their own (OWN), never merged with other actions.
 */

namespace ManagedWord\Plugin\History;

final class Entry {

	/** Seconds after an entry's first write that later writes still join it. */
	const WINDOW = 600;

	const MAX_PARTS   = 50;
	const PART_LENGTH = 191;

	/** What an entry's actions may be. */
	const ACTIONS = array( 'insert', 'update', 'delete', 'ddl', 'activate', 'deactivate', 'pause', 'resume' );

	/** Actions never merged with another: activating a plugin, then deactivating it, are two entries; so are a pause and its end. */
	const OWN = array( 'activate', 'deactivate', 'pause', 'resume' );

	/** Who: the kinds of actor. */
	const ACTORS = array( 'person', 'agent', 'managedword', 'cron', 'queue', 'rest', 'cli', 'visitor' );

	/** Whose writes are joined exactly (a person's, the agent's, Managed Word's): the rest are upserted by window. */
	const EXACT = array( 'person', 'agent', 'managedword' );

	/**
	 * Who's behind a change made through Managed Word, from its request's by: a person (person_…), the agent (run_…,
	 * the ID of its run), or no one (a scheduled update): [ actor_type, actor ].
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function ours( ?string $by ): array {
		$by = (string) $by;
		if ( '' === $by ) {
			return array( 'managedword', '' );
		}
		return array( str_starts_with( $by, 'run_' ) ? 'agent' : 'person', $by );
	}

	/** The action of two writes merged, $was first. */
	public static function action( string $was, string $next ): string {
		return 'update' === $next && 'insert' === $was ? 'insert' : $next;
	}

	/** A part's name as kept: at most PART_LENGTH characters ('' for none). */
	public static function part( string $name ): string {
		return mb_substr( $name, 0, self::PART_LENGTH );
	}

	/**
	 * Parts added to a set: those already in it are kept once; new ones join it while it has room, and are counted in
	 * $more after.
	 *
	 * @param string[] $parts
	 * @param string[] $add
	 * @return array{0: string[], 1: int}
	 */
	public static function parts( array $parts, int $more, array $add ): array {
		$have = array_fill_keys( $parts, true );
		foreach ( $add as $p ) {
			$p = self::part( (string) $p );
			if ( '' === $p || isset( $have[ $p ] ) ) {
				continue;
			}
			if ( count( $have ) < self::MAX_PARTS ) {
				$have[ $p ] = true;
			} else {
				++$more;
			}
		}
		return array( array_map( 'strval', array_keys( $have ) ), $more );
	}

	/**
	 * Two entries of the same actor, source and thing merged, $a the earlier.
	 *
	 * @param array{first_at: string, at: string, count: int, parts: string[], more: int, action: string} $a
	 * @param array{first_at: string, at: string, count: int, parts: string[], more: int, action: string} $b
	 * @return array{first_at: string, at: string, count: int, parts: string[], more: int, action: string}
	 */
	public static function merge( array $a, array $b ): array {
		[ $parts, $more ] = self::parts( $a['parts'], $a['more'] + $b['more'], $b['parts'] );
		return array(
			'first_at' => min( $a['first_at'], $b['first_at'] ),
			'at'       => max( $a['at'], $b['at'] ),
			'count'    => $a['count'] + $b['count'],
			'parts'    => $parts,
			'more'     => $more,
			'action'   => self::action( $a['action'], $b['action'] ),
		) + $a;
	}

	/** Whether a write at $at (stored form) may join an entry first written at $first. */
	public static function joins( string $first, string $at ): bool {
		return self::seconds( $at ) - self::seconds( $first ) <= self::WINDOW;
	}

	/** Now, as the history stores a time: UTC, to the microsecond (Y-m-d H:i:s.u). */
	public static function now( ?float $t = null ): string {
		$t   = $t ?? microtime( true );
		$sec = (int) floor( $t );
		return gmdate( 'Y-m-d H:i:s', $sec ) . sprintf( '.%06d', (int) round( ( $t - $sec ) * 1e6 ) % 1000000 );
	}

	/** A stored time as seconds since the epoch. */
	public static function seconds( string $at ): float {
		$d = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s.u', strlen( $at ) > 19 ? $at : "{$at}.000000", new \DateTimeZone( 'UTC' ) );
		return false === $d ? 0.0 : (float) $d->format( 'U.u' );
	}

	/** A stored time as ISO 8601 (2026-12-02T15:12:41.204511Z). */
	public static function iso( string $at ): string {
		return str_replace( ' ', 'T', strlen( $at ) > 19 ? $at : "{$at}.000000" ) . 'Z';
	}

	/** An ISO 8601 time as stored (UTC), or null when it isn't one. */
	public static function stored( string $iso ): ?string {
		try {
			$d = new \DateTimeImmutable( $iso );
		} catch ( \Exception $e ) {
			return null;
		}
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}
}
