<?php
defined( 'ABSPATH' ) || exit;

function orchard_page_cache_credentials() {
	return defined( 'ORCHARD_CF_ZONE_ID' ) && preg_match( '/^[0-9a-f]{32}$/iD', ORCHARD_CF_ZONE_ID )
		&& defined( 'ORCHARD_CF_API_TOKEN' ) && is_string( ORCHARD_CF_API_TOKEN ) && ORCHARD_CF_API_TOKEN !== '';
}

function orchard_page_cache_option_raw( $name ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read committed edge purge markers directly, bypassing stale object-cache entries.
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $name ) );
	return null === $value ? '' : (string) $value;
}

function orchard_page_cache_full_pending() {
	return orchard_page_cache_option_raw( 'orchard_page_cache_edge_wanted' ) !== orchard_page_cache_option_raw( 'orchard_page_cache_edge_done' );
}

function orchard_page_cache_edge_pending() {
	return orchard_page_cache_full_pending() || orchard_page_cache_job_count( 'purge' ) > 0;
}

function orchard_page_cache_request_purge() {
	orchard_page_cache_schedule_purge( 15 );
	$trusted_writer = ( is_admin() && ! wp_doing_ajax() ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ||
		( is_user_logged_in() && ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) );
	if ( $trusted_writer && ! has_action( 'shutdown', 'orchard_page_cache_purge_edge' ) ) {
		add_action( 'shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX );
	}
}

function orchard_page_cache_schedule_purge( $delay ) {
	if ( ! wp_next_scheduled( 'orchard_page_cache_purge_edge' ) ) {
		wp_schedule_single_event( time() + $delay, 'orchard_page_cache_purge_edge' );
	}
}

function orchard_page_cache_invalidate( $force_edge = false ) {
	$epoch = wp_generate_uuid4();
	update_option( 'orchard_page_cache_epoch', $epoch, true );
	if ( orchard_page_cache_settings()['preload'] ) {
		orchard_page_cache_seed_warm();
	}
	if ( orchard_page_cache_settings()['edge'] || true === $force_edge || orchard_page_cache_edge_pending() ) {
		update_option( 'orchard_page_cache_edge_wanted', $epoch, false );
		orchard_page_cache_request_purge();
	}
}

// Hooks pass IDs, flags or objects, so this wrapper never forces an edge purge.
function orchard_page_cache_content_changed() {
	orchard_page_cache_invalidate();
}

function orchard_page_cache_purge_edge() {
	if ( ! orchard_page_cache_edge_pending() ) {
		return;
	}
	if ( ! orchard_page_cache_settings()['edge'] && ! orchard_page_cache_credentials() ) {
		update_option( 'orchard_page_cache_edge_error', 'Purge paused until Cloudflare credentials are restored.', false );
		return;
	}
	$retry = (int) get_option( 'orchard_page_cache_edge_retry', 0 );
	if ( $retry > time() ) {
		orchard_page_cache_schedule_purge( max( 20, $retry - time() ) );
		return;
	}
	$lease = orchard_page_cache_lease( 'edge', 60 );
	if ( ! $lease ) {
		orchard_page_cache_schedule_purge( 20 );
		return;
	}
	$wanted = orchard_page_cache_option_raw( 'orchard_page_cache_edge_wanted' );
	$full = $wanted !== orchard_page_cache_option_raw( 'orchard_page_cache_edge_done' );
	$covered_id = $full ? orchard_page_cache_last_purge_job_id() : null;
	$rows = $full ? array() : orchard_page_cache_jobs( 'purge', 30 );
	$files = array();
	$malformed = array();
	foreach ( $rows as $row ) {
		$job = json_decode( $row->option_value, true );
		if ( isset( $job['url'] ) && is_string( $job['url'] ) && '' !== $job['url'] ) {
			$files[] = $job['url'];
		} else {
			$malformed[] = $row;
		}
	}
	if ( ! $full && ! $files ) {
		foreach ( $malformed as $row ) {
			orchard_page_cache_ack( $row );
		}
		orchard_page_cache_ack( $lease );
		if ( orchard_page_cache_edge_pending() ) {
			orchard_page_cache_schedule_purge( 15 );
		}
		return;
	}
	$success = false;
	$status = 'Cloudflare credentials are missing or invalid.';
	if ( orchard_page_cache_credentials() ) {
		$url = 'https://api.cloudflare.com/client/v4/zones/' . ORCHARD_CF_ZONE_ID . '/purge_cache';
		$args = array(
			'headers' => array( 'Authorization' => 'Bearer ' . ORCHARD_CF_API_TOKEN, 'Content-Type' => 'application/json' ),
			'body' => wp_json_encode( $full ? array( 'purge_everything' => true ) : array( 'files' => $files ) ),
			'timeout' => 15,
			'redirection' => 0,
			'limit_response_size' => 32768,
			'user-agent' => ORCHARD_HTTP_AGENT,
		);
		$result = wp_remote_post( $url, $args );
		// DNS and connection failures happen before Cloudflare receives the purge.
		if ( is_wp_error( $result ) && preg_match( '/^cURL error (?:[67]:|28: Resolving timed out)/i', $result->get_error_message() ) ) {
			$result = wp_remote_post( $url, $args );
		}
		$code = (int) wp_remote_retrieve_response_code( $result );
		$reply = json_decode( wp_remote_retrieve_body( $result ), true );
		$success = $code >= 200 && $code < 300 && isset( $reply['success'] ) && true === $reply['success'];
		$status = $code ? 'Cloudflare did not confirm the purge (HTTP ' . $code . ').' : 'Cloudflare could not be reached.';
	}
	if ( $success ) {
		if ( $full ) {
			update_option( 'orchard_page_cache_edge_done', $wanted, false );
			if ( null !== $covered_id ) {
				orchard_page_cache_drop_purge_jobs_through( $covered_id );
			}
		}
		foreach ( $rows as $row ) {
			orchard_page_cache_ack( $row );
		}
		delete_option( 'orchard_page_cache_edge_error' );
		delete_option( 'orchard_page_cache_edge_retry' );
		delete_option( 'orchard_page_cache_edge_failures' );
	} else {
		$count = min( 7, 1 + (int) get_option( 'orchard_page_cache_edge_failures', 0 ) );
		$delay = min( HOUR_IN_SECONDS, 30 * ( 2 ** ( $count - 1 ) ) );
		update_option( 'orchard_page_cache_edge_failures', $count, false );
		update_option( 'orchard_page_cache_edge_error', $status, false );
		update_option( 'orchard_page_cache_edge_retry', time() + $delay, false );
	}
	orchard_page_cache_ack( $lease );
	if ( orchard_page_cache_edge_pending() ) {
		orchard_page_cache_schedule_purge( $success ? 15 : $delay );
	}
}

// Compare against the current epoch inside the query, so a concurrent full invalidation
// cannot retire rows written under the new epoch.
function orchard_page_cache_prune_metadata() {
	global $wpdb;
	$prefix = 'orchard_pc_v2_';
	$batch = max( 100, (int) apply_filters( 'orchard_page_cache_prune_batch', 2000 ) );
	$until = microtime( true ) + max( 1, (int) apply_filters( 'orchard_page_cache_prune_seconds', 10 ) );
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Find the id range of the next batch of obsolete metadata.
		$range = $wpdb->get_row( $wpdb->prepare(
			"SELECT MIN(option_id) AS first, MAX(option_id) AS last FROM (SELECT meta.option_id FROM {$wpdb->prefix}orchard_pc_index AS meta
			JOIN $wpdb->options AS active_epoch ON active_epoch.option_name = %s
			WHERE meta.option_name LIKE %s AND SUBSTR(meta.option_name, %d, 36) <> active_epoch.option_value
			ORDER BY meta.option_id LIMIT %d) AS batch",
			'orchard_page_cache_epoch', $wpdb->esc_like( $prefix ) . '%', strlen( $prefix ) + 1, $batch
		) );
		if ( ! $range || null === $range->first ) {
			break;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk delete of obsolete plugin metadata.
		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->prefix}orchard_pc_index WHERE option_id BETWEEN CAST(%s AS DECIMAL(20,0)) AND CAST(%s AS DECIMAL(20,0)) AND option_name LIKE %s
			AND SUBSTR(option_name, %d, 36) <> (SELECT option_value FROM $wpdb->options WHERE option_name = %s)",
			$range->first, $range->last, $wpdb->esc_like( $prefix ) . '%', strlen( $prefix ) + 1, 'orchard_page_cache_epoch'
		) );
	} while ( $deleted && microtime( true ) < $until );
	if ( false !== get_option( 'orchard_pc_recent' ) ) {
		delete_option( 'orchard_pc_recent' );
	}
	if ( get_option( 'orchard_pc_index_version' ) === '1' && ! get_option( 'orchard_pc_legacy_pruned' ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$legacy = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s LIMIT 250",
			$wpdb->esc_like( $prefix ) . '%', $wpdb->esc_like( 'orchard_pc_seen_' ) . '%', $wpdb->esc_like( 'orchard_pc_rev_' ) . '%',
			$wpdb->esc_like( 'orchard_pc_purge_' ) . '%', $wpdb->esc_like( 'orchard_pc_warm_' ) . '%' ) );
		if ( ! $legacy && ! $wpdb->last_error ) {
			update_option( 'orchard_pc_legacy_pruned', 1, false );
		}
		foreach ( $legacy as $name ) {
			delete_option( $name );
		}
	}
}

function orchard_page_cache_maintenance() {
	orchard_page_cache_prune_metadata();
	Orchard_Page_Store::collect();
	orchard_page_cache_purge_edge();
	orchard_page_cache_warm();
}

function orchard_page_cache_option_change( $name, $old = null, $new = null ) {
	if ( $name === 'orchard_page_cache_settings' ) {
		orchard_page_cache_invalidate( ! empty( $old['edge'] ) || ! empty( $new['edge'] ) );
		$old = (array) $old;
		$new = (array) $new;
		foreach ( array( 'early' => array( 'early' ),
			'rules' => array( 'edge', 'manage_rules', 'all_public_routes', 'edge_paths', 'exclusions', 'campaigns', 'excluded_campaign_tags' ) ) as $integration => $keys ) {
			$changed = false;
			foreach ( $keys as $key ) {
				if ( ( $old[ $key ] ?? null ) !== ( $new[ $key ] ?? null ) ) {
					$changed = true;
				}
			}
			if ( $changed && $integration === 'early' && ( ! empty( $old['early'] ) || ! empty( $new['early'] ) ) ) {
				orchard_page_cache_sync_early();
			} elseif ( $changed && $integration === 'rules' && ( ! empty( $old['manage_rules'] ) || ! empty( $new['manage_rules'] ) ) ) {
				orchard_page_cache_sync_rules();
			}
		}
		return;
	}
	$options = array( 'blogname', 'blogdescription', 'home', 'siteurl', 'permalink_structure', 'category_base',
		'tag_base', 'sidebars_widgets', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'sticky_posts',
		'WPLANG', 'timezone_string', 'date_format', 'time_format', 'default_category', 'blog_public', 'stylesheet', 'template', 'wp_attachment_pages_enabled',
		'comment_registration', 'page_comments', 'comments_per_page', 'show_avatars', 'site_icon' );
	if ( in_array( $name, apply_filters( 'orchard_page_cache_invalidating_options', $options ), true ) ||
		strpos( $name, 'theme_mods_' ) === 0 || strpos( $name, 'widget_' ) === 0 ) {
		orchard_page_cache_invalidate();
	}
}

function orchard_page_cache_register_maintenance() {
	orchard_page_cache_register_changes();
	add_action( 'orchard_page_cache_warm', 'orchard_page_cache_warm' );
	// WordPress still resolves the old home directory here, including a custom cache root.
	add_action( 'update_option', static function ( $name ) {
		if ( 'home' === $name ) {
			Orchard_Page_Store::remove_all();
		}
	} );
	add_action( 'updated_option', 'orchard_page_cache_option_change', 10, 3 );
	add_action( 'added_option', 'orchard_page_cache_added_option', 10, 2 );
	add_action( 'deleted_option', 'orchard_page_cache_option_change', 10, 1 );
	add_action( 'orchard_page_cache_purge_edge', 'orchard_page_cache_purge_edge' );
	add_action( 'orchard_page_cache_maintenance', 'orchard_page_cache_maintenance' );
	add_action( 'orchard_page_cache_author_batch', 'orchard_page_cache_author_changed', 10, 3 );
}

function orchard_page_cache_added_option( $name, $value ) {
	orchard_page_cache_option_change( $name, null, $value );
}
