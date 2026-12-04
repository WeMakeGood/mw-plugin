<?php
/**
 * Linking this site to Managed Word.
 *
 * The site's admin shows a one-time code (Admin), which the owner enters in their account. Care, or hosting for a
 * move, then sends site.link with that code and the public keys of the pieces allowed to call the site. The code
 * proves the request comes from someone the owner gave it to; it works once and expires in an hour.
 *
 * The link, not the domain, identifies the site. If the site's address changes from the one it was linked at (a copy
 * of the site elsewhere, or the site moving to a new domain), everything but site.get is refused until the owner links
 * it again with a new code, so a copy can never act as the site.
 */

namespace ManagedWord\Plugin;

final class Link {

	const OPTION      = 'mw_link';
	const CODE_OPTION = 'mw_link_code';
	const CODE_LIFE   = 3600;

	/** Crockford's base32, without letters easily misread. */
	const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	public static function register( Ops $ops ): void {
		$ops->add( 'site.link', array( 'care', 'hosting' ), array( self::class, 'link' ) );
	}

	/** The site's ID this plugin is linked to, or null. */
	public static function site(): ?string {
		$link = get_option( self::OPTION );
		return is_array( $link ) && isset( $link['site'] ) ? (string) $link['site'] : null;
	}

	/** @return ?array{site: string, linked: string, for: string, home: string} */
	public static function current(): ?array {
		$link = get_option( self::OPTION );
		return is_array( $link ) ? $link : null;
	}

	/** Whether the site's address is still the one it was linked at. */
	public static function home_changed(): bool {
		$link = self::current();
		return null !== $link && self::differs( (string) $link['home'], (string) home_url() );
	}

	/** Whether a site's address now differs from the one it was linked at (a scheme or a leading www. aside). */
	public static function differs( string $linked, string $home ): bool {
		return self::normal( $linked ) !== self::normal( $home );
	}

	/**
	 * Operations refused while the site's address differs from the one it was linked at. Removing a key never is: it only
	 * takes access away (a move's key is revoked on the new install after its address has become the domain).
	 */
	public static function refuses( string $op ): bool {
		return self::home_changed() && ! in_array( $op, array( 'site.get', 'site.link', 'key.delete' ), true );
	}

	/** A new one-time code, shown once; only its hash is kept. */
	public static function new_code( int $now ): string {
		$raw = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$raw .= self::ALPHABET[ random_int( 0, 31 ) ];
		}
		update_option( self::CODE_OPTION, array( 'hash' => hash( 'sha256', $raw ), 'until' => $now + self::CODE_LIFE ), false );
		return substr( $raw, 0, 4 ) . '-' . substr( $raw, 4 );
	}

	/** Whether a code is the one waiting, and unexpired; using it consumes it. */
	public static function use_code( string $code, int $now ): bool {
		$want = get_option( self::CODE_OPTION );
		$raw  = strtoupper( preg_replace( '/[^0-9A-Za-z]/', '', $code ) );
		if ( ! is_array( $want ) || $now > (int) $want['until'] || ! hash_equals( (string) $want['hash'], hash( 'sha256', $raw ) ) ) {
			return false;
		}
		delete_option( self::CODE_OPTION );
		return true;
	}

	/**
	 * site.link: checks the code, records the link at the site's current address, and stores the callers' keys.
	 *
	 * Linking for hosting (a move) a site already linked as this same site, at the address it was linked at, adds the
	 * keys given (replacing any with the same IDs) and keeps the others and the link as they are: a care site moving
	 * onto our hosting keeps care's keys. Any other link starts afresh, every key before it removed.
	 */
	public static function link( array $args, array $request ): array {
		if ( ! self::use_code( (string) $args['code'], time() ) ) {
			throw new Refusal( 'bad_code', 'The code is wrong, used, or older than an hour: make a new one in the site\'s admin.' );
		}
		$had  = self::current();
		$keep = 'hosting' === (string) $args['for'] && null !== $had && (string) $had['site'] === (string) $request['site'] && ! self::home_changed();
		if ( $keep ) {
			Keys::hosting_only( (array) $args['keys'], 'hosting' ); // the move's keys only, never another caller's replaced
		} else {
			Keys::clear();
		}
		Keys::put( (array) $args['keys'] );
		if ( ! $keep ) {
			update_option( self::OPTION, array(
				'site'   => (string) $request['site'],
				'linked' => gmdate( 'c' ),
				'for'    => (string) $args['for'],
				'home'   => (string) home_url(),
			), false );
		}
		// What the site runs, as site.link answers it: not whether it's paused or blocked (site.get says that).
		return array_diff_key( Site::report(), array_flip( array( 'paused', 'running', 'settle', 'blocked_by' ) ) );
	}

	private static function normal( string $url ): string {
		return strtolower( rtrim( (string) preg_replace( '#^https?://(www\.)?#i', '', $url ), '/' ) );
	}
}
