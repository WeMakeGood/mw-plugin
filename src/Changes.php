<?php
/**
 * The site's change mark: replaced by every operation that changes the site under the lease (a release applied or
 * reversed, an update, a restore, a resume), which fire the action mw_site_changed. A pull records the mark it was
 * made at; the stream refuses a pull whose mark is no longer the site's (site_changed), so the caller pulls again
 * instead of mixing files from before and after a change. The pull also checks it before it records itself ready.
 *
 * A mark, not a count, and never empty in a pull: a restore can bring back an older options table, and a count could
 * then come back to a value an old pull recorded. The mark never travels in a pull (Export::OWN_OPTIONS), so a site
 * restored from one has none, and an empty mark matches no pull: a pull made while it's empty first sets one
 * (current()). A restore by some other tool that brings back the mark's own row can bring back an old mark; our own
 * restore replaces it, as every change does.
 *
 * Written straight to the options table (one statement, checked), and read from it, never from a cache: stream.php
 * reads it under SHORTINIT, perhaps on a host whose object cache it doesn't share.
 */

namespace ManagedWord\Plugin;

final class Changes {

	const OPTION = 'mw_change';
	const ACTION = 'mw_site_changed';

	public static function register(): void {
		add_action( self::ACTION, array( self::class, 'raise' ) );
	}

	/** A new mark; returns it. */
	public static function raise(): string {
		global $wpdb;
		$mark = bin2hex( random_bytes( 8 ) );
		$done = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
			self::OPTION, $mark
		) );
		if ( false === $done ) {
			throw new Pull\Failure( 'database', "The site's change mark couldn't be written: " . $wpdb->last_error );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return $mark;
	}

	/** The site's mark as stored ('' when there is none). */
	public static function mark(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
	}

	/** The mark a new pull records: the site's, or a new one when it has none. */
	public static function current(): string {
		$mark = self::mark();
		return '' !== $mark ? $mark : self::raise();
	}

	/** Whether a pull's recorded mark is still the site's. An empty mark is no mark, and matches nothing. */
	public static function unchanged( string $recorded ): bool {
		return '' !== $recorded && hash_equals( self::mark(), $recorded );
	}
}
