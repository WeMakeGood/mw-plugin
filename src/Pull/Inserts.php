<?php
/** One table's multi-row INSERTs into the dump: ended at Export::PAGE rows or past Export::STATEMENT bytes. */

namespace ManagedWord\Plugin\Pull;

final class Inserts {

	private string $head;
	private string $buf = '';
	private int $rows   = 0;
	private \Closure $escape;

	/** @param resource|null $gz Null when only fingerprints are wanted. */
	public function __construct( private $gz, string $table, array $names, private array $types, \mysqli $db ) {
		$this->head   = 'INSERT INTO ' . Sql::name( $table ) . ' (' . implode( ',', array_map( array( Sql::class, 'name' ), $names ) ) . ") VALUES\n";
		$this->escape = static fn( string $v ): string => $db->real_escape_string( $v );
	}

	/** @param array<int, ?string> $row */
	public function add( array $row ): void {
		if ( null === $this->gz ) {
			return;
		}
		$vals = array();
		foreach ( $row as $i => $v ) {
			$vals[] = Sql::literal( $v, $this->types[ $i ], $this->escape );
		}
		$this->buf .= ( $this->rows ? ",\n" : '' ) . '(' . implode( ',', $vals ) . ')';
		if ( ++$this->rows >= Export::PAGE || strlen( $this->buf ) >= Export::STATEMENT ) {
			$this->flush();
		}
	}

	public function flush(): void {
		if ( $this->rows && null !== $this->gz ) {
			gzwrite( $this->gz, $this->head . $this->buf . ";\n" );
		}
		$this->buf  = '';
		$this->rows = 0;
	}
}
