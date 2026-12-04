<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Silent deactivation and older releases can leave owned files behind.
require_once __DIR__ . '/integrations.php';
$orchard_page_cache_kept = orchard_page_cache_remove_integrations();
if ( $orchard_page_cache_kept ) {
	if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
		orchard_page_cache_refuse_deletion( WP_UNINSTALL_PLUGIN, orchard_page_cache_cleanup_warning( $orchard_page_cache_kept ) );
	}
	WP_CLI::warning( orchard_page_cache_cleanup_warning( $orchard_page_cache_kept ) );
	$orchard_page_cache_kept = orchard_page_cache_keep_cleanup_record( $orchard_page_cache_kept );
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only the plugin-owned URL index.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}orchard_pc_index" );

// Ownership records can now be discarded along with the remaining options.
( static function ( $kept ) {
	global $wpdb;
	$settings = $wpdb->esc_like( 'orchard_page_cache_' ) . '%';
	$metadata = $wpdb->esc_like( 'orchard_pc_' ) . '%';
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate owned keys in bounded batches during uninstall.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s LIMIT 250", $settings, $metadata ) );
		foreach ( array_diff( $names, $kept ) as $name ) {
			if ( ! delete_option( $name ) ) {
				return;
			}
		}
	} while ( count( $names ) === 250 );
} )( $orchard_page_cache_kept );
