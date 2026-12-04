<?php
/**
 * WordPress admin screens for Orchard Object Cache.
 */

use Orchard\ObjectCache\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/viewer.php';

function orchard_object_cache_settings_url() {
	return admin_url( 'options-general.php?page=orchard-object-cache' );
}

function orchard_object_cache_size_ajax() {
	if ( ! current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' ) ) {
		wp_send_json_error( null, 403 );
	}
	check_ajax_referer( 'orchard_object_cache_size' );
	$cursor = isset( $_POST['cursor'] ) ? wp_unslash( $_POST['cursor'] ) : '';
	if ( ! is_string( $cursor ) || ! preg_match( '/^[0-9]{1,20}$/D', $cursor ) ) {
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
	if ( current_user_can( 'manage_options' ) ) {
		$links = array( 'settings' => '<a href="' . esc_url( orchard_object_cache_settings_url() ) . '">' . esc_html__( 'Settings', 'orchard-object-cache' ) . '</a>' ) + $links;
	}
	return $links;
}

function orchard_object_cache_menu() {
	add_options_page( 'Orchard Object Cache', 'Orchard Object Cache', 'manage_options', 'orchard-object-cache', 'orchard_object_cache_settings_page' );
}

function orchard_object_cache_dashboard_widget() {
	if ( current_user_can( 'manage_options' ) ) {
		wp_add_dashboard_widget( 'orchard_object_cache_status', 'Orchard Object Cache', 'orchard_object_cache_dashboard_status' );
	}
}

function orchard_object_cache_dashboard_status() {
	$issue = Plugin::issue();
	echo '<p><strong>' . esc_html__( 'Status', 'orchard-object-cache' ) . '</strong> &middot; ' . esc_html( $issue ?: __( 'Connected', 'orchard-object-cache' ) ) . '</p>';
	echo '<p><a href="' . esc_url( orchard_object_cache_settings_url() ) . '">' . esc_html__( 'Settings', 'orchard-object-cache' ) . '</a></p>';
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
		echo '<div class="notice notice-success"><p>Object cache flushed.</p></div>';
	} elseif ( 'failed' === $status ) {
		echo '<div class="notice notice-error"><p>Orchard could not flush the object cache. Check the drop-in and Redis connection.</p></div>';
	}
	if ( ! Plugin::active() ) {
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="orchard_object_cache_flush">';
	wp_nonce_field( 'orchard_object_cache_flush' );
	echo '<button type="submit" class="button">Flush object cache</button>';
	echo '<p class="description">Invalidates cached WordPress objects for this installation, including all its sites on multisite.</p></form>';
}

function orchard_object_cache_handle_flush() {
	if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) || ! orchard_object_cache_can_flush() ) {
		wp_die( 'You cannot perform this cache action.', '', array( 'response' => 403 ) );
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
	echo '<h3>Last 24 hours (UTC)</h3><table class="widefat striped"><thead><tr>';
	foreach ( array( 'Hour', 'Requests', 'Hit rate', 'Redis calls/request', 'Redis ms/request', 'Requests ≥20 ms in Redis', 'URL prefetch hits / loaded', 'Encoding savings (KiB)' ) as $label ) {
		echo '<th>' . esc_html( $label ) . '</th>';
	}
	echo '</tr></thead><tbody>';
	foreach ( $cache->history() as $hour => $row ) {
		$requests = max( 1, $row['requests'] ?? 0 );
		$hits = ( $row['local_hits'] ?? 0 ) + ( $row['redis_hits'] ?? 0 );
		$reads = $hits + ( $row['misses'] ?? 0 );
		$cells = array(
			substr( (string) $hour, 4, 2 ) . '-' . substr( (string) $hour, 6, 2 ) . ' ' . substr( (string) $hour, 8, 2 ) . ':00',
			$row['requests'] ?? 0,
			$reads ? number_format( 100 * $hits / $reads, 1 ) . '%' : '—',
			number_format( ( $row['redis_calls'] ?? 0 ) / $requests, 1 ),
			number_format( ( $row['redis_us'] ?? 0 ) / ( 1000 * $requests ), 2 ),
			$row['requests_20ms_plus'] ?? '—',
			( $row['url_prefetch_hits'] ?? 0 ) . ' / ' . ( $row['url_prefetched'] ?? 0 ),
			number_format( ( $row['encoded_bytes_saved'] ?? 0 ) / 1024, 1 ),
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
	$issue  = Plugin::issue();
	echo '<div class="wrap"><h1>Orchard Object Cache</h1><h2>' . esc_html__( 'Connection', 'orchard-object-cache' ) . '</h2><dl>';
	$details = array(
		'Status'  => $issue ?: __( 'Connected', 'orchard-object-cache' ),
		'Drop-in' => $cache ? __( 'Active', 'orchard-object-cache' ) : __( 'Inactive', 'orchard-object-cache' ),
		'URL prefetch' => ( $config['url_prefetch'] ?? true ) ? 'Enabled' : 'Disabled',
		'Compression' => ! empty( $config['compression'] ) && function_exists( 'gzcompress' ) ? 'zlib (fast)' : 'Off',
		'Redis namespace' => Orchard\ObjectCache\uses_custom_prefix( $config ) ? 'Custom prefix from wp-config.php' : 'Automatic for this installation',
		'Client'  => 'PhpRedis ' . ( phpversion( 'redis' ) ?: __( 'unavailable', 'orchard-object-cache' ) ),
		'TLS'     => empty( $config['tls'] ) ? __( 'Off', 'orchard-object-cache' ) : __( 'On', 'orchard-object-cache' ),
	);
	foreach ( $details as $label => $value ) {
		echo '<dt><strong>' . esc_html( $label ) . '</strong></dt><dd>' . esc_html( $value ) . '</dd>';
	}
	if ( current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' ) ) {
		echo '<dt><strong>Estimated site cache size in Redis</strong></dt><dd>';
		if ( $cache && '' === $issue ) {
			wp_enqueue_script( 'orchard-object-cache-size', plugins_url( 'cache-size.js', __FILE__ ), array(), '1.3.3', true );
			echo '<span id="orchard-object-cache-size" role="status" data-nonce="' . esc_attr( wp_create_nonce( 'orchard_object_cache_size' ) ) . '"></span>';
			echo '<noscript>Enable JavaScript to measure cache size.</noscript>';
		} else {
			echo 'Unavailable';
		}
		echo '</dd>';
	}
	echo '</dl>';
	orchard_object_cache_flush_form();
	echo '<h2>' . esc_html__( 'Analytics', 'orchard-object-cache' ) . '</h2>';
	orchard_object_cache_analytics_settings( $config );
	if ( $cache && '' === $issue ) {
		echo '<h3>' . esc_html__( 'Current UTC hour', 'orchard-object-cache' ) . '</h3><dl>';
		foreach ( $cache->hourly() ?? array() as $metric => $value ) {
			echo '<dt>' . esc_html( ucwords( str_replace( '_', ' ', $metric ) ) ) . '</dt><dd>' . esc_html( (string) $value ) . '</dd>';
		}
		echo '</dl>';
		orchard_object_cache_hourly_table( $cache );
	}
	orchard_object_cache_redis_viewer();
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
