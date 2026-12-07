<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Silent deactivation and older releases can leave owned files behind.
require_once __DIR__ . '/integrations.php';
$orchard_page_cache_kept = orchard_page_cache_settle_failed_cleanup( WP_UNINSTALL_PLUGIN, orchard_page_cache_remove_integrations(), defined( 'WP_CLI' ) && WP_CLI );

require_once __DIR__ . '/storage.php';
Orchard_Page_Store::remove_all();

wp_clear_scheduled_hook( 'orchard_page_cache_warm' );
wp_clear_scheduled_hook( 'orchard_page_cache_maintenance' );
wp_clear_scheduled_hook( 'orchard_page_cache_sync_cloudflare_rules' );
wp_clear_scheduled_hook( 'orchard_page_cache_purge_edge' );
wp_unschedule_hook( 'orchard_page_cache_author_batch' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only the plugin-owned URL index.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}orchard_pc_index" );

foreach ( array( 'orchard_pc_remote_rules', 'orchard_pc_remote_campaign' ) as $orchard_page_cache_flag ) {
	if ( get_option( $orchard_page_cache_flag ) ) {
		$orchard_page_cache_kept[] = $orchard_page_cache_flag;
		$orchard_page_cache_kept[] = 'orchard_pc_rule_ref';
	}
}

orchard_page_cache_delete_options( array( 'orchard_page_cache_', 'orchard_pc_' ), $orchard_page_cache_kept );
