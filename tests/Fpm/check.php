<?php
/**
 * Run by bin/check-fpm inside WordPress (WP-CLI), against the same site served by nginx and PHP-FPM: links the site,
 * asks for a pull over HTTP, and checks the answer came while the pull was still running, then that the pull finished
 * after it and streams. Then a release: made, its file pushed through stream.php (SHORTINIT) and the fallback route,
 * applied, and undone by a second release, all over HTTP. Exits non-zero on the first failure.
 */

use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Pull\Pull;
use ManagedWord\Plugin\Stream\Push;
use ManagedWord\Plugin\Stream\Stream;

$base = 'http://mw-fpm-nginx';
$fail = static function ( string $why ): void {
	fwrite( STDERR, "FAIL: {$why}\n" );
	exit( 1 );
};
$pair = static function (): array {
	$kp = sodium_crypto_sign_keypair();
	return array( 'secret' => sodium_crypto_sign_secretkey( $kp ), 'public' => base64_encode( sodium_crypto_sign_publickey( $kp ) ) );
};
$post = static function ( string $url, string $body, array $headers ): array {
	$c = curl_init( $url );
	curl_setopt_array( $c, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120 ) );
	$t0   = microtime( true );
	$out  = (string) curl_exec( $c );
	$code = (int) curl_getinfo( $c, CURLINFO_RESPONSE_CODE );
	curl_close( $c );
	return array( $code, $out, microtime( true ) - $t0 );
};
$site = 'site_01JDX4A9R2T6Y8B3N5C7D1E0FG';
$send = static function ( string $op, array $args, array $key, bool $with_site = true ) use ( $post, $base, $site ): array {
	$body = (string) wp_json_encode( array_filter( array( 'site' => $with_site ? $site : null, 'op' => $op, 'args' => (object) $args, 'at' => time(), 'nonce' => bin2hex( random_bytes( 16 ) ) ), static fn( $v ) => null !== $v ) );
	[ $code, $out, $secs ] = $post( "{$base}/?rest_route=/managedword/v1/request", $body, array( 'Content-Type: application/json', "X-MW-Key: {$key['key']}", 'X-MW-Signature: ' . base64_encode( sodium_crypto_sign_detached( $body, $key['secret'] ) ) ) );
	return array( $code, json_decode( $out, true ), $secs, $out );
};

$care    = array( 'key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WZ' ) + $pair();
$backups = array( 'key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WV' ) + $pair();
$staging = array( 'key' => 'key_01JDX7K2M4N6P8Q0R2S4T6V8WX' ) + $pair();
$keys    = array(
	array( 'key' => $care['key'], 'caller' => 'care', 'public' => $care['public'], 'ops' => array( 'site.link', 'site.get' ) ),
	array( 'key' => $backups['key'], 'caller' => 'backups', 'public' => $backups['public'], 'ops' => array( 'pull.create', 'pull.get', 'pull.delete' ) ),
	array( 'key' => $staging['key'], 'caller' => 'staging', 'public' => $staging['public'], 'ops' => array( 'release.create', 'release.get', 'release.apply' ) ),
);
$GLOBALS['wpdb']->query( 'DELETE FROM ' . $GLOBALS['wpdb']->prefix . 'mw_keys' ); // an earlier run's keys and link
delete_option( Link::OPTION );
[ $code, $linked, , $raw ] = $send( 'site.link', array( 'code' => Link::new_code( time() ), 'for' => 'care', 'keys' => $keys ), $care );
200 === $code || $fail( "site.link answered {$code}: {$raw}" );
[ $code, $sapi ] = $post( "{$base}/wp-content/plugins/managedword/tests/Fpm/sapi.php", '', array() );
'fpm-fcgi' === trim( $sapi ) || $fail( "the site isn't served by PHP-FPM ({$sapi})" );
echo "served by: fpm-fcgi\n";

[ $code, $made, $secs, $raw ] = $send( 'pull.create', array( 'level' => 'backup' ), $backups );
200 === $code || $fail( "pull.create answered {$code}: {$raw}" );
$id = $made['result']['pull'];
'running' === $made['result']['state'] || $fail( "pull.create answered {$made['result']['state']}, not running" );
wp_cache_flush();
$state = Pull::record( $id )['state'] ?? 'none';
printf( "pull.create answered running in %.2f s; the record then said: %s\n", $secs, $state );
'running' === $state || $fail( 'the pull had already ended when its answer arrived' );

$t0 = microtime( true );
do {
	usleep( 250000 );
	[ , $got ] = $send( 'pull.get', array( 'pull' => $id ), $backups );
	$state     = $got['result']['state'] ?? 'refused: ' . ( $got['refused'] ?? '?' );
} while ( 'running' === $state && microtime( true ) - $t0 < 120 );
printf( "pull.get: %s after %.1f s more\n", $state, microtime( true ) - $t0 );
'ready' === $state || $fail( 'the pull didn\'t finish after its answer: ' . wp_json_encode( $got ) );

$req = (string) wp_json_encode( array( 'pull' => $id, 'list' => 'pull', 'want' => array( array( 2, 2 ) ) ) );
[ $code, $answer ] = $post( "{$base}/wp-content/plugins/managedword/stream.php", $req, array( "X-MW-Token: {$got['result']['token']}" ) );
str_starts_with( $answer, Stream::MAGIC ) && str_contains( $answer, '{"end":{}}' ) || $fail( "stream.php under PHP-FPM answered {$code}: " . substr( $answer, 0, 200 ) );
$start    = strpos( $answer, "\n", strlen( Stream::MAGIC ) ) + 1;
$manifest = substr( $answer, $start, $got['result']['files']['manifest.json']['size'] );
hash( 'sha256', $manifest ) === $got['result']['files']['manifest.json']['sha256'] || $fail( 'the streamed manifest differs' );
echo "stream.php under PHP-FPM: manifest.json byte-identical\n";
[ , $del ] = $send( 'pull.delete', array( 'pull' => $id ), $backups );
echo 'pull.delete: ' . ( $del['result']['outcome'] ?? wp_json_encode( $del ) ) . "\n";

// A release: its manifest pushed as unit 0, then one new upload pushed in two requests (stream.php, then the
// fallback route), applied; then undone by a second release.
$make = static function ( array $manifest ) use ( $send, $staging, $fail ): array {
	$rel  = \ManagedWord\Plugin\Ids::make( 'rel' );
	$json = (string) wp_json_encode( $manifest );
	$sum  = array( 'size' => strlen( $json ), 'sha256' => hash( 'sha256', $json ), 'rows' => count( $manifest['rows'] ?? array() ), 'files' => count( $manifest['files'] ?? array() ), 'code' => count( $manifest['code'] ?? array() ) );
	[ $code, $made, , $raw ] = $send( 'release.create', array( 'release' => $rel, 'summary' => $sum ), $staging );
	200 === $code || $fail( "release.create answered {$code}: {$raw}" );
	return array( $rel, $made['result']['token'], $json );
};
$push = static function ( string $url, string $rel, string $token, int $n, int $offset, string $part ) use ( $post ): array {
	$body = Push::MAGIC . wp_json_encode( array( 'push' => array( 'release' => $rel ) ) ) . "\n" . wp_json_encode( array( 'part' => array( 'n' => $n, 'offset' => $offset, 'length' => strlen( $part ) ) ) ) . "\n" . $part . wp_json_encode( array( 'sum' => array( 'crc32' => hash( 'crc32b', $part ) ) ) ) . "\n{\"end\":{}}\n";
	return $post( $url, $body, array( "X-MW-Token: {$token}", 'Content-Type: ' . Stream::TYPE ) );
};
$direct   = "{$base}/wp-content/plugins/managedword/stream.php";
$fallback = "{$base}/?rest_route=/managedword/v1/stream";
$bytes    = str_repeat( "a release's file\n", 4000 );
$path     = 'mw-fpm-check/' . bin2hex( random_bytes( 4 ) ) . '.txt';
[ $rel, $token, $json ] = $make( array( 'files' => array( array( 'n' => 1, 'root' => 'uploads', 'path' => $path, 'op' => 'put', 'expect' => 'absent', 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ), 'mode' => '0644' ) ) ) );
[ $code, $answer ] = $push( $direct, $rel, $token, 0, 0, $json );
str_contains( $answer, '"have":{"n":0,' ) && str_contains( $answer, '"complete":true' ) || $fail( "the manifest's push to stream.php answered {$code}: " . substr( $answer, 0, 300 ) );
[ $code, $got, , $raw ] = $send( 'release.get', array( 'release' => $rel ), $staging );
true === ( $got['result']['manifest']['checked'] ?? null ) || $fail( "release.get didn't check the manifest ({$code}): {$raw}" );
$half = intdiv( strlen( $bytes ), 2 );
[ $code, $answer ] = $push( $direct, $rel, $token, 1, 0, substr( $bytes, 0, $half ) );
str_contains( $answer, '"have":{"n":1,"offset":' . $half . ',' ) || $fail( "a push to stream.php under PHP-FPM answered {$code}: " . substr( $answer, 0, 300 ) );
[ $code, $answer ] = $push( $fallback, $rel, $token, 1, $half, substr( $bytes, $half ) );
str_contains( $answer, '"complete":true' ) || $fail( "a push to the fallback route answered {$code}: " . substr( $answer, 0, 300 ) );
echo "push of the manifest and a file through stream.php and the fallback route: complete\n";
[ $code, $applied, , $raw ] = $send( 'release.apply', array( 'release' => $rel ), $staging );
'applied' === ( $applied['result']['state'] ?? '' ) || $fail( "release.apply answered {$code}: {$raw}" );
$file = wp_upload_dir( null, false )['basedir'] . '/' . $path;
clearstatcache();
is_file( $file ) && hash_file( 'sha256', $file ) === hash( 'sha256', $bytes ) || $fail( 'the released file is not in place, whole' );
// Undone as a new release (undoing a live release is a release like any other): the file deleted.
[ $undo, $token, $json ] = $make( array( 'files' => array( array( 'n' => 1, 'root' => 'uploads', 'path' => $path, 'op' => 'delete', 'expect' => array( 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ) ) ) ) ) );
$push( $fallback, $undo, $token, 0, 0, $json );
[ $code, $back, , $raw ] = $send( 'release.apply', array( 'release' => $undo ), $staging );
'applied' === ( $back['result']['state'] ?? '' ) || $fail( "the undo's release.apply answered {$code}: {$raw}" );
clearstatcache();
is_file( $file ) && $fail( 'the undone file is still there' );
echo "release.apply under PHP-FPM: applied, then undone by a new release\nOK\n";
