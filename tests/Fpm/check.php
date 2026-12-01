<?php
/**
 * Run by bin/check-fpm inside WordPress (WP-CLI), against the same site served by nginx and PHP-FPM: links the site,
 * asks for a pull over HTTP, and checks the answer came while the pull was still running, then that the pull finished
 * after it and streams. Exits non-zero on the first failure.
 */

use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Pull\Pull;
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
$keys    = array(
	array( 'key' => $care['key'], 'caller' => 'care', 'public' => $care['public'], 'ops' => array( 'site.link', 'site.get' ) ),
	array( 'key' => $backups['key'], 'caller' => 'backups', 'public' => $backups['public'], 'ops' => array( 'pull.create', 'pull.get', 'pull.delete' ) ),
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
echo 'pull.delete: ' . ( $del['result']['outcome'] ?? wp_json_encode( $del ) ) . "\nOK\n";
