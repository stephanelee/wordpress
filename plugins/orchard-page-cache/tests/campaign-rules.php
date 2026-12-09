<?php
// Run with wp eval-file on a disposable WordPress installation.
if ( getenv( 'ORCHARD_TEST_SITE' ) !== 'disposable' || defined( 'ORCHARD_CF_API_TOKEN' ) ) {
	throw new RuntimeException( 'Requires a disposable installation without Cloudflare credentials.' );
}
define( 'ORCHARD_CF_ZONE_ID', str_repeat( '0', 32 ) );
define( 'ORCHARD_CF_API_TOKEN', 'offline-fixture' );

$sets = array();
$writes = 0;
$deny_rewrite = false;
$cache_phase = 'http_request_cache_settings';
$rewrite_phase = 'http_request_transform';
$config = array( 'edge' => 1, 'manage_rules' => 1, 'campaigns' => 1, 'all_public_routes' => 0, 'edge_paths' => '/' );
add_filter( 'pre_option_orchard_page_cache_settings', static function () use ( &$config ) { return $config; } );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$sets, &$writes, &$deny_rewrite, $rewrite_phase ) {
	$path = explode( '/', trim( wp_parse_url( $url, PHP_URL_PATH ), '/' ) );
	if ( ( $path[4] ?? '' ) !== 'rulesets' ) {
		return new WP_Error( 'offline', 'Unexpected HTTP request' );
	}
	$data = json_decode( $args['body'] ?? '', true );
	$method = $args['method'];
	$code = 200;
	$result = array();
	if ( $method === 'GET' ) {
		$result = $sets[ $path[6] ] ?? null;
		$code = $result ? 200 : 404;
	} elseif ( ! isset( $path[5] ) && $method === 'POST' ) {
		$phase = $data['phase'];
		$result = $sets[ $phase ] = array( 'id' => $phase, 'rules' => array() );
		++$writes;
	} else {
		$phase = $path[5];
		$id = $path[7] ?? $data['ref'];
		if ( $phase === $rewrite_phase && $deny_rewrite ) {
			$code = 403;
		} elseif ( $method === 'DELETE' ) {
			unset( $sets[ $phase ]['rules'][ $id ] );
			++$writes;
		} else {
			$sets[ $phase ]['rules'][ $id ] = $data + array( 'id' => $id );
			++$writes;
		}
	}
	return array( 'response' => array( 'code' => $code ), 'body' => wp_json_encode( array( 'success' => $code === 200, 'result' => $result ) ) );
}, PHP_INT_MAX, 3 );
function campaign_check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
campaign_check( orchard_page_cache_sync_rules() === 'Synchronized.', 'New zone setup failed' );
$prefix = get_option( 'orchard_pc_rule_ref' );
$id = $prefix . '_campaign';
$rule = $sets[ $rewrite_phase ]['rules'][ $id ];
campaign_check( $rule['action'] === 'rewrite' && $rule['enabled'] && isset( $sets[ $cache_phase ]['rules'][ $prefix . '_public' ] ), 'Both rules must exist' );
foreach ( array( $rule, $sets[ $cache_phase ]['rules'][ $prefix . '_public' ] ) as $managed_rule ) {
	foreach ( array( 'dnt', 'sec-gpc' ) as $signal ) {
		campaign_check( strpos( $managed_rule['expression'], '"' . $signal . '"' ) !== false, 'Missing privacy header exclusion: ' . $signal );
	}
}
$query = $rule['action_parameters']['uri']['query']['expression'];
foreach ( ORCHARD_CAMPAIGN_NAMES as $name ) {
	campaign_check( strpos( $query, '"' . $name . '"' ) !== false, 'Missing campaign parameter' );
}
$foreign = array( 'id' => 'other', 'ref' => 'other', 'enabled' => true );
$sets[ $rewrite_phase ]['rules']['other'] = $foreign;
$count = $writes;
campaign_check( orchard_page_cache_sync_rules() === 'Synchronized.' && $writes === $count, 'Repeated synchronization wrote rules' );
$config['excluded_campaign_tags'] = "mc_cid\npk_source";
orchard_page_cache_sync_rules();
$rewrite = $sets[ $rewrite_phase ]['rules'][ $id ];
$public = $sets[ $cache_phase ]['rules'][ $prefix . '_public' ];
foreach ( array( $rewrite['expression'], $rewrite['action_parameters']['uri']['query']['expression'], $public['expression'] ) as $expression ) {
	campaign_check( strpos( $expression, '"mc_cid"' ) === false && strpos( $expression, '"pk_source"' ) === false &&
		strpos( $expression, '"mtm_campaign"' ) !== false, 'Configured tag selection differs between rules' );
}
$config['excluded_campaign_tags'] = implode( "\n", ORCHARD_CAMPAIGN_NAMES );
orchard_page_cache_sync_rules();
campaign_check( ! isset( $sets[ $rewrite_phase ]['rules'][ $id ] ) && isset( $sets[ $cache_phase ]['rules'][ $prefix . '_public' ] ), 'Empty campaign list must keep clean HTML caching' );
$config['excluded_campaign_tags'] = '';
$config['edge_paths'] = "/\n/landing/";
orchard_page_cache_sync_rules();
campaign_check( strpos( $sets[ $rewrite_phase ]['rules'][ $id ]['expression'], '"/landing/"' ) !== false, 'Path edit did not reach rewrite' );
$config['campaigns'] = 0;
$deny_rewrite = true;
campaign_check( strpos( orchard_page_cache_sync_rules(), '403' ) !== false && get_option( 'orchard_pc_remote_campaign' ), 'Failed removal must be retryable' );
$deny_rewrite = false;
campaign_check( orchard_page_cache_sync_rules() === 'Synchronized.' && $sets[ $rewrite_phase ]['rules'] === array( 'other' => $foreign ), 'Campaign disable must remove only its own rewrite' );
$config['campaigns'] = 1;
orchard_page_cache_sync_rules();
campaign_check( orchard_page_cache_sync_rules( false ) === 'Disabled.' && empty( $sets[ $cache_phase ]['rules'] ) &&
	$sets[ $rewrite_phase ]['rules'] === array( 'other' => $foreign ), 'Failed to clean up managed rules' );
// Exercise WordPress's deactivation hook with a confirmed cache-rule removal and a denied rewrite removal.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$plugin = 'orchard-page-cache/orchard-page-cache.php';
orchard_page_cache_sync_rules();
$deny_rewrite = true;
deactivate_plugins( $plugin );
campaign_check( ! is_plugin_active( $plugin ) && ! wp_next_scheduled( 'orchard_page_cache_maintenance' ), 'Remote failure blocked local deactivation' );
campaign_check( ! get_option( 'orchard_pc_remote_rules' ) && get_option( 'orchard_pc_remote_campaign' ) &&
	get_option( 'orchard_pc_rule_ref' ) === $prefix && strpos( get_option( 'orchard_pc_rules_status' ), '403' ) !== false,
	'Failed deactivation cleanup lost ownership or error details' );
// Uninstall runs in a separate WordPress process with the deactivated plugin unloaded.
function campaign_uninstall() {
	WP_CLI::runcommand( 'plugin uninstall orchard-page-cache --skip-delete' );
	wp_cache_flush();
}
campaign_uninstall();
campaign_check( get_option( 'orchard_pc_rule_ref' ) === $prefix && get_option( 'orchard_pc_remote_campaign' ) &&
	false === get_option( 'orchard_pc_remote_rules' ) && false === get_option( 'orchard_pc_rules_status' ),
	'Uninstall must retain only the outstanding rule ownership' );
$deny_rewrite = false;
$config['edge'] = 0;
campaign_check( ! is_wp_error( activate_plugin( $plugin ) ), 'Could not reactivate for a cleanup retry' );
campaign_check( orchard_page_cache_sync_rules( false ) === 'Disabled.' && ! get_option( 'orchard_pc_remote_campaign' ) &&
	$sets[ $rewrite_phase ]['rules'] === array( 'other' => $foreign ), 'Retry must remove only the remaining owned rule' );
deactivate_plugins( $plugin );
campaign_uninstall();
campaign_check( false === get_option( 'orchard_pc_rule_ref' ) && false === get_option( 'orchard_pc_remote_campaign' ),
	'Successful cleanup must allow uninstall to remove the ownership records' );
campaign_check( ! is_wp_error( activate_plugin( $plugin ) ), 'Could not restore the disposable installation' );

// Cloudflare exclusions must cover root, nested, and terminal protected segments without trailing slashes,
// allow ordinary prefix-sharing paths like /shop/cartoon, and stay under Cloudflare Free's 4096-byte limit.
$boundary_specs = orchard_page_cache_rule_specs( array_merge( orchard_page_cache_settings(), array(
	'all_public_routes' => 1, 'campaigns' => 1, 'exclusions' => "/members/\n/private",
) ) );
$eval_cf_exclusions = static function ( $expr, $path ) {
	$end = strpos( $expr, ')&&http.request.uri.query==""' );
	if ( false === $end ) {
		$end = strpos( $expr, ')&&(http.request.method=="GET"' );
	}
	$head  = false === $end ? '' : substr( $expr, 0, $end );
	$start = strrpos( $head, '&&!(' );
	if ( false === $end || false === $start ) {
		throw new RuntimeException( 'Could not locate path exclusion clause in Cloudflare expression' );
	}
	$clause = substr( $head, $start + 4 );
	$lower  = strtolower( $path );
	foreach ( explode( '||', $clause ) as $term ) {
		if ( preg_match( '/^lower\(http\.request\.uri\.path\) in \{(.+)\}$/', $term, $m ) ) {
			preg_match_all( '/"([^"]*)"/', $m[1], $items );
			if ( in_array( $lower, $items[1], true ) ) {
				return true;
			}
		} elseif ( preg_match( '/^http\.request\.uri\.path wildcard "([^"]*)"$/', $term, $m ) ) {
			$regex = '/^' . str_replace( '\*', '.*', preg_quote( $m[1], '/' ) ) . '$/iD';
			if ( 1 === preg_match( $regex, $path ) ) {
				return true;
			}
		} elseif ( preg_match( '/^starts_with\(lower\(http\.request\.uri\.path\),"([^"]*)"\)$/', $term, $m ) ) {
			if ( 0 === strpos( $lower, $m[1] ) ) {
				return true;
			}
		} else {
			throw new RuntimeException( 'Unexpected exclusion term: ' . $term );
		}
	}
	return false;
};
foreach ( $boundary_specs as $role => $spec ) {
	$expr = $spec['expression'];
	campaign_check( strlen( $expr ) <= 4096, "Boundary expression for $role exceeded 4096 bytes (" . strlen( $expr ) . ')' );
	foreach ( array( 'cart', 'checkout', 'feed', 'my-account', 'wp-json', 'contact' ) as $seg ) {
		campaign_check( false !== strpos( $expr, 'http.request.uri.path wildcard "*/' . $seg . '/*"' ) &&
			false !== strpos( $expr, 'http.request.uri.path wildcard "*/' . $seg . '"' ),
			"Protected segment $seg missing nested or terminal wildcard exclusion in $role" );
	}
	foreach ( array(
		'/cart', '/cart/', '/shop/cart', '/shop/cart/', '/shop/CART', '/shop/cart/step-1',
		'/contact', '/contact/', '/en/contact', '/en/contact/', '/en/contact/form',
		'/checkout', '/shop/checkout', '/shop/checkout/', '/blog/post/feed', '/blog/post/feed/',
		'/en/my-account', '/en/my-account/', '/en/wp-json', '/en/wp-json/v1',
		'/members', '/members/', '/members/area', '/private', '/private/doc',
	) as $blocked_path ) {
		campaign_check( $eval_cf_exclusions( $expr, $blocked_path ), "Expected $blocked_path to be excluded in $role" );
	}
	foreach ( array(
		'/', '/shop/', '/shop/cartoon', '/shop/cartoon/', '/shop/cart-deals/', '/my-cart',
		'/contact-us', '/contact-us/', '/feedback/', '/memberships/', '/private-tour/',
	) as $allowed_path ) {
		campaign_check( ! $eval_cf_exclusions( $expr, $allowed_path ), "Ordinary path $allowed_path was falsely excluded in $role" );
	}
	foreach ( array( 'forwarded', 'x-host', 'x-original-host', 'x-forwarded-prefix', 'x-forwarded-scheme', 'x-method-override', 'x-http-method' ) as $hdr ) {
		campaign_check( false !== strpos( $expr, '"' . $hdr . '"' ), "Missing forwarding/override header exclusion $hdr in $role" );
	}
}
// Explicit edge_paths mode filters contact routes in PHP and omits the redundant 1.9 KB protected-segment block.
$explicit_specs = orchard_page_cache_rule_specs( array_merge( orchard_page_cache_settings(), array(
	'all_public_routes' => 0, 'campaigns' => 1, 'edge_paths' => "/\n/landing/\n/contact/\n/en/contact/",
) ) );
foreach ( $explicit_specs as $role => $spec ) {
	$expr = $spec['expression'];
	campaign_check( strlen( $expr ) < 2200, "Explicit edge_paths expression for $role unexpectedly bloated (" . strlen( $expr ) . ' B)' );
	campaign_check( false === strpos( $expr, 'contact' ) && false === strpos( $expr, 'wp-admin' ), "Explicit edge_paths rule for $role kept contact or redundant protected wildcards" );
}
// Early delivery must distinguish edge-eligible paths from origin-only paths exactly as the rules do.
foreach ( array( '/contact', '/en/CONTACT/form', '/contact-us', '/landing/', '/Landing/' ) as $path ) {
	$early_config = array_merge( orchard_page_cache_settings(), array( 'edge' => 1, 'manage_rules' => 1, 'early_paths' => $path, 'all_public_routes' => 1 ) );
	campaign_check( orchard_page_cache_managed_edge_path( $path, $early_config ) === ! $eval_cf_exclusions( $boundary_specs['public']['expression'], $path ),
		"Early path eligibility disagreed with the site-wide rule for $path" );
	$early_config['all_public_routes'] = 0;
	$early_config['edge_paths'] = "/\n/landing/\n/en/CONTACT/form";
	campaign_check( orchard_page_cache_managed_edge_path( $path, $early_config ) === ( '/landing/' === $path ),
		"Early path eligibility disagreed with the exact edge list for $path" );
}

// User exclusions already covered by a protected segment at any depth must not consume extra bytes.
$dedup_base = orchard_page_cache_rule_specs( array_merge( orchard_page_cache_settings(), array(
	'all_public_routes' => 1, 'campaigns' => 1, 'exclusions' => '/members/',
) ) );
$dedup_nested = orchard_page_cache_rule_specs( array_merge( orchard_page_cache_settings(), array(
	'all_public_routes' => 1, 'campaigns' => 1, 'exclusions' => "/members/\n/en/checkout/\n/shop/cart\n/en/contact/",
) ) );
campaign_check( $dedup_base['public']['expression'] === $dedup_nested['public']['expression'], 'Protected nested user exclusions consumed extra Cloudflare rule bytes' );

// A confirmed full purge must drop all >30 covered URL purges, and an empty/malformed batch must not POST files:[].
global $wpdb;
$purge_calls = array();
$fail_dns = false;
$purge_http = static function ( $pre, $args, $url ) use ( &$purge_calls, &$fail_dns ) {
	if ( false !== strpos( $url, '/purge_cache' ) ) {
		$purge_calls[] = json_decode( $args['body'] ?? '', true );
		if ( $fail_dns ) {
			$fail_dns = false;
			return new WP_Error( 'http_request_failed', 'cURL error 28: Resolving timed out' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'success' => true, 'result' => array() ) ) );
	}
	return $pre;
};
$config['edge'] = 1;
add_filter( 'pre_http_request', $purge_http, PHP_INT_MAX, 3 );
try {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_purge_' ) . '%' ) ); // phpcs:ignore
	for ( $i = 0; $i < 45; ++$i ) {
		orchard_page_cache_queue( 'purge', home_url( "/many-purge-$i/" ) );
	}
	update_option( 'orchard_page_cache_edge_wanted', wp_generate_uuid4(), false );
	delete_option( 'orchard_page_cache_edge_retry' );
	orchard_page_cache_purge_edge();
	campaign_check( 1 === count( $purge_calls ) && ! empty( $purge_calls[0]['purge_everything'] ), 'Full purge did not send purge_everything' );
	campaign_check( 0 === orchard_page_cache_job_count( 'purge' ), 'Full purge left covered URL purges behind' );

	$purge_calls = array();
	$fail_dns = true;
	$url = home_url( '/newsfeed/' );
	orchard_page_cache_queue( 'purge', $url );
	orchard_page_cache_purge_edge();
	$expected = array( 'files' => array( $url ) );
	campaign_check( array( $expected, $expected ) === $purge_calls && 0 === orchard_page_cache_job_count( 'purge' ),
		'A DNS timeout did not retry and clear the same URL purge' );

	$purge_calls = array();
	orchard_page_cache_index_set( orchard_page_cache_job_name( 'purge', home_url( '/malformed/' ) ), '{}' );
	orchard_page_cache_purge_edge();
	campaign_check( 0 === count( $purge_calls ) && 0 === orchard_page_cache_job_count( 'purge' ) && ! get_option( 'orchard_page_cache_edge_error' ),
		'Malformed purge batch called Cloudflare with an empty files array' );
} finally {
	remove_filter( 'pre_http_request', $purge_http, PHP_INT_MAX );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like( 'orchard_pc_purge_' ) . '%' ) ); // phpcs:ignore
	update_option( 'orchard_page_cache_edge_done', get_option( 'orchard_page_cache_edge_wanted', '' ), false );
	delete_option( 'orchard_page_cache_edge_error' );
	delete_option( 'orchard_page_cache_edge_retry' );
	delete_option( 'orchard_page_cache_edge_failures' );
}

WP_CLI::success( 'Campaign rules passed setup, idempotency, path update, error recovery and cleanup.' );
