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
		wp_add_dashboard_widget( 'orchard_pc_cdn', 'Orchard Page Cache · Cloudflare CDN', 'orchard_page_cache_cdn_panel' );
	}
}

function orchard_page_cache_cdn_panel() {
	$enabled = (bool) orchard_page_cache_settings()['edge'];
	$credentials = orchard_page_cache_credentials();
	$result = get_option( 'orchard_pc_cdn_check', array() );
	?>
	<p>Orchard integration <strong><?php echo $enabled ? 'Enabled' : 'Disabled'; ?></strong></p>
	<?php if ( ! $enabled ) { return; } ?>
	<?php if ( empty( $result['time'] ) || ( $result['url'] ?? '' ) !== home_url( '/' ) ) : ?>
	<p>Homepage edge cache <strong>Awaiting first check</strong></p>
	<?php else : ?>
	<p>Homepage edge cache <strong><?php
	if ( time() - $result['time'] > 2 * HOUR_IN_SECONDS ) {
		echo 'Check overdue';
	} else {
		echo $result['hit'] ? 'Working' : 'No verified hit';
	}
	?></strong></p>
	<p>Last homepage check <strong><?php echo esc_html( wp_date( 'M j, Y H:i T', $result['time'] ) ); ?></strong><br>
	<?php echo esc_html( implode( ' → ', $result['statuses'] ) . ( $result['location'] ? ' · ' . $result['location'] : '' ) ); ?></p>
	<?php endif; ?>
	<p><?php echo $credentials ? 'API credentials configured.' : 'API credentials missing.'; ?>
	<?php echo orchard_page_cache_edge_pending() ? 'Purge pending.' : 'No purge pending.'; ?>
	<?php echo esc_html( get_option( 'orchard_page_cache_edge_error', '' ) ); ?></p>
	<p>Orchard checks the public homepage hourly using an anonymous request. A Cloudflare HIT confirms edge caching for that page.</p>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_check_cdn', 'Check Cloudflare now' );
}
