<?php
/**
 * The site's mail while it's paused (Pause): every message wp_mail is asked to send is held in {prefix}mw_mail (Schema)
 * instead, and sent when the pause ends (a batch by site.resume, the rest by the site's scheduled tasks; all of it by
 * the scheduled tasks when a pause runs out). wp_mail answers true for a message held, as it would for one sent.
 *
 * Bounded: at most MAX_COUNT messages and MAX_BYTES in all are held, and a message larger than MAX_MESSAGE (with its
 * attachments) isn't; what can't be held is dropped and counted (DROPPED, reported by site.pause, site.resume and the
 * history's resume entry, and kept until the next pause begins). Two messages held at the same moment may take the
 * hold slightly past its bounds: each checks before it's written.
 *
 * A message is kept as wp_mail was given it, each string base64-encoded (a body in another character set travels as
 * its bytes); attachments by their contents and names, since the files a plugin attached may be gone by the time the
 * pause ends (an attachment that can't be read is left out, as wp_mail itself leaves out one it can't attach). Each is
 * sent once: claimed (a conditional UPDATE), sent, then removed; a claim older than CLAIM (its sender died) is taken
 * again. The held mail never travels in a pull.
 */

namespace ManagedWord\Plugin\Pause;

use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Schema;

final class Mail {

	const MAX_COUNT   = 500;
	const MAX_BYTES   = 26214400;
	const MAX_MESSAGE = 2097152;

	/** The count of messages dropped since the last pause began. */
	const DROPPED = 'mw_pause_dropped';

	/** The scheduled task that sends what's still held once the site is no longer paused. */
	const CRON = 'mw_pause_mail';

	/** A batch: what site.resume sends before it answers, and what each run of the scheduled task sends. */
	const BATCH   = 25;
	const SECONDS = 10;

	/** Seconds after which a claimed message not yet sent is claimed again. */
	const CLAIM = 600;

	public static function register(): void {
		add_filter( 'pre_wp_mail', array( self::class, 'hold' ), PHP_INT_MIN, 2 ); // first: before a plugin that sends through its own service
		add_action( self::CRON, static function (): void {
			self::send( self::BATCH * 4, self::SECONDS * 2 );
			self::schedule();
		} );
	}

	public static function table(): string {
		return Schema::table( 'mail' );
	}

	/**
	 * pre_wp_mail: while the site is paused, the message held (or dropped and counted) and wp_mail answered true.
	 *
	 * @param mixed $return What an earlier filter answered (null: wp_mail goes on).
	 * @param array $atts   wp_mail's to, subject, message, headers, attachments.
	 * @return mixed
	 */
	public static function hold( $return, $atts ) {
		if ( null !== $return || ! Pause::paused( true ) ) { // as stored now: a long WP-CLI run may outlast the pause
			return $return;
		}
		global $wpdb;
		$atts    = is_array( $atts ) ? $atts : array();
		$message = array(
			'to'          => self::strings( $atts['to'] ?? array() ),
			'subject'     => base64_encode( (string) ( $atts['subject'] ?? '' ) ),
			'message'     => base64_encode( (string) ( $atts['message'] ?? '' ) ),
			'headers'     => self::strings( $atts['headers'] ?? array() ),
			'attachments' => array(),
		);
		$size = 0;
		foreach ( self::list( $atts['attachments'] ?? array() ) as $name => $path ) {
			$path = (string) $path;
			$len  = is_file( $path ) && is_readable( $path ) ? @filesize( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $len ) {
				continue; // as wp_mail leaves out an attachment it can't read
			}
			$size += $len;
			if ( $size > self::MAX_MESSAGE ) {
				return self::drop();
			}
			$bytes = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( is_string( $bytes ) ) {
				$message['attachments'][] = array( base64_encode( is_string( $name ) && '' !== $name ? basename( $name ) : basename( $path ) ), base64_encode( $bytes ) );
			}
		}
		$json = wp_json_encode( $message );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_MESSAGE ) {
			return self::drop();
		}
		$now = $wpdb->get_row( 'SELECT COUNT(*) AS n, COALESCE(SUM(size), 0) AS bytes FROM ' . self::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! is_array( $now ) || (int) $now['n'] >= self::MAX_COUNT || (int) $now['bytes'] + strlen( $json ) > self::MAX_BYTES ) {
			return self::drop();
		}
		$ok = $wpdb->insert( self::table(), array( 'held' => gmdate( 'Y-m-d H:i:s' ), 'size' => strlen( $json ), 'message' => $json ) );
		return 1 === $ok ? true : self::drop();
	}

	/** A message that can't be held: counted, and wp_mail answered false (it wasn't sent, and won't be). */
	private static function drop(): bool {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1", self::DROPPED ) );
		wp_cache_delete( self::DROPPED, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return false;
	}

	/** The count of dropped messages set back to none, as a new pause begins. */
	public static function reset_dropped(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::DROPPED ) );
		wp_cache_delete( self::DROPPED, 'options' );
	}

	/** @return array{held: int, dropped: int} The messages held and not yet sent, and those dropped. */
	public static function counts(): array {
		global $wpdb;
		$held    = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL
		$dropped = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::DROPPED ) );
		return array( 'held' => (int) $held, 'dropped' => (int) $dropped );
	}

	/**
	 * Sends held messages, oldest first, while the site isn't paused: at most $max of them, for at most $seconds.
	 * Returns how many were sent.
	 */
	public static function send( int $max, int $seconds ): int {
		global $wpdb;
		$t0   = time();
		$sent = 0;
		while ( $sent < $max && time() - $t0 < $seconds && ! Pause::paused( true ) ) {
			$stale = gmdate( 'Y-m-d H:i:s', time() - self::CLAIM );
			$id    = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE claimed IS NULL OR claimed < %s ORDER BY id LIMIT 1', $stale ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( null === $id ) {
				break;
			}
			$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET claimed = %s WHERE id = %d AND (claimed IS NULL OR claimed < %s)', gmdate( 'Y-m-d H:i:s' ), (int) $id, $stale ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( 1 !== (int) $claimed ) {
				if ( false === $claimed ) {
					break; // the database refused: the scheduled task tries again
				}
				continue; // another sender has it
			}
			$json = $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM ' . self::table() . ' WHERE id = %d', (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$m    = is_string( $json ) ? json_decode( $json, true ) : null;
			if ( is_array( $m ) ) {
				self::deliver( (int) $id, $m );
			}
			$wpdb->delete( self::table(), array( 'id' => (int) $id ) );
			++$sent;
		}
		return $sent;
	}

	/** The scheduled task set to send what's still held, unless it's set already or nothing is. */
	public static function schedule(): void {
		if ( self::counts()['held'] > 0 && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time(), self::CRON );
		}
	}

	/** One held message sent through wp_mail, its attachments written to a folder of their own for the moment. */
	private static function deliver( int $id, array $m ): void {
		$dir   = '';
		$files = array();
		try {
			if ( ! empty( $m['attachments'] ) ) {
				$base = PrivateDir::path( true );
				$dir  = "{$base}/mail-{$id}";
				PrivateDir::remove_tree( $dir );
				if ( ! @mkdir( $dir, 0700 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					$dir = '';
				}
				foreach ( '' === $dir ? array() : (array) $m['attachments'] as $i => $a ) {
					$name = basename( (string) base64_decode( (string) ( $a[0] ?? '' ) ) );
					$name = '' === $name || '.' === $name || '..' === $name ? 'attachment' : $name;
					@mkdir( "{$dir}/{$i}", 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					$path  = "{$dir}/{$i}/{$name}";
					$bytes = (string) base64_decode( (string) ( $a[1] ?? '' ) );
					if ( strlen( $bytes ) === @file_put_contents( $path, $bytes ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
						$files[] = $path;
					}
				}
			}
			$decode = static fn( $v ) => is_array( $v ) ? array_map( static fn( $s ) => (string) base64_decode( (string) $s ), $v ) : (string) base64_decode( (string) $v );
			wp_mail( $decode( $m['to'] ?? array() ), (string) base64_decode( (string) ( $m['subject'] ?? '' ) ), (string) base64_decode( (string) ( $m['message'] ?? '' ) ), $decode( $m['headers'] ?? array() ), $files );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- a message the site's mailer can't send is the mailer's to report (wp_mail_failed)
		} finally {
			if ( '' !== $dir ) {
				PrivateDir::remove_tree( $dir );
			}
		}
	}

	/**
	 * wp_mail's to or headers, base64-encoded as they came: a string as a string (wp_mail splits it itself), a list as a
	 * list.
	 *
	 * @return string|string[]
	 */
	private static function strings( $v ) {
		if ( is_scalar( $v ) ) {
			return base64_encode( (string) $v );
		}
		return is_array( $v ) ? array_values( array_map( static fn( $s ) => base64_encode( is_scalar( $s ) ? (string) $s : '' ), $v ) ) : array();
	}

	/** wp_mail's attachments (a string of paths, one per line, or a list, perhaps keyed by name) as name => path. */
	private static function list( $v ): array {
		if ( is_string( $v ) ) {
			$v = '' === trim( $v ) ? array() : explode( "\n", str_replace( "\r\n", "\n", $v ) );
		}
		return is_array( $v ) ? array_filter( $v, 'is_scalar' ) : array();
	}
}
