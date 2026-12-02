<?php
/**
 * The site as a restore sees it, whatever has loaded: WordPress whole (the signed route), only its database layer
 * (restore.php under SHORTINIT), or nothing of it (restore.php's fallback, bare()). Everything a restore reads or writes
 * goes through here: the database on a connection of the plugin's own (Release\Db), options read and written as rows,
 * never through WordPress's functions or caches.
 *
 * bare(): when WordPress can't load even under SHORTINIT (a broken core file), restore.php loads nothing of it. The
 * database's settings, the table prefix, and the content and uploads folders where they're set are read from
 * wp-config.php by Pull\Config's tokeniser, never by running it, and only literal values are taken; a site whose settings
 * come from the environment, another file or an expression can't use the fallback (config_not_literal: our team restores
 * by hand). The values are defined as WordPress would define them (DB_*, ABSPATH, WP_CONTENT_DIR), since nothing of
 * WordPress runs in that request.
 *
 * The roots (wordpress, content, uploads) are the site's own: Layout::current() where WordPress has loaded whole (its
 * uploads folder as WordPress and its plugins give it); otherwise the roots the site's newest pull recorded (worked out
 * the same way), each only while it's still that folder; and only when there's none, as WordPress works them out with no
 * plugin (ABSPATH, WP_CONTENT_DIR, upload_path or UPLOADS). The restore's manifest says how the backup's roots were laid
 * out, and the restore is refused unless these are laid out the same way.
 */

namespace ManagedWord\Plugin\Restore;

use ManagedWord\Plugin\DbLeaseStore;
use ManagedWord\Plugin\Lease;
use ManagedWord\Plugin\Pull\Config;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Pull\PrivateDir;
use ManagedWord\Plugin\Refusal;
use ManagedWord\Plugin\Release\Db;
use ManagedWord\Plugin\Release\Store;

final class Env {

	/** What has loaded: WordPress whole, its database layer only, or nothing of it. */
	const WORDPRESS = 'wordpress';
	const SHORTINIT = 'shortinit';
	const BARE      = 'bare';

	/** The settings the fallback reads from wp-config.php. */
	const DATABASE = array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' );
	const FOLDERS  = array( 'WP_CONTENT_DIR', 'UPLOADS' );
	const ADDRESS  = array( 'WP_HOME', 'WP_SITEURL' );

	private ?array $roots = null;

	/**
	 * @param string               $plugin    The plugin's own folder, its real path.
	 * @param array<string, mixed> $constants WP_HOME, WP_SITEURL and UPLOADS as wp-config.php sets them (literals).
	 */
	public function __construct(
		public Db $db,
		public string $prefix,
		public string $abspath,
		public string $content,
		public string $plugin,
		public string $mode,
		private array $constants = array()
	) {}

	/** Where WordPress (or its database layer) has loaded: its own settings, on a connection of the plugin's own. */
	public static function wordpress(): self {
		global $wpdb;
		$constants = array();
		foreach ( array_merge( self::ADDRESS, array( 'UPLOADS' ) ) as $c ) {
			if ( defined( $c ) ) {
				$constants[ $c ] = constant( $c );
			}
		}
		return new self( Db::open(), (string) $wpdb->prefix, ABSPATH, rtrim( WP_CONTENT_DIR, '/' ), self::plugin_dir(), defined( 'SHORTINIT' ) && SHORTINIT ? self::SHORTINIT : self::WORDPRESS, $constants );
	}

	/**
	 * Where nothing of WordPress could load: its settings read from wp-config.php's literals ($abspath: WordPress's
	 * folder, with its trailing /). Refused (config_not_literal) when they can't all be read so.
	 */
	public static function bare( string $abspath ): self {
		defined( 'ABSPATH' ) || define( 'ABSPATH', $abspath );
		$file  = Config::file();
		$bytes = null === $file ? false : @file_get_contents( $file, false, null, 0, Config::MAX + 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_string( $bytes ) || strlen( $bytes ) > Config::MAX ) {
			throw new \RuntimeException( "wp-config.php couldn't be read." ); // said to no one: no signature can be checked
		}
		$s  = Config::settings( $bytes, array_merge( self::DATABASE, self::FOLDERS, self::ADDRESS ) );
		$db = array();
		foreach ( self::DATABASE as $name ) {
			if ( ! is_string( $s['values'][ $name ] ?? null ) ) {
				$db[] = $name;
			}
		}
		if ( null === $s['table_prefix'] ) {
			$db[] = '$table_prefix';
		}
		if ( $db ) {
			throw new \RuntimeException( 'Not literal: ' . implode( ', ', $db ) ); // said to no one: no signature can be checked without the database
		}
		$folders = array();
		foreach ( self::FOLDERS as $name ) {
			if ( isset( $s['not_literal'][ $name ] ) || ( isset( $s['values'][ $name ] ) && ! is_string( $s['values'][ $name ] ) ) || ( ! $s['followed'] && ! isset( $s['values'][ $name ] ) ) ) {
				$folders[] = $name; // set by an expression, or perhaps by something that couldn't be followed (an include)
			}
		}
		foreach ( self::DATABASE as $name ) {
			defined( $name ) || define( $name, (string) $s['values'][ $name ] );
		}
		$content = rtrim( (string) ( is_string( $s['values']['WP_CONTENT_DIR'] ?? null ) ? $s['values']['WP_CONTENT_DIR'] : $abspath . 'wp-content' ), '/' );
		defined( 'WP_CONTENT_DIR' ) || define( 'WP_CONTENT_DIR', $content );
		$constants = array();
		foreach ( array_merge( self::ADDRESS, array( 'UPLOADS' ) ) as $c ) {
			if ( is_string( $s['values'][ $c ] ?? null ) ) {
				$constants[ $c ] = $s['values'][ $c ];
			}
		}
		$env = new self( Db::open(), (string) $s['table_prefix'], $abspath, $content, self::plugin_dir(), self::BARE, $constants );
		if ( $folders ) {
			$env->problem = "WordPress couldn't start, and wp-config.php doesn't give " . implode( ', ', $folders ) . ' as literal values (they come from the environment, another file or an expression), so where the site\'s files are can\'t be known without running it: our team restores by hand.';
		}
		return $env;
	}

	/**
	 * Why nothing can be done here, once a request has been verified (config_not_literal): set by bare() when the
	 * database can be reached but a folder's setting can't be read without running wp-config.php.
	 */
	public ?string $problem = null;

	/** The plugin's own folder, its real path. */
	public static function plugin_dir(): string {
		$d = dirname( __DIR__, 2 );
		return rtrim( realpath( $d ) ?: $d, '/' );
	}

	public function close(): void {
		$this->db->close();
	}

	/** The release tables' records, on this connection. */
	public function store(): Store {
		return new Store( $this->db, $this->prefix );
	}

	public function lease(): Lease {
		return new Lease( new DbLeaseStore( $this->db, $this->options() ) );
	}

	public function options(): string {
		return $this->prefix . 'options';
	}

	/** An option's stored value, as the database holds it now (never a cache), or null. */
	public function option( string $name ): ?string {
		$v = $this->db->one( 'SELECT option_value FROM `' . $this->options() . '` WHERE option_name = ' . $this->db->str( $name ) );
		return null === $v ? null : (string) $v;
	}

	/** An option WordPress stored serialised (an array), read without running anything in it. */
	public function option_array( string $name ): ?array {
		$raw = $this->option( $name );
		if ( null === $raw ) {
			return null;
		}
		$v = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return is_array( $v ) ? $v : null;
	}

	/** Writes an option (autoloaded only when asked), and forgets WordPress's cached copy where WordPress is loaded. */
	public function set_option( string $name, string $value, bool $autoload = false ): void {
		$this->db->q( 'INSERT INTO `' . $this->options() . '` (option_name, option_value, autoload) VALUES (' . $this->db->str( $name ) . ', ' . $this->db->str( $value ) . ', ' . ( $autoload ? "'yes'" : "'off'" ) . ') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)' );
		$this->forget( $name );
	}

	/** Removes an option, only while it holds $value (when given). */
	public function delete_option( string $name, ?string $value = null ): void {
		$this->db->q( 'DELETE FROM `' . $this->options() . '` WHERE option_name = ' . $this->db->str( $name ) . ( null === $value ? '' : ' AND option_value = ' . $this->db->str( $value ) ) );
		$this->forget( $name );
	}

	private function forget( string $name ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/** The site's address, as WordPress gives it (WP_HOME, where wp-config.php sets it, before the option). */
	public function home(): string {
		return rtrim( (string) ( $this->constants['WP_HOME'] ?? $this->option( 'home' ) ?? '' ), '/' );
	}

	/** WordPress's own address (WP_SITEURL before the option). */
	public function siteurl(): string {
		return rtrim( (string) ( $this->constants['WP_SITEURL'] ?? $this->option( 'siteurl' ) ?? '' ), '/' );
	}

	/** The plugin's private folder, its real path; '' when it has none yet, unless $make (chosen as PrivateDir chooses). */
	public function private_dir( bool $make = false ): string {
		$choice = $this->option( PrivateDir::OPTION );
		if ( null === $choice || '' === $choice ) {
			if ( ! $make ) {
				return '';
			}
			$this->db->q( 'INSERT IGNORE INTO `' . $this->options() . '` (option_name, option_value, autoload) VALUES (' . $this->db->str( PrivateDir::OPTION ) . ', ' . $this->db->str( PrivateDir::choose( $this->abspath ) ) . ", 'off')" );
			$this->forget( PrivateDir::OPTION );
			$choice = (string) $this->option( PrivateDir::OPTION ); // another request may have chosen first
		}
		$dir = PrivateDir::at( $choice, $this->abspath, $this->content );
		if ( $make ) {
			PrivateDir::make( $dir );
		}
		return rtrim( realpath( $dir ) ?: $dir, '/' );
	}

	/** The plugin's address for restore.php, as WordPress's plugins_url gives it (the site's own scheme). */
	public function endpoint(): string {
		if ( function_exists( 'plugins_url' ) && function_exists( 'set_url_scheme' ) ) {
			$scheme = 'https' === strtolower( (string) parse_url( (string) get_option( 'siteurl' ), PHP_URL_SCHEME ) ) ? 'https' : 'http';
			return set_url_scheme( plugins_url( 'restore.php', $this->plugin . '/managedword.php' ), $scheme );
		}
		$abs     = rtrim( realpath( $this->abspath ) ?: $this->abspath, '/' );
		$content = rtrim( realpath( $this->content ) ?: $this->content, '/' );
		if ( str_starts_with( $this->plugin . '/', $content . '/' ) ) {
			$base = defined( 'WP_CONTENT_URL' ) ? rtrim( (string) WP_CONTENT_URL, '/' ) : $this->siteurl() . '/' . ( str_starts_with( $content . '/', $abs . '/' ) ? substr( $content, strlen( $abs ) + 1 ) : 'wp-content' );
			return $base . substr( $this->plugin, strlen( $content ) ) . '/restore.php';
		}
		return $this->siteurl() . ( str_starts_with( $this->plugin . '/', $abs . '/' ) ? substr( $this->plugin, strlen( $abs ) ) : '' ) . '/restore.php';
	}

	/**
	 * The site's roots (Layout::roots' form): see the top. Worked out once.
	 *
	 * @return array<string, ?string>
	 */
	public function roots(): array {
		if ( null !== $this->roots ) {
			return $this->roots;
		}
		if ( self::WORDPRESS === $this->mode ) {
			return $this->roots = Layout::current();
		}
		$pulled = $this->db->one( 'SELECT root FROM `' . $this->prefix . "mw_pulls` WHERE root IS NOT NULL AND root <> '' ORDER BY created DESC LIMIT 1" );
		$pulled = is_string( $pulled ) ? json_decode( $pulled, true ) : null;
		if ( is_array( $pulled ) ) {
			$ok = true;
			foreach ( Layout::ROLES as $role ) {
				$p  = $pulled[ $role ] ?? null;
				$ok = $ok && ( null === $p || ( is_string( $p ) && realpath( $p ) === $p && is_dir( $p ) ) );
			}
			if ( $ok && is_string( $pulled['wordpress'] ?? null ) && realpath( $this->abspath ) === $pulled['wordpress'] ) {
				return $this->roots = array( 'wordpress' => $pulled['wordpress'], 'content' => $pulled['content'] ?? null, 'uploads' => $pulled['uploads'] ?? null );
			}
		}
		return $this->roots = Layout::roots( $this->abspath, $this->content, $this->uploads() );
	}

	/** The uploads folder as wp_upload_dir works it out with no plugin: upload_path, or UPLOADS, or the content folder's. */
	public function uploads(): string {
		$path = trim( (string) $this->option( 'upload_path' ) );
		if ( '' === $path || 'wp-content/uploads' === $path ) {
			$dir = $this->content . '/uploads';
		} elseif ( str_starts_with( $path, '/' ) ) {
			$dir = $path;
		} else {
			$dir = rtrim( $this->abspath, '/' ) . '/' . ltrim( $path, '/' );
		}
		if ( is_string( $this->constants['UPLOADS'] ?? null ) ) {
			$dir = $this->abspath . $this->constants['UPLOADS'];
		}
		return $dir;
	}
}
