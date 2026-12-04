<?php
/** Remove the per-site analytics preference when WordPress deletes the plugin. */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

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
