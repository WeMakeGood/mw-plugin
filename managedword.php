<?php
/**
 * Plugin Name: Managed Word
 * Plugin URI: https://managedword.com
 * Description: Links this site to Managed Word care, and answers Managed Word's signed requests: copies for its staging site and backups, releases and updates checked there first, the site's history, and recovery when it won't start.
 * Version: 1.0.0-dev
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

// On a host whose PHP or WordPress is older than this plugin needs, it stands down with a notice instead of stopping the site.
if ( PHP_VERSION_ID < 80100 || version_compare( (string) get_bloginfo( 'version' ), '6.5', '<' ) ) {
	add_action( 'admin_notices', static function (): void {
		echo '<div class="notice notice-error"><p>Managed Word needs PHP 8.1 and WordPress 6.5 or later, so it is not running on this site.</p></div>';
	} );
	return;
}

require_once __DIR__ . '/vendor/autoload.php';

ManagedWord\Plugin\Plugin::boot( __FILE__ );
