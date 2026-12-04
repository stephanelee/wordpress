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
WP_CLI::success( 'Network administrators can manage Redis and site administrators can manage their own analytics preference.' );
