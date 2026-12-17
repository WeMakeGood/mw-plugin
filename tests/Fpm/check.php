<?php
/**
 * Run by bin/check-fpm inside WordPress (WP-CLI), against the same site served by nginx and PHP-FPM: links the site,
 * asks for a pull over HTTP, and checks the answer came while the pull was still running, then that the pull finished
 * after it and streams. Then a release: made, its file pushed through stream.php (SHORTINIT) and the fallback route,
 * applied, and undone by a second release, all over HTTP. Then an update: a test plugin updated from v1 to v2 with
 * update.apply, whose own requests (through maintenance with its pass, its migration as an administrator, its checks)
 * PHP-FPM serves after the update resets its compiled code. Then a restore: a backup made from a pull, the site changed,
 * and the backup put back through restore.php (signed requests, pushes, the apply and its checks), all over HTTP. Then
 * a moved site's restore: a backup holding a .user.ini (Wordfence's) that prepends a file by the old server's path, which
 * PHP-FPM, reading it on every request (bin/check-fpm sets user_ini.cache_ttl to 0), must find pointing at this
 * server's file afterwards: the site answers, and the prepended file runs.
 * Exits non-zero on the first failure.
 */

use ManagedWord\Plugin\Link;
use ManagedWord\Plugin\Pull\OwnCode;
use ManagedWord\Plugin\Release\Manifest;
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
	array( 'key' => $backups['key'], 'caller' => 'backups', 'public' => $backups['public'], 'ops' => array( 'pull.create', 'pull.get', 'pull.delete', 'restore.create', 'restore.get', 'restore.apply' ) ),
	array( 'key' => $staging['key'], 'caller' => 'staging', 'public' => $staging['public'], 'ops' => array( 'release.create', 'release.get', 'release.apply', 'update.apply' ) ),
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
echo "release.apply under PHP-FPM: applied, then undone by a new release\n";

// An update: a test plugin at v1 updated to v2, whose migration (on admin_init) stores its version. The site can't
// reach its own address (wp-env's localhost:8888) from inside the PHP-FPM container, so a must-use plugin sends the
// update's own requests to nginx instead (the filter mw_update_loopback).
$slug   = 'mw-fpm-upd';
$folder = WP_PLUGIN_DIR . "/{$slug}";
$mu     = WPMU_PLUGIN_DIR . '/mw-fpm-loopback.php';
$was    = (array) get_option( 'active_plugins', array() );
$v      = static fn( int $n ): array => array(
	'mw-fpm-upd.php' => "<?php\n/**\n * Plugin Name: MW FPM update\n * Version: {$n}\n */\n" . ( $n > 1 ? "add_action( 'admin_init', static function () {\n\tif ( (int) get_option( 'mw_fpm_upd_db' ) < {$n} ) {\n\t\tupdate_option( 'mw_fpm_upd_db', '{$n}' );\n\t}\n} );\n" : '' ),
	'readme.txt'     => "v{$n}\n",
);
$clean = static function () use ( $folder, $mu, $was ): void {
	exec( 'rm -rf ' . escapeshellarg( $folder ) );
	@unlink( $mu ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	update_option( 'active_plugins', $was );
	delete_option( 'mw_fpm_upd_db' );
};
register_shutdown_function( $clean );
exec( 'rm -rf ' . escapeshellarg( $folder ) );
foreach ( $v( 1 ) as $path => $bytes ) {
	wp_mkdir_p( dirname( "{$folder}/{$path}" ) );
	file_put_contents( "{$folder}/{$path}", $bytes );
	touch( "{$folder}/{$path}", time() - 3600 );
}
update_option( 'mw_fpm_upd_db', '1' );
update_option( 'active_plugins', array_values( array_unique( array_merge( $was, array( 'managedword/managedword.php', "{$slug}/mw-fpm-upd.php" ) ) ) ) );
$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) . ( wp_parse_url( home_url( '/' ), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url( '/' ), PHP_URL_PORT ) : '' );
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents( $mu, "<?php\nadd_filter( 'mw_update_loopback', static function ( array \$to ): array {\n\treturn str_starts_with( \$to['url'], " . var_export( $home, true ) . " ) ? array( 'url' => 'http://mw-fpm-nginx' . substr( \$to['url'], " . strlen( $home ) . " ), 'headers' => \$to['headers'] + array( 'Host' => " . var_export( substr( $home, strpos( $home, '//' ) + 2 ), true ) . " ) ) : \$to;\n} );\n" );
$files = $v( 2 );
$list  = array();
$sums  = array();
foreach ( $files as $path => $bytes ) {
	$list[]        = array( 'path' => $path, 'size' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ), 'mode' => '0644' );
	$sums[ $path ] = hash( 'sha256', $bytes );
}
$manifest = array( 'code' => array( array( 'n' => 1, 'root' => 'content', 'path' => "plugins/{$slug}", 'op' => 'replace', 'expect' => OwnCode::hash( $folder )['hash'], 'hash' => Manifest::hash( $sums ), 'files' => $list ) ) );
$json     = (string) wp_json_encode( $manifest );
$upd      = \ManagedWord\Plugin\Ids::make( 'upd' );
[ $code, $made, , $raw ] = $send( 'release.create', array( 'release' => $upd, 'kind' => 'update', 'summary' => array( 'size' => strlen( $json ), 'sha256' => hash( 'sha256', $json ), 'rows' => 0, 'files' => 0, 'code' => 1 ), 'items' => array( array( 'kind' => 'plugin', 'slug' => $slug, 'from' => '1', 'to' => '2' ) ) ), $staging );
200 === $code || $fail( "the update's release.create answered {$code}: {$raw}" );
$token = $made['result']['token'];
$push( $direct, $upd, $token, 0, 0, $json );
[ $code, $got, , $raw ] = $send( 'release.get', array( 'release' => $upd ), $staging );
'created' === ( $got['result']['state'] ?? '' ) && true === ( $got['result']['manifest']['checked'] ?? null ) || $fail( "the update's manifest wasn't taken ({$code}): {$raw}" );
count( $got['result']['push']['units'] ) === 1 + count( $files ) || $fail( "the update's units: {$raw}" );
$push_f = static function ( int $f, string $bytes ) use ( $post, $direct, $upd, $token ): array {
	$body = Push::MAGIC . wp_json_encode( array( 'push' => array( 'release' => $upd ) ) ) . "\n" . wp_json_encode( array( 'part' => array( 'n' => 1, 'f' => $f, 'offset' => 0, 'length' => strlen( $bytes ) ) ) ) . "\n" . $bytes . wp_json_encode( array( 'sum' => array( 'crc32' => hash( 'crc32b', $bytes ) ) ) ) . "\n{\"end\":{}}\n";
	return $post( $direct, $body, array( "X-MW-Token: {$token}", 'Content-Type: ' . Stream::TYPE ) );
};
foreach ( array_values( $files ) as $f => $bytes ) {
	[ $code, $answer ] = $push_f( $f, $bytes );
	str_contains( $answer, '"complete":true' ) || $fail( "the update's file {$f} answered {$code}: " . substr( $answer, 0, 300 ) );
}
[ $code, $applied, $secs, $raw ] = $send( 'update.apply', array( 'release' => $upd ), $staging );
'applied' === ( $applied['result']['state'] ?? '' ) && 'applied' === ( $applied['result']['outcome'] ?? '' ) || $fail( "update.apply answered {$code}: {$raw}" );
array( 'home' => 200, 'login' => 200, 'admin' => 200 ) === $applied['result']['checks'] || $fail( 'the checks: ' . wp_json_encode( $applied['result']['checks'] ) );
wp_cache_flush();
clearstatcache();
'2' === get_option( 'mw_fpm_upd_db' ) || $fail( "the update's migration didn't run: " . wp_json_encode( get_option( 'mw_fpm_upd_db' ) ) );
"v2\n" === file_get_contents( "{$folder}/readme.txt" ) || $fail( 'the plugin folder is not v2' );
is_file( ABSPATH . '.maintenance' ) && $fail( 'maintenance was left on' );
printf( "update.apply under PHP-FPM: applied in %.1f s, its migration run, checks %s, maintenance off\n", $secs, wp_json_encode( $applied['result']['checks'] ) );

// A restore: a backup of the site now (a pull), then an option and a file changed and a file added, then the backup
// pushed and applied through restore.php, which PHP-FPM serves with only WordPress's database layer.
$later = wp_upload_dir( null, false )['basedir'] . '/mw-fpm-restore-later.txt';
@unlink( $later ); // an earlier run's, which a backup would otherwise hold
register_shutdown_function( static fn() => @unlink( $later ) );
$made = Pull::create( array( 'level' => 'backup' ), $backups['key'], 'backups', false );
'ready' === $made['state'] || $fail( 'the backup\'s pull: ' . wp_json_encode( $made ) );
$backup = \ManagedWord\Tests\Support\Restorer::backup( $made['pull'], '/tmp/mw-fpm-restore' );
register_shutdown_function( static fn() => exec( 'rm -rf /tmp/mw-fpm-restore' ) );
$blog   = get_option( 'blogname' );
update_option( 'blogname', 'Changed after the backup' );
$readme = ABSPATH . 'readme.html';
$was    = (string) file_get_contents( $readme );
file_put_contents( $readme, 'changed after the backup' );
file_put_contents( $later, 'later' );
$endpoint = "{$base}/wp-content/plugins/managedword/restore.php";
$loaded   = '';
$restorer = new \ManagedWord\Tests\Support\Restorer(
	static function ( string $op, array $args ) use ( $endpoint, $backups, $site, &$loaded ): array {
		$body = (string) wp_json_encode( array( 'site' => $site, 'op' => $op, 'args' => (object) $args, 'at' => time(), 'nonce' => bin2hex( random_bytes( 16 ) ) ) );
		$c    = curl_init( $endpoint );
		curl_setopt_array( $c, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => array( 'Content-Type: application/json', "X-MW-Key: {$backups['key']}", 'X-MW-Signature: ' . base64_encode( sodium_crypto_sign_detached( $body, $backups['secret'] ) ) ), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 600, CURLOPT_HEADERFUNCTION => static function ( $c, string $h ) use ( &$loaded ): int {
			if ( 0 === stripos( $h, 'X-MW-WordPress:' ) ) {
				$loaded = trim( substr( $h, 15 ) );
			}
			return strlen( $h );
		} ) );
		$out  = (string) curl_exec( $c );
		$code = (int) curl_getinfo( $c, CURLINFO_RESPONSE_CODE );
		curl_close( $c );
		return array( $code, (array) json_decode( $out, true ) );
	},
	static function ( string $body, string $token ) use ( $post, $endpoint ): array {
		[ $code, $out ] = $post( $endpoint, $body, array( "X-MW-Token: {$token}", 'Content-Type: ' . Stream::TYPE ) );
		return array( $code, $out );
	},
	1000000 // nginx takes 1 MB bodies by default: a caller starts at 1 MB, and grows only to what the site takes
);
try {
	[ $rst ] = $restorer->prepare( $backup );
} catch ( \RuntimeException $e ) {
	$fail( 'the restore\'s push: ' . $e->getMessage() );
}
'database' === $loaded || $fail( "restore.php didn't run with WordPress's database layer ({$loaded})" );
[ $code, $done ] = $restorer->apply( $rst );
'restored' === ( $done['result']['state'] ?? '' ) && 'restored' === ( $done['result']['outcome'] ?? '' ) || $fail( "restore.apply answered {$code}: " . wp_json_encode( $done ) );
array( 'home' => 200, 'login' => 200 ) === $done['result']['checks'] || $fail( 'the restore\'s checks: ' . wp_json_encode( $done['result']['checks'] ) );
wp_cache_flush();
clearstatcache();
$blog === get_option( 'blogname' ) || $fail( 'the restored option is ' . wp_json_encode( get_option( 'blogname' ) ) );
$was === file_get_contents( $readme ) || $fail( 'readme.html is not the backup\'s' );
is_file( $later ) && $fail( 'a file added since the backup is still there' );
is_file( ABSPATH . '.maintenance' ) && $fail( 'maintenance was left on' );
echo "restore.apply under PHP-FPM through restore.php: restored, checks " . wp_json_encode( $done['result']['checks'] ) . ", maintenance off\n";

// A moved site's backup: its .user.ini prepends Wordfence's file by a path of the old server. PHP-FPM reads .user.ini on
// every request here (user_ini.cache_ttl 0), so a restore that put the old path back would fail every request, the
// restore's own included; adapted, the prepended file runs on this server.
$waf = ABSPATH . 'mw-fpm-waf.php';
$ini = ABSPATH . '.user.ini';
register_shutdown_function( static function () use ( $waf, $ini ): void {
	@unlink( $waf );
	@unlink( $ini );
} );
file_put_contents( $waf, "<?php header( 'X-MW-Waf: ran' );\n" );
$made   = Pull::create( array( 'level' => 'backup' ), $backups['key'], 'backups', false );
'ready' === $made['state'] || $fail( 'the second backup\'s pull: ' . wp_json_encode( $made ) );
$backup = \ManagedWord\Tests\Support\Restorer::backup( $made['pull'], '/tmp/mw-fpm-restore' );
$text   = "; Wordfence WAF\nauto_prepend_file = '/home/olduser/example.org/public/mw-fpm-waf.php'\n; END Wordfence WAF\n";
$sha    = hash( 'sha256', $text );
file_put_contents( "/tmp/mw-fpm-restore/{$sha}", $text );
$backup['lists']['wordpress'][] = array( '.user.ini', strlen( $text ), $sha, '0644' );
usort( $backup['lists']['wordpress'], static fn( $a, $b ) => strcmp( \ManagedWord\Tests\Support\Restorer::key( $a ), \ManagedWord\Tests\Support\Restorer::key( $b ) ) );
[ $rst ] = $restorer->prepare( $backup );
[ $code, $done ] = $restorer->apply( $rst );
'restored' === ( $done['result']['state'] ?? '' ) && 'restored' === ( $done['result']['outcome'] ?? '' ) || $fail( "the moved site's restore answered {$code}: " . wp_json_encode( $done ) );
array( 'home' => 200, 'login' => 200 ) === $done['result']['checks'] || $fail( 'the moved site\'s restore checks: ' . wp_json_encode( $done['result']['checks'] ) );
clearstatcache();
$adapted = "; Wordfence WAF\nauto_prepend_file = '" . rtrim( (string) realpath( ABSPATH ), '/' ) . "/mw-fpm-waf.php'\n; END Wordfence WAF\n";
$adapted === file_get_contents( $ini ) || $fail( 'the .user.ini is ' . wp_json_encode( file_get_contents( $ini ) ) );
$c = curl_init( $base . '/' );
curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array( 'Host: ' . wp_parse_url( home_url( '/' ), PHP_URL_HOST ) . ( wp_parse_url( home_url( '/' ), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url( '/' ), PHP_URL_PORT ) : '' ) ) ) );
$page = (string) curl_exec( $c );
$http = (int) curl_getinfo( $c, CURLINFO_RESPONSE_CODE );
curl_close( $c );
200 === $http || $fail( "the site answers {$http} after the moved site's restore" );
false !== stripos( $page, "X-MW-Waf: ran" ) || $fail( "the prepended file didn't run on this server: PHP-FPM didn't read the adapted .user.ini" );
echo "moved site's .user.ini under PHP-FPM: its prepend adapted to this server's file, the site answers 200 and the file runs\nOK\n";
