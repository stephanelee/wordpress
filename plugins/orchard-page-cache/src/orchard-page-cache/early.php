<?php
defined( 'ABSPATH' ) || exit;

( static function ( $snapshot ) {
	// Runs from the advanced-cache drop-in, before ordinary plugins and the main query.
	if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ||
		( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || wp_doing_ajax() || is_admin() || headers_sent() ||
		( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ||
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Bypass every request with form data.
		! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] || ! empty( $_POST ) || ! empty( $_COOKIE ) ||
		! empty( $_SERVER['CONTENT_LENGTH'] ) || has_filter( 'orchard_page_cache_bypass' ) || is_multisite() ) {
		return;
	}
	foreach ( array( 'REMOTE_USER', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST', 'REDIRECT_HTTP_AUTHORIZATION' ) as $name ) {
		if ( isset( $_SERVER[ $name ] ) && '' !== $_SERVER[ $name ] ) {
			return;
		}
	}
	$fast = null !== $snapshot;
	if ( ! $fast && ! in_array( plugin_basename( __DIR__ . '/orchard-page-cache.php' ), (array) get_option( 'active_plugins' ), true ) ) {
		return;
	}
	$config = $fast ? $snapshot['orchard_page_cache_settings'] : get_option( 'orchard_page_cache_settings', array() );
	if ( empty( $config['early'] ) ) {
		return;
	}
	require_once __DIR__ . '/request.php';
	if ( $fast && ( $snapshot['orchard_pc_release'] ?? '' ) !== ORCHARD_CACHE_RELEASE ) {
		return;
	}
	$path = orchard_page_cache_request_path( $config['campaigns'] ?? true, $config['excluded_campaign_tags'] ?? '' );
	if ( ! orchard_page_cache_reload_headers_ok() || ! orchard_page_cache_early_path_allowed( $path, $config, $snapshot ) ) {
		return;
	}
	$allowed = array( 'HTTP_HOST', 'HTTP_ACCEPT', 'HTTP_ACCEPT_LANGUAGE', 'HTTP_ACCEPT_ENCODING', 'HTTP_USER_AGENT', 'HTTP_CONNECTION',
		'HTTP_REFERER', 'HTTP_PRIORITY', 'HTTP_UPGRADE_INSECURE_REQUESTS', 'HTTP_SEC_FETCH_DEST', 'HTTP_SEC_FETCH_MODE',
		'HTTP_SEC_FETCH_SITE', 'HTTP_SEC_FETCH_USER', 'HTTP_SEC_CH_UA', 'HTTP_SEC_CH_UA_MOBILE', 'HTTP_SEC_CH_UA_PLATFORM',
		'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_PORT', 'HTTP_X_REAL_IP', 'HTTP_TRUE_CLIENT_IP',
		'HTTP_VIA', 'HTTP_CDN_LOOP', 'HTTP_X_REQUEST_ID', 'HTTP_CF_CONNECTING_IP', 'HTTP_CF_RAY', 'HTTP_CF_VISITOR',
		'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_CACHE_CONTROL', 'HTTP_PRAGMA' );
	foreach ( $_SERVER as $name => $value ) {
		// Apache can populate this variable with an empty string for anonymous requests.
		if ( 'HTTP_AUTHORIZATION' === $name && '' === $value ) {
			continue;
		}
		if ( strpos( $name, 'HTTP_' ) === 0 && ! in_array( $name, $allowed, true ) ) {
			return;
		}
	}
	$accept = orchard_page_cache_request_value( 'HTTP_ACCEPT', '*/*' );
	if ( $accept !== '*/*' && ( ! preg_match( '~^text/html(?:,|$)~i', $accept ) || stripos( $accept, 'json' ) !== false ) ) {
		return;
	}
	$home = $fast ? $snapshot['parsed_home'] : wp_parse_url( get_option( 'home' ) );
	if ( empty( $home['host'] ) || empty( $home['scheme'] ) ) {
		return;
	}
	$host = $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
	if ( strcasecmp( $host, orchard_page_cache_request_value( 'HTTP_HOST' ) ) !== 0 || $home['scheme'] !== ( is_ssl() ? 'https' : 'http' ) ||
		! orchard_page_cache_forwarded_headers_ok( $home ) ) {
		return;
	}
	$url = $home['scheme'] . '://' . $host . $path;
	$epoch = $fast ? ( $snapshot['orchard_page_cache_epoch'] ?? '' ) : get_option( 'orchard_page_cache_epoch' );
	if ( ! $epoch || ( ! $fast && ! get_option( 'orchard_pc_index_version' ) ) ) {
		return;
	}
	if ( $fast ) {
		if ( $snapshot['request_url'] !== $url ) {
			return;
		}
		$rev = $snapshot['revision'];
	} else {
		global $wpdb;
		require_once __DIR__ . '/metadata.php';
		$rev = (string) orchard_page_cache_index_get( orchard_page_cache_revision_name( $epoch, $url ) );
		if ( $wpdb->last_error ) {
			return;
		}
	}
	$ttl = max( 0, min( DAY_IN_SECONDS, (int) ( $config['ttl'] ?? DAY_IN_SECONDS ) ) );
	if ( $fast ) {
		$entry = $snapshot['entry'];
	} else {
		require_once __DIR__ . '/storage.php';
		$dir = get_option( 'orchard_pc_early_dir', '' );
		if ( ! orchard_page_cache_early_dir_valid( $dir, $home ) ) {
			return;
		}
		$entry = Orchard_Page_Store::read_at( $dir, orchard_page_cache_early_key( array( 'url' => $url ) ), $ttl );
	}
	if ( ! $entry || ! isset( $entry[3]['headers'], $entry[3]['post_id'], $entry[3]['url'], $entry[3]['rev'], $entry[3]['epoch'] ) ||
		! is_array( $entry[3]['headers'] ) || ! is_int( $entry[3]['post_id'] ) || ( $entry[3]['release'] ?? '' ) !== ORCHARD_CACHE_RELEASE ||
		$entry[3]['url'] !== $url || $entry[3]['rev'] !== $rev || $entry[3]['epoch'] !== $epoch ) {
		return;
	}
	// An obsolete manifest may point at a deleted predecessor of a reused URL.
	if ( $fast && ! $snapshot['visible'] ) {
		add_filter( 'orchard_page_cache_bypass', '__return_true', PHP_INT_MAX );
		return;
	}
	if ( ! $fast && ! empty( $entry[3]['post_id'] ) ) {
		$post = get_post( $entry[3]['post_id'] );
		if ( ! $post || $post->post_status !== 'publish' || $post->post_password !== '' ) {
			return;
		}
	}
	$edge = orchard_page_cache_managed_edge_path( $path, $config );
	if ( $edge ) {
		$locale = $fast ? ( ( $snapshot['WPLANG'] ?? '' ) ?: 'en_US' ) : orchard_page_cache_site_locale();
		if ( ( $entry[3]['edge_locale'] ?? '' ) !== $locale || has_filter( 'orchard_page_cache_negotiated_locale' ) ||
			( ! $fast && determine_locale() !== $locale ) ) {
			return;
		}
	}
	if ( $fast && $edge && ! $snapshot['edge_ready'] ) {
		return;
	}
	if ( ! $fast && ! orchard_page_cache_context_current( $entry[3], $edge ) ) {
		// Only an edge-only denial (such as a pending purge) may fall back to a normal cache hit.
		if ( ! $edge || ! orchard_page_cache_context_current( $entry[3] ) ) {
			add_filter( 'orchard_page_cache_bypass', '__return_true', PHP_INT_MAX );
		}
		return;
	}
	$remaining = $ttl ? $entry[2] + $ttl - time() : 0;
	if ( ( $ttl && $remaining <= 0 ) || headers_sent() || http_response_code() !== 200 ) {
		return;
	}
	foreach ( headers_list() as $header ) {
		if ( stripos( $header, 'X-Powered-By:' ) !== 0 ) {
			return;
		}
	}
	foreach ( $entry[3]['headers'] as $name => $values ) {
		if ( ! in_array( $name, ORCHARD_PAGE_CACHE_REPLAY_HEADERS, true ) || ! is_array( $values ) ) {
			return;
		}
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || preg_match( '/[\r\n\x00]/', $value ) ) {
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
	orchard_page_cache_browser_headers( (int) ( $config['browser_ttl'] ?? 60 ), $remaining );
	orchard_page_cache_edge_headers( $edge, $config['edge_ttl'] ?? YEAR_IN_SECONDS, $remaining );
	header( 'X-Orchard-Cache: EARLY-HIT' );
	echo $entry[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the verified public HTML response byte for byte.
	exit;
} )( $orchard_page_cache_snapshot ?? null );
