<?php
/**
 * The statements of a dump the plugin wrote (Pull\Export's database.sql.gz format), read one at a time: the file is
 * decompressed a piece at a time and split where a statement ends (a ";" outside any quoted string, backticked name or
 * comment), so memory holds one statement and one piece, never the dump. A statement is at most Export::STATEMENT
 * bytes and one row, as Export writes them; a statement larger than $max is refused rather than held.
 *
 * Quoting as MySQL reads it, and as the export writes it: in '…' and "…" a backslash escapes the next byte and a quote
 * doubled is one quote; in `…` a backtick doubled is one backtick. A line starting "-- " where a statement would start
 * is a comment. Nothing here runs a statement: RestorePoint decides what each one may be.
 */

namespace ManagedWord\Plugin\Update;

use ManagedWord\Plugin\Pull\Failure;

final class Statements {

	/** Bytes decompressed at a time. */
	const PIECE = 1048576;

	/** The largest statement taken by default: far above what the export writes for any row it can read. */
	const MAX = 67108864;

	/**
	 * The statements of a gzip file, each without its ending ";" and the whitespace before it.
	 *
	 * @return \Generator<int, string>
	 */
	public static function read( string $gz, int $max = self::MAX ): \Generator {
		$fh = @gzopen( $gz, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $fh ) {
			throw new Failure( 'write_failed', "The restore point can't be read." );
		}
		try {
			yield from self::split( ( static function () use ( $fh ) {
				while ( ! gzeof( $fh ) ) {
					$piece = gzread( $fh, self::PIECE );
					if ( false === $piece ) {
						throw new Failure( 'write_failed', "The restore point can't be read whole." );
					}
					if ( '' !== $piece ) {
						yield $piece;
					}
				}
			} )(), $max );
		} finally {
			gzclose( $fh );
		}
	}

	/**
	 * Splits SQL text, given in pieces of any size, into statements.
	 *
	 * @param iterable<string> $pieces
	 * @return \Generator<int, string>
	 */
	public static function split( iterable $pieces, int $max = self::MAX ): \Generator {
		$buf   = '';
		$pos   = 0;    // how far $buf has been read
		$quote = null; // the quote being read inside, or null
		$start = true; // nothing but whitespace and comments read yet for this statement
		$it    = ( static fn() => yield from $pieces )();
		$fill  = static function () use ( $it, &$buf, $max ): bool {
			if ( ! $it->valid() ) {
				return false;
			}
			$buf .= (string) $it->current();
			$it->next();
			if ( strlen( $buf ) > $max + self::PIECE ) {
				throw new Failure( 'internal', 'The restore point holds a statement larger than can be read.' );
			}
			return true;
		};
		while ( true ) {
			$len = strlen( $buf );
			if ( $start ) {
				$pos += strspn( $buf, " \t\r\n", $pos );
				if ( $pos >= $len ) {
					$buf = '';
					$pos = 0;
					if ( ! $fill() ) {
						break;
					}
					continue;
				}
				if ( '-' === $buf[ $pos ] ) {
					if ( $pos + 1 >= $len && $fill() ) {
						continue; // the next byte says whether it's a comment
					}
					if ( '-' === ( $buf[ $pos + 1 ] ?? '' ) ) {
						$nl = strpos( $buf, "\n", $pos );
						if ( false === $nl ) {
							if ( $fill() ) {
								continue;
							}
							$buf = '';
							$pos = 0;
							break;
						}
						$pos = $nl + 1;
						continue;
					}
				}
				$buf   = substr( $buf, $pos );
				$pos   = 0;
				$start = false;
				continue;
			}
			if ( null === $quote ) {
				$pos += strcspn( $buf, ";'\"`", $pos );
				if ( $pos >= $len ) {
					if ( ! $fill() ) {
						break;
					}
					continue;
				}
				if ( ';' === $buf[ $pos ] ) {
					$stmt  = rtrim( substr( $buf, 0, $pos ) );
					$buf   = substr( $buf, $pos + 1 );
					$pos   = 0;
					$start = true;
					if ( strlen( $stmt ) > $max ) {
						throw new Failure( 'internal', 'The restore point holds a statement larger than can be read.' );
					}
					if ( '' !== $stmt ) {
						yield $stmt;
					}
					continue;
				}
				$quote = $buf[ $pos ];
				++$pos;
				continue;
			}
			// Inside a quote: to its next quote, or (but in backticks) its next backslash.
			$pos += strcspn( $buf, '`' === $quote ? '`' : $quote . '\\', $pos );
			if ( $pos >= $len ) {
				if ( ! $fill() ) {
					break;
				}
				continue;
			}
			if ( $pos + 1 >= $len && $fill() ) {
				continue; // the byte after decides: read it first
			}
			if ( '\\' === $buf[ $pos ] ) {
				$pos += 2;
				continue;
			}
			if ( ( $buf[ $pos + 1 ] ?? '' ) === $quote ) {
				$pos += 2; // a doubled quote is one quote
				continue;
			}
			$quote = null;
			++$pos;
		}
		if ( null !== $quote || ( ! $start && '' !== trim( $buf ) ) ) {
			throw new Failure( 'internal', 'The restore point ends part-way through a statement.' );
		}
	}
}
