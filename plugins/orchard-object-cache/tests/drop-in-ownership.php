<?php
namespace Orchard\ObjectCache;

// Exercise checksum read failures even when the test process can read every file.
function hash_file( $algorithm, $path ) {
	return defined( 'ORCHARD_TEST_CHECKSUM_FAILURE' ) ? false : \hash_file( $algorithm, $path );
}

require $argv[1] . '/wp-load.php';

$owns = new \ReflectionMethod( Orchard_Object_Plugin::class, 'owns' );
if ( PHP_VERSION_ID < 80100 ) {
	$owns->setAccessible( true );
}
if ( true !== $owns->invoke( null ) ) {
	throw new \RuntimeException( 'Expected the installed Orchard drop-in to be recognized.' );
}
define( 'ORCHARD_TEST_CHECKSUM_FAILURE', true );
if ( false !== $owns->invoke( null ) ) {
	throw new \RuntimeException( 'An unreadable checksum must never establish ownership.' );
}
