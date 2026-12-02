<?php
/**
 * A move pull's config.json (contracts/files/config): the site's own settings from its wp-config.php, so the new
 * install keeps them, and its salts (signed-in sessions carry on). The file is tokenised, never run: each define()
 * whose name and value are literals is carried with its value as written; one whose value is anything else, or that's
 * defined more than once with different values, is named in not_literal. The install's own settings (the database,
 * ABSPATH, the addresses, the folders' paths, a debug log's path) are left out, and the table prefix is carried on its
 * own, from $table_prefix's literal. Holds no rules about what any other constant means.
 */

namespace ManagedWord\Plugin\Pull;

final class Config {

	/** The largest wp-config.php read. */
	const MAX = 1048576;

	/** The install's own constants, never carried: the database, ABSPATH, the addresses, the folders' paths. */
	const INSTALL = '/^(DB_[A-Za-z0-9_]*|ABSPATH|WP_HOME|WP_SITEURL|WP_CONTENT_DIR|WP_CONTENT_URL|WP_PLUGIN_DIR|WP_PLUGIN_URL|PLUGINDIR|WPMU_PLUGIN_DIR|WPMU_PLUGIN_URL|MUPLUGINDIR|UPLOADS|WP_TEMP_DIR|WP_LANG_DIR|LANGDIR)$/';

	const NAME_RE = '/^[A-Za-z_][A-Za-z0-9_]{0,127}$/';

	/** Tokens passed over between the ones that matter. */
	const SKIP = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT );

	/** Where WordPress finds wp-config.php: its own folder, or the one above when that isn't another WordPress's. */
	public static function file(): ?string {
		if ( is_file( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( rtrim( ABSPATH, '/' ) );
		return is_file( "{$up}/wp-config.php" ) && ! is_file( "{$up}/wp-settings.php" ) ? "{$up}/wp-config.php" : null;
	}

	/**
	 * config.json's content for a wp-config.php (null: there's none).
	 *
	 * @return array{format: string, wp_config: string, table_prefix: ?string, constants: object, not_literal: string[]}
	 */
	public static function read( ?string $file ): array {
		$out = array( 'format' => 'mw-config-1', 'wp_config' => 'missing', 'table_prefix' => null, 'constants' => new \stdClass(), 'not_literal' => array() );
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

	/**
	 * The constants and table prefix a wp-config.php's source defines.
	 *
	 * @return array{table_prefix: ?string, constants: object, not_literal: string[]}
	 */
	public static function parse( string $source ): array {
		try {
			$t = token_get_all( $source, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			$t = token_get_all( $source ); // a file PHP can't parse is still tokenised as far as it goes
		}
		$t      = array_values( array_filter( $t, static fn( $x ) => ! is_array( $x ) || ! in_array( $x[0], self::SKIP, true ) ) );
		$n      = count( $t );
		$found  = array(); // name => [ value ] or null for not literal
		$prefix = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$x = $t[ $i ];
			if ( is_array( $x ) && T_VARIABLE === $x[0] && '$table_prefix' === $x[1] && '=' === ( $t[ $i + 1 ] ?? null ) ) {
				$v        = self::literal( $t[ $i + 2 ] ?? null, $t[ $i + 3 ] ?? null );
				$prefix[] = null !== $v && ';' === ( $t[ $i + ( $v[1] ? 4 : 3 ) ] ?? null ) && is_string( $v[0] ) ? $v[0] : null;
				continue;
			}
			if ( ! self::is_define( $t, $i ) ) {
				continue;
			}
			$name = self::literal( $t[ $i + 2 ] ?? null, null );
			if ( null === $name || ! is_string( $name[0] ) || ',' !== ( $t[ $i + 3 ] ?? null ) || ! preg_match( self::NAME_RE, $name[0] ) ) {
				continue; // a name that isn't a literal can't be carried, nor named
			}
			$v    = self::literal( $t[ $i + 4 ] ?? null, $t[ $i + 5 ] ?? null );
			$next = null === $v ? null : ( $t[ $i + ( $v[1] ? 6 : 5 ) ] ?? null );
			$v    = null !== $v && ( ')' === $next || ',' === $next ) ? array( $v[0] ) : null; // followed by anything else: an expression
			$key  = $name[0];
			if ( array_key_exists( $key, $found ) && $found[ $key ] !== $v ) {
				$v = null; // defined more than once, differently: which one holds depends on running it
			}
			$found[ $key ] = $v;
		}
		$constants = new \stdClass();
		$not       = array();
		foreach ( $found as $name => $v ) {
			if ( preg_match( self::INSTALL, $name ) || ( 'WP_DEBUG_LOG' === $name && ( null === $v || is_string( $v[0] ) ) ) ) {
				continue; // the install's own (a debug log's path, or one that may be)
			}
			if ( null === $v || ( is_string( $v[0] ) && ! preg_match( '//u', $v[0] ) ) ) {
				$not[] = $name; // not a literal, or a string JSON can't carry (not UTF-8)
			} else {
				$constants->{$name} = $v[0];
			}
		}
		$prefix = array_unique( $prefix, SORT_REGULAR );
		return array(
			'table_prefix' => 1 === count( $prefix ) && is_string( $prefix[0] ) && preg_match( '/^[A-Za-z0-9_]{1,64}$/', $prefix[0] ) ? $prefix[0] : null,
			'constants'    => $constants,
			'not_literal'  => $not,
		);
	}

	/** Whether token $i begins a call of PHP's define(): define or \define, followed by (, and not a method or a declaration. */
	private static function is_define( array $t, int $i ): bool {
		$x = $t[ $i ];
		if ( ! is_array( $x ) || ! ( ( T_STRING === $x[0] && 'define' === strtolower( $x[1] ) ) || ( T_NAME_FULLY_QUALIFIED === $x[0] && '\\define' === strtolower( $x[1] ) ) ) ) {
			return false;
		}
		if ( '(' !== ( $t[ $i + 1 ] ?? null ) ) {
			return false;
		}
		$before = $t[ $i - 1 ] ?? null;
		return ! ( is_array( $before ) && in_array( $before[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST ), true ) );
	}

	/**
	 * A literal's value: [ value, whether it took two tokens (a sign and a number) ], or null when it isn't one.
	 *
	 * @param mixed $x    The token.
	 * @param mixed $next The token after it, for a signed number.
	 * @return ?array{0: mixed, 1: bool}
	 */
	private static function literal( $x, $next ): ?array {
		if ( '-' === $x || '+' === $x ) {
			$v = self::literal( $next, null );
			return null !== $v && ( is_int( $v[0] ) || is_float( $v[0] ) ) ? array( '-' === $x ? -$v[0] : $v[0], true ) : null;
		}
		if ( ! is_array( $x ) ) {
			return null;
		}
		switch ( $x[0] ) {
			case T_CONSTANT_ENCAPSED_STRING:
				$v = self::string( $x[1] );
				return null === $v ? null : array( $v, false );
			case T_LNUMBER:
				$s = strtolower( str_replace( '_', '', $x[1] ) );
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
			case T_DNUMBER:
				$f = (float) str_replace( '_', '', $x[1] );
				return is_finite( $f ) ? array( $f, false ) : null;
			case T_STRING:
			case T_NAME_FULLY_QUALIFIED:
				$w = strtolower( ltrim( $x[1], '\\' ) );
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
