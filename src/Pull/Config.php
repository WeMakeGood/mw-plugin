<?php
/**
 * A move pull's config.json (contracts/files/config): the site's own settings from its wp-config.php, so the new
 * install keeps them, and its salts (signed-in sessions carry on). The file is tokenised, never run:
 * - a define() at the top level whose name and value are literals is carried, its value as written (after a return,
 *   exit or die outside a function, every define is conditional: the file may have stopped before it);
 * - one whose value is anything else (expression), that sits inside an if, a switch, a loop, a function or behind
 *   a condition (conditional: whether it runs depends on the old host; carried after all only when an unconditional
 *   define gives it the same value), that's defined again differently (redefined), that has no value (no_value), or
 *   whose value JSON or PHP can't carry exactly (unrepresentable), is named in not_literal with why;
 * - what can't be followed without running the file is named in not_followed with its line, never with a path: each
 *   include or require (included; WordPress's own loader, wp-settings.php, aside), a top-level const, a define()
 *   called on a class or object (Config::define, as Bedrock's), a define() with named arguments, one whose name isn't
 *   a literal, and a file PHP can't parse (parse_error, read as far as it goes);
 * - left out (left_out, by name): the install's own (the database, ABSPATH, the addresses, the folders' paths and
 *   addresses, a debug log's path), and the old host's own services: its filesystem access (FTP_*, FS_METHOD,
 *   FS_CHMOD_*, FS_*TIMEOUT), its proxy (WP_PROXY_*), its database's TLS (MYSQL_SSL_*, MYSQL_CLIENT_FLAGS), its object
 *   cache's connection (WP_REDIS_* but the key prefix, MEMCACHED_SERVERS; WP_CACHE_KEY_SALT is kept), a multisite's
 *   or the cookies' domain (DOMAIN_CURRENT_SITE, COOKIE_DOMAIN), a host's own (HOSTS), and any constant whose value is
 *   an absolute path on this server.
 * The table prefix is carried on its own, from $table_prefix's literal. This is WordPress's own knowledge, so it's here
 * and not in the Sync Library; it holds no rules about any plugin.
 */

namespace ManagedWord\Plugin\Pull;

final class Config {

	/** The largest wp-config.php read. */
	const MAX = 1048576;

	/** The install's own constants: the database, ABSPATH, the addresses, the folders' paths and addresses. */
	const INSTALL = '/^(DB_[A-Za-z0-9_]*|ABSPATH|WP_HOME|WP_SITEURL|WP_CONTENT_DIR|WP_CONTENT_URL|WP_PLUGIN_DIR|WP_PLUGIN_URL|PLUGINDIR|WPMU_PLUGIN_DIR|WPMU_PLUGIN_URL|MUPLUGINDIR|UPLOADS|WP_TEMP_DIR|WP_LANG_DIR|LANGDIR|DOMAIN_CURRENT_SITE|COOKIE_DOMAIN)$/';

	/** The old host's own services: filesystem access, proxy, the database's TLS, the object cache's connection. */
	const SERVICES = '/^(FTP_[A-Za-z0-9_]*|FS_METHOD|FS_CHMOD_[A-Za-z0-9_]*|FS_CONNECT_TIMEOUT|FS_TIMEOUT|WP_PROXY_[A-Za-z0-9_]*|MYSQL_SSL_[A-Za-z0-9_]*|MYSQL_CLIENT_FLAGS|WP_REDIS_(?!PREFIX$)[A-Za-z0-9_]*|MEMCACHED_SERVERS)$/';

	/**
	 * Hosts' own constants: WP Engine (WPE_, PWP_), Pantheon, Kinsta, GoDaddy (GD_, WPAAS_), WordPress.com and its
	 * Atomic hosting, Pressable, Flywheel, WPMU DEV Hosting, SpinupWP, GridPane, Cloudways, RunCloud.
	 */
	const HOSTS = '/^(WPE_|PWP_|PANTHEON_|KINSTA_|KINSTAMU_|GD_|WPAAS_|WPCOM_|WPCOMSH_|ATOMIC_|IS_ATOMIC|IS_PRESSABLE|PRESSABLE_|FLYWHEEL_|WPMUDEV_HOSTING_|SPINUPWP_|GRIDPANE_|CLOUDWAYS_|RUNCLOUD_)/';

	const NAME_RE = '/^[A-Za-z_][A-Za-z0-9_]{0,127}$/';

	/** Tokens passed over between the ones that matter. */
	const SKIP = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT );

	/** Tokens that make what follows them in a statement conditional. */
	const CONDITIONS = array( T_IF, T_ELSEIF, T_ELSE, T_WHILE, T_DO, T_FOR, T_FOREACH, T_SWITCH, T_CASE, T_DEFAULT, T_FN, T_FUNCTION, T_MATCH, T_RETURN, T_COALESCE, T_BOOLEAN_OR, T_BOOLEAN_AND, T_LOGICAL_OR, T_LOGICAL_AND, T_LOGICAL_XOR, T_TRY, T_CATCH );

	/** Control structures that may open an alternative-syntax block (if (…): … endif;). */
	const ALT_OPEN = array( T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE );
	const ALT_CLOSE = array( T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE );

	const INCLUDES = array( T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE );

	/** Where WordPress finds wp-config.php: its own folder, or the one above when that isn't another WordPress's. */
	public static function file( ?string $abspath = null ): ?string {
		$abspath ??= ABSPATH;
		if ( is_file( $abspath . 'wp-config.php' ) ) {
			return $abspath . 'wp-config.php';
		}
		$up = dirname( rtrim( $abspath, '/' ) );
		return is_file( "{$up}/wp-config.php" ) && ! is_file( "{$up}/wp-settings.php" ) ? "{$up}/wp-config.php" : null;
	}

	/**
	 * config.json's content for a wp-config.php (null: there's none).
	 *
	 * @return array<string, mixed>
	 */
	public static function read( ?string $file ): array {
		$out = array( 'format' => 'mw-config-1', 'wp_config' => 'missing', 'table_prefix' => null, 'constants' => new \stdClass(), 'not_literal' => array(), 'not_followed' => array(), 'left_out' => array() );
		if ( null === $file ) {
			return $out;
		}
		$size  = @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$bytes = false === $size || $size > self::MAX ? false : @file_get_contents( $file, false, null, 0, self::MAX + 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_string( $bytes ) || strlen( $bytes ) > self::MAX ) {
			return array( 'wp_config' => 'unreadable' ) + $out;
		}
		return array( 'wp_config' => 'read' ) + self::parse( $bytes ) + $out;
	}

	/** Whether a value is an absolute path on this server (a folder at its top that exists here), or a Windows one. */
	public static function is_path( string $v ): bool {
		if ( preg_match( '#^[A-Za-z]:[\\\\/]#', $v ) ) {
			return true;
		}
		if ( ! preg_match( '#^/([^/]+)#', $v, $m ) ) {
			return false;
		}
		return @file_exists( $v ) || @is_dir( '/' . $m[1] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir may forbid the look
	}

	/**
	 * What a wp-config.php's source defines, as config.json gives it (but format and wp_config).
	 *
	 * @param ?callable $is_path fn( string ): bool, whether a value is an absolute path here (is_path()).
	 * @return array{table_prefix: ?string, constants: object, not_literal: array, not_followed: array, left_out: string[]}
	 */
	public static function parse( string $source, ?callable $is_path = null ): array {
		$is_path ??= array( self::class, 'is_path' );
		[ $found, $prefix, $not_followed ] = self::scan( $source );
		$constants = new \stdClass();
		$not       = array();
		$left      = array();
		foreach ( $found as $name => $all ) {
			[ $value, $why ] = self::settle( $all );
			$path            = null === $why && is_string( $value ) && $is_path( $value );
			if ( preg_match( self::INSTALL, $name ) || preg_match( self::SERVICES, $name ) || preg_match( self::HOSTS, $name ) || ( 'WP_DEBUG_LOG' === $name && ! is_bool( $value ) ) || $path ) {
				$left[] = $name;
			} elseif ( null !== $why ) {
				$not[] = array( 'name' => $name, 'why' => $why );
			} else {
				$constants->{$name} = $value;
			}
		}
		return array(
			'table_prefix' => self::prefix( $prefix ),
			'constants'    => $constants,
			'not_literal'  => $not,
			'not_followed' => $not_followed,
			'left_out'     => $left,
		);
	}

	/**
	 * Settings of the install itself, as restore.php's fallback reads them without running anything (the database's,
	 * the folders'): each of $names wp-config.php gives as a literal, settled as parse() settles a define; why for each it
	 * gives otherwise (expression, conditional, redefined, no_value, unrepresentable); the table prefix when it's a
	 * literal (null otherwise); and whether anything in the file couldn't be followed (an include, a parse error...), so a
	 * name that's absent may still be set elsewhere.
	 *
	 * @param string[] $names
	 * @return array{values: array<string, mixed>, not_literal: array<string, string>, table_prefix: ?string, followed: bool}
	 */
	public static function settings( string $source, array $names ): array {
		[ $found, $prefix, $not_followed ] = self::scan( $source );
		$values = array();
		$not    = array();
		foreach ( $names as $name ) {
			if ( ! isset( $found[ $name ] ) ) {
				continue;
			}
			[ $value, $why ] = self::settle( $found[ $name ] );
			if ( null === $why ) {
				$values[ $name ] = $value;
			} else {
				$not[ $name ] = $why;
			}
		}
		return array( 'values' => $values, 'not_literal' => $not, 'table_prefix' => self::prefix( $prefix ), 'followed' => ! $not_followed );
	}

	/**
	 * The files a wp-config.php includes by a literal path (never run): a string; __DIR__ or dirname( __FILE__ ) and a
	 * string; ABSPATH and a string. A relative string is taken from the config's own folder ($dir). WordPress's own
	 * loader (wp-settings.php) aside; an include whose path is anything else is passed over (not_followed says so).
	 *
	 * @return string[] Absolute paths.
	 */
	public static function includes( string $source, string $dir, string $abspath ): array {
		try {
			$raw = token_get_all( $source );
		} catch ( \Throwable $e ) {
			return array();
		}
		$t = array_values( array_filter( $raw, static fn( $x ) => ! is_array( $x ) || ! in_array( $x[0], self::SKIP, true ) ) );
		$out = array();
		$n   = count( $t );
		for ( $i = 0; $i < $n; $i++ ) {
			if ( ! is_array( $t[ $i ] ) || ! in_array( $t[ $i ][0], self::INCLUDES, true ) ) {
				continue;
			}
			$expr = array();
			for ( $j = $i + 1; $j < $n && ';' !== $t[ $j ] && ! ( is_array( $t[ $j ] ) && T_CLOSE_TAG === $t[ $j ][0] ); $j++ ) {
				if ( '(' !== $t[ $j ] && ')' !== $t[ $j ] ) {
					$expr[] = $t[ $j ];
				}
			}
			$id   = static fn( $x ) => is_array( $x ) ? $x[0] : $x;
			$last = end( $expr );
			if ( ! is_array( $last ) || T_CONSTANT_ENCAPSED_STRING !== $last[0] ) {
				continue;
			}
			$tail = self::string( $last[1] );
			if ( null === $tail ) {
				continue;
			}
			$head = array_map( $id, array_slice( $expr, 0, -1 ) );
			if ( array() === $head ) {
				$path = str_starts_with( $tail, '/' ) ? $tail : rtrim( $dir, '/' ) . '/' . $tail;
			} elseif ( array( T_DIR, '.' ) === $head ) {
				$path = rtrim( $dir, '/' ) . $tail;
			} elseif ( array( T_STRING, T_FILE, '.' ) === $head && 'dirname' === strtolower( (string) $expr[0][1] ) ) {
				$path = rtrim( $dir, '/' ) . $tail;
			} elseif ( array( T_STRING, '.' ) === $head && 'ABSPATH' === $expr[0][1] ) {
				$path = $abspath . ltrim( $tail, '/' );
			} else {
				continue;
			}
			if ( 'wp-settings.php' === basename( $path ) ) {
				continue; // WordPress's own loader
			}
			$out[] = realpath( $path ) ?: $path;
		}
		return array_values( array_unique( $out ) );
	}

	/** The table prefix when every assignment of it is the same literal, and it's one WordPress takes. */
	private static function prefix( array $prefix ): ?string {
		$prefix = array_values( array_unique( $prefix, SORT_REGULAR ) );
		return 1 === count( $prefix ) && is_string( $prefix[0] ) && preg_match( '/^[A-Za-z0-9_]{1,64}$/', $prefix[0] ) ? $prefix[0] : null;
	}

	/**
	 * The file's defines, as found: each name's every define [ value or null, why or null, conditional ], every
	 * assignment of $table_prefix (its literal, or null), and what couldn't be followed.
	 *
	 * @return array{0: array<string, array<int, array{0: mixed, 1: ?string, 2: bool}>>, 1: array<int, ?string>, 2: array<int, array>}
	 */
	private static function scan( string $source ): array {
		$not_followed = array();
		try {
			$raw = token_get_all( $source, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			$raw            = token_get_all( $source ); // read as far as it goes
			$not_followed[] = array( 'kind' => 'parse_error', 'line' => max( 1, (int) $e->getLine() ) );
		}
		$t    = array(); // [ id or the character, text, line ]
		$line = 1;
		foreach ( $raw as $x ) {
			if ( is_array( $x ) ) {
				$line = $x[2];
				if ( ! in_array( $x[0], self::SKIP, true ) ) {
					$t[] = array( $x[0], $x[1], $x[2] );
				}
				$line += substr_count( $x[1], "\n" );
			} else {
				$t[] = array( $x, $x, $line );
			}
		}
		$n      = count( $t );
		$found  = array(); // name => list of [ value or null, why or null, conditional ]
		$prefix = array();
		$brace  = 0;
		$alt    = 0;
		$cond   = false; // the statement so far has made what follows conditional
		$paren  = 0;     // inside ( … ): a ; or a brace there (a for's clauses, a closure's body) ends no statement of the file's
		$blocks = array(); // each open brace: a function's body, or another block
		$fn     = false; // a function's body comes next
		$string = false; // inside a string with interpolation, or a heredoc: its braces are the string's
		$ended  = false; // a return, exit or die outside any function: what follows runs only when it didn't
		for ( $i = 0; $i < $n; $i++ ) {
			[ $id, $text, $ln ] = $t[ $i ];
			if ( '"' === $id || '`' === $id ) {
				$string = ! $string;
				continue;
			}
			if ( T_START_HEREDOC === $id || T_END_HEREDOC === $id ) {
				$string = T_START_HEREDOC === $id;
				continue;
			}
			if ( $string ) {
				continue;
			}
			if ( '(' === $id || ')' === $id ) {
				$paren = max( 0, $paren + ( '(' === $id ? 1 : -1 ) );
				continue;
			}
			if ( ';' === $id || T_OPEN_TAG === $id || T_CLOSE_TAG === $id ) {
				if ( 0 === $paren ) {
					$cond = false;
					$fn   = false;
				}
				continue;
			}
			if ( '{' === $id || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
				$blocks[] = $fn ? 'function' : 'block';
				$fn       = false;
				++$brace;
				if ( 0 === $paren ) {
					$cond = false;
				}
				continue;
			}
			if ( '}' === $id ) {
				array_pop( $blocks );
				$brace = max( 0, $brace - 1 );
				if ( 0 === $paren ) {
					$cond = false;
				}
				continue;
			}
			if ( T_FUNCTION === $id ) {
				$fn = true;
			}
			if ( ( T_RETURN === $id || T_EXIT === $id ) && ! in_array( 'function', $blocks, true ) ) {
				$ended = true; // the file may stop here: every define after it is conditional
			}
			if ( in_array( $id, self::ALT_CLOSE, true ) ) {
				$alt  = max( 0, $alt - 1 );
				$cond = false;
				continue;
			}
			if ( in_array( $id, self::ALT_OPEN, true ) && ':' === ( $t[ self::after_parens( $t, $i + 1 ) ][0] ?? null ) ) {
				++$alt;
			}
			if ( in_array( $id, self::CONDITIONS, true ) || '?' === $id ) {
				$cond = true;
				continue;
			}
			if ( in_array( $id, self::INCLUDES, true ) ) {
				if ( ! self::loads_wordpress( $t, $i ) ) {
					$not_followed[] = array( 'kind' => 'included', 'line' => $ln );
				}
				continue;
			}
			if ( T_CONST === $id && 0 === $brace ) {
				$name           = $t[ $i + 1 ] ?? null;
				$not_followed[] = array( 'kind' => 'const', 'line' => $ln ) + ( null !== $name && T_STRING === $name[0] ? array( 'name' => $name[1] ) : array() );
				continue;
			}
			if ( T_VARIABLE === $id && '$table_prefix' === $text && '=' === ( $t[ $i + 1 ][0] ?? null ) ) {
				$v        = self::literal( $t[ $i + 2 ] ?? null, $t[ $i + 3 ] ?? null );
				$ok       = null !== $v && ';' === ( $t[ $i + ( $v[1] ? 4 : 3 ) ][0] ?? null ) && is_string( $v[0] ) && 0 === $brace && 0 === $alt && ! $cond && ! $ended;
				$prefix[] = $ok ? $v[0] : null;
				continue;
			}
			if ( ! self::is_define( $t, $i ) || '(' !== ( $t[ $i + 1 ][0] ?? null ) ) {
				continue;
			}
			$before = $t[ $i - 1 ][0] ?? null;
			$first  = self::literal( $t[ $i + 2 ] ?? null, null );
			$ends   = in_array( $t[ $i + 3 ][0] ?? null, array( ',', ')' ), true ); // a literal that's the whole of the name, not the start of an expression
			$named  = $ends && null !== $first && is_string( $first[0] ) && preg_match( self::NAME_RE, $first[0] ) ? array( 'name' => $first[0] ) : array();
			if ( in_array( $before, array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
				$not_followed[] = array( 'kind' => 'class_define', 'line' => $ln ) + $named;
				continue;
			}
			if ( in_array( $before, array( T_FUNCTION, T_NEW, T_CONST ), true ) ) {
				continue; // a declaration of something named define, not a call
			}
			if ( T_STRING === ( $t[ $i + 2 ][0] ?? null ) && ':' === ( $t[ $i + 3 ][0] ?? null ) ) {
				$named = array();
				for ( $j = $i + 2; $j < $n && ')' !== $t[ $j ][0]; $j++ ) {
					if ( 'constant_name' === $t[ $j ][1] && ':' === ( $t[ $j + 1 ][0] ?? null ) ) {
						$v     = self::literal( $t[ $j + 2 ] ?? null, null );
						$named = null !== $v && is_string( $v[0] ) && preg_match( self::NAME_RE, $v[0] ) ? array( 'name' => $v[0] ) : array();
					}
				}
				$not_followed[] = array( 'kind' => 'named_arguments', 'line' => $ln ) + $named;
				continue;
			}
			if ( ! $named ) {
				$not_followed[] = array( 'kind' => 'name_not_literal', 'line' => $ln );
				continue;
			}
			$conditional = $brace > 0 || $alt > 0 || $cond || $ended;
			$after       = $t[ $i + 3 ][0] ?? null;
			if ( ')' === $after ) {
				$found[ $named['name'] ][] = array( null, 'no_value', $conditional );
				continue;
			}
			$v    = self::literal( $t[ $i + 4 ] ?? null, $t[ $i + 5 ] ?? null );
			$next = null === $v ? null : ( $t[ $i + ( $v[1] ? 6 : 5 ) ][0] ?? null );
			if ( null === $v || ( ')' !== $next && ',' !== $next ) ) {
				$found[ $named['name'] ][] = array( null, 'expression', $conditional );
				continue;
			}
			$found[ $named['name'] ][] = array( $v[0], ( is_string( $v[0] ) && ! preg_match( '//u', $v[0] ) ) || $v[0] instanceof \stdClass ? 'unrepresentable' : null, $conditional );
		}
		return array( $found, $prefix, $not_followed );
	}

	/**
	 * A name's defines settled: [ the value, null ] when it can be carried, or [ null, why ]. A conditional define is
	 * carried only beside an unconditional one with the same value; any other disagreement isn't carried.
	 *
	 * @param array<int, array{0: mixed, 1: ?string, 2: bool}> $all
	 * @return array{0: mixed, 1: ?string}
	 */
	private static function settle( array $all ): array {
		foreach ( $all as [ , $why ] ) {
			if ( null !== $why ) {
				return array( null, $why );
			}
		}
		$values = array_map( static fn( $d ) => $d[0], $all );
		$same   = count( array_unique( array_map( static fn( $v ) => serialize( $v ), $values ) ) ) === 1;
		$any    = (bool) array_filter( $all, static fn( $d ) => ! $d[2] );
		$cond   = (bool) array_filter( $all, static fn( $d ) => $d[2] );
		if ( $cond && ! ( $any && $same ) ) {
			return array( null, 'conditional' );
		}
		return $same ? array( $values[0], null ) : array( null, 'redefined' );
	}

	/** The index of the token after a balanced ( … ) starting at $i (or $i itself when there's none). */
	private static function after_parens( array $t, int $i ): int {
		if ( '(' !== ( $t[ $i ][0] ?? null ) ) {
			return $i;
		}
		for ( $depth = 0, $n = count( $t ); $i < $n; $i++ ) {
			$depth += '(' === $t[ $i ][0] ? 1 : ( ')' === $t[ $i ][0] ? -1 : 0 );
			if ( 0 === $depth ) {
				return $i + 1;
			}
		}
		return $i;
	}

	/** Whether the include at $i loads WordPress itself (its expression's last string ends with wp-settings.php). */
	private static function loads_wordpress( array $t, int $i ): bool {
		$last = null;
		for ( $j = $i + 1, $n = count( $t ); $j < $n && ';' !== $t[ $j ][0]; $j++ ) {
			if ( T_CONSTANT_ENCAPSED_STRING === $t[ $j ][0] ) {
				$last = $t[ $j ][1];
			}
		}
		return null !== $last && (bool) preg_match( '#[/\'"]wp-settings\.php[\'"]$#', $last );
	}

	/** Whether token $i is the name define (or \define), whatever its case. */
	private static function is_define( array $t, int $i ): bool {
		[ $id, $text ] = $t[ $i ];
		return ( T_STRING === $id && 'define' === strtolower( $text ) ) || ( T_NAME_FULLY_QUALIFIED === $id && '\\define' === strtolower( $text ) );
	}

	/**
	 * A literal's value: [ value, whether it took two tokens (a sign and a number) ], or null when it isn't one. A number
	 * PHP itself can't hold exactly (an integer past 64 bits) is a literal whose value is a stdClass: unrepresentable.
	 *
	 * @param ?array $x    The token ([ id or character, text, line ]).
	 * @param ?array $next The token after it, for a signed number.
	 * @return ?array{0: mixed, 1: bool}
	 */
	private static function literal( ?array $x, ?array $next ): ?array {
		if ( null === $x ) {
			return null;
		}
		[ $id, $text ] = $x;
		if ( '-' === $id || '+' === $id ) {
			$v = self::literal( $next, null );
			if ( null === $v || $v[1] || ! ( is_int( $v[0] ) || is_float( $v[0] ) || $v[0] instanceof \stdClass ) ) {
				return null;
			}
			return array( $v[0] instanceof \stdClass || '+' === $id ? $v[0] : -$v[0], true );
		}
		if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
			$v = self::string( $text );
			return null === $v ? null : array( $v, false );
		}
		if ( T_LNUMBER === $id ) {
			$s = strtolower( str_replace( '_', '', $text ) );
			if ( str_starts_with( $s, '0x' ) ) {
				return array( (int) hexdec( substr( $s, 2 ) ), false );
			}
			if ( str_starts_with( $s, '0b' ) ) {
				return array( (int) bindec( substr( $s, 2 ) ), false );
			}
			if ( str_starts_with( $s, '0o' ) ) {
				return array( (int) octdec( substr( $s, 2 ) ), false );
			}
			return array( strlen( $s ) > 1 && '0' === $s[0] ? (int) octdec( $s ) : (int) $s, false );
		}
		if ( T_DNUMBER === $id ) {
			$s = strtolower( str_replace( '_', '', $text ) );
			if ( preg_match( '/^(0[xbo]|[0-9]+$)/', $s ) ) {
				return array( new \stdClass(), false ); // an integer too large for PHP: it became an inexact float
			}
			$f = (float) $s;
			return is_finite( $f ) ? array( $f, false ) : array( new \stdClass(), false );
		}
		if ( T_STRING === $id || T_NAME_FULLY_QUALIFIED === $id ) {
			$w = strtolower( ltrim( $text, '\\' ) );
			$k = array( 'true' => true, 'false' => false, 'null' => null );
			return array_key_exists( $w, $k ) ? array( $k[ $w ], false ) : null;
		}
		return null;
	}

	/** A PHP string literal's value, without running it: single-quoted, or double-quoted with no variable in it. */
	private static function string( string $lit ): ?string {
		$q    = $lit[0];
		$body = substr( $lit, 1, -1 );
		if ( "'" === $q ) {
			return preg_replace( "/\\\\([\\\\'])/", '$1', $body );
		}
		if ( '"' !== $q ) {
			return null;
		}
		$map = array( 'n' => "\n", 't' => "\t", 'r' => "\r", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$', '"' => '"' );
		$out = preg_replace_callback(
			'/\\\\(u\{[0-9A-Fa-f]+\}|x[0-9A-Fa-f]{1,2}|[0-7]{1,3}|.)/s',
			static function ( array $m ) use ( $map ): string {
				$e = $m[1];
				if ( 'u' === $e[0] && strlen( $e ) > 1 ) {
					return self::utf8( (int) hexdec( substr( $e, 2, -1 ) ) );
				}
				if ( 'x' === $e[0] && strlen( $e ) > 1 ) {
					return chr( (int) hexdec( substr( $e, 1 ) ) );
				}
				if ( ctype_digit( $e ) ) {
					return chr( octdec( $e ) & 0xff );
				}
				return $map[ $e ] ?? '\\' . $e;
			},
			$body
		);
		return is_string( $out ) ? $out : null;
	}

	/** A code point as UTF-8, as PHP writes \u{…}. */
	private static function utf8( int $c ): string {
		if ( $c < 0x80 ) {
			return chr( $c );
		}
		if ( $c < 0x800 ) {
			return chr( 0xC0 | ( $c >> 6 ) ) . chr( 0x80 | ( $c & 0x3F ) );
		}
		if ( $c < 0x10000 ) {
			return chr( 0xE0 | ( $c >> 12 ) ) . chr( 0x80 | ( ( $c >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $c & 0x3F ) );
		}
		return chr( 0xF0 | ( ( $c >> 18 ) & 0x07 ) ) . chr( 0x80 | ( ( $c >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $c >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $c & 0x3F ) );
	}
}
