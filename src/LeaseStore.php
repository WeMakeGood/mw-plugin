<?php
/** Where the site's lease is kept: one row, read, added if absent, or replaced only if unchanged. */

namespace ManagedWord\Plugin;

interface LeaseStore {
	/** @return ?array{holder: string, op: string, until: int} */
	public function read(): ?array;
	public function add( array $lease ): bool;
	public function replace( array $old, array $new ): bool;
	public function remove( array $old ): bool;
}
