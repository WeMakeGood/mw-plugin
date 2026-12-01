<?php
namespace ManagedWord\Tests\Unit;

use ManagedWord\Plugin\Contracts;
use PHPUnit\Framework\TestCase;

final class ContractsTest extends TestCase {

	public function test_every_contract_has_its_title_and_description_and_its_examples_pass_and_fail_as_they_say(): void {
		$dir = dirname( __DIR__, 2 ) . '/contracts';
		$c   = new Contracts( $dir );
		$this->assertNotEmpty( $c->names() );
		foreach ( $c->names() as $name ) {
			$schema = json_decode( (string) file_get_contents( "{$dir}/{$name}.schema.json" ), true );
			$this->assertSame( basename( $name ), $schema['title'], "{$name}: title" );
			$this->assertNotEmpty( $schema['description'], "{$name}: description" );
			$examples = glob( "{$dir}/{$name}.examples/*.json" );
			$this->assertNotEmpty( preg_grep( '#/valid-#', $examples ), "{$name}: a valid example" );
			$this->assertNotEmpty( preg_grep( '#/invalid-#', $examples ), "{$name}: an invalid example" );
			foreach ( $examples as $f ) {
				$r = $c->check( $name, json_decode( (string) file_get_contents( $f ) ) );
				$this->assertSame( str_contains( basename( $f ), 'valid-' ) && ! str_starts_with( basename( $f ), 'invalid-' ), $r['ok'], "{$name}/" . basename( $f ) . ': ' . $r['errors'] );
			}
		}
	}

	/**
	 * Ajv's strictRequired, which Core keeps on: every subschema that requires a property declares it in its own
	 * properties (inside if, then, else, allOf and the rest too), even if only as true.
	 */
	public function test_every_required_property_is_declared_where_it_is_required(): void {
		$dir = dirname( __DIR__, 2 ) . '/contracts';
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		$bad = array();
		$walk = static function ( $node, string $at ) use ( &$walk, &$bad ): void {
			if ( ! is_array( $node ) ) {
				return;
			}
			if ( isset( $node['required'] ) && is_array( $node['required'] ) && ! array_is_list( $node ) ) {
				foreach ( $node['required'] as $name ) {
					if ( ! array_key_exists( $name, (array) ( $node['properties'] ?? array() ) ) ) {
						$bad[] = "{$at}: {$name}";
					}
				}
			}
			foreach ( $node as $k => $v ) {
				$walk( $v, "{$at}/{$k}" );
			}
		};
		foreach ( $it as $f ) {
			if ( str_ends_with( (string) $f, '.schema.json' ) ) {
				$walk( json_decode( (string) file_get_contents( (string) $f ), true ), substr( (string) $f, strlen( $dir ) + 1 ) . '#' );
			}
		}
		$this->assertSame( array(), $bad );
	}
}
