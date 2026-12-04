<?php
/**
 * WordPress admin screens for Orchard Object Cache.
 */

use Orchard\ObjectCache\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


function orchard_object_cache_settings_url() {
	return is_multisite() ? network_admin_url( 'settings.php?page=orchard-object-cache' ) : admin_url( 'options-general.php?page=orchard-object-cache' );
}

function orchard_object_cache_size_ajax() {
	if ( ! current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' ) ) {
		wp_send_json_error( null, 403 );
	}
	check_ajax_referer( 'orchard_object_cache_size' );
	$cursor = isset( $_POST['cursor'] ) ? filter_var( wp_unslash( $_POST['cursor'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[0-9]{1,20}$/D' ) ) ) : false;
	if ( false === $cursor ) {
		wp_send_json_error( null, 400 );
	}
	$store = Orchard\ObjectCache\make_store();
	$bytes = 0;
	for ( $batch = 0; $batch < 8; ++$batch ) {
		$page = $store->run( 'memory_page', '', array( $cursor ) );
		if ( null === $page ) {
			wp_send_json_error( null, 503 );
		}
		list( $cursor, $size ) = $page;
		$bytes += $size;
		if ( '0' === $cursor ) {
			break;
		}
	}
	wp_send_json_success( array( 'cursor' => $cursor, 'bytes' => $bytes ) );
}

function orchard_object_cache_plugin_links( $links ) {
	if ( orchard_object_cache_can_flush() ) {
		$links = array( 'settings' => '<a href="' . esc_url( orchard_object_cache_settings_url() ) . '">' . esc_html__( 'Settings', 'orchard-object-cache' ) . '</a>' ) + $links;
	}
	return $links;
}

function orchard_object_cache_menu() {
	add_submenu_page( is_multisite() ? 'settings.php' : 'options-general.php', __( 'Orchard Object Cache', 'orchard-object-cache' ),
		__( 'Orchard Object Cache', 'orchard-object-cache' ), is_multisite() ? 'manage_network_options' : 'manage_options',
		'orchard-object-cache', 'orchard_object_cache_settings_page' );
}

function orchard_object_cache_site_analytics_menu() {
	add_options_page( __( 'Orchard Object Cache', 'orchard-object-cache' ), __( 'Orchard Object Cache', 'orchard-object-cache' ), 'manage_options', 'orchard-object-cache-analytics', static function () {
		echo '<div class="wrap"><h1>' . esc_html__( 'Orchard Object Cache', 'orchard-object-cache' ) . '</h1>';
		orchard_object_cache_analytics_settings( Orchard\ObjectCache\settings() );
		echo '</div>';
	} );
}

function orchard_object_cache_dashboard_widget() {
	if ( orchard_object_cache_can_flush() ) {
		wp_add_dashboard_widget( 'orchard_object_cache_status', __( 'Orchard Object Cache', 'orchard-object-cache' ), 'orchard_object_cache_dashboard_status' );
	}
}

function orchard_object_cache_dashboard_status() {
	echo '<p><strong>' . esc_html__( 'Status', 'orchard-object-cache' ) . '</strong> &middot; ' . esc_html( Plugin::current_status() ) . '</p>';
	echo '<p><a href="' . esc_url( orchard_object_cache_settings_url() ) . '">' . esc_html__( 'Settings', 'orchard-object-cache' ) . '</a></p>';
}

function orchard_object_cache_privacy_content() {
	wp_add_privacy_policy_content(
		__( 'Orchard Object Cache', 'orchard-object-cache' ),
		'<p>' . esc_html__( 'This site uses Redis to cache data from WordPress, themes, and plugins. Cached data may contain personal information. If the site uses a hosted Redis service, its provider receives the cached keys and values.', 'orchard-object-cache' ) . '</p><p>' .
		esc_html__( 'When enabled, aggregate cache metrics are retained for 25 hours. URL prefetch stores a digest of eligible public request paths and the associated cache key names for up to one day.', 'orchard-object-cache' ) . '</p>'
	);
}

function orchard_object_cache_register_settings() {
	register_setting(
		'orchard_object_cache',
		'orchard_object_cache_analytics',
		array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => true,
		)
	);
}

function orchard_object_cache_can_flush() {
	return current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
}

function orchard_object_cache_flush_form() {
	if ( ! orchard_object_cache_can_flush() ) {
		return;
	}
	$status = isset( $_GET['orchard_flush'] ) ? sanitize_key( wp_unslash( $_GET['orchard_flush'] ) ) : '';
	if ( $status && ( ! isset( $_GET['orchard_notice_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['orchard_notice_nonce'] ) ), 'orchard_flush_notice_' . $status ) ) ) {
		$status = '';
	}
	if ( 'done' === $status ) {
		echo '<div class="notice notice-success"><p>' . esc_html__( 'Object cache flushed.', 'orchard-object-cache' ) . '</p></div>';
	} elseif ( 'failed' === $status ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Orchard Object Cache could not flush cached objects. Check the drop-in and Redis connection.', 'orchard-object-cache' ) . '</p></div>';
	}
	if ( ! Plugin::active() ) {
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="orchard_object_cache_flush">';
	wp_nonce_field( 'orchard_object_cache_flush' );
	echo '<button type="submit" class="button">' . esc_html__( 'Flush object cache', 'orchard-object-cache' ) . '</button>';
	echo '<p class="description">' . esc_html__( 'Invalidates cached WordPress objects for this installation, including all its sites on multisite.', 'orchard-object-cache' ) . '</p></form>';
}

function orchard_object_cache_handle_flush() {
	if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) || ! orchard_object_cache_can_flush() ) {
		wp_die( esc_html__( 'You cannot perform this cache action.', 'orchard-object-cache' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'orchard_object_cache_flush' );
	$cache  = Plugin::active();
	$status = $cache && $cache->flush() ? 'done' : 'failed';
	$url = add_query_arg(
		array( 'orchard_flush' => $status, 'orchard_notice_nonce' => wp_create_nonce( 'orchard_flush_notice_' . $status ) ),
		orchard_object_cache_settings_url()
	);
	wp_safe_redirect( $url, 303 );
	exit;
}

function orchard_object_cache_hourly_table( $cache ) {
	echo '<h3>' . esc_html__( 'Last 24 hours (UTC)', 'orchard-object-cache' ) . '</h3><table class="widefat striped"><thead><tr>';
	$labels = array(
		__( 'Hour', 'orchard-object-cache' ),
		__( 'Requests', 'orchard-object-cache' ),
		__( 'Hit rate', 'orchard-object-cache' ),
		__( 'Redis calls/request', 'orchard-object-cache' ),
		__( 'Redis ms/request', 'orchard-object-cache' ),
		__( 'Requests ≥20 ms in Redis', 'orchard-object-cache' ),
		__( 'URL prefetch hits / loaded', 'orchard-object-cache' ),
		__( 'Encoding savings (KiB)', 'orchard-object-cache' ),
	);
	foreach ( $labels as $label ) {
		echo '<th>' . esc_html( $label ) . '</th>';
	}
	echo '</tr></thead><tbody>';
	/* translators: PHP date format for an hourly UTC cache metric. */
	$hour_format = _x( 'm-d H:i', 'hourly metrics date format', 'orchard-object-cache' );
	$utc = new DateTimeZone( 'UTC' );
	foreach ( $cache->history() as $hour => $row ) {
		$requests = max( 1, $row['requests'] ?? 0 );
		$hits = ( $row['local_hits'] ?? 0 ) + ( $row['redis_hits'] ?? 0 );
		$reads = $hits + ( $row['misses'] ?? 0 );
		$cells = array(
			wp_date( $hour_format, DateTimeImmutable::createFromFormat( '!YmdH', (string) $hour, $utc )->getTimestamp(), $utc ),
			number_format_i18n( $row['requests'] ?? 0 ),
			/* translators: %s: Localized cache hit rate as a percentage. */
			$reads ? sprintf( __( '%s%%', 'orchard-object-cache' ), number_format_i18n( 100 * $hits / $reads, 1 ) ) : '—',
			number_format_i18n( ( $row['redis_calls'] ?? 0 ) / $requests, 1 ),
			number_format_i18n( ( $row['redis_us'] ?? 0 ) / ( 1000 * $requests ), 2 ),
			isset( $row['requests_20ms_plus'] ) ? number_format_i18n( $row['requests_20ms_plus'] ) : '—',
			number_format_i18n( $row['url_prefetch_hits'] ?? 0 ) . ' / ' . number_format_i18n( $row['url_prefetched'] ?? 0 ),
			number_format_i18n( ( $row['encoded_bytes_saved'] ?? 0 ) / 1024, 1 ),
		);
		echo '<tr>';
		foreach ( $cells as $value ) {
			echo '<td>' . esc_html( (string) $value ) . '</td>';
		}
		echo '</tr>';
	}
	echo '</tbody></table>';
}

function orchard_object_cache_settings_page() {
	$config = Orchard\ObjectCache\settings();
	$cache  = Plugin::active();
	$issue  = Plugin::current_issue();
	echo '<div class="wrap"><h1>' . esc_html__( 'Orchard Object Cache', 'orchard-object-cache' ) . '</h1><h2>' . esc_html__( 'Connection', 'orchard-object-cache' ) . '</h2><dl>';
	$details = array(
		__( 'Status', 'orchard-object-cache' )  => Plugin::current_status(),
		__( 'Drop-in', 'orchard-object-cache' ) => $cache ? __( 'Active', 'orchard-object-cache' ) : __( 'Inactive', 'orchard-object-cache' ),
		__( 'URL prefetch', 'orchard-object-cache' ) => ( $config['url_prefetch'] ?? true ) ? __( 'Enabled', 'orchard-object-cache' ) : __( 'Disabled', 'orchard-object-cache' ),
		__( 'Compression', 'orchard-object-cache' ) => ! empty( $config['compression'] ) && function_exists( 'gzcompress' ) ? __( 'zlib (fast)', 'orchard-object-cache' ) : __( 'Off', 'orchard-object-cache' ),
		__( 'Redis namespace', 'orchard-object-cache' ) => Orchard\ObjectCache\uses_custom_prefix( $config ) ? __( 'Custom prefix from wp-config.php', 'orchard-object-cache' ) : __( 'Automatic for this installation', 'orchard-object-cache' ),
		__( 'Client', 'orchard-object-cache' )  => phpversion( 'redis' ) ? 'PhpRedis ' . phpversion( 'redis' ) : __( 'PhpRedis unavailable', 'orchard-object-cache' ),
		__( 'TLS', 'orchard-object-cache' )     => empty( $config['tls'] ) ? __( 'Off', 'orchard-object-cache' ) : __( 'On', 'orchard-object-cache' ),
	);
	foreach ( $details as $label => $value ) {
		echo '<dt><strong>' . esc_html( $label ) . '</strong></dt><dd>' . esc_html( $value ) . '</dd>';
	}
	if ( current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' ) ) {
		echo '<dt><strong>' . esc_html__( 'Estimated site cache size in Redis', 'orchard-object-cache' ) . '</strong></dt><dd>';
		if ( $cache && '' === $issue ) {
			wp_enqueue_script( 'orchard-object-cache-size', plugins_url( 'cache-size.js', __FILE__ ), array( 'wp-i18n' ), substr( hash_file( 'sha256', __DIR__ . '/cache-size.js' ), 0, 12 ), true );
			wp_set_script_translations( 'orchard-object-cache-size', 'orchard-object-cache' );
			echo '<button type="button" id="orchard-object-cache-measure" class="button hide-if-no-js">' . esc_html__( 'Measure size', 'orchard-object-cache' ) . '</button> ';
			echo '<span id="orchard-object-cache-size" role="status" data-nonce="' . esc_attr( wp_create_nonce( 'orchard_object_cache_size' ) ) . '"></span>';
			echo '<noscript>' . esc_html__( 'Enable JavaScript to measure cache size.', 'orchard-object-cache' ) . '</noscript>';
		} else {
			echo esc_html__( 'Unavailable', 'orchard-object-cache' );
		}
		echo '</dd>';
	}
	echo '</dl>';
	orchard_object_cache_flush_form();
	echo '<h2>' . esc_html__( 'Analytics', 'orchard-object-cache' ) . '</h2>';
	if ( ! is_multisite() ) {
		orchard_object_cache_analytics_settings( $config );
	}
	if ( $cache && '' === $issue ) {
		echo '<h3>' . esc_html__( 'Current UTC hour', 'orchard-object-cache' ) . '</h3><dl>';
		foreach ( $cache->hourly() ?? array() as $metric => $value ) {
			echo '<dt>' . esc_html( Plugin::metric_label( $metric ) ) . '</dt><dd>' . esc_html( number_format_i18n( $value ) ) . '</dd>';
		}
		echo '</dl>';
		orchard_object_cache_hourly_table( $cache );
	}
	echo '</div>';
}

function orchard_object_cache_analytics_settings( $config ) {
	if ( isset( $config['analytics'] ) ) {
		echo '<p>' . esc_html( $config['analytics'] ? __( 'Recording enabled in wp-config.php.', 'orchard-object-cache' ) : __( 'Recording disabled in wp-config.php.', 'orchard-object-cache' ) ) . '</p>';
	} else {
		echo '<form method="post" action="options.php">';
		settings_fields( 'orchard_object_cache' );
		echo '<input type="hidden" name="orchard_object_cache_analytics" value="0"><label><input type="checkbox" name="orchard_object_cache_analytics" value="1" ' . checked( get_option( 'orchard_object_cache_analytics', true ), true, false ) . '> ' . esc_html__( 'Record hourly cache metrics', 'orchard-object-cache' ) . '</label>';
		submit_button();
		echo '</form>';
	}
}
