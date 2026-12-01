<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Pull\Failure;
use ManagedWord\Plugin\Pull\Gzip;
use ManagedWord\Plugin\Pull\Sql;
use ManagedWord\Plugin\Update\Statements;
use PHPUnit\Framework\TestCase;

/**
 * The restore point's reader: a dump in the export's own format (Pull\Export, Pull\Inserts, Pull\Sql::literal) read
 * back a statement at a time, exactly, whatever size the pieces come in; and its values read back from the statements
 * are the values written. The database round trip (export, restore, every table as before) is in the WordPress suite.
 */
final class StatementsTest extends TestCase {

	/** As mysqli's real_escape_string escapes, for a utf8mb4 connection. */
	private static function escape( string $v ): string {
		return strtr( $v, array( "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', '\\' => '\\\\', "'" => "\\'", '"' => '\\"', "\x1a" => '\\Z' ) );
	}

	/** The rows of the test table: id, a BIT, a binary value, text, a nullable float; generated columns aren't written. */
	private static function rows( bool $long_too = true ): array {
		$long = ! $long_too ? 'short' : str_repeat( "a long value; with 'quotes', \"doubles\", `ticks`, -- dashes, \\ backslashes and \n new lines.\r\n", 40000 ); // about 3.5 MB
		return array(
			array( '1', '5', "\x00\x01;'\x1a", 'plain', '1.2345678' ),
			array( '2', '0', '', '', null ),
			array( '-3', '255', null, "it's \"one\";\n-- not a comment\n/* nor this */", '-0.5' ),
			array( '4', '1', implode( array_map( 'chr', range( 0, 255 ) ) ), $long, '16777217' ),
			array( '5', '128', "\xff\xfe", "ü € 😀 `x`;", '0' ),
		);
	}

	private const TYPES = array( 'int(11)', 'bit(8)', 'varbinary(1000)', 'longtext', 'float' );

	/** A dump as the export writes one: its heading and SET lines, then a table's DROP, CREATE and multi-row INSERTs. */
	private static function dump( int $per_insert, bool $long_too = true ): array {
		$create = "CREATE TABLE `wp_mw_t``odd` (\n  `id` int(11) NOT NULL,\n  `flags` bit(8) DEFAULT NULL,\n  `b` varbinary(1000) DEFAULT NULL COMMENT 'it''s; binary',\n  `v` longtext,\n  `fl` float DEFAULT NULL,\n  `g` int GENERATED ALWAYS AS ((`id` * 2)) VIRTUAL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='semi;colon \"and\" `tick`'";
		$stmts  = array( 'SET NAMES utf8mb4', "SET TIME_ZONE='+00:00'", 'SET FOREIGN_KEY_CHECKS=0', 'SET UNIQUE_CHECKS=0', "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'", 'DROP TABLE IF EXISTS `wp_mw_t``odd`', $create );
		$head   = 'INSERT INTO `wp_mw_t``odd` (`id`,`flags`,`b`,`v`,`fl`) VALUES' . "\n";
		foreach ( array_chunk( self::rows( $long_too ), $per_insert ) as $chunk ) {
			$tuples = array();
			foreach ( $chunk as $row ) {
				$vals = array();
				foreach ( $row as $i => $v ) {
					$vals[] = 0 === $i && null !== $v ? $v : Sql::literal( $v, self::TYPES[ $i ], static fn( string $s ): string => self::escape( $s ) );
				}
				$tuples[] = '(' . implode( ',', $vals ) . ')';
			}
			$stmts[] = $head . implode( ",\n", $tuples );
		}
		$text = "-- Managed Word restore point for upd_01JDX8E6K7M2Q8R4T6V0W2X4YZ; at 2026-12-01T18:00:00+00:00 -- 'odd\n";
		foreach ( $stmts as $i => $s ) {
			$text .= ( 6 === $i ? "\n" : '' ) . $s . ";\n";
		}
		return array( $text, $stmts );
	}

	private static function pieces( string $text, int $size ): \Generator {
		for ( $at = 0; $at < strlen( $text ); $at += $size ) {
			yield substr( $text, $at, $size );
		}
	}

	public function test_statements_come_back_exactly_whatever_the_pieces(): void {
		foreach ( array( 1, 2 ) as $per_insert ) {
			foreach ( array( 1, 2, 3, 7, 1000, 65536, 1048576, 0 ) as $size ) {
				[ $text, $stmts ] = self::dump( $per_insert, $size >= 1000 || 0 === $size ); // the value of megabytes in larger pieces
				$size           = $size ?: strlen( $text );
				$got = iterator_to_array( Statements::split( self::pieces( $text, $size ) ), false );
				$this->assertSame( count( $stmts ), count( $got ), "pieces of {$size}" );
				$this->assertTrue( $stmts === $got, "pieces of {$size}: every statement exactly" );
			}
		}
	}

	public function test_the_values_read_back_are_the_values_written(): void {
		[ $text ] = self::dump( 2 );
		$rows     = array();
		foreach ( Statements::split( self::pieces( $text, 4096 ) ) as $s ) {
			if ( str_starts_with( $s, 'INSERT INTO ' ) ) {
				array_push( $rows, ...self::tuples( substr( $s, strpos( $s, "VALUES\n" ) + 7 ) ) );
			}
		}
		$this->assertTrue( self::rows() === $rows, 'BIT, binary, NULL, quotes, new lines and a value of megabytes, each as written' );
	}

	public function test_a_dump_read_from_gzip_in_pieces(): void {
		[ $text, $stmts ] = self::dump( 1 );
		$file = tempnam( sys_get_temp_dir(), 'mw-dump-' );
		$gz   = new Gzip( $file, 'restore.sql.gz' );
		$gz->write( $text );
		$gz->close();
		$got = iterator_to_array( Statements::read( $file ), false );
		unlink( $file );
		$this->assertTrue( $stmts === $got );
	}

	public function test_a_dump_cut_off_part_way_is_refused(): void {
		[ $text ] = self::dump( 2 );
		foreach ( array( strpos( $text, "'it''s" ) + 3, strlen( $text ) - 3 ) as $at ) {
			try {
				iterator_to_array( Statements::split( self::pieces( substr( $text, 0, $at ), 512 ) ) );
				$this->fail( "a dump cut at {$at} was read as whole" );
			} catch ( Failure $e ) {
				$this->assertStringContainsString( 'part-way', $e->getMessage() );
			}
		}
	}

	public function test_a_statement_larger_than_the_limit_is_refused(): void {
		$this->expectException( Failure::class );
		iterator_to_array( Statements::split( self::pieces( "SELECT '" . str_repeat( 'x', 5000 ) . "';\n", 100 ), 1000 ) );
	}

	/**
	 * The tuples of an INSERT's VALUES, read back as values: NULL, numbers unquoted (BIT's), 0x hex (binary), quoted
	 * text with MySQL's escapes. Written here, apart from the reader, to show the statements are whole.
	 */
	private static function tuples( string $values ): array {
		$out = array();
		$i   = 0;
		$n   = strlen( $values );
		$row = null;
		while ( $i < $n ) {
			$c = $values[ $i ];
			if ( '(' === $c && null === $row ) {
				$row = array();
				++$i;
				continue;
			}
			if ( ')' === $c ) {
				$out[] = $row;
				$row   = null;
				++$i;
				continue;
			}
			if ( ',' === $c || "\n" === $c ) {
				++$i;
				continue;
			}
			if ( "'" === $c ) {
				$v = '';
				++$i;
				while ( "'" !== $values[ $i ] ) {
					if ( '\\' === $values[ $i ] ) {
						$v .= strtr( $values[ $i + 1 ], array( '0' => "\0", 'n' => "\n", 'r' => "\r", 'Z' => "\x1a" ) );
						$i += 2;
						continue;
					}
					$v .= $values[ $i++ ];
				}
				++$i;
				$row[] = $v;
				continue;
			}
			$len = strcspn( $values, ',)', $i );
			$tok = substr( $values, $i, $len );
			$i  += $len;
			$row[] = 'NULL' === $tok ? null : ( str_starts_with( $tok, '0x' ) ? hex2bin( substr( $tok, 2 ) ) : $tok );
		}
		return $out;
	}
}
