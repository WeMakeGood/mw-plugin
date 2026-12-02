<?php
/** The plugin's page in the site's admin: whether it's linked, and the one-time code that links it. */

namespace ManagedWord\Plugin;

final class Admin {

	public static function register(): void {
		add_action( 'admin_menu', static function (): void {
			add_options_page( 'Managed Word', 'Managed Word', 'manage_options', 'managedword', array( self::class, 'page' ) );
		} );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$code = null;
		if ( isset( $_POST['mw_new_code'] ) && check_admin_referer( 'mw_new_code' ) ) {
			$code = Link::new_code( time() );
		}
		$link = Link::current();
		echo '<div class="wrap"><h1>Managed Word</h1>';
		try {
			$blocked = Release\Releases::blocked_by();
		} catch ( \Throwable $e ) {
			$blocked = array( 'release' => '', 'why' => "The plugin's release records couldn't be read." ); // the page is still shown
		}
		if ( null !== $blocked ) {
			echo '<div class="notice notice-error inline"><p><strong>A release to this site stopped part-way, and couldn\'t be reversed yet.</strong> ' . esc_html( $blocked['why'] ) . ' Managed Word has been told; no other release is applied until it is.</p></div>';
		}
		$problem = get_option( Schema::PROBLEM );
		if ( is_string( $problem ) && '' !== $problem ) {
			echo '<div class="notice notice-error inline"><p><strong>The plugin\'s tables couldn\'t be brought up to date.</strong> ' . esc_html( $problem ) . ' It will try again on the next page load; until then Managed Word can\'t make copies of this site.</p></div>';
		}
		if ( null !== $link && ! Link::home_changed() ) {
			echo '<p>This site is linked to Managed Word ' . esc_html( 'care' === $link['for'] ? 'care' : 'hosting' ) . ' since ' . esc_html( $link['linked'] ) . '.</p>';
		} elseif ( null !== $link ) {
			echo '<p><strong>This site\'s address has changed since it was linked.</strong> Make a new code and enter it in your Managed Word account to confirm it\'s the same site.</p>';
		} else {
			echo '<p>To link this site, make a code here and enter it in your Managed Word account within an hour.</p>';
		}
		if ( null !== $code ) {
			echo '<p style="font-size:2em;font-family:monospace;letter-spacing:.1em">' . esc_html( $code ) . '</p><p>This code works once, for an hour.</p>';
		}
		echo '<p>Every change on this site in the last 90 days, and who made it: <a href="' . esc_url( History\Screen::url() ) . '">Tools → Site history</a>.</p>';
		echo '<form method="post">';
		wp_nonce_field( 'mw_new_code' );
		echo '<p><button class="button button-primary" name="mw_new_code" value="1">Make a code</button></p></form></div>';
	}
}
