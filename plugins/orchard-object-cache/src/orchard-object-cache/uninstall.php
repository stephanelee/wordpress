<?php
/** Remove the installation identity, recovery records and per-site analytics preferences when WordPress deletes the plugin. */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/plugin.php';
// Silent deactivation may have left the loader installed. Finish removing it first.
\Orchard\ObjectCache\Plugin::disable();
$orchard_cache = \Orchard\ObjectCache\Plugin::active();
if ( $orchard_cache ) {
	$orchard_cache->disconnect_for_uninstall();
}
$orchard_namespace = \Orchard\ObjectCache\Plugin::remove_recorded_namespace();
if ( 'failed' === $orchard_namespace ) {
	wp_die( esc_html__( 'Orchard Object Cache could not remove its Redis data. Restore the Redis configuration used at activation and its SCAN and UNLINK permissions, then retry deletion.', 'orchard-object-cache' ) );
}
if ( 'unavailable' === $orchard_namespace ) {
	wp_die( esc_html__( 'Orchard Object Cache could not read its installation identity, so it cannot tell whether its Redis data is still where it was recorded. Check database access, then retry deletion.', 'orchard-object-cache' ) );
}
if ( 'changed' === $orchard_namespace && defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::warning( __( 'The Redis configuration changed since Orchard Object Cache last used it, so its data under the previous configuration was left in place. Cached values there expire within 7 days, but the namespace index has no expiry. Remove the old orchard:v1: keys on that Redis server if you no longer need them.', 'orchard-object-cache' ) );
}

global $wpdb;
// These bootstrap records are shared across blogs and are always read directly from SQL.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->base_prefix}options WHERE option_name = %s OR option_name LIKE %s",
	'orchard_object_cache_installation_id', $wpdb->esc_like( 'orchard_object_cache_recovery_' ) . '%' ) );

if ( ! is_multisite() ) {
	delete_option( 'orchard_object_cache_analytics' );
	return;
}

$orchard_offset = 0;
do {
	$orchard_site_ids = get_sites( array(
		'fields'  => 'ids',
		'number'  => 100,
		'offset'  => $orchard_offset,
		'orderby' => 'id',
		'order'   => 'ASC',
	) );
	foreach ( $orchard_site_ids as $orchard_site_id ) {
		delete_blog_option( $orchard_site_id, 'orchard_object_cache_analytics' );
	}
	$orchard_offset += count( $orchard_site_ids );
} while ( count( $orchard_site_ids ) === 100 );
