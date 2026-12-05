<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/metadata.php';

const ORCHARD_CACHE_RELEASE = '1.2.21';

// Only these exact names may share a public page. Functional parameters keep their usual behavior.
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

// Cache eligibility compares request bytes exactly. Normalizing malformed input can turn a bypass into a hit.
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
	// Inspect the wire names before PHP normalizes dots, brackets and encoded names.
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

function orchard_page_cache_cookie_excluded( $name, $excluded ) {
	foreach ( orchard_page_cache_lines( $excluded ) as $pattern ) {
		$prefix = substr( $pattern, -1 ) === '*';
		if ( $prefix ? strpos( $name, substr( $pattern, 0, -1 ) ) === 0 : $name === $pattern ) {
			return true;
		}
	}
	return false;
}

function orchard_page_cache_edge_cookie_names( $config ) {
	$names = array();
	foreach ( orchard_page_cache_lines( $config['cookie_names'] ?? '' ) as $name ) {
		if ( orchard_page_cache_safe_cookie_name( $name ) && ! orchard_page_cache_cookie_excluded( $name, $config['cookie_exclusions'] ?? '' ) ) {
			$names[] = $name;
		}
	}
	return array_values( array_unique( $names ) );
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
		if ( orchard_page_cache_cookie_excluded( $name, $excluded ) ) {
			return false;
		}
		$found[ $name ] = true;
	}
	return ! array_diff( array_keys( $_COOKIE ), array_keys( $found ) );
}

// Performance plugins can append plain HTML comments after the document closes.
function orchard_page_cache_complete_html( $html ) {
	return 1 === preg_match( '~</html>\s*(?:<!--[^<>]*-->\s*)*$~iD', $html );
}

function orchard_page_cache_browser_headers( $browser, $remaining ) {
	$browser = $remaining ? min( $browser, $remaining ) : $browser;
	if ( $browser > 0 ) {
		header( 'Vary: Cookie, Authorization', false );
	}
	header( 'Cache-Control: private, ' . ( $browser > 0 ? 'max-age=' . $browser : 'no-store' ) );
}
