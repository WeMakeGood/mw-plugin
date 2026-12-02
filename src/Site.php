<?php
/** site.get: what the site runs, as care and Staging need to know it, and whether it's paused (Pause\Pause). */

namespace ManagedWord\Plugin;

final class Site {

	public static function register( Ops $ops ): void {
		$ops->add( 'site.get', array( 'care', 'staging', 'hosting' ), static fn( array $args, array $request ): array => self::report() );
	}

	/** @return array<string,mixed> */
	public static function report(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active  = (array) get_option( 'active_plugins', array() );
		$plugins = array();
		foreach ( get_plugins() as $file => $p ) {
			$plugins[] = array( 'slug' => dirname( $file ) === '.' ? basename( $file, '.php' ) : dirname( $file ), 'file' => $file, 'version' => (string) $p['Version'], 'active' => in_array( $file, $active, true ) );
		}
		$themes = array();
		$stylesheet = get_stylesheet();
		$template   = get_template();
		foreach ( wp_get_themes() as $slug => $t ) {
			$themes[] = array( 'slug' => (string) $slug, 'version' => (string) $t->get( 'Version' ), 'active' => $slug === $stylesheet || $slug === $template );
		}
		$link = Link::current();
		return array(
			'site'         => Link::site(),
			'home'         => (string) home_url(),
			'home_changed' => Link::home_changed(),
			'linked'       => $link['linked'] ?? null,
			'plugin'       => Plugin::version(),
			'wordpress'    => (string) get_bloginfo( 'version' ),
			'php'          => PHP_VERSION,
			'plugins'      => $plugins,
			'themes'       => $themes,
		) + ( null === ( $blocked = Release\Releases::blocked_by() ?? self::restore_blocked() ) ? array() : array( 'blocked_by' => $blocked ) ) + Pause\Pause::report();
	}

	/** A restore stopped part-way, when one is (Restore\Restores::blocked), read only while one is named. */
	private static function restore_blocked(): ?array {
		global $wpdb;
		if ( ! is_string( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Restore\Restores::ACTIVE ) ) ) ) {
			return null;
		}
		$env = Restore\Env::wordpress();
		try {
			return Restore\Restores::blocked( $env );
		} finally {
			$env->close();
		}
	}
}
