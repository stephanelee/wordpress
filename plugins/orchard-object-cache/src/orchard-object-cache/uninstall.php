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
	wp_die( esc_html__( 'Orchard Object Cache could not remove its Redis data. Restore the Redis configuration used at activation and its UNLINK permission, then retry deletion.', 'orchard-object-cache' ) );
}
if ( 'unavailable' === $orchard_namespace ) {
	wp_die( esc_html__( 'Orchard Object Cache could not read its installation identity, so it cannot tell whether its Redis data is still where it was recorded. Check database access, then retry deletion.', 'orchard-object-cache' ) );
}
if ( 'changed' === $orchard_namespace ) {
	$orchard_root = get_site_option( 'orchard_object_cache_uninstall_root', '' );
	$orchard_message = __( 'Orchard Object Cache left its former Redis namespace on the previously configured server.', 'orchard-object-cache' );
	if ( is_string( $orchard_root ) && preg_match( '/^orchard:v1:[0-9a-f]{64}$/D', $orchard_root ) ) {
		$orchard_message .= ' ' . $orchard_root;
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		\WP_CLI::warning( $orchard_message );
	} else {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- An uninstalled plugin cannot register a future admin notice.
		error_log( $orchard_message );
	}
}
delete_site_option( 'orchard_object_cache_uninstall_root' );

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
