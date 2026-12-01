<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Pull\Sql;
use PHPUnit\Framework\TestCase;

final class SqlTest extends TestCase {

	private function esc(): callable {
		return static fn( string $v ): string => str_replace( "'", "''", $v );
	}

	public function test_values_are_written_by_their_columns_type(): void {
		$e = $this->esc();
		$this->assertSame( 'NULL', Sql::literal( null, 'varchar(20)', $e ) );
		$this->assertSame( "'it''s'", Sql::literal( "it's", 'varchar(20)', $e ) );
		$this->assertSame( '34', Sql::literal( '34', 'bit(8)', $e ), 'a BIT column as an unquoted number' );
		$this->assertSame( '0x00ff', Sql::literal( "\x00\xff", 'varbinary(4)', $e ) );
		$this->assertSame( '0x0102', Sql::literal( "\x01\x02", 'longblob', $e ) );
		$this->assertSame( '0x0101', Sql::literal( "\x01\x01", 'point', $e ), 'spatial values as hex, as mysqldump --hex-blob' );
		$this->assertSame( "''", Sql::literal( '', 'blob', $e ) );
		$this->assertSame( '`a`+0 AS `a`', Sql::select( 'a', 'bit(1)' ) );
		$this->assertSame( '`we``ird`', Sql::select( 'we`ird', 'int' ) );
		$this->assertSame( '`f`+0e0 AS `f`', Sql::select( 'f', 'float unsigned' ), 'a FLOAT read as a double: its own text has only 6 digits' );
		$this->assertSame( '`d`', Sql::select( 'd', 'double' ) );
		$this->assertTrue( Sql::generated( 'VIRTUAL GENERATED' ) && Sql::generated( 'STORED GENERATED' ) && Sql::generated( 'PERSISTENT GENERATED' ) );
		$this->assertFalse( Sql::generated( 'DEFAULT_GENERATED' ), 'an expression default is an ordinary column' );
		$this->expectException( \UnexpectedValueException::class );
		Sql::literal( "\x22", 'bit(8)', $e );
	}

	public function test_a_key_bound_is_a_number_unquoted_so_a_bigint_never_compares_as_a_double(): void {
		$e = $this->esc();
		$this->assertSame( '9007199254740993', Sql::bound( '9007199254740993', 'bigint(20) unsigned', $e ) );
		$this->assertSame( "'9007199254740993'", Sql::bound( '9007199254740993', 'varchar(20)', $e ) );
	}

	public function test_the_keyset_predicate_for_one_two_and_three_columns(): void {
		$this->assertSame( '`id` > 5', Sql::after( array( 'id' ), array( '5' ) ) );
		$this->assertSame( "`a` >= 1 AND (`a` > 1 OR (`a` = 1 AND (`b` > 'x')))", Sql::after( array( 'a', 'b' ), array( '1', "'x'" ) ) );
		$this->assertSame( '`a` >= 1 AND (`a` > 1 OR (`a` = 1 AND (`b` > 2 OR (`b` = 2 AND (`c` > 3)))))', Sql::after( array( 'a', 'b', 'c' ), array( '1', '2', '3' ) ) );
	}

	/** Paging by the predicate reads every row once, in key order, whatever the page size and however the leading column repeats. */
	public function test_keyset_paging_reads_every_row_once_in_key_order(): void {
		$db = new \PDO( 'sqlite::memory:' );
		$db->exec( 'CREATE TABLE t (a INTEGER NOT NULL, b TEXT NOT NULL, c INTEGER NOT NULL, v TEXT, PRIMARY KEY (a, b, c))' );
		$want = array();
		foreach ( range( 1, 7 ) as $a ) {
			foreach ( array( 'x', "y'q", 'z' ) as $b ) {
				foreach ( range( 1, 3 ) as $c ) {
					$db->exec( "INSERT INTO t VALUES ({$a}, '" . str_replace( "'", "''", $b ) . "', {$c}, 'r')" );
					$want[] = array( (string) $a, $b, (string) $c );
				}
			}
		}
		usort( $want, static fn( $x, $y ) => array( (int) $x[0], $x[1], (int) $x[2] ) <=> array( (int) $y[0], $y[1], (int) $y[2] ) );
		$types = array( 'int', 'varchar(5)', 'int' );
		foreach ( array( 1, 2, 4, 7, 100 ) as $page ) {
			$got   = array();
			$where = '';
			do {
				$rows = $db->query( 'SELECT a, b, c FROM t' . $where . ' ORDER BY ' . Sql::order( array( 'a', 'b', 'c' ) ) . " LIMIT {$page}" )->fetchAll( \PDO::FETCH_NUM );
				foreach ( $rows as $r ) {
					$got[] = array_map( 'strval', $r );
				}
				if ( $rows ) {
					$last   = array_map( 'strval', end( $rows ) );
					$bounds = array_map( fn( $i ) => Sql::bound( $last[ $i ], $types[ $i ], $this->esc() ), array( 0, 1, 2 ) );
					$where  = ' WHERE ' . Sql::after( array( 'a', 'b', 'c' ), $bounds );
				}
			} while ( count( $rows ) === $page );
			$this->assertSame( $want, $got, "page size {$page}" );
		}
	}

	public function test_the_paging_key_is_the_primary_key_else_a_usable_unique_key_else_none(): void {
		$cols = array(
			'id'    => array( 'type' => 'bigint', 'nullable' => false, 'generated' => false ),
			'slug'  => array( 'type' => 'varchar(20)', 'nullable' => false, 'generated' => false ),
			'maybe' => array( 'type' => 'varchar(20)', 'nullable' => true, 'generated' => false ),
			'gen'   => array( 'type' => 'int', 'nullable' => false, 'generated' => true ),
			'f'     => array( 'type' => 'double', 'nullable' => false, 'generated' => false ),
			'kind'  => array( 'type' => "enum('zeta','alpha')", 'nullable' => false, 'generated' => false ),
			'tags'  => array( 'type' => "set('a','b')", 'nullable' => false, 'generated' => false ),
		);
		$ix = static fn( $name, $seq, $col, $unique = true, $sub = null ) => array( 'Key_name' => $name, 'Non_unique' => $unique ? '0' : '1', 'Seq_in_index' => (string) $seq, 'Column_name' => $col, 'Sub_part' => $sub );
		$this->assertSame( array( 'id', 'slug' ), Sql::key( array( $ix( 'u_slug', 1, 'slug' ), $ix( 'PRIMARY', 2, 'slug' ), $ix( 'PRIMARY', 1, 'id' ) ), $cols ) );
		$this->assertSame( array( 'slug' ), Sql::key( array( $ix( 'u_maybe', 1, 'maybe' ), $ix( 'u_slug', 1, 'slug' ) ), $cols ) );
		$this->assertNull( Sql::key( array( $ix( 'u_maybe', 1, 'maybe' ), $ix( 'u_gen', 1, 'gen' ), $ix( 'u_f', 1, 'f' ), $ix( 'u_pre', 1, 'slug', true, '5' ), $ix( 'k', 1, 'id', false ) ), $cols ) );
		// ORDER BY sorts an ENUM or SET by member number, but a bound compares it as a string: paging would skip rows.
		$this->assertNull( Sql::key( array( $ix( 'PRIMARY', 1, 'kind' ), $ix( 'PRIMARY', 2, 'id' ) ), $cols ) );
		$this->assertNull( Sql::key( array( $ix( 'u_tags', 1, 'tags' ) ), $cols ) );
	}

	public function test_a_rows_fingerprint_input_is_unambiguous_and_binary_safe(): void {
		$this->assertSame( 'N1:a0:', Sql::serial( array( null, 'a', '' ) ) );
		$this->assertNotSame( Sql::serial( array( 'ab', 'c' ) ), Sql::serial( array( 'a', 'bc' ) ) );
		$this->assertSame( "2:\x00\xff", Sql::serial( array( "\x00\xff" ) ) );
		$this->assertSame( '7', Sql::row_key( array( '7' ), array( 'int' ) ) );
		$this->assertSame( '["7","x"]', Sql::row_key( array( '7', 'x' ), array( 'int', 'varchar(3)' ) ) );
		$this->assertSame( '0x00ff', Sql::row_key( array( "\x00\xff" ), array( 'varbinary(2)' ) ) );
	}
}
