<?php
/**
 * The site's change mark: replaced by every operation that changes the site under the lease (a release applied or
 * reversed, an update, a restore, a resume), which fire the action mw_site_changed. A pull records the mark it was
 * made at; the stream refuses a pull whose mark is no longer the site's (site_changed), so the caller pulls again
 * instead of mixing files from before and after a change.
 *
 * A mark, not a count: a restore can bring back an older options table, and a count could then come back to a value
 * an old pull recorded; a fresh random mark never does. The mark itself never travels in a pull (Export::OWN_OPTIONS).
 * Changes made directly on live (an upload, an edit in the admin) don't replace it, as with any backup tool.
 */

namespace ManagedWord\Plugin;

final class Changes {

	const OPTION = 'mw_change';
	const ACTION = 'mw_site_changed';

	public static function register(): void {
		add_action( self::ACTION, array( self::class, 'raise' ) );
	}

	/** A new mark. */
	public static function raise(): void {
		update_option( self::OPTION, bin2hex( random_bytes( 8 ) ), false );
	}

	/** The site's mark as stored ('' before any change), read from the database, not a cache: stream.php reads it too. */
	public static function mark(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
	}
}
