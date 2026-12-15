<?php
/**
 * The stream's link-swap race, run as plain PHP in a process of its own: no PHPUnit, no Brain Monkey, no Patchwork,
 * whose stream wrapper slows every file call so much that a leak of one answer in thousands is never reached.
 * StreamTest runs it; it can be run by hand too.
 *
 * Usage: php link-race.php <src> <scratch dir> <seconds> [<readers>]
 *
 * A folder inside the root is swapped for a link to a folder outside it and back, over and over (with no pause: any
 * pause closes the window), while <readers> processes (3 by default, so a slow machine still makes enough tries) ask
 * the stream for the file in it. Every reader stops at the first answer anywhere that serves the outside file. Then,
 * with nothing swapping, it asks once more: the real file must be served (steady). Prints the counts as JSON.
 */

[ , $src, $t, $secs ] = $argv;
$readers              = max( 1, (int) ( $argv[4] ?? 3 ) );
spl_autoload_register(
	static function ( string $c ) use ( $src ): void {
		$p = 'ManagedWord\\Plugin\\';
		if ( str_starts_with( $c, $p ) ) {
			require $src . '/' . str_replace( '\\', '/', substr( $c, strlen( $p ) ) ) . '.php';
		}
	}
);

use ManagedWord\Plugin\Pull\FileList;
use ManagedWord\Plugin\Pull\FilesIndex;
use ManagedWord\Plugin\Pull\Layout;
use ManagedWord\Plugin\Stream\Stream;

mkdir( "{$t}/secret", 0755, true );
mkdir( "{$t}/wp/a", 0755, true );
mkdir( "{$t}/pd" );
file_put_contents( "{$t}/secret/f.txt", 'OUTSIDE!' );
file_put_contents( "{$t}/wp/a/f.txt", 'inside!!' );
touch( "{$t}/secret/f.txt", 1700000000 ); // the same size and times: only where the file is tells them apart
touch( "{$t}/wp/a/f.txt", 1700000000 );
$roots = Layout::roots( "{$t}/wp", "{$t}/none", "{$t}/none" );
FilesIndex::write( "{$t}/pd/files.json", "{$t}/pd/files.idx", FileList::walk( Layout::plan( $roots )['walk'] )[0] );
symlink( "{$t}/secret", "{$t}/lnk" );

$answer = static function () use ( $t, $roots ): string {
	$o = '';
	( new Stream( static fn() => null, static function ( string $s ) use ( &$o ) { $o .= $s; } ) )->send( array( 'list' => 'files' ), "{$t}/pd", $roots );
	return str_contains( $o, 'OUTSIDE!' ) ? 'outside' : ( str_contains( $o, 'inside!!' ) ? 'inside' : 'gone' );
};

$stop = "{$t}/stop";
$pid  = pcntl_fork();
if ( 0 === $pid ) {
	$end = microtime( true ) + (float) $secs + 1;
	while ( ! file_exists( $stop ) && microtime( true ) < $end ) {
		rename( "{$t}/wp/a", "{$t}/wp/a_real" );
		rename( "{$t}/lnk", "{$t}/wp/a" );
		rename( "{$t}/wp/a", "{$t}/lnk" );
		rename( "{$t}/wp/a_real", "{$t}/wp/a" );
	}
	exit( 0 );
}
$kids = array();
for ( $r = 0; $r < $readers; $r++ ) {
	$kid = pcntl_fork();
	if ( 0 === $kid ) {
		$count = array( 'inside' => 0, 'outside' => 0, 'gone' => 0 );
		$end   = microtime( true ) + (float) $secs;
		while ( microtime( true ) < $end && ! file_exists( $stop ) ) {
			$got = $answer();
			++$count[ $got ];
			if ( 'outside' === $got ) {
				touch( $stop );
			}
		}
		file_put_contents( "{$t}/count-{$r}", json_encode( $count ) );
		exit( 0 );
	}
	$kids[] = $kid;
}
foreach ( $kids as $kid ) {
	pcntl_waitpid( $kid, $status );
}
touch( $stop );
pcntl_waitpid( $pid, $status );
$count = array( 'inside' => 0, 'outside' => 0, 'gone' => 0 );
for ( $r = 0; $r < $readers; $r++ ) {
	foreach ( (array) json_decode( (string) @file_get_contents( "{$t}/count-{$r}" ), true ) as $k => $n ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$count[ $k ] += (int) $n;
	}
}
$count['steady'] = $answer(); // the swapper has stopped with the real folder in place
echo json_encode( $count ), "\n";
