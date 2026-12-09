<?php
defined( 'ABSPATH' ) || exit;

const ORCHARD_HTTP_AGENT = 'Orchard-Cache-Check/1.0';

function orchard_page_cache_url( $url ) {
	if ( ! is_string( $url ) || $url === '' ) {
		return false;
	}
	$home = untrailingslashit( (string) get_option( 'home' ) );
	if ( strpos( $url, $home . '/' ) !== 0 && $url !== $home ) {
		return false;
	}
	$parts = wp_parse_url( $url );
	if ( ! $parts || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) ||
		! orchard_page_cache_public_path( $parts['path'] ?? '/', orchard_page_cache_settings()['exclusions'] ) ) {
		return false;
	}
	return $url === $home ? $home . '/' : $url;
}

function orchard_page_cache_job_name( $kind, $url ) {
	return 'orchard_pc_' . $kind . '_' . hash( 'sha256', $url );
}

function orchard_page_cache_queue( $kind, $url ) {
	$name = orchard_page_cache_job_name( $kind, $url );
	if ( $kind === 'warm' && ! orchard_page_cache_index_get( $name ) && orchard_page_cache_job_count( 'warm' ) >= 100 ) {
		return;
	}
	if ( $kind === 'purge' && ! orchard_page_cache_index_get( $name ) &&
		orchard_page_cache_job_count( 'purge' ) >= max( 30, (int) apply_filters( 'orchard_page_cache_purge_limit', 500 ) ) &&
		orchard_page_cache_purge_everything() ) {
		return;
	}
	orchard_page_cache_index_set( $name, wp_json_encode( array( 'url' => $url, 'token' => wp_generate_uuid4() ) ) );
}

function orchard_page_cache_purge_everything() {
	$covered_jobs = orchard_page_cache_last_purge_job_id();
	if ( ! $covered_jobs || ! orchard_page_cache_request_full_purge() ) {
		return false;
	}
	orchard_page_cache_drop_purge_jobs_through( $covered_jobs );
	return true;
}

function orchard_page_cache_last_purge_job_id() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Snapshot the queued URL purges by escaped prefix.
	$id = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(option_id) FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_purge_' ) . '%' ) );
	return $wpdb->last_error ? null : $id;
}

function orchard_page_cache_request_full_purge() {
	global $wpdb;
	$wanted = wp_generate_uuid4();
	update_option( 'orchard_page_cache_edge_wanted', $wanted, false );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the stored value, not a cached copy.
	return $wanted === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'orchard_page_cache_edge_wanted' ) );
}

function orchard_page_cache_drop_purge_jobs_through( $last_id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only the URL purges that existed before the full purge was requested.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s AND option_id <= CAST(%s AS DECIMAL(20,0))", $wpdb->esc_like( 'orchard_pc_purge_' ) . '%', $last_id ) );
}

function orchard_page_cache_job_count( $kind ) {
	global $wpdb;
	$like = $wpdb->esc_like( 'orchard_pc_' . $kind . '_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Count current queue rows by escaped prefix.
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $like ) );
}

function orchard_page_cache_jobs( $kind, $limit ) {
	global $wpdb;
	$like = $wpdb->esc_like( 'orchard_pc_' . $kind . '_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fetch the oldest pending jobs by prefix and insertion order.
	return $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, 1 AS indexed_row FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s ORDER BY option_id LIMIT %d", $like, $limit ) );
}

function orchard_page_cache_ack( $row ) {
	global $wpdb;
	if ( ! empty( $row->indexed_row ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->prefix . 'orchard_pc_index', array( 'option_name' => $row->option_name, 'option_value' => $row->option_value ) );
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Compare and delete atomically so a concurrent replacement survives.
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name=%s AND option_value=%s", $row->option_name, $row->option_value ) );
	wp_cache_delete( $row->option_name, 'options' );
}

function orchard_page_cache_lease( $worker, $seconds ) {
	global $wpdb;
	$name = 'orchard_pc_lock_' . $worker;
	$value = ( time() + $seconds ) . ':' . wp_generate_uuid4();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current lease before conditional expiry.
	$old = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name=%s", $name ) );
	if ( is_string( $old ) && (int) $old < time() ) {
		orchard_page_cache_ack( (object) array( 'option_name' => $name, 'option_value' => $old ) );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire the unique lease atomically without overwriting another worker.
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name,option_value,autoload) VALUES (%s,%s,'no')", $name, $value ) );
	return $inserted === 1 ? (object) array( 'option_name' => $name, 'option_value' => $value ) : false;
}

function orchard_page_cache_retry_warm( $row, $job ) {
	global $wpdb;
	$job['attempts'] = 1 + (int) ( $job['attempts'] ?? 0 );
	if ( $job['attempts'] >= 3 ) {
		return false;
	}
	$job['due'] = time() + 30 * $job['attempts'];
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-update keeps the retry intact on worker exit or DB error.
	$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}orchard_pc_index SET option_value=%s WHERE option_name=%s AND option_value=%s",
		wp_json_encode( $job ), $row->option_name, $row->option_value ) );
	return false === $updated ? null : true;
}

function orchard_page_cache_schedule( $hook, $delay ) {
	if ( ! wp_next_scheduled( $hook ) ) {
		wp_schedule_single_event( time() + max( 1, $delay ), $hook );
	}
}

function orchard_page_cache_child_prefix( $epoch, $parent ) {
	return 'orchard_pc_v2_' . $epoch . '_p_' . hash( 'sha256', untrailingslashit( $parent ) ) . '_';
}

// Not URLs, so they never collide with a page's pagination parent.
const ORCHARD_PAGE_LIST_DEPENDENCY = 'core/page-list';
const ORCHARD_MODIFIED_PAGE_LIST_DEPENDENCY = 'core/modified-page-list';
const ORCHARD_POST_LIST_DEPENDENCY = 'core/post-listing';
const ORCHARD_ADJACENT_POST_DEPENDENCY = 'core/adjacent-post';
const ORCHARD_COMMENT_LIST_DEPENDENCY = 'core/comment-listing';
const ORCHARD_PAGE_QUERY_DEPENDENCIES = array(
	'post_modified'     => ORCHARD_MODIFIED_PAGE_LIST_DEPENDENCY,
	'post_modified_gmt' => 'core/modified-gmt-page-list',
	'post_content'      => 'core/page-content-search',
	'post_excerpt'      => 'core/page-excerpt-search',
);

function orchard_page_cache_register_dependencies( $epoch, $parents, $url ) {
	global $wpdb;
	$suffix = hash( 'sha256', $url );
	foreach ( array_chunk( $parents, 64 ) as $batch ) {
		$args = array();
		foreach ( $batch as $parent ) {
			$args[] = orchard_page_cache_child_prefix( $epoch, $parent ) . $suffix;
			$args[] = $url;
		}
		$values = implode( ',', array_fill( 0, count( $batch ), '(%s,%s)' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholder pairs are interpolated.
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}orchard_pc_index (option_name,option_value) VALUES $values", $args ) ) ) {
			return false;
		}
	}
	return true;
}

function orchard_page_cache_register_dependency( $epoch, $parent, $url, $reader_revision = null ) {
	global $wpdb;
	$prefix = orchard_page_cache_child_prefix( $epoch, $parent );
	$suffix = hash( 'sha256', $url );
	if ( null !== $reader_revision ) {
		// One row per source and reader. A late render must not replace a newer reader revision.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Register only while the reader revision is still current.
		return false !== $wpdb->query( $wpdb->prepare(
			"REPLACE INTO {$wpdb->prefix}orchard_pc_index (option_name,option_value)
			SELECT %s,%s FROM (SELECT 1 AS seed) AS seed
			LEFT JOIN {$wpdb->prefix}orchard_pc_index AS revision ON revision.option_name=%s
			WHERE COALESCE(revision.option_value,'')=%s",
			$prefix . 'c' . $suffix, wp_json_encode( array( $url, $reader_revision ) ),
			orchard_page_cache_revision_name( $epoch, $url ), $reader_revision
		) );
	}
	$name = $prefix . $suffix;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return false !== $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}orchard_pc_index (option_name,option_value) VALUES (%s,%s)", $name, $url ) );
}

// Record a child before it is served, so edits can purge its exact URL at the edge.
function orchard_page_cache_register_child( $epoch, $url ) {
	global $wp_rewrite;
	if ( is_singular() && ( (int) get_query_var( 'page' ) > 1 || (int) get_query_var( 'cpage' ) > 0 ) ) {
		$parent = get_permalink( get_queried_object_id() );
	} else {
		$pagination = preg_quote( $wp_rewrite->pagination_base, '~' );
		$comments = preg_quote( $wp_rewrite->comments_pagination_base, '~' );
		$parent = preg_replace( '~/(?:' . $pagination . '/|' . $comments . '-)[0-9]+/?$~D', '/', $url );
	}
	if ( ! $parent || untrailingslashit( $url ) === untrailingslashit( $parent ) ) {
		return true;
	}
	return orchard_page_cache_register_dependency( $epoch, $parent, $url );
}

function orchard_page_cache_related_pages( $urls, $epoch = null, $page_list_changed = false, $dependencies = null ) {
	global $wpdb;
	$epoch = $epoch ?? get_option( 'orchard_page_cache_epoch' );
	$all = array();
	foreach ( array_unique( array_filter( $urls, 'is_string' ) ) as $original ) {
		$url = orchard_page_cache_url( $original );
		if ( ! $url ) {
			continue;
		}
		$all[ $url ] = true;
	}
	$parents = array_keys( $all );
	if ( is_array( $dependencies ) ) {
		$parents = array_merge( $parents, $dependencies );
	} elseif ( $urls ) {
		$parents[] = ORCHARD_POST_LIST_DEPENDENCY;
	}
	if ( $page_list_changed ) {
		$parents[] = ORCHARD_PAGE_LIST_DEPENDENCY;
	}
	foreach ( $parents as $parent ) {
		$prefix = orchard_page_cache_child_prefix( $epoch, $parent );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read indexed dependencies by prefix at invalidation time.
		$children = $wpdb->get_results( $wpdb->prepare(
			"SELECT child.option_value AS child, revision.option_value AS reader_revision
			FROM {$wpdb->prefix}orchard_pc_index AS child
			LEFT JOIN {$wpdb->prefix}orchard_pc_index AS revision ON SUBSTR(child.option_value,1,1)='['
				AND revision.option_name=CONCAT(%s,SUBSTR(child.option_name,-64))
			WHERE child.option_name LIKE %s", 'orchard_pc_v2_' . $epoch . '_r_', $wpdb->esc_like( $prefix ) . '%'
		) );
		foreach ( $children as $row ) {
			$child = $row->child;
			if ( '[' === substr( $child, 0, 1 ) ) {
				$reader = json_decode( $child, true );
				if ( ! isset( $reader[0], $reader[1] ) || (string) $row->reader_revision !== $reader[1] ) {
					continue;
				}
				$child = $reader[0];
			}
			if ( orchard_page_cache_url( $child ) ) {
				$all[ $child ] = true;
			}
		}
	}
	return array_keys( $all );
}

function orchard_page_cache_invalidate_urls( $urls, $warm = array(), $page_list_changed = false, $dependencies = null, $recent = true ) {
	$settings = orchard_page_cache_settings();
	$epoch = get_option( 'orchard_page_cache_epoch' );
	$affected = orchard_page_cache_related_pages( $urls, $epoch, $page_list_changed, $dependencies );
	$no_page_read_the_change = ! $affected && ! $recent && $urls === $warm;
	if ( $no_page_read_the_change ) {
		return;
	}
	foreach ( $affected as $url ) {
		orchard_page_cache_index_set( orchard_page_cache_revision_name( $epoch, $url ), wp_generate_uuid4() );
		if ( $settings['edge'] ) {
			orchard_page_cache_queue( 'purge', $url );
		}
	}
	if ( $settings['edge'] ) {
		orchard_page_cache_request_purge();
	}
	if ( $settings['preload'] ) {
		$warm_urls = $urls === $warm && ! $page_list_changed ? $affected : orchard_page_cache_related_pages( $warm, $epoch, false, $dependencies );
		foreach ( $warm_urls as $url ) {
			orchard_page_cache_queue( 'warm', $url );
		}
		if ( $recent ) {
			orchard_page_cache_warm_recent();
		}
		orchard_page_cache_schedule( 'orchard_page_cache_warm', 20 );
	}
}

function orchard_page_cache_seed_warm() {
	orchard_page_cache_warm_recent();
	foreach ( array_merge( array( home_url( '/' ) ), array_map( 'get_permalink', get_posts( array(
		'numberposts' => 15, 'post_status' => 'publish', 'has_password' => false, 'fields' => 'ids',
	) ) ) ) as $url ) {
		if ( orchard_page_cache_url( $url ) ) {
			orchard_page_cache_queue( 'warm', $url );
		}
	}
	orchard_page_cache_schedule( 'orchard_page_cache_warm', 5 );
}

function orchard_page_cache_warm( $manual = false ) {
	$config = orchard_page_cache_settings();
	if ( $manual ) {
		update_option( 'orchard_pc_manual_warming', wp_generate_uuid4(), false );
	}
	$manual_token = get_option( 'orchard_pc_manual_warming', '' );
	if ( ! $manual_token && ! $config['preload'] ) {
		return;
	}
	if ( $config['edge'] && orchard_page_cache_edge_pending() && (int) get_option( 'orchard_page_cache_edge_failures', 0 ) < 7 ) {
		orchard_page_cache_schedule( 'orchard_page_cache_warm', 60 );
		return;
	}
	$lease = orchard_page_cache_lease( 'warm', 90 );
	if ( ! $lease ) {
		orchard_page_cache_schedule( 'orchard_page_cache_warm', 30 );
		return;
	}
	$limit = min( 8, max( 1, (int) $config['warm_batch'] ) );
	$now = time();
	$due = array();
	$retries = array();
	foreach ( orchard_page_cache_jobs( 'warm', 200 ) as $row ) {
		$job = json_decode( $row->option_value, true );
		if ( ( $job['due'] ?? 0 ) > $now ) {
			continue;
		}
		if ( ! empty( $job['attempts'] ) ) {
			$retries[] = array( $row, $job );
		} else {
			$due[] = array( $row, $job );
		}
	}
	foreach ( array_slice( array_merge( $due, $retries ), 0, $limit ) as $entry ) {
		list( $row, $job ) = $entry;
		$url = orchard_page_cache_url( $job['url'] ?? false );
		$status = 'Skipped an ineligible URL.';
		if ( $url ) {
			$response = wp_safe_remote_get( $url, array( 'timeout' => 5, 'redirection' => 0, 'user-agent' => ORCHARD_HTTP_AGENT,
				'headers' => array( 'Accept' => 'text/html' ), 'cookies' => array(), 'limit_response_size' => Orchard_Page_Store::LIMIT + 1 ) );
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code === 0 || $code === 429 || $code >= 500 ) {
				$retried = orchard_page_cache_retry_warm( $row, $job );
				if ( true === $retried ) {
					update_option( 'orchard_page_cache_warm_status', 'Retry pending for ' . $url, false );
					continue;
				}
				if ( null === $retried ) {
					continue;
				}
			}
			$from_edge = orchard_page_cache_served_by_edge( $response );
			if ( $from_edge ) {
				$retried = orchard_page_cache_retry_warm( $row, $job );
				if ( true === $retried ) {
					update_option( 'orchard_page_cache_warm_status', 'Retry pending for ' . $url . ' (served by Cloudflare)', false );
					continue;
				}
				if ( null === $retried ) {
					continue;
				}
			}
			$html = wp_remote_retrieve_body( $response );
			$complete = strlen( $html ) <= Orchard_Page_Store::LIMIT && orchard_page_cache_complete_html( $html );
			$state = strtoupper( (string) wp_remote_retrieve_header( $response, 'x-orchard-cache' ) );
			if ( $from_edge ) {
				$status = 'Served by Cloudflare; origin fill unconfirmed for ' . $url;
			} elseif ( $code === 200 && $complete && in_array( $state, array( 'MISS', 'HIT', 'EARLY-HIT' ), true ) ) {
				$status = 'Warmed ' . $url;
			} else {
				$status = $code === 200 ? 'Fetched; cache fill unconfirmed for ' . $url : 'Fetch failed (' . $code . ') ' . $url;
			}
		}
		update_option( 'orchard_page_cache_warm_status', $status, false );
		orchard_page_cache_ack( $row );
	}
	orchard_page_cache_ack( $lease );
	if ( orchard_page_cache_job_count( 'warm' ) ) {
		orchard_page_cache_schedule( 'orchard_page_cache_warm', 20 );
	} elseif ( $manual_token ) {
		orchard_page_cache_ack( (object) array( 'option_name' => 'orchard_pc_manual_warming', 'option_value' => $manual_token ) );
	}
}

function orchard_page_cache_served_by_edge( $response ) {
	$edge = strtoupper( (string) wp_remote_retrieve_header( $response, 'cf-cache-status' ) );
	return in_array( $edge, array( 'HIT', 'STALE', 'UPDATING', 'REVALIDATED' ), true );
}

function orchard_page_cache_revision( $url, $epoch = null ) {
	$epoch = $epoch ?? get_option( 'orchard_page_cache_epoch' );
	return (string) orchard_page_cache_index_get( orchard_page_cache_revision_name( $epoch, $url ) );
}

function orchard_page_cache_request_url( $path ) {
	$parts = wp_parse_url( get_option( 'home' ) );
	return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $path;
}

function orchard_page_cache_recent_slot( $url ) {
	return 'orchard_pc_recent_slot_' . ( hexdec( substr( hash( 'sha256', $url ), 0, 6 ) ) % 64 );
}

function orchard_page_cache_request_state( $url, $epoch, $recent_warm ) {
	if ( ! $recent_warm ) {
		return array( orchard_page_cache_revision( $url, $epoch ), 0 );
	}
	global $wpdb;
	$revision = orchard_page_cache_revision_name( $epoch, $url );
	$slot = orchard_page_cache_recent_slot( $url );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read both request markers by their unique names.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name,option_value FROM {$wpdb->prefix}orchard_pc_index WHERE option_name IN (%s,%s)", $revision, $slot ), OBJECT_K );
	return array( (string) ( $rows[ $revision ]->option_value ?? '' ), (int) substr( $rows[ $slot ]->option_value ?? '', 0, 10 ) );
}

function orchard_page_cache_recent( $url, $sampled_at = 0 ) {
	if ( ! orchard_page_cache_settings()['recent_warm'] || $sampled_at + 600 > time() ) {
		return;
	}
	$slot = orchard_page_cache_recent_slot( $url );
	$seen = (int) substr( (string) orchard_page_cache_index_get( $slot ), 0, 10 );
	if ( $seen + 600 > time() ) {
		return;
	}
	orchard_page_cache_index_set( $slot, sprintf( '%010d', time() ) . '|' . $url );
}

function orchard_page_cache_recent_slots() {
	$slots = array();
	for ( $i = 0; $i < 64; ++$i ) {
		$slots[] = 'orchard_pc_recent_slot_' . $i;
	}
	return $slots;
}

function orchard_page_cache_recent_urls( $limit = 24 ) {
	global $wpdb;
	$slots = orchard_page_cache_recent_slots();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Read the fixed set of plugin-owned visit slots by their unique names.
	$values = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->prefix}orchard_pc_index WHERE option_name IN (" . implode( ',', array_fill( 0, count( $slots ), '%s' ) ) . ')', $slots ) );
	$cutoff = sprintf( '%010d', time() - DAY_IN_SECONDS );
	$values = array_filter( $values, static function ( $value ) use ( $cutoff ) {
		return strcmp( substr( $value, 0, 10 ), $cutoff ) >= 0;
	} );
	rsort( $values, SORT_STRING );
	$urls = array();
	foreach ( array_slice( $values, 0, $limit ) as $value ) {
		$urls[] = substr( $value, 11 );
	}
	return $urls;
}

function orchard_page_cache_warm_recent() {
	if ( ! orchard_page_cache_settings()['recent_warm'] ) {
		return;
	}
	foreach ( orchard_page_cache_recent_urls() as $url ) {
		if ( orchard_page_cache_url( $url ) ) {
			orchard_page_cache_queue( 'warm', $url );
		}
	}
}

function orchard_page_cache_context_current( $context, $edge = false ) {
	global $wpdb;
	$revision = orchard_page_cache_revision_name( $context['epoch'], $context['url'] );
	$sql = "SELECT e.option_value AS epoch, r.option_value AS revision FROM $wpdb->options e
		LEFT JOIN {$wpdb->prefix}orchard_pc_index r ON r.option_name=%s WHERE e.option_name='orchard_page_cache_epoch'";
	if ( $edge ) {
		$sql .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}orchard_pc_index WHERE option_name = %s)
			AND COALESCE((SELECT option_value FROM $wpdb->options WHERE option_name='orchard_page_cache_edge_wanted'),'')
			= COALESCE((SELECT option_value FROM $wpdb->options WHERE option_name='orchard_page_cache_edge_done'),'')";
	}
	$args = $edge ? array( $revision, orchard_page_cache_job_name( 'purge', $context['url'] ) ) : array( $revision );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- SQL assembled solely from fixed clauses above.
	$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ) );
	return $row && $row->epoch === $context['epoch'] && (string) $row->revision === $context['rev'];
}
