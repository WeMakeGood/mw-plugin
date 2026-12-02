<?php
/**
 * What the history hears from WordPress: every change made through it, recorded by Journal with who and which code.
 *   posts of every type, their meta and their terms (post:<ID>); terms and their meta (term:<ID>); users and their
 *   meta (user:<ID>); comments and their meta (comment:<ID>); links (link:<ID>); options (option:<name>);
 *   plugins' own tables, as wholes (Queries, through $wpdb's query filter);
 *   code: a plugin or theme installed, updated, deleted, activated or deactivated, the theme switched, WordPress itself
 *   updated (wordpress), and a file saved in WordPress's file editor (the plugin or theme, with the file as its part).
 * A write to one of WordPress's own tables made around its functions (a plugin's own SQL through $wpdb, WP-CLI's
 * search-replace) is recorded as the table (table:postmeta), with its actor and the code that made it (direct()).
 * Left out, as WordPress's own scratch data and bookkeeping only: transients and site transients, the cron and
 * rewrite_rules options, users' sessions (session_tokens), revisions and auto-drafts (with their meta and terms), the
 * post meta in BOOKKEEPING, and the plugin's own tables and options. A post's status changed outside wp_insert_post
 * (wp_publish_post) is caught by transition_post_status. Counts WordPress derives and writes straight to its tables
 * (a post's comment_count, a term's count) aren't recorded: they follow from changes that are. Nothing else is filtered: the plugin holds
 * no rules about what any plugin's data means.
 */

namespace ManagedWord\Plugin\History;

use ManagedWord\Plugin\Release\Rows;

final class Hooks {

	/**
	 * WordPress's own bookkeeping on a post, derived from what is recorded already (who edits it now and last, its old
	 * slug and date for redirects, the status it had before the trash, pings waiting to be sent): never recorded.
	 */
	const BOOKKEEPING = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_trash_meta_comments_status', '_wp_desired_post_slug', '_encloseme', '_pingme' );

	/** @var array<int, true> posts whose update is recorded in this request (post_updated, or its status alone) */
	private static array $updated = array();

	/** @var array<int, true> posts wp_insert_post is updating now (pre_post_update): post_updated records them */
	private static array $updating = array();

	/** @var ?array{0: string, 1: string, 2: string, 3: ?string} a file being saved in the file editor: entity, part, path, its hash before */
	private static ?array $editing = null;

	/** @var array<string, array<string, string>> by prefix: full names of the tables hooks record => short names */
	private static array $hooked = array();

	/** The first letters of statements that open or end a transaction: START, SET, BEGIN, COMMIT, ROLLBACK. */
	const TRX_FIRST = array( 'S' => true, 's' => true, 'B' => true, 'b' => true, 'C' => true, 'c' => true, 'R' => true, 'r' => true );

	const TRX_RE = '/^\s*(START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK|SET\s+(?:SESSION\s+|@@(?:SESSION\.)?)?autocommit\s*=\s*(\w+))\b/i';

	public static function register(): void {
		Journal::register();
		// Posts.
		add_action( 'wp_insert_post', array( self::class, 'post_saved' ), PHP_INT_MAX, 3 );
		add_action( 'post_updated', array( self::class, 'post_updated' ), PHP_INT_MAX, 3 );
		add_action( 'attachment_updated', array( self::class, 'post_updated' ), PHP_INT_MAX, 3 );
		add_action( 'add_attachment', static fn( $id ) => Journal::record( 'post:' . (int) $id, 'insert' ), PHP_INT_MAX, 1 );
		add_action( 'deleted_post', static function ( $id, $post = null ): void {
			if ( ! self::bookkeeping( $post ) ) {
				Journal::record( 'post:' . (int) $id, 'delete' );
			}
		}, PHP_INT_MAX, 2 );
		add_action( 'pre_post_update', static function ( $id ): void {
			self::$updating[ (int) $id ] = true;
		}, PHP_INT_MAX, 1 );
		add_action( 'transition_post_status', array( self::class, 'post_status' ), PHP_INT_MAX, 3 );
		// Meta of every kind of object.
		foreach ( array( 'post', 'term', 'user', 'comment' ) as $type ) {
			add_action( "added_{$type}_meta", static fn( $mid, $id, $key ) => self::meta( $type, $id, $key ), PHP_INT_MAX, 3 );
			add_action( "updated_{$type}_meta", static fn( $mid, $id, $key ) => self::meta( $type, $id, $key ), PHP_INT_MAX, 3 );
			add_action( "deleted_{$type}_meta", static fn( $mids, $id, $key ) => self::meta( $type, $id, $key, true ), PHP_INT_MAX, 3 );
		}
		// Options.
		add_action( 'added_option', static fn( $name ) => self::option( $name, 'insert' ), PHP_INT_MAX, 1 );
		add_action( 'updated_option', static fn( $name ) => self::option( $name, 'update' ), PHP_INT_MAX, 1 );
		add_action( 'deleted_option', static fn( $name ) => self::option( $name, 'delete' ), PHP_INT_MAX, 1 );
		// Terms and what they're set on.
		add_action( 'created_term', static fn( $id ) => Journal::record( 'term:' . (int) $id, 'insert' ), PHP_INT_MAX, 1 );
		add_action( 'edited_term', static fn( $id ) => Journal::record( 'term:' . (int) $id, 'update' ), PHP_INT_MAX, 1 );
		add_action( 'delete_term', static fn( $id ) => Journal::record( 'term:' . (int) $id, 'delete' ), PHP_INT_MAX, 1 );
		add_action( 'set_object_terms', array( self::class, 'terms_set' ), PHP_INT_MAX, 6 );
		add_action( 'deleted_term_relationships', static fn( $id, $tts, $tax ) => self::terms( (int) $id, (string) $tax ), PHP_INT_MAX, 3 );
		// Users.
		add_action( 'user_register', static fn( $id ) => Journal::record( 'user:' . (int) $id, 'insert' ), PHP_INT_MAX, 1 );
		add_action( 'profile_update', array( self::class, 'user_updated' ), PHP_INT_MAX, 2 );
		add_action( 'deleted_user', static fn( $id ) => Journal::record( 'user:' . (int) $id, 'delete' ), PHP_INT_MAX, 1 );
		add_action( 'wp_set_password', static fn( $password, $id ) => Journal::record( 'user:' . (int) $id, 'update', array( 'user_pass' ) ), PHP_INT_MAX, 2 );
		add_action( 'retrieve_password_key', static function ( $login ): void {
			$u = get_user_by( 'login', (string) $login );
			if ( $u ) {
				Journal::record( 'user:' . (int) $u->ID, 'update', array( 'user_activation_key' ) );
			}
		}, PHP_INT_MAX, 1 );
		// Comments.
		add_action( 'wp_insert_comment', static fn( $id ) => Journal::record( 'comment:' . (int) $id, 'insert' ), PHP_INT_MAX, 1 );
		add_action( 'edit_comment', static fn( $id ) => Journal::record( 'comment:' . (int) $id, 'update' ), PHP_INT_MAX, 1 );
		add_action( 'deleted_comment', static fn( $id ) => Journal::record( 'comment:' . (int) $id, 'delete' ), PHP_INT_MAX, 1 );
		add_action( 'wp_set_comment_status', static function ( $id, $status ): void {
			if ( 'delete' !== $status ) {
				Journal::record( 'comment:' . (int) $id, 'update', array( 'comment_approved' ) );
			}
		}, PHP_INT_MAX, 2 );
		// Links.
		add_action( 'add_link', static fn( $id ) => Journal::record( 'link:' . (int) $id, 'insert' ), PHP_INT_MAX, 1 );
		add_action( 'edit_link', static fn( $id ) => Journal::record( 'link:' . (int) $id, 'update' ), PHP_INT_MAX, 1 );
		add_action( 'deleted_link', static fn( $id ) => Journal::record( 'link:' . (int) $id, 'delete' ), PHP_INT_MAX, 1 );
		// Code.
		add_action( 'activated_plugin', static fn( $file ) => Journal::record( 'plugin:' . Entity::plugin( (string) $file ), 'activate' ), PHP_INT_MAX, 1 );
		add_action( 'deactivated_plugin', static fn( $file ) => Journal::record( 'plugin:' . Entity::plugin( (string) $file ), 'deactivate' ), PHP_INT_MAX, 1 );
		add_action( 'deleted_plugin', static function ( $file, $deleted ): void {
			if ( $deleted ) {
				Journal::record( 'plugin:' . Entity::plugin( (string) $file ), 'delete' );
			}
		}, PHP_INT_MAX, 2 );
		add_action( 'deleted_theme', static function ( $stylesheet, $deleted ): void {
			if ( $deleted ) {
				Journal::record( 'theme:' . (string) $stylesheet, 'delete' );
			}
		}, PHP_INT_MAX, 2 );
		add_action( 'switch_theme', array( self::class, 'theme_switched' ), PHP_INT_MAX, 3 );
		add_action( 'upgrader_process_complete', array( self::class, 'upgraded' ), PHP_INT_MAX, 2 );
		add_action( 'wp_ajax_edit-theme-plugin-file', array( self::class, 'editing' ), 0 ); // checks the capability itself
		// Plugins' own tables.
		add_filter( 'query', array( self::class, 'query' ), PHP_INT_MAX );
	}

	/* ------------------------------------------------------------------------------------------ content */

	/** Whether a post is WordPress's own bookkeeping: a revision, or an auto-draft (the editor opened, nothing saved). */
	public static function bookkeeping( $post ): bool {
		if ( is_numeric( $post ) ) {
			$post = get_post( (int) $post );
		}
		return is_object( $post ) && ( 'revision' === ( $post->post_type ?? '' ) || 'auto-draft' === ( $post->post_status ?? '' ) );
	}

	/** A post made (wp_insert_post), or updated where neither post_updated nor its status recorded it. */
	public static function post_saved( $id, $post, $update ): void {
		$id = (int) $id;
		if ( ! self::bookkeeping( $post ) ) {
			if ( ! $update ) {
				Journal::record( "post:{$id}", 'insert' );
			} elseif ( ! isset( self::$updated[ $id ] ) ) {
				Journal::record( "post:{$id}", 'update' );
			}
		}
		unset( self::$updated[ $id ], self::$updating[ $id ] );
	}

	/** A post updated: the columns that changed. An auto-draft saved for the first time is the post made. */
	public static function post_updated( $id, $after, $before ): void {
		$id = (int) $id;
		unset( self::$updating[ $id ] );
		if ( ! is_object( $after ) || ! is_object( $before ) || self::bookkeeping( $after ) ) {
			return;
		}
		self::$updated[ $id ] = true;
		if ( 'auto-draft' === ( $before->post_status ?? '' ) ) {
			Journal::record( "post:{$id}", 'insert' );
			return;
		}
		$parts = Entity::changed( array_diff_key( get_object_vars( $before ), array( 'filter' => 1 ) ), array_diff_key( get_object_vars( $after ), array( 'filter' => 1 ) ) );
		if ( $parts ) {
			Journal::record( "post:{$id}", 'update', $parts );
		}
	}

	/**
	 * A post's status changed: recorded here when nothing else records it (wp_publish_post, as WordPress's cron
	 * publishes a scheduled post; a plugin's own call). In wp_insert_post, post_updated records it with the rest; a new
	 * post's first status is its making.
	 */
	public static function post_status( $new, $old, $post ): void {
		$id = is_object( $post ) ? (int) $post->ID : 0;
		if ( $new === $old || 'new' === $old || $id <= 0 || isset( self::$updating[ $id ] ) || self::bookkeeping( $post ) || 'auto-draft' === $old ) {
			return;
		}
		self::$updated[ $id ] = true;
		Journal::record( "post:{$id}", 'update', array( 'post_status' ) );
	}

	/** A meta value of an object added, changed or deleted: an update of the object, its part the key. */
	public static function meta( string $type, $id, $key, bool $deleted = false ): void {
		$key = (string) $key;
		if ( 'user' === $type && 'session_tokens' === $key ) {
			return; // WordPress's own sessions: scratch
		}
		if ( 'post' === $type && in_array( $key, self::BOOKKEEPING, true ) ) {
			return;
		}
		$id = (int) $id;
		if ( 'post' === $type && $id > 0 && self::bookkeeping( $id ) ) {
			return; // a revision's meta, an auto-draft's
		}
		if ( $id <= 0 ) {
			// delete_metadata() across every object: the meta table, as a whole
			Journal::record( 'table:' . $type . 'meta', $deleted ? 'delete' : 'update', array( "meta:{$key}" ) );
			return;
		}
		Journal::record( "{$type}:{$id}", 'update', array( "meta:{$key}" ) );
	}

	/** Whether an option is recorded: not a transient, the cron or rewrite rules, or one of the plugin's own. */
	public static function recorded_option( string $name ): bool {
		$n = strtolower( $name );
		return ! ( str_starts_with( $n, '_transient_' ) || str_starts_with( $n, '_site_transient_' ) || 'cron' === $n || 'rewrite_rules' === $n || Rows::own_name( $name ) );
	}

	public static function option( $name, string $action ): void {
		$name = (string) $name;
		if ( self::recorded_option( $name ) ) {
			Journal::record( "option:{$name}", $action );
		}
	}

	/** An object's terms set: recorded when they changed. */
	public static function terms_set( $id, $terms, $tt_ids, $taxonomy, $append, $old ): void {
		$new = array_map( 'intval', (array) $tt_ids );
		$old = array_map( 'intval', (array) $old );
		if ( array_diff( $new, $old ) || ( ! $append && array_diff( $old, $new ) ) ) {
			self::terms( (int) $id, (string) $taxonomy );
		}
	}

	/** An object's terms of a taxonomy changed: a link's link categories, otherwise a post's. */
	public static function terms( int $id, string $taxonomy ): void {
		if ( 'link_category' !== $taxonomy && self::bookkeeping( $id ) ) {
			return;
		}
		Journal::record( ( 'link_category' === $taxonomy ? 'link' : 'post' ) . ":{$id}", 'update', array( "terms:{$taxonomy}" ) );
	}

	/** A user updated: the columns of their row that changed (never their values). */
	public static function user_updated( $id, $old ): void {
		$id  = (int) $id;
		$now = get_userdata( $id ); // WordPress has cleaned its cache of them by now
		$parts = is_object( $old ) && isset( $old->data ) && is_object( $now ) && isset( $now->data ) ? Entity::changed( (array) $old->data, (array) $now->data ) : array();
		Journal::record( "user:{$id}", 'update', $parts );
	}

	/* ------------------------------------------------------------------------------------------ code */

	public static function theme_switched( $name, $new, $old ): void {
		if ( $old instanceof \WP_Theme ) {
			Journal::record( 'theme:' . $old->get_stylesheet(), 'deactivate' );
		}
		if ( $new instanceof \WP_Theme ) {
			Journal::record( 'theme:' . $new->get_stylesheet(), 'activate' );
		}
	}

	/**
	 * WordPress's upgraders finished: what they installed or updated. Not an update of Managed Word's own (its
	 * migration fires this as WordPress's upgraders do; the update records itself).
	 */
	public static function upgraded( $upgrader, $extra ): void {
		if ( defined( 'MW_MAINTENANCE' ) && 'pass' === MW_MAINTENANCE ) {
			return;
		}
		$extra  = (array) $extra;
		$type   = (string) ( $extra['type'] ?? '' );
		$action = 'install' === ( $extra['action'] ?? '' ) ? 'insert' : 'update';
		if ( 'core' === $type ) {
			Journal::record( 'wordpress', 'update' );
			return;
		}
		if ( 'plugin' !== $type && 'theme' !== $type ) {
			return; // translations: language files, not code
		}
		$names = array();
		if ( 'insert' === $action ) {
			$dest = is_object( $upgrader ) && isset( $upgrader->result ) && is_array( $upgrader->result ) ? (string) ( $upgrader->result['destination_name'] ?? '' ) : '';
			if ( '' !== $dest ) {
				$names[] = $dest;
			}
		} elseif ( 'plugin' === $type ) {
			foreach ( (array) ( $extra['plugins'] ?? ( isset( $extra['plugin'] ) ? array( $extra['plugin'] ) : array() ) ) as $file ) {
				$names[] = Entity::plugin( (string) $file );
			}
		} else {
			$names = array_map( 'strval', (array) ( $extra['themes'] ?? ( isset( $extra['theme'] ) ? array( $extra['theme'] ) : array() ) ) );
		}
		foreach ( array_unique( $names ) as $n ) {
			Journal::record( "{$type}:{$n}", $action );
		}
	}

	/**
	 * A file about to be saved in WordPress's file editor: its hash now, checked again when the request ends, so only a
	 * save that changed it is recorded. Only for someone WordPress lets edit plugins or themes (as it checks before it
	 * saves), and only for a file inside the plugin's or theme's own folder.
	 */
	public static function editing(): void {
		$file = wp_unslash( (string) ( $_POST['file'] ?? '' ) ); // phpcs:ignore WordPress.Security -- read only to find which file; WordPress checks the request
		if ( '' === $file || 0 !== validate_file( $file ) ) {
			return;
		}
		if ( ! empty( $_POST['plugin'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			if ( ! current_user_can( 'edit_plugins' ) ) {
				return; // WordPress refuses the save; nothing of the request is read
			}
			$slug   = Entity::plugin( wp_unslash( (string) $_POST['plugin'] ) ); // phpcs:ignore WordPress.Security
			$path   = WP_PLUGIN_DIR . '/' . $file;
			$entity = "plugin:{$slug}";
			$part   = str_starts_with( $file, "{$slug}/" ) ? substr( $file, strlen( $slug ) + 1 ) : $file;
		} elseif ( ! empty( $_POST['theme'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			if ( ! current_user_can( 'edit_themes' ) ) {
				return;
			}
			$theme = wp_get_theme( wp_unslash( (string) $_POST['theme'] ) ); // phpcs:ignore WordPress.Security
			if ( ! $theme->exists() ) {
				return;
			}
			$path   = $theme->get_stylesheet_directory() . '/' . $file;
			$entity = 'theme:' . $theme->get_stylesheet();
			$part   = $file;
		} else {
			return;
		}
		self::$editing = array( $entity, 'file:' . $part, $path, is_file( $path ) ? (string) hash_file( 'sha256', $path ) : null );
		add_action( 'shutdown', array( self::class, 'edited' ), 0 );
	}

	/** The file editor's request ended: recorded if the file changed. */
	public static function edited(): void {
		if ( null === self::$editing ) {
			return;
		}
		[ $entity, $part, $path, $was ] = self::$editing;
		self::$editing = null;
		clearstatcache( true, $path );
		$now = is_file( $path ) ? (string) hash_file( 'sha256', $path ) : null;
		if ( $now !== $was ) {
			Journal::record( $entity, 'update', array( $part ) );
		}
	}

	/* ------------------------------------------------------------------------------------------ tables */

	/** $wpdb's query filter: a write to a plugin's own table recorded as the table's. Returns the query untouched. */
	public static function query( $sql ) {
		if ( ! is_string( $sql ) || Journal::writing() ) {
			return $sql;
		}
		if ( ! Journal::profiling() ) {
			return self::look( $sql );
		}
		$t0 = hrtime( true );
		try {
			return self::look( $sql );
		} finally {
			Journal::profiled( hrtime( true ) - $t0 );
		}
	}

	private static function look( string $sql ): string {
		$c = ltrim( substr( $sql, 0, 24 ) )[0] ?? '';
		if ( isset( self::TRX_FIRST[ $c ] ) && preg_match( self::TRX_RE, $sql, $m ) ) {
			// WordPress's connection opening or ending a transaction: the history never writes on it while one is open.
			$v = strtoupper( $m[1] );
			Journal::site_transaction( str_starts_with( $v, 'START' ) || 'BEGIN' === $v || in_array( strtoupper( (string) ( $m[2] ?? '' ) ), array( '0', 'OFF' ), true ) );
			return $sql;
		}
		$w = Queries::parse( $sql );
		if ( null === $w ) {
			return $sql;
		}
		global $wpdb;
		$hooked = self::hooked();
		if ( isset( $hooked[ $w[1] ] ) ) {
			// WordPress's own table: its functions' writes are heard by the hooks; one made around them is recorded as
			// what it plainly names (an option, an object's meta key), or the table as a whole.
			$source = self::direct();
			if ( null !== $source ) {
				$named = Queries::named( $sql, $hooked[ $w[1] ] );
				if ( null !== $named ) {
					Journal::record( $named[0], str_starts_with( $named[0], 'table:' ) || null === $named[1] ? $w[0] : 'update', null === $named[1] ? array() : array( $named[1] ), $source );
				}
			}
			return $sql;
		}
		$short = Queries::table( $w[1], (string) $wpdb->prefix, $hooked );
		if ( null !== $short ) {
			Journal::record( "table:{$short}", $w[0] );
		}
		return $sql;
	}

	/**
	 * Who called $wpdb for a write to one of WordPress's own tables, when it wasn't WordPress's own code (its functions
	 * write through $wpdb themselves) nor this plugin's: the code that wrote around WordPress's functions, as a source
	 * (plugin:<slug>, theme:<slug>, mu-plugin:<name>, wp-cli, or unknown). Null for WordPress's own. The caller is found
	 * from a short backtrace: the file the outermost of $wpdb's own frames was called from.
	 */
	public static function direct(): ?string {
		$dropin = defined( 'WP_CONTENT_DIR' ) ? str_replace( '\\', '/', WP_CONTENT_DIR . '/db.php' ) : '';
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		$file   = null;
		$seen   = false;
		foreach ( $frames as $k => $f ) {
			// The database layer: wpdb's methods (a drop-in's class among them), and any function of the db.php drop-in
			// (frame k's function is where frame k-1 was called from).
			$layer = ( isset( $f['class'] ) && is_a( (string) $f['class'], 'wpdb', true ) )
				|| ( $k > 0 && '' !== $dropin && str_replace( '\\', '/', (string) ( $frames[ $k - 1 ]['file'] ?? '' ) ) === $dropin );
			if ( $layer ) {
				$seen = true;
				$file = isset( $f['file'] ) ? str_replace( '\\', '/', (string) $f['file'] ) : null;
			} elseif ( $seen ) {
				break;
			}
		}
		if ( null === $file ) {
			return null;
		}
		foreach ( self::roots() as $abs ) {
			if ( str_starts_with( $file, $abs . WPINC . '/' ) || str_starts_with( $file, $abs . 'wp-admin/' ) || dirname( $file ) . '/' === $abs ) {
				return null; // WordPress's own
			}
		}
		$source = Journal::source_of( $file );
		if ( 'managedword' === $source ) {
			return null; // this plugin's own (its change mark, its options)
		}
		if ( null !== $source ) {
			return $source;
		}
		return str_contains( $file, 'wp-cli' ) ? 'wp-cli' : 'unknown';
	}

	/** @var ?string[] WordPress's folder, as given and as it really is */
	private static ?array $roots = null;

	/** @return string[] */
	private static function roots(): array {
		if ( null === self::$roots ) {
			$abs         = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
			$real        = realpath( ABSPATH );
			self::$roots = array_values( array_unique( array( $abs, false === $real ? $abs : rtrim( str_replace( '\\', '/', $real ), '/' ) . '/' ) ) );
		}
		return self::$roots;
	}

	/** @return array<string, string> full names of WordPress's own tables the hooks record => their names without the prefix */
	private static function hooked(): array {
		global $wpdb;
		$prefix = (string) $wpdb->prefix;
		if ( ! isset( self::$hooked[ $prefix ] ) ) {
			$set = array();
			foreach ( Entity::HOOKED as $t ) {
				$set[ $prefix . $t ] = $t;
			}
			$set[ $wpdb->users ]    = 'users';
			$set[ $wpdb->usermeta ] = 'usermeta';
			self::$hooked[ $prefix ] = $set;
		}
		return self::$hooked[ $prefix ];
	}
}
