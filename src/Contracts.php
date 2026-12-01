<?php
/**
 * The contracts, checked at run time with the opis/json-schema the plugin ships (prefixed, so it can't clash with
 * another plugin's copy). A contract's name is its path under contracts/ without .schema.json (roles/live/pull.create.request);
 * every file's $id is indexed once, so one contract can refer to another by $id.
 */

namespace ManagedWord\Plugin;

use ManagedWord\Plugin\Vendor\Opis\JsonSchema\Errors\ErrorFormatter;
use ManagedWord\Plugin\Vendor\Opis\JsonSchema\Uri;
use ManagedWord\Plugin\Vendor\Opis\JsonSchema\Validator;

final class Contracts {

	private static ?Contracts $instance = null;

	private Validator $validator;

	/** @var array<string,string> name => $id */
	private array $ids = array();

	/** @var array<string,string> $id => file */
	private array $files = array();

	public static function get(): self {
		return self::$instance ??= new self( dirname( __DIR__ ) . '/contracts' );
	}

	public function __construct( string $dir ) {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			$path = (string) $f;
			if ( ! str_ends_with( $path, '.schema.json' ) || str_contains( $path, '.examples/' ) ) {
				continue;
			}
			$schema = json_decode( (string) file_get_contents( $path ) );
			if ( ! is_object( $schema ) || ! isset( $schema->{'$id'} ) ) {
				throw new \RuntimeException( "Contract without an \$id: {$path}" );
			}
			$name                          = substr( $path, strlen( $dir ) + 1, -strlen( '.schema.json' ) );
			$this->ids[ $name ]            = (string) $schema->{'$id'};
			$this->files[ $schema->{'$id'} ] = $path;
		}
		$this->validator = new Validator();
		$this->validator->setMaxErrors( 5 );
		$this->validator->resolver()->registerProtocol( 'https', function ( Uri $uri ) {
			$id = (string) $uri;
			$id = explode( '#', $id )[0];
			return isset( $this->files[ $id ] ) ? json_decode( (string) file_get_contents( $this->files[ $id ] ) ) : null;
		} );
	}

	public function has( string $name ): bool {
		return isset( $this->ids[ $name ] );
	}

	/** @return string[] */
	public function names(): array {
		$names = array_keys( $this->ids );
		sort( $names );
		return $names;
	}

	/**
	 * @param mixed $data Decoded JSON. JSON decoded as objects is checked as it is; PHP arrays are taken as json_encode
	 *                    would send them (a copy is made: pass objects for anything large).
	 * @return array{ok: bool, errors: string}
	 */
	public function check( string $name, $data ): array {
		if ( ! isset( $this->ids[ $name ] ) ) {
			throw new \InvalidArgumentException( "No contract named {$name}." );
		}
		if ( ! is_object( $data ) ) {
			$data = json_decode( (string) json_encode( $data ) );
		}
		$result = $this->validator->validate( $data, $this->ids[ $name ] );
		if ( $result->isValid() ) {
			return array( 'ok' => true, 'errors' => '' );
		}
		return array( 'ok' => false, 'errors' => (string) json_encode( ( new ErrorFormatter() )->format( $result->error() ), JSON_UNESCAPED_SLASHES ) );
	}
}
