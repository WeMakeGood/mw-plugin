<?php
/** An operation that can't be done now, or at all, with the reason in our terms (busy, home_changed, bad_code…). */

namespace ManagedWord\Plugin;

final class Refusal extends \RuntimeException {
	/** @param array<string,mixed> $more What else the refusal says (blocked_by: the release a site waits on). */
	public function __construct( public string $refused, string $why, public array $more = array() ) {
		parent::__construct( $why );
	}
}
