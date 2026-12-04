<?php
/**
 * The operations this plugin answers: each with the callers it may ever be allowed to, and its handler. A caller's
 * key names the operations it's allowed; a key can never be allowed an operation its caller isn't listed for here, so
 * only Backups and hosting (loading a move's copy into the new install) can ever restore, and only hosting can pause a
 * site.
 */

namespace ManagedWord\Plugin;

final class Ops {

	/** @var array<string, array{callers: string[], run: callable}> */
	private array $ops = array();

	/** @param string[] $callers */
	public function add( string $op, array $callers, callable $run ): void {
		$this->ops[ $op ] = array( 'callers' => $callers, 'run' => $run );
	}

	public function has( string $op ): bool {
		return isset( $this->ops[ $op ] );
	}

	public function allows( string $op, string $caller ): bool {
		return isset( $this->ops[ $op ] ) && in_array( $caller, $this->ops[ $op ]['callers'], true );
	}

	/**
	 * @param array<string,mixed> $args
	 * @param array<string,mixed> $request The whole verified request (who called, as whom).
	 * @return array<string,mixed>
	 */
	public function run( string $op, array $args, array $request ): array {
		return ( $this->ops[ $op ]['run'] )( $args, $request );
	}

	/** @return string[] */
	public function names(): array {
		return array_keys( $this->ops );
	}
}
