<?php
defined( 'ABSPATH' ) || exit;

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
	// IGNORE keeps any newer job a retry finds in the index.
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

function orchard_page_cache_job_name( $kind, $url ) {
	return 'orchard_pc_' . $kind . '_' . hash( 'sha256', $url );
}

function orchard_page_cache_locale_name( $context ) {
	return 'orchard_pc_v2_' . $context['epoch'] . '_l_' . hash( 'sha256', $context['url'] );
}

function orchard_page_cache_context_current( $context, $edge = false ) {
	global $wpdb;
	$revision = orchard_page_cache_revision_name( $context['epoch'], $context['url'] );
	$singular = ! empty( $context['post_id'] );
	$args = array( $revision );
	$sql = 'SELECT e.option_value AS epoch, r.option_value AS revision';
	if ( $singular ) {
		$sql .= ', p.post_status, LENGTH(p.post_password) AS password_bytes';
	}
	$sql .= " FROM $wpdb->options e LEFT JOIN {$wpdb->prefix}orchard_pc_index r ON r.option_name=%s";
	if ( $singular ) {
		$sql .= " INNER JOIN $wpdb->posts p ON p.ID=%d";
		$args[] = $context['post_id'];
	}
	$sql .= " WHERE e.option_name='orchard_page_cache_epoch'";
	if ( $edge ) {
		$args[] = orchard_page_cache_job_name( 'purge', $context['url'] );
		$args[] = orchard_page_cache_locale_name( $context );
		$sql .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}orchard_pc_index WHERE option_name IN (%s,%s))
			AND COALESCE((SELECT option_value FROM $wpdb->options WHERE option_name='orchard_page_cache_edge_wanted'),'')
			= COALESCE((SELECT option_value FROM $wpdb->options WHERE option_name='orchard_page_cache_edge_done'),'')";
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- SQL assembled solely from fixed clauses above.
	$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ) );
	// Match get_post() strictly even on case-insensitive, space-padding database collations.
	return $row && $row->epoch === $context['epoch'] && (string) $row->revision === $context['rev'] &&
		( ! $singular || ( 'publish' === $row->post_status && '0' === (string) $row->password_bytes ) );
}
