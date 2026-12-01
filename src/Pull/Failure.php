<?php
/**
 * Why a pull failed, as a code a caller can act on, beside the reason in words. Whether trying again later could
 * succeed (passes) follows from the code:
 *   site_changed  an operation changed the site while the pull ran: make a new pull             passes
 *   lease_lost    the pull lost the site's lease (it ran out, or another took it)               passes
 *   stopped       the pull stopped before it finished (a host's time limit, a crash)            passes
 *   read_cut_off  a read of a table was cut off part-way (a killed query, a statement limit)    passes
 *   write_failed  an output couldn't be written (the disk full, a folder gone or unwritable)   doesn't
 *   database      the database refused a query or a connection (a broken table, a bad record)  doesn't
 *   internal      anything else                                                                 doesn't
 * The codes that don't pass need someone to look: trying again unchanged would fail the same way.
 */

namespace ManagedWord\Plugin\Pull;

final class Failure extends \RuntimeException {

	const PASSES = array(
		'site_changed' => true,
		'lease_lost'   => true,
		'stopped'      => true,
		'read_cut_off' => true,
		'write_failed' => false,
		'database'     => false,
		'internal'     => false,
	);

	public function __construct( public string $kind, string $why, ?\Throwable $previous = null ) {
		parent::__construct( $why, 0, $previous );
	}

	/** A failure's code: its own, or internal for anything not raised as a Failure. */
	public static function code( \Throwable $e ): string {
		return $e instanceof self ? $e->kind : 'internal';
	}

	public static function passes( string $code ): bool {
		return self::PASSES[ $code ] ?? false;
	}
}
