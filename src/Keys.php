<?php
/**
 * The public keys of the pieces allowed to call this site, each with the operations it's allowed, one row each in
 * {prefix}mw_keys (Schema). Care (or hosting, for a move) registers them when it links the site, and rotates or
 * removes them with a signed request.
 */

namespace ManagedWord\Plugin;

final class Keys {

	const ID_RE = '/^key_[0-7][0-9A-HJKMNP-TV-Z]{25}$/';

	public static function register( Ops $ops ): void {
		$ops->add( 'key.create', array( 'care', 'hosting' ), array( self::class, 'create' ) );
		$ops->add( 'key.delete', array( 'care', 'hosting' ), array( self::class, 'delete' ) );
	}

	/** @return array<string, array{key: string, caller: string, public: string, ops: string[], added: string}> */
	public static function all(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . Schema::keys() . ' ORDER BY key_id', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ $row['key_id'] ] = self::from_row( $row );
		}
		return $out;
	}

	public static function get( string $key_id ): ?array {
		global $wpdb;
		if ( ! preg_match( self::ID_RE, $key_id ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::keys() . ' WHERE key_id = %s', $key_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return is_array( $row ) ? self::from_row( $row ) : null;
	}

	/**
	 * Stores keys; each is allowed only operations its caller may ever have.
	 *
	 * @param array<int, array<string,mixed>> $keys
	 */
	public static function put( array $keys ): void {
		global $wpdb;
		$ops = Plugin::ops();
		foreach ( $keys as $k ) {
			$allowed = array_values( array_filter( (array) $k['ops'], static fn( $op ) => $ops->allows( (string) $op, (string) $k['caller'] ) ) );
			$wpdb->replace( Schema::keys(), array(
				'key_id'     => (string) $k['key'],
				'caller'     => (string) $k['caller'],
				'public_key' => (string) $k['public'],
				'ops'        => (string) wp_json_encode( $allowed ),
				'added'      => gmdate( 'Y-m-d H:i:s' ),
			) );
		}
	}

	/**
	 * Hosting adds only hosting's keys, and never under the ID of another caller's key (it can't replace care's, Staging's
	 * or Backups'). Refused otherwise; other callers pass.
	 *
	 * @param array<int, array<string,mixed>> $keys
	 */
	public static function hosting_only( array $keys, string $caller ): void {
		if ( 'hosting' !== $caller ) {
			return;
		}
		foreach ( $keys as $k ) {
			$had = self::get( (string) ( $k['key'] ?? '' ) );
			if ( 'hosting' !== ( $k['caller'] ?? null ) || ( null !== $had && 'hosting' !== $had['caller'] ) ) {
				throw new Refusal( 'not_allowed', 'Hosting adds only its own keys.' );
			}
		}
	}

	/** key.create: adds or replaces keys (a rotation is a new key, then the old one deleted). */
	public static function create( array $args, array $request ): array {
		self::hosting_only( (array) $args['keys'], (string) ( $request['caller'] ?? '' ) );
		self::put( (array) $args['keys'] );
		return array( 'keys' => array_keys( self::all() ) );
	}

	/**
	 * key.delete: removes keys. The key that signed this request can't remove itself, except hosting's: a move's key is
	 * the only key hosting holds for the site, and revoking it is how the move ends.
	 */
	public static function delete( array $args, array $request ): array {
		global $wpdb;
		foreach ( (array) $args['keys'] as $id ) {
			if ( $id === $request['key'] && 'hosting' !== ( $request['caller'] ?? '' ) ) {
				throw new Refusal( 'not_allowed', 'A key cannot remove itself.' );
			}
			// Hosting removes only hosting's keys (a move's): never care's, Staging's or Backups'.
			$k = self::get( (string) $id );
			if ( 'hosting' === ( $request['caller'] ?? '' ) && null !== $k && 'hosting' !== $k['caller'] ) {
				throw new Refusal( 'not_allowed', 'Hosting removes only its own keys.' );
			}
		}
		foreach ( (array) $args['keys'] as $id ) {
			$wpdb->delete( Schema::keys(), array( 'key_id' => (string) $id ) );
		}
		return array( 'keys' => array_keys( self::all() ) );
	}

	/** Every key removed: what ending care or a move does. */
	public static function clear(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Schema::keys() ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** A stored key's row as a key. @return array{key: string, caller: string, public: string, ops: string[], added: string} */
	public static function from_row( array $row ): array {
		$ops = json_decode( (string) $row['ops'], true );
		return array(
			'key'    => (string) $row['key_id'],
			'caller' => (string) $row['caller'],
			'public' => (string) $row['public_key'],
			'ops'    => is_array( $ops ) ? array_values( array_map( 'strval', $ops ) ) : array(),
			'added'  => gmdate( 'c', (int) strtotime( $row['added'] . ' UTC' ) ),
		);
	}
}
