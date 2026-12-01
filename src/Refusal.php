<?php
/** An operation that can't be done now, or at all, with the reason in our terms (busy, home_changed, bad_code…). */

namespace ManagedWord\Plugin;

final class Refusal extends \RuntimeException {
	public function __construct( public string $refused, string $why ) {
		parent::__construct( $why );
	}
}
