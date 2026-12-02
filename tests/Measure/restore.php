<?php
/**
 * How much memory a restore's files take, and how long, on a root of some size: a folder in the container's /tmp with
 * [files] files in folders of 1,000, its restore list (one line per file, in a restore's order), checked and made into
 * units as restore.get does (Lists), then the folder made exactly its list (Tree), with 1% of its files differing (put
 * from their pushed units) and a tenth as many again not listed (removed). Each step's PHP peak memory, under the
 * memory limit a small site has (128M; WP-CLI lifts PHP's, so it's set here). Not part of the plugin.
 *
 *   npx wp-env run cli wp eval-file wp-content/plugins/managedword/tests/Measure/restore.php [files]
 */

use ManagedWord\Plugin\Restore\Env;
use ManagedWord\Plugin\Restore\Lists;
use ManagedWord\Plugin\Restore\Tree;
use ManagedWord\Plugin\Restore\Units;

ini_set( 'memory_limit', '128M' ); // phpcs:ignore WordPress.PHP.IniSet
$n    = (int) ( $args[0] ?? 100000 );
$base = '/tmp/mw-restore-measure';
exec( 'rm -rf ' . escapeshellarg( $base ) );
mkdir( "{$base}/root", 0755, true );
mkdir( "{$base}/in", 0700 );
$id   = 'rst_01JDXB2C4D6E8F0G2H4J6K8M0N';
$env  = Env::wordpress();
$st   = $env->store();
$st->remove( $id );
$st->add( array( 'release_id' => $id, 'owner_key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV', 'state' => 'applying', 'kind' => 'restore', 'manifest_hash' => str_repeat( 'a', 64 ), 'units' => '[]', 'created' => gmdate( 'Y-m-d H:i:s' ) ) );

// The root and its list, written in the list's order (names zero-padded, so byte order is number order).
$t0   = microtime( true );
$list = fopen( "{$base}/list", 'wb' );
$diff = 0;
for ( $i = 0; $i < $n; $i++ ) {
	$dir  = sprintf( 'd%04d', intdiv( $i, 1000 ) );
	$path = sprintf( '%s/f%06d.txt', $dir, $i );
	$want = "file {$i}\n";
	if ( 0 === $i % 1000 ) {
		mkdir( "{$base}/root/{$dir}" );
		file_put_contents( "{$base}/root/{$dir}/zz-unlisted-a.txt", 'not listed' ); // and a tenth as many again, below
	}
	file_put_contents( "{$base}/root/{$path}", 0 === $i % 100 ? "differs {$i}\n" : $want );
	if ( 0 === $i % 10 ) {
		file_put_contents( "{$base}/root/{$dir}/f{$i}-unlisted.txt", 'not listed' );
	}
	if ( 0 === $i % 100 ) {
		file_put_contents( "{$base}/in/6.{$i}", $want ); // its pushed unit
		++$diff;
	}
	fwrite( $list, json_encode( array( $path, strlen( $want ), hash( 'sha256', $want ), '0644' ) ) . "\n" );
}
fclose( $list );
printf( "PHP %s, memory_limit %s; %d files listed, %d differing, %d not listed; made in %.1f s\n", PHP_VERSION, ini_get( 'memory_limit' ), $n, $diff, intdiv( $n, 10 ) + intdiv( $n + 999, 1000 ), microtime( true ) - $t0 );

$measure = static function ( string $what, callable $fn ): void {
	gc_collect_cycles();
	memory_reset_peak_usage();
	$was = memory_get_usage();
	$t0  = microtime( true );
	$fn();
	printf( "%-34s %.1f s, peak memory %.1f MiB above the start (%.1f MiB in all)\n", $what, microtime( true ) - $t0, ( memory_get_peak_usage() - $was ) / 1048576, memory_get_peak_usage() / 1048576 );
};
$measure( 'the list checked (Lists::scan):', static function () use ( $base, $n ): void {
	$p = Lists::scan( "{$base}/list", 'content', $n, null );
	null === $p || WP_CLI::error( $p['why'] );
} );
$measure( 'its units written (one transaction):', static function () use ( $st, $id, $base ): void {
	$st->transaction( static fn() => $st->add_units( $id, ( static function () use ( $base ) {
		foreach ( Lists::read( "{$base}/list" ) as $e ) {
			yield array( 'n' => 6, 'f' => $e['f'], 'size' => $e['size'], 'sha256' => $e['sha256'] );
		}
	} )() ) );
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE {$GLOBALS['wpdb']->prefix}mw_release_units SET have = size, complete = 1 WHERE release_id = %s AND f % 100 = 0", $id ) );
} );
$measure( 'the root made exactly its list:', static function () use ( $st, $id, $base ): void {
	( new Tree( 'content', "{$base}/root", "{$base}/list", 6, "{$base}/in", new Units( $st, $id, 6 ), array(), array(), array(), static function (): void {} ) )->sync();
} );
$left = (int) trim( (string) shell_exec( 'find ' . escapeshellarg( "{$base}/root" ) . ' -type f | wc -l' ) );
$bad  = (int) trim( (string) shell_exec( 'grep -rl differs ' . escapeshellarg( "{$base}/root" ) . ' | wc -l' ) );
printf( "files on the root now: %d (listed: %d); differing still: %d\n", $left, $n, $bad );
$st->remove( $id );
$env->close();
exec( 'rm -rf ' . escapeshellarg( $base ) );
