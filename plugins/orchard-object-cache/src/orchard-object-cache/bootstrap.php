<?php
namespace Orchard\ObjectCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/cache.php';

function settings(): array {
	$config = defined( 'ORCHARD_REDIS' ) ? ORCHARD_REDIS : array();
	return is_array( $config ) ? $config : array( 'host' => '' );
}

function uses_custom_prefix( array $config ): bool {
	return isset( $config['prefix'] ) && is_string( $config['prefix'] ) && trim( $config['prefix'] ) !== '';
}

function make_store(): Orchard_Object_Store {
	global $table_prefix, $wpdb;
	$config    = settings();
	$namespace = uses_custom_prefix( $config ) ? $config['prefix'] : ( ABSPATH . '|' . DB_NAME . '|' . ( $wpdb->base_prefix ?? $table_prefix ) );
	return new Orchard_Object_Store( $config, $namespace );
}

class_alias( Orchard_Object_Cache::class, __NAMESPACE__ . '\\Cache' );
class_alias( Orchard_Object_Store::class, __NAMESPACE__ . '\\Store' );
