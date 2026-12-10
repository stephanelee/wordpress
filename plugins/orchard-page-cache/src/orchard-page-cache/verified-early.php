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
	if ( ! isset( $snapshot['entry'] ) ) {
		require_once __DIR__ . '/metadata.php';
	}
	if ( ! $fast && ! in_array( plugin_basename( __DIR__ . '/orchard-page-cache.php' ), (array) get_option( 'active_plugins' ), true ) ) {
		return;
	}
	$config = $fast ? $snapshot['orchard_page_cache_settings'] : get_option( 'orchard_page_cache_settings', array() );
	if ( empty( $config['early'] ) ) {
		return;
	}
	if ( ! is_readable( __DIR__ . '/request.php' ) ) {
		return;
	}
	require_once __DIR__ . '/request.php';
	if ( ! function_exists( 'orchard_page_cache_early_headers_ok' ) ) {
		return;
	}
	if ( $fast && ( $snapshot['orchard_pc_release'] ?? '' ) !== ORCHARD_CACHE_RELEASE ) {
		return;
	}
	$path = orchard_page_cache_request_path( $config['campaigns'] ?? true, $config['excluded_campaign_tags'] ?? '' );
	if ( ! orchard_page_cache_reload_headers_ok() || ! orchard_page_cache_early_path_allowed( $path, $config, $snapshot ) ) {
		return;
	}
	if ( ! orchard_page_cache_early_headers_ok() ) {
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
		$rev = (string) orchard_page_cache_index_get( orchard_page_cache_revision_name( $epoch, $url ) );
		if ( $wpdb->last_error ) {
			return;
		}
	}
	$ttl = max( 0, min( DAY_IN_SECONDS, (int) ( $config['ttl'] ?? DAY_IN_SECONDS ) ) );
	if ( isset( $snapshot['entry'] ) ) {
		$entry = $snapshot['entry'];
	} else {
		require_once __DIR__ . '/storage.php';
		$key = orchard_page_cache_early_key( array( 'epoch' => $epoch, 'url' => $url, 'rev' => $rev ) );
		$dir = $fast ? ( $snapshot['orchard_pc_early_dir'] ?? '' ) : get_option( 'orchard_pc_early_dir', '' );
		if ( ! orchard_page_cache_early_dir_valid( $dir, $home ) ) {
			return;
		}
		$entry = Orchard_Page_Store::read_at( $dir, $key, $ttl );
	}
	if ( ! $entry || ! isset( $entry[3]['headers'], $entry[3]['post_id'], $entry[3]['url'], $entry[3]['rev'], $entry[3]['epoch'] ) ||
		! is_array( $entry[3]['headers'] ) || ! is_int( $entry[3]['post_id'] ) || ( $entry[3]['release'] ?? '' ) !== ORCHARD_CACHE_RELEASE ||
		$entry[3]['url'] !== $url || $entry[3]['rev'] !== $rev || $entry[3]['epoch'] !== $epoch ) {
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
	if ( isset( $snapshot['entry'] ) && $edge && ! $snapshot['edge_ready'] ) {
		return;
	}
	if ( ! isset( $snapshot['entry'] ) && ! orchard_page_cache_context_current( $entry[3], $edge ) ) {
		// Only an edge-only denial (such as a pending purge) may fall back to a normal cache hit.
		if ( ! $edge || ! orchard_page_cache_context_current( $entry[3] ) ) {
			add_filter( 'orchard_page_cache_bypass', '__return_true', PHP_INT_MAX );
		}
		return;
	}
	$remaining = $ttl ? $entry[2] + $ttl - time() : 0;
	if ( ( $ttl && $remaining <= 0 ) || ! orchard_page_cache_send_early( $entry, $config, $edge, $remaining ) ) {
		return;
	}
	echo $entry[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the verified public HTML response byte for byte.
	if ( ! isset( $snapshot['entry'] ) && defined( 'ORCHARD_PAGE_CACHE_FAST_BOOTSTRAP' ) && true === ORCHARD_PAGE_CACHE_FAST_BOOTSTRAP ) {
		// A lost publish race or a changed object-cache runtime leaves the URL-scoped copy behind. Repair it only from an entry this reader
		// replayed, after the response body, so a failure cannot alter the page.
		if ( ob_start() ) {
			try {
				Orchard_Page_Store::refresh_alias( $dir, orchard_page_cache_fast_key( $url ), $entry );
			} catch ( Throwable $error ) {
				unset( $error );
			} finally {
				ob_end_clean();
			}
		}
	}
	exit;
} )( $orchard_page_cache_snapshot ?? null );
