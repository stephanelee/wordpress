<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Deactivation tears down integrations and cache files. Delete only this site's Orchard Page Cache options.
( static function () {
	global $wpdb;
	$settings = $wpdb->esc_like( 'orchard_page_cache_' ) . '%';
	$metadata = $wpdb->esc_like( 'orchard_pc_' ) . '%';
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate owned keys in bounded batches during uninstall.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s LIMIT 250", $settings, $metadata ) );
		foreach ( $names as $name ) {
			if ( ! delete_option( $name ) ) {
				return;
			}
		}
	} while ( count( $names ) === 250 );
} )();
