<?php
/**
 * A release's manifest (roles/live/release.create.request's manifest): every change it makes, numbered n (each n once,
 * across rows, files and code; changes are made in n order and reversed in the opposite order), and the WordPress
 * actions to run after it (After). What the contract can't say is checked here, against this site, before the release
 * is kept: each problem names its change and why, and any problem refuses the release whole (bad_manifest).
 *
 * Rows: the table (without the prefix) must be this install's, have a usable key (the pull's rule), be transactional
 * (InnoDB: a release's rows are applied in one transaction, and a table outside it can't be reversed with them), and
 * not be one of the plugin's own, nor have a trigger or a foreign key (it as parent or child) that cascades or sets NULL
 * (cascades: a person handles those); the key must be one of that table's; no row is changed twice. An insert expects
 * "absent" and gives values for its key's columns that make the same key; when its table's counter was reserved for
 * this release, its counter column lies in that range. An update expects a fingerprint and gives the columns it sets,
 * never another value for a key column. A delete expects a fingerprint and gives no values. A value names a stored
 * column the table has, and is one of its type (Rows::decode).
 *
 * Files: a root and a path under it (never through another root nested in it, so a file has one name), not inside a
 * code change's folder, and not twice. A put gives the new file's size, SHA-256 and mode, and expects the file now
 * there ({size, sha256}) or "absent"; a delete expects the file now there.
 *
 * Never touched, by a file or a code change: the Managed Word plugin's own folder; any part named as its working or
 * private folders (.mw-*, mw-private*); WordPress itself (wordpress:wp-admin/, wordpress:wp-includes/ and core's files
 * at WordPress's top: index.php, license.txt, readme.html, xmlrpc.php, wp-*.php, wp-config.php among them), whose
 * changes come through updates, not releases. A single file of code (a mu-plugins loader, a file inside a plugin) may
 * come as a file change with its own expect: the plugin doesn't judge what code a release carries; the release's review
 * and approval are the boundary for that. Nor, by a row, the plugin's tables or its options (named as the option
 * column compares them: case and trailing spaces ignored). Other site files (.htaccess, robots.txt) are allowed.
 *
 * Code: a folder of the site's own code directly under a plugins, themes or mu-plugins folder (guard['code_parents']),
 * holding no root and not inside another code change's folder. replace expects its own-code hash now and gives the new folder's
 * files and hash; add expects "absent" and gives them too; remove expects the hash now. The hash given must be the
 * own-code hash of the files given (OwnCode's: SHA-256 over "path\0sha256\n" in path order), so a folder assembled from
 * them is checked against it; a .git folder or a private folder's name in a path can't be part of one.
 *
 * An update (guard['update']: its items) has no rows, and changes only what its items name (update()): each plugin or
 * theme item's folder, directly in a plugins or themes folder (guard['plugin_parents'], ['theme_parents']), replaced
 * (a third-party plugin's or theme's too: an update is the vendor's code, tested on the staging site); and for a core
 * item WordPress itself as a set: wordpress:wp-admin and wordpress:wp-includes replaced as code changes, and those of
 * its own files at its top that differ as file changes (put or delete), never wp-config.php. Every item has its changes
 * and every change its item. The Managed Word plugin's own folder is never an update's either.
 */

namespace ManagedWord\Plugin\Release;

final class Manifest {

	/** The most problems reported for one manifest. */
	const MAX_PROBLEMS = 50;

	/** A path's own rules beyond the contract's: no empty, . or .. part, and no NUL. */
	const PATH_RE = '#^(?!/)(?!.*//)(?!(.*/)?\.\.?(/|$))[^\0]+(?<!/)$#';

	/**
	 * Every problem with a manifest, or none.
	 *
	 * @param \Closure $table    fn( string $short ): ?array, Rows::table().
	 * @param array<string, array{start: int, count: int}> $reserved This release's reservation, by table.
	 * @param array<string, array<string,mixed>> $roots Layout::plan()['manifest']: each root's relation to the others.
	 * @param array{own: string[], code_parents: string[], case_blind?: array<string,bool>} $guard What the site keeps
	 *                 out of a release: the plugin's own folders, and the folders whose direct children may be code
	 *                 changes, each as "root:path"; and which roots are on a filesystem that ignores case (two names
	 *                 differing only by case are then one file or folder).
	 * @return array<int, array{n?: int, why: string, code: string}>
	 */
	public static function problems( array $m, \Closure $table, array $reserved, array $roots, array $guard ): array {
		$out  = array();
		$add  = static function ( ?int $n, string $why, string $code = 'bad_manifest' ) use ( &$out ): void {
			if ( count( $out ) < self::MAX_PROBLEMS ) {
				$out[] = ( null === $n ? array() : array( 'n' => $n ) ) + array( 'why' => ( null === $n ? '' : "Change {$n}: " ) . $why, 'code' => $code );
			}
		};
		$seen = array();
		foreach ( array( 'rows', 'files', 'code' ) as $kind ) {
			foreach ( (array) ( $m[ $kind ] ?? array() ) as $c ) {
				$n = (int) $c['n'];
				if ( isset( $seen[ $n ] ) ) {
					$add( $n, 'its number is used by another change.' );
				}
				$seen[ $n ] = true;
			}
		}
		if ( ! $seen ) {
			$add( null, 'The release changes nothing.' );
		}
		self::rows( (array) ( $m['rows'] ?? array() ), $table, $reserved, $add );
		if ( isset( $guard['update'] ) ) {
			self::update( $m, $guard, $add );
		}
		$folders = array();
		foreach ( (array) ( $m['code'] ?? array() ) as $c ) {
			self::code( $c, $roots, $guard, $folders, $add );
		}
		$paths = array();
		foreach ( (array) ( $m['files'] ?? array() ) as $c ) {
			self::file( $c, $roots, $guard, $folders, $paths, $add );
		}
		return $out;
	}

	private static function rows( array $rows, \Closure $table, array $reserved, \Closure $add ): void {
		$keys = array();
		foreach ( $rows as $c ) {
			$n = (int) $c['n'];
			$t = $table( (string) $c['table'] );
			if ( null === $t ) {
				$add( $n, "this site has no table {$c['table']}." );
				continue;
			}
			if ( $t['own'] ) {
				$add( $n, "{$c['table']} is the Managed Word plugin's own table." );
				continue;
			}
			if ( 'InnoDB' !== $t['engine'] ) {
				$add( $n, "{$c['table']} is {$t['engine']}, not InnoDB: its rows can't be applied and reversed in one transaction.", 'not_transactional' );
				continue;
			}
			if ( null !== ( $t['cascades'] ?? null ) ) {
				$add( $n, "{$c['table']}: {$t['cascades']}, so changing its rows reaches rows the release doesn't name. A person handles it.", 'cascades' );
				continue;
			}
			if ( null === $t['key'] ) {
				$add( $n, "{$c['table']} has no usable key (a primary key, or a unique key of NOT NULL columns), so no row of it can be named." );
				continue;
			}
			$key = (string) $c['key'];
			$kv  = Rows::key_values( $key, $t['key'], $t['columns'] );
			if ( null === $kv ) {
				$add( $n, "the key isn't one of {$c['table']}'s (" . implode( ', ', $t['key'] ) . ').' );
				continue;
			}
			if ( isset( $keys[ $c['table'] ][ $key ] ) ) {
				$add( $n, 'the same row is changed by change ' . $keys[ $c['table'] ][ $key ] . '.' );
				continue;
			}
			$keys[ $c['table'] ][ $key ] = $n;
			$op     = (string) $c['op'];
			$values = isset( $c['values'] ) ? (array) $c['values'] : null;
			foreach ( (array) $values as $col => $v ) {
				$col = (string) $col;
				if ( ! isset( $t['columns'][ $col ] ) ) {
					$add( $n, "{$c['table']} has no column {$col}." );
				} elseif ( $t['columns'][ $col ]['generated'] ) {
					$add( $n, "{$c['table']}.{$col} is a generated column: its value is MySQL's to compute." );
				} elseif ( null !== $v && null === Rows::decode( (string) $v, $t['columns'][ $col ]['type'] ) ) {
					$add( $n, "the value for {$c['table']}.{$col} isn't one of its type ({$t['columns'][ $col ]['type']})." );
				} elseif ( null === $v && ! $t['columns'][ $col ]['nullable'] ) {
					$add( $n, "{$c['table']}.{$col} can't be NULL." );
				}
			}
			if ( 'options' === $c['table'] && isset( $values['option_name'] ) && Rows::own_name( (string) $values['option_name'] ) ) {
				$add( $n, "{$values['option_name']} is one of the Managed Word plugin's own options." );
			}
			if ( 'insert' === $op ) {
				$given = array();
				foreach ( $t['key'] as $i => $col ) {
					if ( ! array_key_exists( $col, (array) $values ) || null === $values[ $col ] ) {
						$add( $n, "an insert gives its key's column {$col}." );
						continue 2;
					}
					$given[] = Rows::decode( (string) $values[ $col ], $t['columns'][ $col ]['type'] );
				}
				if ( $given !== $kv ) {
					$add( $n, "the values' key isn't the key named." );
				}
				$r = $reserved[ $c['table'] ] ?? null;
				if ( null !== $r && null !== $t['auto'] ) {
					$id = (string) ( $values[ $t['auto'] ] ?? '' );
					if ( ! ctype_digit( $id ) || (int) $id < $r['start'] || (int) $id >= $r['start'] + $r['count'] ) {
						$add( $n, "{$c['table']}.{$t['auto']} {$id} is outside the IDs set aside for this release ({$r['start']} to " . ( $r['start'] + $r['count'] - 1 ) . ').', 'outside_reservation' );
					}
				}
			} elseif ( 'update' === $op ) {
				foreach ( $t['key'] as $i => $col ) {
					if ( array_key_exists( $col, (array) $values ) && Rows::decode( (string) $values[ $col ], $t['columns'][ $col ]['type'] ) !== $kv[ $i ] ) {
						$add( $n, "an update can't change the key's column {$col}: delete the row and insert it under its new key." );
					}
				}
			}
		}
	}

	private static function code( array $c, array $roots, array $guard, array &$folders, \Closure $add ): void {
		$n    = (int) $c['n'];
		$spec = "{$c['root']}:{$c['path']}";
		if ( ! self::path_ok( (string) $c['path'] ) ) {
			$add( $n, 'the path has an empty, . or .. part.' );
			return;
		}
		$why = self::reaches( (string) $c['root'], (string) $c['path'], $roots, true, ! empty( $guard['case_blind'][ $c['root'] ] ) );
		if ( null !== $why ) {
			$add( $n, $why );
			return;
		}
		$why = self::forbidden( (string) $c['root'], (string) $c['path'], $guard, true );
		if ( null !== $why ) {
			$add( $n, $why );
			return;
		}
		$blind = ! empty( $guard['case_blind'][ $c['root'] ] );
		$key   = static fn( string $s ): string => $blind ? self::fold( $s ) : $s;
		if ( ! self::core_target( (string) $c['root'], (string) $c['path'], $guard, true ) && ( ! in_array( $key( dirname( $spec ) ), array_map( $key, (array) $guard['code_parents'] ), true ) || '.' === dirname( (string) $c['path'] ) ) ) {
			$add( $n, 'a code change is a folder directly in a plugins, themes or mu-plugins folder.' );
			return;
		}
		foreach ( $folders as $other => $m ) {
			if ( $key( $other ) === $key( $spec ) || self::inside( $spec, $other, $blind ) || self::inside( $other, $spec, $blind ) ) {
				$add( $n, "its folder overlaps change {$m}'s." );
				return;
			}
		}
		$folders[ $spec ] = $n;
		if ( 'remove' === $c['op'] || ! empty( $guard['again'] ) ) {
			return; // checked again at apply: its files were checked with the manifest, and are its units now
		}
		$list = array();
		foreach ( (array) $c['files'] as $f ) {
			$p = (string) $f['path'];
			if ( ! self::path_ok( $p ) || preg_match( '#(^|/)\.git(/|$)#', $p ) || preg_match( '#(^|/)mw-private(-[0-9a-f]+)?/#', $p ) ) {
				$add( $n, 'a file\'s path has an empty, . or .. part, or a part the own-code hash leaves out (.git, a private folder).' );
				return;
			}
			if ( isset( $list[ $p ] ) ) {
				$add( $n, 'a file is listed twice.' );
				return;
			}
			$list[ $p ] = (string) $f['sha256'];
		}
		$empty = array();
		foreach ( (array) ( $c['folders'] ?? array() ) as $f ) {
			$f = (string) $f;
			if ( ! self::path_ok( $f ) || preg_match( '#(^|/)\.git(/|$)#', $f ) || preg_match( '#(^|/)mw-private(-[0-9a-f]+)?(/|$)#', $f ) ) {
				$add( $n, 'an empty folder\'s path has an empty, . or .. part, or a part the own-code hash leaves out (.git, a private folder).' );
				return;
			}
			if ( isset( $empty[ $f ] ) || isset( $list[ $f ] ) ) {
				$add( $n, 'an empty folder is listed twice, or as a file too.' );
				return;
			}
			foreach ( array_merge( array_keys( $list ), array_keys( $empty ) ) as $other ) {
				if ( str_starts_with( (string) $other, $f . '/' ) || str_starts_with( $f, $other . '/' ) ) {
					$add( $n, "an empty folder ({$f}) holds, or is inside, another of the folder's files or empty folders." );
					return;
				}
			}
			$empty[ $f ] = true;
		}
		if ( self::hash( $list, array_keys( $empty ) ) !== $c['hash'] ) {
			$add( $n, "the hash isn't the own-code hash of the files given." );
		}
	}

	private static function file( array $c, array $roots, array $guard, array $folders, array &$paths, \Closure $add ): void {
		$n    = (int) $c['n'];
		$spec = "{$c['root']}:{$c['path']}";
		if ( ! self::path_ok( (string) $c['path'] ) ) {
			$add( $n, 'the path has an empty, . or .. part.' );
			return;
		}
		$blind = ! empty( $guard['case_blind'][ $c['root'] ] );
		$why   = self::reaches( (string) $c['root'], (string) $c['path'], $roots, false, $blind ) ?? self::forbidden( (string) $c['root'], (string) $c['path'], $guard, false );
		if ( null !== $why ) {
			$add( $n, $why );
			return;
		}
		foreach ( $folders as $folder => $m ) {
			if ( self::inside( $spec, $folder, $blind ) ) {
				$add( $n, "it is inside change {$m}'s code folder." );
				return;
			}
		}
		$at = $blind ? self::fold( $spec ) : $spec;
		if ( isset( $paths[ $at ] ) ) {
			$add( $n, "the same file is changed by change {$paths[ $at ]}." );
			return;
		}
		$paths[ $at ] = $n;
	}

	/** Why a path under a root can't be a release's (its root is missing or refused, or it reaches into another root), or null. */
	private static function reaches( string $root, string $path, array $roots, bool $folder, bool $blind = false ): ?string {
		$r = $roots[ $root ] ?? array( 'missing' => true );
		if ( isset( $r['missing'] ) || isset( $r['refused'] ) || isset( $r['unreadable'] ) ) {
			return "the {$root} root is missing or refused on this site.";
		}
		if ( isset( $r['same_as'] ) ) {
			return "the {$root} root is the same folder as the {$r['same_as']} root: name it by that root.";
		}
		foreach ( $roots as $other => $o ) {
			$in = $o['within'] ?? null;
			if ( null === $in || $in['root'] !== $root ) {
				continue;
			}
			$inner = rtrim( (string) $in['path'], '/' );
			$lower = $path;
			if ( $blind ) {
				$inner = self::fold( $inner );
				$lower = self::fold( $path );
			}
			if ( $lower === $inner || str_starts_with( $lower . '/', $inner . '/' ) ) {
				return "it is inside the {$other} root: name it by that root.";
			}
			if ( $folder && str_starts_with( $inner . '/', $lower . '/' ) ) {
				return "its folder holds the {$other} root.";
			}
		}
		if ( preg_match( '#(^|/)mw-private(-[0-9a-f]+)?(/|$)#', $path ) ) {
			return "it is in a folder named as the plugin's private folder.";
		}
		return null;
	}

	/**
	 * WordPress's own files at its top, as its packages hold them (the same from 6.x to 7.1): all an update's core item
	 * may put or delete there. A version that adds one adds it here.
	 */
	const CORE_ROOT_FILES = array( 'index.php', 'license.txt', 'readme.html', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php', 'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php' );

	/** What a release never touches at WordPress's top: core's files, wp-config.php, anything named as theirs. */
	const CORE_FILES = '#^(index\.php|license\.txt|readme\.html|xmlrpc\.php|wp-[^/]*\.php)$#i';

	/** Why a release may never touch this path (the plugin's own, its working names, WordPress itself), or null. */
	private static function forbidden( string $root, string $path, array $guard, bool $folder ): ?string {
		$spec = "{$root}:{$path}";
		foreach ( (array) $guard['own'] as $own ) {
			if ( '' !== $own && ( self::fold( $spec ) === self::fold( $own ) || self::under( $spec, $own ) || ( $folder && self::under( $own, $spec ) ) ) ) {
				return "it is the Managed Word plugin's own folder, which a release never changes.";
			}
		}
		if ( preg_match( '#(^|/)(\.mw-[^/]*|mw-private[^/]*)(/|$)#i', $path ) ) {
			return "it is named as one of the Managed Word plugin's working or private folders.";
		}
		if ( 'wordpress' === $root && ( preg_match( '#^(wp-admin|wp-includes)(/|$)#i', $path ) || preg_match( self::CORE_FILES, $path ) ) && ! self::core_target( $root, $path, $guard, $folder ) ) {
			return 'wp-config.php' === strtolower( $path ) ? 'it is wp-config.php, which neither a release nor an update changes.'
				: ( isset( $guard['update'] ) ? 'it is part of WordPress itself, which only an update with a core item changes, as a set (wp-admin and wp-includes whole, the files at its top one by one).' : 'it is part of WordPress itself, or wp-config.php: WordPress changes come through updates, not releases.' );
		}
		return null;
	}

	/**
	 * Whether a target is one of WordPress's own an update with a core item replaces: wordpress:wp-admin or
	 * wordpress:wp-includes whole (a code change), or one of its files at its top but wp-config.php (a file change).
	 */
	private static function core_target( string $root, string $path, array $guard, bool $folder ): bool {
		if ( 'wordpress' !== $root || ! in_array( 'core', array_column( (array) ( $guard['update'] ?? array() ), 'kind' ), true ) ) {
			return false;
		}
		return $folder ? in_array( $path, array( 'wp-admin', 'wp-includes' ), true ) : in_array( $path, self::CORE_ROOT_FILES, true );
	}

	/** An update's own rules: no rows; each change one of its items', replacing; each item with its changes. */
	private static function update( array $m, array $guard, \Closure $add ): void {
		$items = array();
		foreach ( (array) $guard['update'] as $i ) {
			$k = "{$i['kind']}:{$i['slug']}";
			if ( isset( $items[ $k ] ) ) {
				$add( null, "The update names {$i['kind']} {$i['slug']} twice." );
			}
			$items[ $k ] = array();
		}
		if ( ! empty( $m['rows'] ) ) {
			$add( null, 'An update carries no rows: what it changes in the database, its own migration changes.' );
		}
		$kinds = array( 'plugin' => (array) ( $guard['plugin_parents'] ?? array() ), 'theme' => (array) ( $guard['theme_parents'] ?? array() ) );
		foreach ( (array) ( $m['code'] ?? array() ) as $c ) {
			$n    = (int) $c['n'];
			$spec = "{$c['root']}:{$c['path']}";
			if ( 'replace' !== $c['op'] ) {
				$add( $n, 'an update replaces a folder that is there (op replace).' );
				continue;
			}
			$item = self::core_target( (string) $c['root'], (string) $c['path'], $guard, true ) ? 'core:wordpress' : null;
			foreach ( $kinds as $kind => $parents ) {
				if ( null === $item && in_array( dirname( $spec ), $parents, true ) ) {
					$item = $kind . ':' . basename( (string) $c['path'] );
				}
			}
			if ( null === $item || ! isset( $items[ $item ] ) ) {
				$add( $n, "its folder ({$spec}) isn't the folder of one of the update's items." );
				continue;
			}
			$items[ $item ][] = (string) $c['path'];
		}
		foreach ( (array) ( $m['files'] ?? array() ) as $c ) {
			if ( ! self::core_target( (string) $c['root'], (string) $c['path'], $guard, false ) || 'rmdir' === $c['op'] ) {
				$add( (int) $c['n'], "an update's file changes are WordPress's own files at its top (put or delete), with a core item." );
			}
		}
		if ( ! empty( $guard['again'] ) ) {
			return; // a batch of the changes, checked again at apply: each item had its changes when the manifest was checked
		}
		foreach ( $items as $k => $paths ) {
			if ( 'core:wordpress' === $k ) {
				foreach ( array( 'wp-admin', 'wp-includes' ) as $f ) {
					if ( ! in_array( $f, $paths, true ) ) {
						$add( null, "The core item has no change replacing wordpress:{$f}: WordPress is updated as a set." );
					}
				}
			} elseif ( 1 !== count( $paths ) ) {
				$add( null, "The item {$k} has " . count( $paths ) . ' changes: it has one, replacing its folder.' );
			}
		}
	}

	/**
	 * Whether "root:a/b/c" is inside "root:a/b", compared case-blind: the protected places (the plugin's own folders,
	 * its working names, WordPress itself) are kept out by any case, since a filesystem that ignores case (macOS,
	 * Windows, some mounts) would reach them so.
	 */
	private static function under( string $inner, string $outer ): bool {
		return self::inside( $inner, $outer, true );
	}

	/** Whether "root:a/b/c" is inside "root:a/b": by any case where the root's filesystem ignores case, else exactly. */
	private static function inside( string $inner, string $outer, bool $blind ): bool {
		return $blind ? str_starts_with( self::fold( $inner ), self::fold( $outer ) . '/' ) : str_starts_with( $inner, $outer . '/' );
	}

	/** A path as a case-blind filesystem compares it. */
	public static function fold( string $p ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $p, 'UTF-8' ) : strtolower( $p );
	}

	public static function path_ok( string $p ): bool {
		return '' !== $p && strlen( $p ) <= 1024 && (bool) preg_match( self::PATH_RE, $p );
	}

	/**
	 * The own-code hash of a folder (OwnCode::hash's): its files (path => SHA-256) and its empty folders (paths), each
	 * empty folder as "path/" with nothing after the NUL, all in path order.
	 *
	 * @param array<string,string> $files
	 * @param string[]             $folders
	 */
	public static function hash( array $files, array $folders = array() ): string {
		foreach ( $folders as $f ) {
			$files[ rtrim( (string) $f, '/' ) . '/' ] = '';
		}
		ksort( $files, SORT_STRING );
		$ctx = hash_init( 'sha256' );
		foreach ( $files as $p => $sha ) {
			hash_update( $ctx, $p . "\0" . $sha . "\n" );
		}
		return hash_final( $ctx );
	}

	/**
	 * What a release's files are pushed as: one unit per file a put brings, and per file of a code folder it brings.
	 *
	 * @return array<int, array{n: int, f?: int, size: int, sha256: string}>
	 */
	public static function units( array $m ): array {
		$out = array();
		foreach ( (array) ( $m['files'] ?? array() ) as $c ) {
			if ( 'put' === $c['op'] ) {
				$out[] = array( 'n' => (int) $c['n'], 'size' => (int) $c['size'], 'sha256' => (string) $c['sha256'] );
			}
		}
		foreach ( (array) ( $m['code'] ?? array() ) as $c ) {
			foreach ( array_values( (array) ( $c['files'] ?? array() ) ) as $f => $file ) {
				$out[] = array( 'n' => (int) $c['n'], 'f' => $f, 'size' => (int) $file['size'], 'sha256' => (string) $file['sha256'] );
			}
		}
		usort( $out, static fn( $a, $b ) => array( $a['n'], $a['f'] ?? -1 ) <=> array( $b['n'], $b['f'] ?? -1 ) );
		return $out;
	}

	/**
	 * units() as JSON, written a unit at a time without a second list of them in memory (a manifest of many code files
	 * holds tens of thousands).
	 */
	public static function units_json( array $m, array $first = array() ): string {
		$order = array();
		foreach ( array( 'files', 'code' ) as $kind ) {
			foreach ( (array) ( $m[ $kind ] ?? array() ) as $i => $c ) {
				$order[ (int) $c['n'] ] = array( $kind, $i );
			}
		}
		ksort( $order );
		$out = array();
		foreach ( $first as $u ) {
			$out[] = json_encode( $u, JSON_THROW_ON_ERROR );
		}
		$json = '[' . implode( ',', $out );
		$sep  = $out ? ',' : '';
		unset( $out );
		foreach ( $order as $n => [ $kind, $i ] ) {
			$c = $m[ $kind ][ $i ];
			if ( 'files' === $kind ) {
				if ( 'put' === $c['op'] ) {
					$json .= $sep . '{"n":' . $n . ',"size":' . (int) $c['size'] . ',"sha256":"' . preg_replace( '/[^0-9a-f]/', '', (string) $c['sha256'] ) . '"}';
					$sep   = ',';
				}
				continue;
			}
			foreach ( array_values( (array) ( $c['files'] ?? array() ) ) as $f => $file ) {
				$json .= $sep . '{"n":' . $n . ',"f":' . $f . ',"size":' . (int) $file['size'] . ',"sha256":"' . preg_replace( '/[^0-9a-f]/', '', (string) $file['sha256'] ) . '"}';
				$sep   = ',';
			}
		}
		return $json . ']';
	}

	/** A unit's file name in the release's incoming folder: its numbers only, never a caller's path. */
	public static function unit_name( int $n, ?int $f ): string {
		return null === $f ? (string) $n : "{$n}.{$f}";
	}

	/** Every change in n order, each with its kind (row, file, code). @return array<int, array> */
	public static function changes( array $m ): array {
		$out = array();
		foreach ( array( 'rows' => 'row', 'files' => 'file', 'code' => 'code' ) as $list => $kind ) {
			foreach ( (array) ( $m[ $list ] ?? array() ) as $c ) {
				$out[ (int) $c['n'] ] = array( 'kind' => $kind ) + $c;
			}
		}
		ksort( $out );
		return $out;
	}
}
