<?php
// Run after network activation on a disposable multisite installation.
if ( getenv( 'ORCHARD_TEST_SITE' ) !== 'disposable' || ! is_multisite() ) {
	throw new RuntimeException( 'Requires disposable WordPress multisite.' );
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_set_current_user( get_user_by( 'login', 'fixture' )->ID );
orchard_object_cache_menu();
global $submenu;
if ( ! in_array( 'orchard-object-cache', array_column( $submenu['settings.php'], 2 ), true ) ||
	! orchard_object_cache_can_flush() || network_admin_url( 'settings.php?page=orchard-object-cache' ) !== orchard_object_cache_settings_url() ) {
	throw new RuntimeException( 'Missing network settings or management access.' );
}
$id = wp_insert_user( array( 'user_login' => wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
wp_set_current_user( $id );
orchard_object_cache_site_analytics_menu();
if ( ! current_user_can( 'manage_options' ) || orchard_object_cache_can_flush() || orchard_object_cache_plugin_links( array() ) ||
	Orchard\ObjectCache\Plugin::debug_info( array() ) || ! in_array( 'orchard-object-cache-analytics', array_column( $submenu['options-general.php'], 2 ), true ) ) {
	throw new RuntimeException( 'Site administrator access does not match the per-site analytics scope.' );
}
$subsite = wp_insert_site( array( 'domain' => get_current_site()->domain, 'path' => '/sweep-check/', 'title' => 'Sweep Check', 'user_id' => get_user_by( 'login', 'fixture' )->ID ) );
if ( is_wp_error( $subsite ) ) {
	throw new RuntimeException( 'Could not create test subsite: ' . $subsite->get_error_message() );
}
try {
	switch_to_blog( $subsite );
	try {
		wp_clear_scheduled_hook( 'orchard_object_cache_sweep' );
		Orchard\ObjectCache\Plugin::schedule_sweep();
		if ( wp_next_scheduled( 'orchard_object_cache_sweep' ) ) {
			throw new RuntimeException( 'Subsites must not schedule redundant installation-wide sweep events.' );
		}
	} finally {
		restore_current_blog();
	}
} finally {
	wp_delete_site( $subsite );
}
WP_CLI::success( 'Network administrators can manage Redis and site administrators can manage their own analytics preference.' );
