<?php
defined( 'ABSPATH' ) || exit;

( static function () {
	// Runs from the advanced-cache drop-in, before ordinary plugins and the main query.
	if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ||
		( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || headers_sent() ||
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Bypass every request with form data.
		! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] || ! empty( $_POST ) || ! empty( $_COOKIE ) ||
		! empty( $_SERVER['CONTENT_LENGTH'] ) || ! empty( $_SERVER['REMOTE_USER'] ) ||
		! empty( $_SERVER['PHP_AUTH_USER'] ) || ! empty( $_SERVER['PHP_AUTH_PW'] ) || ! empty( $_SERVER['PHP_AUTH_DIGEST'] ) ||
		! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) || has_filter( 'orchard_page_cache_bypass' ) || is_multisite() ) {
		return;
	}
	$plugin = plugin_basename( __DIR__ . '/orchard-page-cache.php' );
	if ( ! in_array( $plugin, (array) get_option( 'active_plugins' ), true ) ) {
		return;
	}
	$config = get_option( 'orchard_page_cache_settings', array() );
	if ( empty( $config['early'] ) || ! empty( $config['edge'] ) ) {
		return;
	}
	require_once __DIR__ . '/request.php';
	require_once __DIR__ . '/storage.php';
	$path = orchard_page_cache_request_path( $config['campaigns'] ?? true, $config['excluded_campaign_tags'] ?? '' );
	if ( ! orchard_page_cache_reload_headers_ok() || ! orchard_page_cache_early_path_matches( $path, $config['early_paths'] ?? '' ) ||
		! orchard_page_cache_public_path( $path, $config['exclusions'] ?? '' ) ) {
		return;
	}
	$allowed = array( 'HTTP_HOST', 'HTTP_ACCEPT', 'HTTP_ACCEPT_LANGUAGE', 'HTTP_ACCEPT_ENCODING', 'HTTP_USER_AGENT', 'HTTP_CONNECTION',
		'HTTP_REFERER', 'HTTP_PRIORITY', 'HTTP_UPGRADE_INSECURE_REQUESTS', 'HTTP_SEC_FETCH_DEST', 'HTTP_SEC_FETCH_MODE',
		'HTTP_SEC_FETCH_SITE', 'HTTP_SEC_FETCH_USER', 'HTTP_SEC_CH_UA', 'HTTP_SEC_CH_UA_MOBILE', 'HTTP_SEC_CH_UA_PLATFORM',
		'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_PORT', 'HTTP_X_REAL_IP', 'HTTP_TRUE_CLIENT_IP',
		'HTTP_VIA', 'HTTP_CDN_LOOP', 'HTTP_X_REQUEST_ID', 'HTTP_CF_CONNECTING_IP', 'HTTP_CF_RAY', 'HTTP_CF_VISITOR',
		'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_CACHE_CONTROL', 'HTTP_PRAGMA' );
	foreach ( $_SERVER as $name => $value ) {
		if ( strpos( $name, 'HTTP_' ) === 0 && ! in_array( $name, $allowed, true ) ) {
			return;
		}
	}
	$scheme = is_ssl() ? 'https' : 'http';
	if ( strtolower( orchard_page_cache_request_value( 'HTTP_X_FORWARDED_PROTO', $scheme ) ) !== $scheme ) {
		return;
	}
	$visitor = json_decode( orchard_page_cache_request_value( 'HTTP_CF_VISITOR', '{"scheme":"' . $scheme . '"}' ), true );
	if ( ! is_array( $visitor ) || ( $visitor['scheme'] ?? '' ) !== $scheme ) {
		return;
	}
	$accept = orchard_page_cache_request_value( 'HTTP_ACCEPT', '*/*' );
	if ( $accept !== '*/*' && ( ! preg_match( '~^text/html(?:,|$)~i', $accept ) || stripos( $accept, 'json' ) !== false ) ) {
		return;
	}
	foreach ( headers_list() as $header ) {
		if ( stripos( $header, 'X-Powered-By:' ) !== 0 ) {
			return;
		}
	}
	$home = wp_parse_url( get_option( 'home' ) );
	$host = $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
	if ( strcasecmp( $host, orchard_page_cache_request_value( 'HTTP_HOST' ) ) !== 0 || $home['scheme'] !== ( is_ssl() ? 'https' : 'http' ) ) {
		return;
	}
	$public_port = (string) ( $home['port'] ?? ( 'https' === $home['scheme'] ? 443 : 80 ) );
	if ( orchard_page_cache_request_value( 'HTTP_X_FORWARDED_PORT', $public_port ) !== $public_port ) {
		return;
	}
	$url = $home['scheme'] . '://' . $host . $path;
	$epoch = get_option( 'orchard_page_cache_epoch' );
	if ( ! get_option( 'orchard_pc_index_version' ) ) {
		return;
	}
	$rev = (string) orchard_page_cache_index_get( orchard_page_cache_revision_name( $epoch, $url ) );
	global $wpdb;
	if ( $wpdb->last_error ) {
		return;
	}
	$key = orchard_page_cache_early_key( array( 'epoch' => $epoch, 'url' => $url, 'rev' => $rev ) );
	$dir = get_option( 'orchard_pc_early_dir', '' );
	if ( ! is_string( $dir ) || $dir === '' || realpath( $dir ) !== $dir || basename( $dir ) !== 'disk_cache' ) {
		return;
	}
	// Pluggable functions used to derive a custom cache name load after this hook.
	if ( defined( 'ORCHARD_CACHE_DIR' ) ) {
		if ( ! is_string( ORCHARD_CACHE_DIR ) || dirname( $dir, 2 ) !== realpath( ORCHARD_CACHE_DIR ) ||
			! preg_match( '/^orchard-[a-f0-9]{32}$/D', basename( dirname( $dir ) ) ) ) {
			return;
		}
	} elseif ( $dir !== Orchard_Page_Store::directory( false ) ) {
		return;
	}
	$guard = defined( 'ORCHARD_CACHE_DIR' ) ? dirname( $dir ) : dirname( $dir, 2 );
	if ( is_link( $guard . '/.htaccess' ) || @file_get_contents( $guard . '/.htaccess' ) !== Orchard_Page_Store::GUARD ||
		file_exists( $dir . '/.htaccess' ) || ( $guard !== dirname( $dir ) && file_exists( dirname( $dir ) . '/.htaccess' ) ) ) {
		return;
	}
	$ttl = max( 0, min( DAY_IN_SECONDS, (int) ( $config['ttl'] ?? DAY_IN_SECONDS ) ) );
	$entry = Orchard_Page_Store::read_at( $dir, $key, $ttl );
	if ( ! $entry || ( $entry[3]['release'] ?? '' ) !== ORCHARD_CACHE_RELEASE || $entry[3]['url'] !== $url || $entry[3]['rev'] !== $rev || $entry[3]['epoch'] !== $epoch ) {
		return;
	}
	if ( ! empty( $entry[3]['post_id'] ) ) {
		$post = get_post( $entry[3]['post_id'] );
		if ( ! $post || $post->post_status !== 'publish' || $post->post_password !== '' ) {
			return;
		}
	}
	if ( http_response_code() !== 200 ) {
		return;
	}
	foreach ( $entry[3]['headers'] as $name => $values ) {
		foreach ( $values as $value ) {
			if ( ! preg_match( '/^[a-z0-9-]+$/D', $name ) || ! is_string( $value ) || preg_match( '/[\r\n]/', $value ) ) {
				return;
			}
		}
	}
	foreach ( $entry[3]['headers'] as $name => $values ) {
		foreach ( $values as $value ) {
			header( $name . ': ' . $value, false );
		}
	}
	header( 'Content-Type: ' . $entry[1] );
	orchard_page_cache_browser_headers( (int) ( $config['browser_ttl'] ?? 60 ), $ttl ? max( 1, $entry[2] + $ttl - time() ) : 0 );
	header( 'Cloudflare-CDN-Cache-Control: no-store' );
	header( 'X-Orchard-Cache: EARLY-HIT' );
	echo $entry[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the verified public HTML response byte for byte.
	exit;
} )();
