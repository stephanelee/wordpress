<?php
defined( 'ABSPATH' ) || exit;

// High-cardinality URL revisions, reverse dependencies and work queues share an indexed table.
function orchard_page_cache_install_index() {
	global $wpdb;
	if ( get_option( 'orchard_pc_index_version' ) === '1' ) {
		return true;
	}
	$collate = $wpdb->get_charset_collate();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress supplies the collation.
	$created = $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}orchard_pc_index (
		option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		option_name varchar(191) NOT NULL,
		option_value longtext NOT NULL,
		PRIMARY KEY (option_id),
		UNIQUE KEY option_name (option_name)
	) $collate" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress provides the charset and collation.
	if ( false === $created ) {
		return false;
	}
	// A retry must preserve any newer job already in the index.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$migrated = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}orchard_pc_index (option_name,option_value)
		SELECT option_name,option_value FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'orchard_pc_v2_' ) . '%', $wpdb->esc_like( 'orchard_pc_purge_' ) . '%', $wpdb->esc_like( 'orchard_pc_warm_' ) . '%' ) );
	if ( false === $migrated ) {
		return false;
	}
	update_option( 'orchard_pc_index_version', '1', true );
	return true;
}

function orchard_page_cache_index_get( $key ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->prefix}orchard_pc_index WHERE option_name=%s", $key ) );
}

function orchard_page_cache_index_set( $key, $value ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return false !== $wpdb->replace( $wpdb->prefix . 'orchard_pc_index', array( 'option_name' => $key, 'option_value' => $value ) );
}
