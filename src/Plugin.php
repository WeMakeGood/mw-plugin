<?php
/**
 * The plugin's parts, booted once. Each part registers the operations it answers on the one table, and its own hooks.
 */

namespace ManagedWord\Plugin;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static string $file = '';

	private static ?Ops $ops = null;

	public static function boot( string $file ): void {
		self::$file = $file;
		register_activation_hook( $file, array( Schema::class, 'install' ) );
		Schema::upgrade();
		$ops = self::ops();
		Link::register( $ops );
		Keys::register( $ops );
		Site::register( $ops );
		Pull\Pull::register( $ops );
		Release\Releases::register( $ops );
		Update\Updates::register( $ops );
		Pause\Pause::register( $ops ); // and a pause that has run out is ended now
		Restore\Restores::register( $ops ); // also answered by restore.php, which runs without WordPress
		History\History::register( $ops );
		Changes::register();
		Admin::register();
		add_action( 'rest_api_init', array( Request\Router::class, 'routes' ) );
		add_action( 'rest_api_init', array( Stream\Fallback::class, 'routes' ) );
		Release\Recovery::boot(); // a release that stopped part-way is reversed now (an update's, once plugins have loaded)
		Restore\Recovery::boot(); // a restore whose process died before its swap is ended now, nothing changed
		Update\Maintenance::sweep(); // maintenance no update running names is ended
	}

	public static function ops(): Ops {
		return self::$ops ??= new Ops();
	}

	/** The plugin's folder, without a trailing slash. */
	public static function dir(): string {
		return dirname( self::$file ?: dirname( __DIR__ ) . '/managedword.php' );
	}

	public static function version(): string {
		$data = get_file_data( self::dir() . '/managedword.php', array( 'Version' => 'Version' ) );
		return (string) $data['Version'];
	}
}
