<?php
/**
 * A .user.ini (PHP's per-folder settings) from another server, made to fit this one: the file's own lines, changed only
 * where a setting names a path that isn't here, and nothing else (comments, blank lines, line endings and order are
 * kept).
 *
 * Only active "name = value" lines are looked at (";" starts a comment; a value is quoted with ' or ", or bare). A value
 * holds a path when it, or an element of a ":" list, starts with "/": a URL (scheme://), a regular expression (one with
 * its metacharacters) or anything relative is not one. Windows paths are not read.
 *
 *  - every path named exists here: the line is kept (error_log's file is made when first written, so its folder is enough);
 *  - a setting naming one file (auto_prepend_file, auto_append_file) whose path isn't here, but whose file is in this
 *    site (locate()): only its path is replaced with this server's;
 *  - any other line with a path that isn't here (open_basedir, error_log, session.save_path, upload_tmp_dir,
 *    include_path, a list with one path missing, a file that isn't in the site): commented out, with a line above
 *    saying the setting named a folder on the site's previous server.
 *
 * With nothing to change the text comes back exactly as it went in.
 */

namespace ManagedWord\Plugin\Restore;

final class HostSettings {

	/** The settings that name one file. */
	const SINGLE = array( 'auto_prepend_file', 'auto_append_file' );

	/** What a regular expression holds that a path (almost) never does. */
	const REGEX = '/[\^$*+?()|\[\]{}\\\\]/';

	/**
	 * @param string   $text   The file.
	 * @param \Closure $exists fn( string $path ): bool, whether a path exists on this server.
	 * @param \Closure $find   fn( string $path ): ?string, this server's path for the file a path of the old server names, if the site holds it.
	 * @return array{0: string, 1: array<int, array{setting: string, action: string}>} the text, and what was changed: the
	 *         setting's name, and moved (its path replaced) or left_out (commented out).
	 */
	public static function adapt( string $text, \Closure $exists, \Closure $find ): array {
		$parts   = preg_split( '/(\r\n|\n|\r)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts   = false === $parts ? array( $text ) : $parts;
		$eol     = preg_match( '/\r\n|\n|\r/', $text, $m ) ? $m[0] : "\n";
		$changes = array();
		$out     = '';
		for ( $i = 0, $n = count( $parts ); $i < $n; $i += 2 ) {
			$line = $parts[ $i ];
			$end  = $parts[ $i + 1 ] ?? '';
			$s    = self::setting( $line );
			$new  = null;
			if ( null !== $s ) {
				$paths = self::paths( $s['value'], in_array( strtolower( $s['name'] ), self::SINGLE, true ) );
				$log   = 'error_log' === strtolower( $s['name'] );
				if ( $paths && array_filter( $paths, static fn( $p ) => ! $exists( $p ) && ! ( $log && $exists( dirname( $p ) ) ) ) ) {
					$to = 1 === count( $paths ) && in_array( strtolower( $s['name'] ), self::SINGLE, true ) ? $find( $paths[0] ) : null;
					if ( null !== $to && self::writable( $to, $s['quote'] ) ) {
						$new       = substr( $line, 0, $s['start'] ) . $to . substr( $line, $s['start'] + strlen( $s['value'] ) );
						$changes[] = array( 'setting' => $s['name'], 'action' => 'moved' );
					} else {
						$new       = "; Managed Word: the next line named a folder on this site's previous server, so it is left out here." . ( '' === $end ? $eol : $end ) . '; ' . $line;
						$changes[] = array( 'setting' => $s['name'], 'action' => 'left_out' );
					}
				}
			}
			$out .= ( $new ?? $line ) . $end;
		}
		return array( $changes ? $out : $text, $changes );
	}

	/**
	 * The file in this site that a path from the old server names, or null: the longest tail of the path (by whole
	 * segments) that is a regular file under WordPress's folder, else under the content or uploads folder for a tail that
	 * begins with that folder's own name. Never outside them, never through "..", never through a link that leaves them.
	 *
	 * @param array<int, array{0: ?string, 1: string}> $bases [ folder's own name or null for WordPress's, its real path ].
	 */
	public static function locate( string $path, array $bases ): ?string {
		$segs = array_values( array_filter( explode( '/', $path ), static fn( $s ) => '' !== $s ) );
		if ( array_intersect( array( '.', '..' ), $segs ) ) {
			return null;
		}
		for ( $i = 0, $n = count( $segs ); $i < $n; $i++ ) { // the longest tail first
			$tail = array_slice( $segs, $i );
			foreach ( $bases as [ $name, $dir ] ) {
				if ( null === $name ) {
					$rel = $tail;
				} elseif ( count( $tail ) > 1 && $tail[0] === $name ) {
					$rel = array_slice( $tail, 1 );
				} else {
					continue;
				}
				$abs  = rtrim( $dir, '/' ) . '/' . implode( '/', $rel );
				$real = @realpath( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( false !== $real && str_starts_with( $real, rtrim( $dir, '/' ) . '/' ) && @is_file( $real ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					return $real;
				}
			}
		}
		return null;
	}

	/** A line as an active setting: its name, value, where the value starts in the line, and its quote; or null. */
	private static function setting( string $line ): ?array {
		if ( ! preg_match( '/^[ \t]*([A-Za-z_][A-Za-z0-9_.\-]*)[ \t]*=[ \t]*/', $line, $m ) ) {
			return null;
		}
		$at   = strlen( $m[0] );
		$rest = substr( $line, $at );
		$q    = '' === $rest ? '' : $rest[0];
		if ( '"' === $q || "'" === $q ) {
			$end = strpos( $rest, $q, 1 );
			if ( false === $end || ! preg_match( '/^[ \t]*(;.*)?$/D', substr( $rest, $end + 1 ) ) ) {
				return null; // more than the one string: not a plain value
			}
			return array( 'name' => $m[1], 'value' => substr( $rest, 1, $end - 1 ), 'start' => $at + 1, 'quote' => $q );
		}
		$semi = strpos( $rest, ';' );
		return array( 'name' => $m[1], 'value' => rtrim( false === $semi ? $rest : substr( $rest, 0, $semi ) ), 'start' => $at, 'quote' => '' );
	}

	/** The absolute paths a value names (one setting's file whole, else each element of a ":" list). @return string[] */
	private static function paths( string $value, bool $single ): array {
		if ( preg_match( '#^[A-Za-z][A-Za-z0-9+.\-]*://#', $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $single ? array( $value ) : explode( ':', $value ) as $el ) {
			$el = trim( $el );
			if ( '' !== $el && '/' === $el[0] && '/' !== ( $el[1] ?? '' ) && ! preg_match( self::REGEX, $el ) ) {
				$out[] = $el;
			}
		}
		return $out;
	}

	/** Whether a path can stand in a value written with $quote as it is. */
	private static function writable( string $path, string $quote ): bool {
		return '' === $quote ? ! preg_match( '/[;"\']|^\s|\s$/', $path ) : ! str_contains( $path, $quote );
	}
}
