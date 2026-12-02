<?php
/**
 * The site's history in its own admin, for administrators: Tools → Site history. Newest first, a page at a time,
 * filtered by dates, who (the kind of actor, and a login), the kind of thing and the code that made the change. Who is
 * shown by the site user's login and name, never their email. Export downloads the history as filtered, as CSV (a
 * nonce'd admin-post request), so the owner can keep it when care ends.
 */

namespace ManagedWord\Plugin\History;

final class Screen {

	const SLUG   = 'managedword-history';
	const EXPORT = 'mw_history_export';
	const PAGE   = 50;

	/** Export: rows read at a time. */
	const EXPORT_PAGE = 500;

	const WHO = array(
		'person'  => 'Someone signed in, or a person at Managed Word',
		'agent'       => "Managed Word's agent",
		'managedword' => 'Managed Word, automatically',
		'cron'    => 'Scheduled task',
		'queue'   => 'Background job',
		'cli'     => 'WP-CLI',
		'rest'    => 'API, no one signed in',
		'visitor' => 'Visitor',
	);

	const KINDS = array( 'post', 'user', 'term', 'comment', 'link', 'option', 'table', 'plugin', 'theme', 'mu-plugin', 'code', 'file', 'wordpress', 'history', 'site' );

	const CSV = array( 'id', 'first_at', 'at', 'count', 'entity', 'parts', 'parts_more', 'action', 'actor_type', 'actor', 'login', 'source', 'release' );

	public static function register(): void {
		add_action( 'admin_menu', static function (): void {
			add_management_page( 'Site history', 'Site history', 'manage_options', self::SLUG, array( self::class, 'page' ) );
		} );
		add_action( 'admin_post_' . self::EXPORT, array( self::class, 'export_request' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::SLUG ) + $args, admin_url( 'tools.php' ) );
	}

	/**
	 * The filters a request asks for (its query string), as History::rows() takes them; dates are the site's own days.
	 *
	 * @return array<string, string>
	 */
	public static function filters( array $q ): array {
		$out = array();
		$tz  = wp_timezone();
		foreach ( array( 'from' => 'since', 'to' => 'until' ) as $field => $key ) {
			$v = isset( $q[ $field ] ) ? sanitize_text_field( wp_unslash( (string) $q[ $field ] ) ) : '';
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) {
				$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $v, $tz );
				if ( false !== $d ) {
					$out[ $key ] = ( 'until' === $key ? $d->modify( '+1 day' ) : $d )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
				}
			}
		}
		$who = isset( $q['who'] ) ? sanitize_key( wp_unslash( (string) $q['who'] ) ) : '';
		if ( isset( self::WHO[ $who ] ) ) {
			$out['actor_type'] = $who;
		}
		$kind = isset( $q['kind'] ) ? sanitize_key( wp_unslash( (string) $q['kind'] ) ) : '';
		if ( in_array( $kind, self::KINDS, true ) ) {
			$out['kind'] = $kind;
		}
		foreach ( array( 'login' => 'login', 'plugin' => 'source' ) as $field => $key ) {
			$v = isset( $q[ $field ] ) ? trim( sanitize_text_field( wp_unslash( (string) $q[ $field ] ) ) ) : '';
			if ( '' !== $v ) {
				$out[ $key ] = 'source' === $key && 'wordpress' !== $v && ! str_contains( $v, ':' ) ? "plugin:{$v}" : mb_substr( $v, 0, 191 );
			}
		}
		return $out;
	}

	/** The screen. */
	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Sorry, you are not allowed to see this site\'s history.', '', array( 'response' => 403 ) );
		}
		$q       = $_GET; // phpcs:ignore WordPress.Security.NonceVerification -- a read, filtered
		$filters = self::filters( $q );
		$after   = isset( $q['after'] ) && ctype_digit( (string) $q['after'] ) ? (int) $q['after'] : 0;
		echo '<div class="wrap"><h1>Site history</h1>';
		echo '<p>Every change on this site in the last 90 days, and who made it. Changes Managed Word made carry the person behind them; changes made here carry the site\'s own user.</p>';
		$problem = get_option( Journal::PROBLEM );
		if ( is_array( $problem ) ) {
			echo '<div class="notice notice-warning inline"><p><strong>Some changes may be missing from the history.</strong> ' . esc_html( (string) ( $problem['why'] ?? '' ) ) . ' (' . esc_html( (string) ( $problem['at'] ?? '' ) ) . ')</p></div>';
		}
		self::form( $q );
		try {
			[ $rows, $next ] = History::rows( $filters, true, $after, self::PAGE );
		} catch ( \Throwable $e ) {
			echo '<div class="notice notice-error inline"><p>The history couldn\'t be read just now.</p></div></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Changed</th><th>Action</th><th>Code</th><th>Release</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">Nothing in the history matches.</td></tr>';
		}
		foreach ( $rows as $r ) {
			$e = History::entry( $r );
			echo '<tr><td>' . esc_html( self::when( $e ) ) . '</td><td>' . esc_html( self::who( $e ) ) . '</td><td>' . esc_html( self::what( $e['entity'] ) ) . '</td><td>'
				. esc_html( implode( ', ', $e['parts'] ) . ( isset( $e['parts_more'] ) ? " and {$e['parts_more']} more" : '' ) ) . '</td><td>' . esc_html( $e['action'] . ( $e['count'] > 1 ? " ({$e['count']} writes)" : '' ) ) . '</td><td>'
				. esc_html( $e['source'] ) . '</td><td>' . esc_html( $e['release'] ?? '' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$keep = array_intersect_key( $q, array_flip( array( 'from', 'to', 'who', 'kind', 'login', 'plugin' ) ) );
		$keep = array_map( static fn( $v ) => sanitize_text_field( wp_unslash( (string) $v ) ), $keep );
		echo '<p>';
		if ( $after > 0 ) {
			echo '<a class="button" href="' . esc_url( self::url( $keep ) ) . '">Newest</a> ';
		}
		if ( null !== $next ) {
			echo '<a class="button" href="' . esc_url( self::url( $keep + array( 'after' => $next ) ) ) . '">Older</a>';
		}
		echo '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::EXPORT ) . '">';
		foreach ( $keep as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		wp_nonce_field( self::EXPORT, '_wpnonce', false );
		echo '<p><button class="button">Export as CSV</button> the history as filtered here.</p></form></div>';
	}

	private static function form( array $q ): void {
		$v = static fn( string $k ): string => isset( $q[ $k ] ) ? sanitize_text_field( wp_unslash( (string) $q[ $k ] ) ) : '';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><p>';
		echo '<label>From <input type="date" name="from" value="' . esc_attr( $v( 'from' ) ) . '"></label> ';
		echo '<label>To <input type="date" name="to" value="' . esc_attr( $v( 'to' ) ) . '"></label> ';
		echo '<label>Who <select name="who"><option value="">Anyone</option>';
		foreach ( self::WHO as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $v( 'who' ), $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label> ';
		echo '<label>Login <input type="text" name="login" size="12" value="' . esc_attr( $v( 'login' ) ) . '"></label> ';
		echo '<label>What <select name="kind"><option value="">Anything</option>';
		foreach ( self::KINDS as $k ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $v( 'kind' ), $k, false ) . '>' . esc_html( $k ) . '</option>';
		}
		echo '</select></label> ';
		echo '<label>Plugin <input type="text" name="plugin" size="14" placeholder="slug, or wordpress" value="' . esc_attr( $v( 'plugin' ) ) . '"></label> ';
		echo '<button class="button">Filter</button></p></form>';
	}

	private static function when( array $e ): string {
		$at  = strtotime( substr( $e['at'], 0, 19 ) . 'Z' );
		$out = wp_date( 'Y-m-d H:i:s', $at );
		if ( $e['first_at'] !== $e['at'] ) {
			$out = wp_date( 'Y-m-d H:i:s', strtotime( substr( $e['first_at'], 0, 19 ) . 'Z' ) ) . ' to ' . wp_date( 'H:i:s', $at );
		}
		return (string) $out;
	}

	/** Who, in words: the site user's name and login (never their email), or the kind of actor. */
	public static function who( array $e ): string {
		$actor = (string) ( $e['actor'] ?? '' );
		if ( str_starts_with( $actor, 'person_' ) ) {
			return "Managed Word ({$actor})";
		}
		if ( str_starts_with( $actor, 'run_' ) ) {
			return "Managed Word's agent ({$actor})";
		}
		$label = 'person' === $e['actor_type'] ? '' : ( self::WHO[ $e['actor_type'] ] ?? $e['actor_type'] );
		if ( str_starts_with( $actor, 'user:' ) ) {
			$user  = get_userdata( (int) substr( $actor, 5 ) );
			$name  = $user && ! str_contains( (string) $user->display_name, '@' ) && $user->display_name !== ( $e['login'] ?? '' ) ? $user->display_name . ' ' : '';
			$login = (string) ( $e['login'] ?? ( $user ? $user->user_login : '' ) );
			return trim( $name . '(' . ( '' === $login ? $actor : $login ) . ')' . ( '' === $label ? '' : ", {$label}" ) );
		}
		return '' === $label ? 'Someone' : $label;
	}

	/** The thing, in words: a post by its title as it is now, when it's still there. */
	private static function what( string $entity ): string {
		if ( preg_match( '/^post:(\d+)$/', $entity, $m ) ) {
			$post = get_post( (int) $m[1] );
			if ( $post ) {
				return $entity . ' (' . $post->post_type . ': ' . wp_strip_all_tags( get_the_title( $post ) ) . ')';
			}
		}
		return $entity;
	}

	/** Export: the history as filtered, as CSV, for an administrator whose request carries the screen's nonce. */
	public static function export_request(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Sorry, you are not allowed to export this site\'s history.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::EXPORT );
		$filters = self::filters( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- checked just above
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="site-history-' . gmdate( 'Y-m-d' ) . '.csv"' );
		}
		$out = fopen( 'php://output', 'w' );
		self::csv( $filters, $out );
		fclose( $out );
		if ( apply_filters( 'mw_history_export_exits', true ) ) {
			exit;
		}
	}

	/**
	 * Writes the history as filtered to a stream as CSV, newest first, a page at a time (never all of it in memory).
	 *
	 * @param resource $out
	 */
	public static function csv( array $filters, $out ): int {
		fputcsv( $out, self::CSV, ',', '"', '' );
		$after = 0;
		$n     = 0;
		do {
			[ $rows, $next ] = History::rows( $filters, true, $after, self::EXPORT_PAGE );
			foreach ( $rows as $r ) {
				$e = History::entry( $r );
				$line = array();
				foreach ( self::CSV as $c ) {
					$v      = 'parts' === $c ? implode( ' ', $e['parts'] ) : (string) ( $e[ $c ] ?? '' );
					$line[] = self::cell( $v );
				}
				fputcsv( $out, $line, ',', '"', '' );
				++$n;
			}
			$after = (int) $next;
		} while ( null !== $next );
		return $n;
	}

	/** A cell a spreadsheet won't take as a formula. */
	public static function cell( string $v ): string {
		return '' !== $v && str_contains( "=+-@\t\r", $v[0] ) ? "'{$v}" : $v;
	}
}
