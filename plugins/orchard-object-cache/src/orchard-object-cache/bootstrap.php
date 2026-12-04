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

// The drop-in runs before the option API has a working object cache. All blogs
// and PHP workers in one installation must use the same primary options table.
function automatic_identity(): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted base table. Bypass Redis at bootstrap.
	$rows    = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->base_prefix}options WHERE option_name IN ('siteurl','orchard_object_cache_installation_id','orchard_object_cache_recovery_auto','orchard_object_cache_recovery_auto_claim')", OBJECT_K );
	$markers = $wpdb->last_error ? array( false, false ) : array( $rows['orchard_object_cache_recovery_auto']->option_value ?? null, $rows['orchard_object_cache_recovery_auto_claim']->option_value ?? null );
	if ( empty( $rows['siteurl']->option_value ) ) {
		return array_merge( array( null ), $markers );
	}
	$id = $rows['orchard_object_cache_installation_id']->option_value ?? '';
	if ( '' === $id ) {
		// Only one worker wins first use. Read back the winner, including after a concurrent insert.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->base_prefix}options (option_name, option_value, autoload) VALUES ('orchard_object_cache_installation_id', %s, 'no')", bin2hex( random_bytes( 16 ) ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = $wpdb->get_var( "SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = 'orchard_object_cache_installation_id'" );
	}
	if ( ! is_string( $id ) || ! preg_match( '/^[0-9a-f]{32}$/D', $id ) ) {
		return array_merge( array( null ), $markers );
	}
	// Site URL and deployment identity also distinguish typical clones of the same database.
	return array_merge( array( implode( "\0", array( $id, $rows['siteurl']->option_value, defined( 'WP_SITEURL' ) ? WP_SITEURL : '',
		defined( 'WP_HOME' ) ? WP_HOME : '', defined( 'WP_ENVIRONMENT_TYPE' ) ? WP_ENVIRONMENT_TYPE : '',
		defined( 'AUTH_KEY' ) ? hash( 'sha256', AUTH_KEY ) : '', DB_HOST, DB_NAME, $wpdb->base_prefix, ABSPATH ) ) ), $markers );
}

function automatic_namespace(): ?string {
	return automatic_identity()[0];
}

function make_store(): Orchard_Object_Store {
	$config = settings();
	if ( uses_custom_prefix( $config ) ) {
		return new Orchard_Object_Store( $config, $config['prefix'] );
	}
	return new Orchard_Object_Store( $config, static function () {
		return automatic_identity();
	}, true );
}

class_alias( Orchard_Object_Cache::class, __NAMESPACE__ . '\\Cache' );
class_alias( Orchard_Object_Store::class, __NAMESPACE__ . '\\Store' );
