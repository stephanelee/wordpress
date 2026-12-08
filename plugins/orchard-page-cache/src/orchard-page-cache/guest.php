<?php
defined( 'ABSPATH' ) || exit;

function orchard_page_cache_guest_name( $action ) {
	return is_string( $action ) && preg_match( '/^orchard_public_[a-z][a-z0-9_]{0,48}$/D', $action ) &&
		! preg_match( '/auth|login|logout|admin|rest|delete|edit|update|password|checkout|payment|account|upload|private|session/i', $action );
}

function orchard_page_cache_guest_action( $action ) {
	return orchard_page_cache_guest_name( $action ) && in_array( $action, orchard_page_cache_lines( orchard_page_cache_settings()['nonce_actions'] ), true );
}

function orchard_page_cache_plain_guest() {
	if ( is_user_logged_in() || ! empty( $_COOKIE ) || ! empty( $_SERVER['HTTP_COOKIE'] ) || session_status() === PHP_SESSION_ACTIVE ) {
		return false;
	}
	foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST',
		'REMOTE_USER', 'HTTP_X_AUTH_TOKEN', 'HTTP_X_API_KEY', 'HTTP_X_REMOTE_USER', 'HTTP_X_FORWARDED_USER',
		'HTTP_X_FORWARDED_AUTHORIZATION', 'HTTP_PROXY_AUTHORIZATION', 'HTTP_CF_ACCESS_JWT_ASSERTION', 'HTTP_CF_ACCESS_AUTHENTICATED_USER_EMAIL' ) as $key ) {
		if ( ! empty( $_SERVER[ $key ] ) ) {
			return false;
		}
	}
	global $wp_filter;
	foreach ( $wp_filter['nonce_user_logged_out']->callbacks ?? array() as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			if ( $callback['function'] !== array( 'Orchard_Page_Delivery', 'observe_guest_nonce' ) ) {
				return false;
			}
		}
	}
	return true;
}

function orchard_page_cache_guest_nonce_field( $action, $name = '_wpnonce' ) {
	if ( ! orchard_page_cache_guest_name( $action ) || ! is_string( $name ) || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/D', $name ) ) {
		return '';
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Any query selects the dynamic form.
	if ( ! orchard_page_cache_guest_action( $action ) || ! orchard_page_cache_plain_guest() || ! empty( $_GET ) ) {
		return wp_nonce_field( $action, $name, false, false );
	}
	$uri = orchard_page_cache_request_value( 'REQUEST_URI', '/' );
	if ( ! orchard_page_cache_public_path( $uri, orchard_page_cache_settings()['exclusions'] ) ) {
		return wp_nonce_field( $action, $name, false, false );
	}
	wp_enqueue_script( 'orchard-public-forms', plugins_url( 'guest.js', __FILE__ ), array(), ORCHARD_CACHE_RELEASE, true );
	return '<span data-orchard-guest="' . esc_attr( $action ) . '" data-field="' . esc_attr( base64_encode( $name ) ) .
		'" data-endpoint="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"><a href="' .
		esc_url( add_query_arg( 'orchard_live_form', '1', orchard_page_cache_request_url( $uri ) ) ) .
		'">' . esc_html__( 'Open the live form', 'orchard-page-cache' ) . '</a></span>';
}

function orchard_page_cache_normalize_origin( $url, $allow_path = false ) {
	$parts = wp_parse_url( (string) $url );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return '';
	}
	if ( ! $allow_path && ( isset( $parts['user'] ) || isset( $parts['pass'] ) ||
		( isset( $parts['path'] ) && '' !== $parts['path'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) ) {
		return '';
	}
	$scheme       = strtolower( (string) $parts['scheme'] );
	$host         = strtolower( (string) $parts['host'] );
	$port         = isset( $parts['port'] ) ? (int) $parts['port'] : null;
	$default_port = 'https' === $scheme ? 443 : ( 'http' === $scheme ? 80 : null );
	return $scheme . '://' . $host . ( null !== $port && $port !== $default_port ? ':' . $port : '' );
}

function orchard_page_cache_expected_origin() {
	return orchard_page_cache_normalize_origin( get_option( 'home' ), true );
}

function orchard_page_cache_guest_token() {
	nocache_headers();
	header( 'Cloudflare-CDN-Cache-Control: no-store' );
	// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public token bootstrap cannot require a prior nonce. The action is strictly allowlisted below and authenticated requests are rejected.
	$action = isset( $_POST['guest_action'] ) && is_string( $_POST['guest_action'] ) ? wp_unslash( $_POST['guest_action'] ) : '';
	$origin = orchard_page_cache_request_value( 'HTTP_ORIGIN' );
	$expected_origin = orchard_page_cache_expected_origin();
	if ( ( orchard_page_cache_request_value( 'REQUEST_METHOD' ) ) !== 'POST' || ! orchard_page_cache_guest_action( $action ) ||
		! orchard_page_cache_plain_guest() || ( '' !== $origin && ( '' === $expected_origin || orchard_page_cache_normalize_origin( $origin ) !== $expected_origin ) ) ) {
		wp_send_json_error( array( 'message' => __( 'Guest refresh is unavailable.', 'orchard-page-cache' ) ), 403 );
	}
	wp_send_json_success( array( 'token' => wp_create_nonce( $action ) ) );
}

function orchard_page_cache_guest_register() {
	add_shortcode( 'orchard_guest_nonce', function ( $atts ) {
		$atts = shortcode_atts( array( 'action' => '', 'name' => '_wpnonce' ), $atts );
		return orchard_page_cache_guest_nonce_field( $atts['action'], $atts['name'] );
	} );
	add_action( 'wp_ajax_nopriv_orchard_page_cache_guest_token', 'orchard_page_cache_guest_token' );
	add_action( 'wp_ajax_orchard_page_cache_guest_token', 'orchard_page_cache_guest_token' );
}
