<?php
defined( 'ABSPATH' ) || exit;

function orchard_page_cache_check_cdn() {
	if ( ! orchard_page_cache_settings()['edge'] ) {
		return;
	}
	$url = home_url( '/' );
	$result = array( 'url' => $url, 'statuses' => array(), 'hit' => false, 'location' => '' );
	for ( $attempt = 0; $attempt < 2; ++$attempt ) {
		$response = wp_safe_remote_get( $url, array(
			'timeout' => 6, 'redirection' => 0, 'limit_response_size' => Orchard_Page_Store::LIMIT + 1,
			'user-agent' => ORCHARD_HTTP_AGENT, 'headers' => array( 'Accept' => 'text/html' ), 'cookies' => array(),
		) );
		$code = (int) wp_remote_retrieve_response_code( $response );
		$ray = (string) wp_remote_retrieve_header( $response, 'cf-ray' );
		$status = strtoupper( (string) wp_remote_retrieve_header( $response, 'cf-cache-status' ) );
		if ( is_wp_error( $response ) ) {
			$result['statuses'][] = 'Request failed';
			break;
		}
		if ( 200 !== $code ) {
			$result['statuses'][] = 'HTTP ' . $code;
			break;
		}
		if ( ! preg_match( '/^[0-9a-f]+-([a-z]{3})$/iD', $ray, $matches ) ) {
			$result['statuses'][] = 'No Cloudflare edge header';
			break;
		}
		$result['location'] = strtoupper( $matches[1] );
		$result['statuses'][] = preg_match( '/^[A-Z_]{1,24}$/D', $status ) ? $status : 'No cache status';
		if ( 'HIT' === $status && stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'text/html' ) === 0 ) {
			$result['hit'] = true;
			break;
		}
	}
	$result['time'] = time();
	update_option( 'orchard_pc_cdn_check', $result, false );
}

function orchard_page_cache_check_cdn_now() {
	orchard_page_cache_authorize( 'orchard_page_cache_check_cdn' );
	orchard_page_cache_check_cdn();
	wp_safe_redirect( admin_url( 'options-general.php?page=orchard-page-cache' ) );
	exit;
}

function orchard_page_cache_dashboard_widget() {
	if ( current_user_can( 'manage_options' ) ) {
		wp_add_dashboard_widget( 'orchard_pc_cdn', __( 'Orchard Page Cache · Cloudflare CDN', 'orchard-page-cache' ), 'orchard_page_cache_cdn_panel' );
	}
}

function orchard_page_cache_cdn_panel() {
	$enabled = (bool) orchard_page_cache_settings()['edge'];
	$credentials = orchard_page_cache_credentials();
	$result = get_option( 'orchard_pc_cdn_check', array() );
	?>
	<p><?php esc_html_e( 'Orchard integration', 'orchard-page-cache' ); ?> <strong><?php echo $enabled ? esc_html__( 'Enabled', 'orchard-page-cache' ) : esc_html__( 'Disabled', 'orchard-page-cache' ); ?></strong></p>
	<?php
	if ( ! $enabled ) {
		$error = get_option( 'orchard_page_cache_edge_error', '' );
		if ( orchard_page_cache_edge_pending() || $error ) {
			echo '<p>' . ( orchard_page_cache_edge_pending() ? esc_html__( 'Purge pending.', 'orchard-page-cache' ) . ' ' : '' ) . esc_html( orchard_page_cache_status_text( $error ) ) . '</p>';
		}
		return;
	}
	?>
	<?php if ( empty( $result['time'] ) || ( $result['url'] ?? '' ) !== home_url( '/' ) ) : ?>
	<p><?php esc_html_e( 'Homepage edge cache', 'orchard-page-cache' ); ?> <strong><?php esc_html_e( 'Awaiting first check', 'orchard-page-cache' ); ?></strong></p>
	<?php else : ?>
	<p><?php esc_html_e( 'Homepage edge cache', 'orchard-page-cache' ); ?> <strong><?php
	if ( time() - $result['time'] > 2 * HOUR_IN_SECONDS ) {
		echo esc_html__( 'Check overdue', 'orchard-page-cache' );
	} else {
		echo $result['hit'] ? esc_html__( 'Working', 'orchard-page-cache' ) : esc_html__( 'No verified hit', 'orchard-page-cache' );
	}
	?></strong></p>
	<p><?php esc_html_e( 'Last homepage check', 'orchard-page-cache' ); ?> <strong><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $result['time'] ) ); ?></strong><br>
	<?php echo esc_html( implode( ' → ', array_map( 'orchard_page_cache_status_text', $result['statuses'] ) ) . ( $result['location'] ? ' · ' . $result['location'] : '' ) ); ?></p>
	<?php endif; ?>
	<p><?php echo $credentials ? esc_html__( 'API credentials configured.', 'orchard-page-cache' ) : esc_html__( 'API credentials missing.', 'orchard-page-cache' ); ?>
	<?php echo orchard_page_cache_edge_pending() ? esc_html__( 'Purge pending.', 'orchard-page-cache' ) : esc_html__( 'No purge pending.', 'orchard-page-cache' ); ?>
	<?php echo esc_html( orchard_page_cache_status_text( get_option( 'orchard_page_cache_edge_error', '' ) ) ); ?></p>
	<p><?php esc_html_e( 'The hourly check requests the homepage without cookies. The managed Cloudflare rule serves requests whose cookies are all on the cookie allowlist and sends other requests with cookies to WordPress. This works on every Cloudflare plan for a short allowlist.', 'orchard-page-cache' ); ?></p>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_check_cdn', __( 'Check Cloudflare now', 'orchard-page-cache' ) );
}
