<?php
/**
 * The public keys of the pieces allowed to call this site, each with the operations it's allowed. Care (or hosting,
 * for a move) registers them when it links the site, and rotates or removes them with a signed request.
 */

namespace ManagedWord\Plugin;

final class Keys {

	const OPTION = 'mw_keys';

	public static function register( Ops $ops ): void {
		$ops->add( 'key.create', array( 'care', 'hosting' ), array( self::class, 'create' ) );
		$ops->add( 'key.delete', array( 'care', 'hosting' ), array( self::class, 'delete' ) );
	}

	/** @return array<string, array{key: string, caller: string, public: string, ops: string[], added: string}> */
	public static function all(): array {
		$keys = get_option( self::OPTION, array() );
		return is_array( $keys ) ? $keys : array();
	}

	public static function get( string $key_id ): ?array {
		return self::all()[ $key_id ] ?? null;
	}

	/**
	 * Stores keys; each is allowed only operations its caller may ever have.
	 *
	 * @param array<int, array<string,mixed>> $keys
	 */
	public static function put( array $keys ): void {
		$all = self::all();
		$ops = Plugin::ops();
		foreach ( $keys as $k ) {
			$allowed = array_values( array_filter( (array) $k['ops'], static fn( $op ) => $ops->allows( (string) $op, (string) $k['caller'] ) ) );
			$all[ (string) $k['key'] ] = array(
				'key'    => (string) $k['key'],
				'caller' => (string) $k['caller'],
				'public' => (string) $k['public'],
				'ops'    => $allowed,
				'added'  => gmdate( 'c' ),
			);
		}
		update_option( self::OPTION, $all, false );
	}

	/** key.create: adds or replaces keys (a rotation is a new key, then the old one deleted). */
	public static function create( array $args, array $request ): array {
		self::put( (array) $args['keys'] );
		return array( 'keys' => array_keys( self::all() ) );
	}

	/** key.delete: removes keys. The key that signed this request can't remove itself. */
	public static function delete( array $args, array $request ): array {
		$all = self::all();
		foreach ( (array) $args['keys'] as $id ) {
			if ( $id === $request['key'] ) {
				throw new Refusal( 'not_allowed', 'A key cannot remove itself.' );
			}
			unset( $all[ $id ] );
		}
		update_option( self::OPTION, $all, false );
		return array( 'keys' => array_keys( $all ) );
	}

	/** Every key removed: what ending care or a move does. */
	public static function clear(): void {
		delete_option( self::OPTION );
	}
}
