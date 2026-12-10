<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/metadata.php';

const ORCHARD_CACHE_RELEASE = '1.2.32';

const ORCHARD_PAGE_CACHE_REPLAY_HEADERS = array( 'link', 'x-frame-options', 'x-content-type-options', 'x-robots-tag', 'content-security-policy',
	'content-security-policy-report-only', 'referrer-policy', 'strict-transport-security', 'permissions-policy', 'vary', 'content-language' );

const ORCHARD_PAGE_CACHE_EARLY_HEADERS = array( 'HTTP_HOST', 'HTTP_ACCEPT', 'HTTP_ACCEPT_LANGUAGE', 'HTTP_ACCEPT_ENCODING', 'HTTP_USER_AGENT', 'HTTP_CONNECTION',
	'HTTP_REFERER', 'HTTP_PRIORITY', 'HTTP_UPGRADE_INSECURE_REQUESTS', 'HTTP_SEC_FETCH_DEST', 'HTTP_SEC_FETCH_MODE',
	'HTTP_SEC_FETCH_SITE', 'HTTP_SEC_FETCH_USER', 'HTTP_SEC_CH_UA', 'HTTP_SEC_CH_UA_MOBILE', 'HTTP_SEC_CH_UA_PLATFORM',
	'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_PORT', 'HTTP_X_REAL_IP', 'HTTP_TRUE_CLIENT_IP',
	'HTTP_VIA', 'HTTP_CDN_LOOP', 'HTTP_X_REQUEST_ID', 'HTTP_CF_CONNECTING_IP', 'HTTP_CF_RAY', 'HTTP_CF_VISITOR',
	'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_CACHE_CONTROL', 'HTTP_PRAGMA' );

// Reviewed Orchard Object Cache loaders, including the legacy loader retained on upgrades, and the runtime they delegate to.
const ORCHARD_PAGE_CACHE_OBJECT_LOADERS = array(
	'f9d17b5449f730b427f0d65d685d94812d12e573a16707042d4b1b4341b1cc33',
	'a62734cab76329474d53b303f429ed5da8bca31d4b2116bd77dabe77b1de6733',
);
const ORCHARD_PAGE_CACHE_OBJECT_RUNTIME = array(
	'api.php' => '583cc61c8bd550e012747df670df2af1e8e562c828fb5a5620019c006f611ad9',
	'bootstrap.php' => '306b83300c80df818307e0f7fc7a0787cffcea295d1a57989826a459f257c693',
	'cache.php' => '5cceeeb92e166367ccfbf2c15e9a397c2f103de20c3a40be6c7db2d7f60999bd',
	'storage.php' => 'e6474df29aa590b173406752dd7e7a900dd2ba070042739c386ac47bbfdffe11',
	'connection.php' => 'dc0cf1eac8557d8026dc2e6905ffc10b2c168c25e96ec4106fbadcae8e515fbf',
);

const ORCHARD_CAMPAIGN_NAMES = array(
	'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
	'utm_source_platform', 'utm_creative_format', 'utm_marketing_tactic',
	'fbclid', 'gclid', 'msclkid', 'gbraid', 'wbraid', 'gad_source',
	'mtm_source', 'mtm_medium', 'mtm_campaign', 'mtm_keyword', 'mtm_cid', 'mtm_content',
	'pk_source', 'pk_medium', 'pk_campaign', 'pk_keyword', 'pk_cid', 'pk_content', 'mc_cid',
);

function orchard_page_cache_campaign_names( $excluded ) {
	return $excluded === '' ? ORCHARD_CAMPAIGN_NAMES : array_diff( ORCHARD_CAMPAIGN_NAMES, orchard_page_cache_lines( $excluded ) );
}

// Return raw bytes: normalizing malformed input could turn a bypass into a hit.
function orchard_page_cache_request_value( $key, $default = '' ) {
	if ( ! isset( $_SERVER[ $key ] ) ) {
		return $default;
	}
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Consumers validate the original value against the route or header policy.
	return is_string( $_SERVER[ $key ] ) ? $_SERVER[ $key ] : "\x00";
}

function orchard_page_cache_reload_headers_ok() {
	$control = strtolower( trim( orchard_page_cache_request_value( 'HTTP_CACHE_CONTROL' ) ) );
	$pragma = strtolower( trim( orchard_page_cache_request_value( 'HTTP_PRAGMA' ) ) );
	if ( '' !== $pragma && 'no-cache' !== $pragma ) {
		return false;
	}
	foreach ( explode( ',', $control ) as $directive ) {
		if ( ! in_array( trim( $directive ), array( '', 'max-age=0', 'no-cache' ), true ) ) {
			return false;
		}
	}
	return true;
}

function orchard_page_cache_forwarded_headers_ok( $home = null, $server_slashed = false ) {
	$scheme = is_ssl() ? 'https' : 'http';
	if ( strtolower( orchard_page_cache_request_value( 'HTTP_X_FORWARDED_PROTO', $scheme ) ) !== $scheme ) {
		return false;
	}
	// WordPress adds slashes to server variables after early delivery and before template delivery.
	$json = orchard_page_cache_request_value( 'HTTP_CF_VISITOR', '{"scheme":"' . $scheme . '"}' );
	$visitor = json_decode( $server_slashed ? wp_unslash( $json ) : $json, true );
	if ( ! is_array( $visitor ) || ( $visitor['scheme'] ?? '' ) !== $scheme ) {
		return false;
	}
	if ( null === $home ) {
		$home = wp_parse_url( home_url( '/' ) );
	}
	if ( ! is_array( $home ) || empty( $home['scheme'] ) ) {
		return false;
	}
	$public_port = (string) ( $home['port'] ?? ( 'https' === $home['scheme'] ? 443 : 80 ) );
	return orchard_page_cache_request_value( 'HTTP_X_FORWARDED_PORT', $public_port ) === $public_port;
}

function orchard_page_cache_early_dir_valid( $dir, $home = null ) {
	if ( ! is_string( $dir ) || '' === $dir || realpath( $dir ) !== $dir || 'disk_cache' !== basename( $dir ) ) {
		return false;
	}
	if ( ! defined( 'ORCHARD_CACHE_DIR' ) ) {
		return $dir === Orchard_Page_Store::directory( false, $home );
	}
	// The custom directory name uses pluggable functions unavailable during early delivery.
	$parent = ORCHARD_CACHE_DIR;
	$base   = is_string( $parent ) && '' !== $parent ? realpath( $parent ) : false;
	$guard  = dirname( $dir );
	if ( ! $base || dirname( $guard ) !== $base || ! preg_match( '/^orchard-[0-9a-f]{32}$/D', basename( $guard ) ) ) {
		return false;
	}
	$dirs = array( $guard, $dir );
	foreach ( $dirs as $path ) {
		clearstatcache( true, $path );
		$stat = @lstat( $path );
		if ( ! $stat || ( $stat['mode'] & 0170000 ) !== 0040000 || ( $stat['mode'] & 0022 ) !== 0 ) {
			return false;
		}
	}
	$guard_file = $guard . '/.htaccess';
	if ( is_link( $guard_file ) || @file_get_contents( $guard_file ) !== Orchard_Page_Store::GUARD ) {
		return false;
	}
	$htaccess = $dir . '/.htaccess';
	return ! is_link( $htaccess ) && ( ! file_exists( $htaccess ) || @file_get_contents( $htaccess ) === Orchard_Page_Store::GUARD );
}

function orchard_page_cache_request_path( $campaigns, $excluded = '' ) {
	$uri = orchard_page_cache_request_value( 'REQUEST_URI' );
	$parts = explode( '?', $uri, 2 );
	$query = orchard_page_cache_request_value( 'QUERY_STRING' );
	if ( count( $parts ) === 1 ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query presence determines cache eligibility.
		return $query === '' && empty( $_GET ) ? $uri : false;
	}
	if ( ! $campaigns || $query === '' || $query !== $parts[1] || strpos( $query, ';' ) !== false ) {
		return false;
	}
	$names = orchard_page_cache_campaign_names( $excluded );
	// Read raw names: PHP rewrites dots, brackets and encoded names in $_GET.
	foreach ( explode( '&', $query ) as $pair ) {
		$name = explode( '=', $pair, 2 )[0];
		if ( ! in_array( $name, $names, true ) ) {
			return false;
		}
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only comparison against exact campaign names; array values bypass.
	foreach ( $_GET as $name => $value ) {
		if ( ! in_array( $name, $names, true ) || ! is_string( $value ) ) {
			return false;
		}
	}
	return $parts[0];
}

function orchard_page_cache_revision_name( $epoch, $url ) {
	return 'orchard_pc_v2_' . $epoch . '_r_' . hash( 'sha256', $url );
}

function orchard_page_cache_site_locale() {
	$locale = (string) get_option( 'WPLANG', '' );
	if ( '' === $locale && defined( 'WPLANG' ) ) {
		$locale = (string) WPLANG;
	}
	return '' === $locale ? 'en_US' : $locale;
}

function orchard_page_cache_early_language() {
	return strtolower( (string) preg_replace( '/\s+/', '', orchard_page_cache_request_value( 'HTTP_ACCEPT_LANGUAGE' ) ) );
}

function orchard_page_cache_early_key( $ctx ) {
	return hash( 'sha256', serialize( array( ORCHARD_CACHE_RELEASE, $ctx['epoch'], $ctx['url'], $ctx['rev'], orchard_page_cache_early_language() ) ) );
}

function orchard_page_cache_fast_key( $url ) {
	return hash( 'sha256', serialize( array( ORCHARD_CACHE_RELEASE, 'fast', $url, orchard_page_cache_early_language() ) ) );
}

function orchard_page_cache_early_headers_ok() {
	foreach ( $_SERVER as $name => $value ) {
		// Apache can populate this variable with an empty string for anonymous requests.
		if ( 'HTTP_AUTHORIZATION' === $name && '' === $value ) {
			continue;
		}
		if ( strpos( $name, 'HTTP_' ) === 0 && ! in_array( $name, ORCHARD_PAGE_CACHE_EARLY_HEADERS, true ) ) {
			return false;
		}
	}
	$accept = orchard_page_cache_request_value( 'HTTP_ACCEPT', '*/*' );
	return $accept === '*/*' || ( preg_match( '~^text/html(?:,|$)~i', $accept ) && stripos( $accept, 'json' ) === false );
}

// Returns null without an object cache, the file signatures when every file is a reviewed release, otherwise false.
// Without $verify, only the signatures are collected for comparison.
function orchard_page_cache_runtime_state( $verify ) {
	$object = WP_CONTENT_DIR . '/object-cache.php';
	if ( ! file_exists( $object ) && ! is_link( $object ) ) {
		return null;
	}
	$runtime = ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins' ) . '/orchard-object-cache/';
	$files = array( $object => ORCHARD_PAGE_CACHE_OBJECT_LOADERS );
	foreach ( ORCHARD_PAGE_CACHE_OBJECT_RUNTIME as $name => $digest ) {
		$files[ $runtime . $name ] = array( $digest );
	}
	$state = array();
	foreach ( $files as $path => $digests ) {
		// PHP resolves __DIR__ at the symlink target, which could load different siblings.
		clearstatcache( true, $path );
		$stat = @lstat( $path );
		if ( ! $stat || ( $stat['mode'] & 0170000 ) !== 0100000 ) {
			return false;
		}
		if ( $verify ) {
			// Timestamps have one-second resolution, so a same-size rewrite within that second could keep its signature.
			if ( max( $stat['mtime'], $stat['ctime'] ) >= time() - 1 || ! in_array( @hash_file( 'sha256', $path ), $digests, true ) ) {
				return false;
			}
		}
		$state[] = array( $path, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'] );
	}
	return $state;
}

function orchard_page_cache_send_early( $entry, $config, $edge, $remaining ) {
	if ( headers_sent() || http_response_code() !== 200 ) {
		return false;
	}
	foreach ( headers_list() as $header ) {
		if ( stripos( $header, 'X-Powered-By:' ) !== 0 ) {
			return false;
		}
	}
	foreach ( $entry[3]['headers'] as $name => $values ) {
		if ( ! in_array( $name, ORCHARD_PAGE_CACHE_REPLAY_HEADERS, true ) || ! is_array( $values ) ) {
			return false;
		}
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || preg_match( '/[\r\n\x00]/', $value ) ) {
				return false;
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
	return true;
}

function orchard_page_cache_lines( $list ) {
	return array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/\R/', (string) $list ) ), 'strlen' ) ) );
}

function orchard_page_cache_early_path_matches( $path, $patterns ) {
	if ( ! is_string( $path ) ) {
		return false;
	}
	foreach ( orchard_page_cache_lines( $patterns ) as $pattern ) {
		if ( $path === $pattern || ( strlen( $pattern ) > 2 && substr( $pattern, -2 ) === '/*' && strpos( $path, substr( $pattern, 0, -1 ) ) === 0 ) ) {
			return true;
		}
	}
	return false;
}

const ORCHARD_PAGE_CACHE_PROTECTED_SEGMENTS = array( 'wp-admin', 'wp-login', 'wp-json', 'wp-content', 'wp-includes', 'feed', 'search', 'preview', 'embed',
	'trackback', 'checkout', 'cart', 'basket', 'my-account', 'account', 'login', 'logout', 'register', 'wc-api', 'edd-api' );

function orchard_page_cache_edge_protected_path( $path ) {
	$protected = array_merge( ORCHARD_PAGE_CACHE_PROTECTED_SEGMENTS, array( 'contact' ) );
	$segments  = array_filter( explode( '/', strtolower( (string) $path ) ), 'strlen' );
	foreach ( $segments as $segment ) {
		if ( in_array( $segment, $protected, true ) ) {
			return true;
		}
	}
	return false;
}

function orchard_page_cache_managed_edge_path( $path, $config ) {
	return ! empty( $config['edge'] ) && ! empty( $config['manage_rules'] ) && ! orchard_page_cache_edge_protected_path( $path ) &&
		( ! empty( $config['all_public_routes'] ) || in_array( $path, orchard_page_cache_lines( $config['edge_paths'] ?? '' ), true ) );
}

function orchard_page_cache_early_path_allowed( $path, $config, $snapshot = null ) {
	if ( ! orchard_page_cache_early_path_matches( $path, $config['early_paths'] ?? '' ) || ! orchard_page_cache_public_path( $path, $config['exclusions'] ?? '' ) ) {
		return false;
	}
	if ( empty( $config['edge'] ) ) {
		return true;
	}
	if ( empty( $config['manage_rules'] ) ) {
		return false;
	}
	if ( ! orchard_page_cache_managed_edge_path( $path, $config ) ) {
		return true;
	}
	$home = null === $snapshot ? wp_parse_url( get_option( 'home' ) ) : $snapshot['parsed_home'];
	$root = rtrim( (string) ( $home['path'] ?? '' ), '/\\' ) . '/';
	if ( 0 !== strpos( $path, $root ) || '' !== orchard_page_cache_request_value( 'QUERY_STRING' ) || ! orchard_page_cache_credentials() ) {
		return false;
	}
	if ( null !== $snapshot ) {
		return ! empty( $snapshot['orchard_pc_remote_rules'] ) && 'Synchronized.' === ( $snapshot['orchard_pc_rules_status'] ?? '' );
	}
	return get_option( 'orchard_pc_remote_rules' ) && 'Synchronized.' === get_option( 'orchard_pc_rules_status' );
}

function orchard_page_cache_public_path( $path, $exclusions ) {
	if ( ! is_string( $path ) || ! preg_match( '~^/[a-z0-9/_\~-]*$~iD', $path ) || strpos( $path, '//' ) !== false ||
		array_intersect( explode( '/', strtolower( $path ) ), ORCHARD_PAGE_CACHE_PROTECTED_SEGMENTS ) ) {
		return false;
	}
	foreach ( orchard_page_cache_lines( $exclusions ) as $prefix ) {
		if ( $prefix === '/' || stripos( rtrim( $path, '/' ) . '/', rtrim( $prefix, '/' ) . '/' ) === 0 ) {
			return false;
		}
	}
	return true;
}

function orchard_page_cache_safe_cookie_name( $name ) {
	return preg_match( '/^[A-Za-z0-9_-]{1,80}$/D', $name ) &&
		! preg_match( '/wordpress|wp[-_]|woocommerce|wc[-_]|sess|auth|login|user|member|pass|cart|token|nonce|csrf|customer|identity|account|comment|phpsess|sso|jwt|sid|logged|private|secure|access/i', $name );
}

function orchard_page_cache_cookies_ok( $names, $excluded = '' ) {
	$raw = orchard_page_cache_request_value( 'HTTP_COOKIE' );
	if ( $raw === '' ) {
		return empty( $_COOKIE );
	}
	$allow = orchard_page_cache_lines( $names );
	if ( ! $allow ) {
		return false;
	}
	$found = array();
	foreach ( explode( ';', $raw ) as $cookie ) {
		$pair = explode( '=', trim( $cookie ), 2 );
		$name = $pair[0];
		if ( count( $pair ) !== 2 || ! orchard_page_cache_safe_cookie_name( $name ) || ! in_array( $name, $allow, true ) ||
			isset( $found[ $name ] ) || ! preg_match( '/^[a-zA-Z0-9._%~-]{0,256}$/D', $pair[1] ) ) {
			return false;
		}
		foreach ( orchard_page_cache_lines( $excluded ) as $pattern ) {
			$prefix = substr( $pattern, -1 ) === '*';
			if ( $prefix ? strpos( $name, substr( $pattern, 0, -1 ) ) === 0 : $name === $pattern ) {
				return false;
			}
		}
		$found[ $name ] = true;
	}
	return ! array_diff( array_keys( $_COOKIE ), array_keys( $found ) );
}

// Allow trailing HTML comments that performance plugins append.
function orchard_page_cache_complete_html( $html ) {
	return 1 === preg_match( '~</html>\s*(?:<!--[^<>]*-->\s*)*$~iD', $html );
}

function orchard_page_cache_credentials() {
	return defined( 'ORCHARD_CF_ZONE_ID' ) && preg_match( '/^[0-9a-f]{32}$/iD', ORCHARD_CF_ZONE_ID )
		&& defined( 'ORCHARD_CF_API_TOKEN' ) && is_string( ORCHARD_CF_API_TOKEN ) && ORCHARD_CF_API_TOKEN !== '';
}

function orchard_page_cache_edge_headers( $eligible, $edge_ttl, $remaining ) {
	$edge_ttl = max( 1, (int) $edge_ttl );
	$edge_ttl = $remaining ? min( $edge_ttl, $remaining ) : $edge_ttl;
	header( 'Cloudflare-CDN-Cache-Control: ' . ( $eligible ? 'public, max-age=' . $edge_ttl : 'no-store' ) );
}

function orchard_page_cache_browser_headers( $browser, $remaining ) {
	$browser = $remaining ? min( $browser, $remaining ) : $browser;
	if ( $browser > 0 ) {
		header( 'Vary: Cookie, Authorization, DNT, Sec-GPC', false );
	}
	header( 'Cache-Control: private, ' . ( $browser > 0 ? 'max-age=' . $browser : 'no-store' ) );
}
