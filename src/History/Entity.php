<?php
/**
 * What a thing on the site is called in the history (its entity), with no WordPress in it: post:<ID>, user:<ID>,
 * term:<ID>, comment:<ID>, link:<ID>, option:<name>, table:<name>, plugin:<slug>, theme:<slug>, mu-plugin:<name>,
 * code:<root>:<path>, file:<root>:<path>, wordpress, history. A row of WordPress's own tables is named for the object
 * it belongs to (a meta row for its object, with the part meta:<key>), so a row a release or drift.get names and a write
 * the site's hooks saw are found under the same entity. Holds no rules about what any of it means.
 */

namespace ManagedWord\Plugin\History;

final class Entity {

	const LENGTH = 191;

	/** WordPress's object tables (without the prefix) => the entity they name, and the column naming it. */
	const OBJECTS = array(
		'posts'    => array( 'post', 'ID' ),
		'users'    => array( 'user', 'ID' ),
		'comments' => array( 'comment', 'comment_ID' ),
		'terms'    => array( 'term', 'term_id' ),
		'links'    => array( 'link', 'link_id' ),
	);

	/** WordPress's meta tables => the entity their object is, and the column naming it. */
	const META = array(
		'postmeta'    => array( 'post', 'post_id' ),
		'usermeta'    => array( 'user', 'user_id' ),
		'commentmeta' => array( 'comment', 'comment_id' ),
		'termmeta'    => array( 'term', 'term_id' ),
	);

	/** Every table of WordPress's own a hook records (without the prefix): its writes never count as a plugin table's. */
	const HOOKED = array( 'posts', 'postmeta', 'options', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'users', 'usermeta', 'comments', 'commentmeta', 'links' );

	/** An entity's kind: its part before the first colon. */
	public static function kind( string $entity ): string {
		$i = strpos( $entity, ':' );
		return false === $i ? $entity : substr( $entity, 0, $i );
	}

	/** An entity no longer than the column holds: a long one keeps its start and a hash of the whole. */
	public static function fit( string $entity ): string {
		if ( mb_strlen( $entity ) <= self::LENGTH ) {
			return $entity;
		}
		return mb_substr( $entity, 0, self::LENGTH - 17 ) . '~' . substr( hash( 'sha256', $entity ), 0, 16 );
	}

	/**
	 * What a row is in the history: [ entity, how an entry is matched to it ]. The match is null (any entry of the
	 * entity), 'columns' (an entry that wrote a column of the object, or made or removed it), or a part (meta:<key>) or
	 * a part's start (terms:) the entry must have written. Null when the row's object can't be told (a meta row or an
	 * option without its values).
	 *
	 * @param ?array<string, ?string> $values The row's stored values, when known.
	 * @return ?array{0: string, 1: ?string}
	 */
	public static function row( string $table, string $key, ?array $values ): ?array {
		if ( isset( self::OBJECTS[ $table ] ) ) {
			return ctype_digit( $key ) ? array( self::OBJECTS[ $table ][0] . ':' . $key, 'columns' ) : null;
		}
		if ( isset( self::META[ $table ] ) ) {
			[ $type, $col ] = self::META[ $table ];
			$id             = (string) ( $values[ $col ] ?? '' );
			return ctype_digit( $id ) && isset( $values['meta_key'] ) ? array( "{$type}:{$id}", 'meta:' . Entry::part( (string) $values['meta_key'] ) ) : null;
		}
		if ( 'options' === $table ) {
			return isset( $values['option_name'] ) ? array( self::fit( 'option:' . $values['option_name'] ), null ) : null;
		}
		if ( 'term_taxonomy' === $table ) {
			$id = (string) ( $values['term_id'] ?? '' );
			return ctype_digit( $id ) ? array( "term:{$id}", 'columns' ) : null;
		}
		if ( 'term_relationships' === $table ) {
			$k  = json_decode( $key, true );
			$id = is_array( $k ) ? (string) ( $k[0] ?? '' ) : (string) ( $values['object_id'] ?? '' );
			return ctype_digit( $id ) ? array( "post:{$id}", 'terms:' ) : null;
		}
		return array( self::fit( "table:{$table}" ), null );
	}

	/** Whether an entry (its parts, how many more, its action) touched a row matched as row() says. */
	public static function matches( ?string $match, array $parts, int $more, string $action ): bool {
		if ( null === $match || $more > 0 || 'update' !== $action ) {
			return true; // the whole thing, or one made or removed, or parts beyond those kept that may include it
		}
		foreach ( $parts as $p ) {
			if ( 'columns' === $match ? ! str_contains( $p, ':' ) : ( str_ends_with( $match, ':' ) ? str_starts_with( $p, $match ) : $p === $match ) ) {
				return true;
			}
		}
		return 'columns' === $match && ! $parts;
	}

	/**
	 * A code folder or file a release changes ("root:path", as its target): plugins, themes and must-use plugins by
	 * their own names, WordPress's own files as wordpress, anything else as code:<root>:<path>.
	 *
	 * @return array{0: string, 1: ?string} [ entity, the part: a file's path inside a plugin or theme, or null ]
	 */
	public static function code( string $target ): array {
		[ $root, $path ] = array_pad( explode( ':', $target, 2 ), 2, '' );
		if ( 'wordpress' === $root ) {
			return array( 'wordpress', 'file:' . $path );
		}
		if ( 'content' === $root && preg_match( '#^(plugins|themes|mu-plugins)/([^/]+)(?:/(.+))?$#', $path, $m ) ) {
			$kind = array( 'plugins' => 'plugin', 'themes' => 'theme', 'mu-plugins' => 'mu-plugin' )[ $m[1] ];
			$name = 'mu-plugin' === $kind ? preg_replace( '/\.php$/', '', $m[2] ) : $m[2];
			return array( self::fit( "{$kind}:{$name}" ), isset( $m[3] ) ? Entry::part( 'file:' . $m[3] ) : null );
		}
		return array( self::fit( "code:{$root}:{$path}" ), null );
	}

	/** A file a release changes ("root:path"): what code() names when it's code, file:<root>:<path> otherwise. */
	public static function file( string $target ): array {
		[ $root, $path ] = array_pad( explode( ':', $target, 2 ), 2, '' );
		if ( 'wordpress' === $root || ( 'content' === $root && preg_match( '#^(plugins|themes|mu-plugins)/#', $path ) ) ) {
			return self::code( $target );
		}
		return array( self::fit( "file:{$root}:{$path}" ), null );
	}

	/** A plugin's slug from its file (akismet/akismet.php: akismet; hello.php: hello). */
	public static function plugin( string $file ): string {
		$dir = dirname( str_replace( '\\', '/', $file ) );
		return '.' === $dir ? (string) preg_replace( '/\.php$/', '', basename( $file ) ) : explode( '/', $dir )[0];
	}

	/**
	 * Which parts of an object's row differ between two sets of its values (its columns' names, never their values).
	 *
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 * @return string[]
	 */
	public static function changed( array $before, array $after ): array {
		$out = array();
		foreach ( $after as $c => $v ) {
			if ( ! array_key_exists( $c, $before ) || (string) $before[ $c ] !== (string) $v || ( null === $before[ $c ] ) !== ( null === $v ) ) {
				$out[] = (string) $c;
			}
		}
		foreach ( $before as $c => $v ) {
			if ( ! array_key_exists( $c, $after ) ) {
				$out[] = (string) $c;
			}
		}
		return $out;
	}
}
