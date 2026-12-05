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
$deny_cookie_rule = false;
$cache_phase = 'http_request_cache_settings';
$rewrite_phase = 'http_request_transform';
$config = array( 'edge' => 1, 'manage_rules' => 1, 'campaigns' => 1, 'all_public_routes' => 0, 'edge_paths' => '/' );
add_filter( 'pre_option_orchard_page_cache_settings', static function () use ( &$config ) { return $config; } );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$sets, &$writes, &$deny_rewrite, &$deny_cookie_rule, $rewrite_phase ) {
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
		} elseif ( $deny_cookie_rule && strpos( $data['expression'] ?? '', 'http.cookie' ) !== false ) {
			$code = 400;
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
$public_rule = static function () use ( &$sets, $cache_phase, $prefix ) {
	return $sets[ $cache_phase ]['rules'][ $prefix . '_public' ]['expression'];
};
campaign_check( strpos( $public_rule(), '"cookie"' ) !== false && strpos( $public_rule(), 'http.cookie' ) === false, 'An empty allowlist let cookies reach the edge' );
$edge_serves = static function ( $expression, $header ) {
	$start = strpos( $expression, '((len(http.cookie) eq 0 or ' );
	for ( $end = $start, $depth = 0; ; ++$end ) {
		$depth += ( '(' === $expression[ $end ] ) - ( ')' === $expression[ $end ] );
		if ( 0 === $depth ) {
			break;
		}
	}
	$php = strtr( substr( $expression, $start, $end - $start + 1 ), array( 'len(http.cookie) eq 0' => '0 === strlen( $c )',
		'http.cookie strict wildcard ' => 'fnmatch( ', 'http.cookie wildcard ' => 'fnmatch( ', ' and ' => ' && ', ' or ' => ' || ', 'not ' => '! ' ) );
	$php = preg_replace( '/fnmatch\( ("[^"]*")/', 'fnmatch( $1, $c )', $php );
	$serves = eval( 'return static function ( $c ) { return ' . $php . '; };' );
	return $serves( $header );
};
$config['cookie_names'] = "_ga\n_ga_ABC123\n_gid\nwp_test";
$config['cookie_exclusions'] = '_gid*';
campaign_check( orchard_page_cache_sync_rules() === 'Synchronized.', 'Cookie allowlist rule failed' );
campaign_check( strpos( $public_rule(), '"cookie"' ) === false && strpos( $public_rule(), '"_gid=*"' ) === false && strpos( $public_rule(), '"wp_test=*"' ) === false &&
	strlen( $public_rule() ) <= 4096, 'Allowlisted cookies still skip the edge or excluded names reached the rule' );
foreach ( array( '' => true, '_ga=GA1.2.3.4' => true, '_ga_ABC123=GS1.1' => true, '_ga=1; _ga_ABC123=2' => true, '_ga_ABC123=2; _ga=1' => true,
	'_ga=1; _ga=2' => false, '_ga=1; _ga_ABC123=2; _ga=3' => false, '_ga_ABC123=1; _ga=2; _ga_ABC123=3' => false, '_gid=1' => false, '_ga=1; _gid=2' => false, '_ga=1; wordpress_logged_in_x=y' => false,
	'wordpress_logged_in_x=y; _ga=1' => false, '_GA=1' => false, '_ga=1;' => false, 'x_ga=1' => false, '_ga=1; x=_ga=2' => false,
	'_ga=1; _ga=2; _ga=3; _ga=4; _ga=5' => false, 'wp_test=1' => false ) as $header => $edge ) {
	campaign_check( $edge === $edge_serves( $public_rule(), $header ), 'Cookie allowlist rule misjudged ' . $header );
}
$deny_cookie_rule = true;
$config['cookie_names'] = "_ga\n_gid";
$fallback = orchard_page_cache_sync_rules();
campaign_check( strpos( $fallback, 'cookie allowlist' ) !== false && strpos( $public_rule(), '"cookie"' ) !== false && strpos( $public_rule(), 'http.cookie' ) === false,
	'A rejected cookie rule did not fall back to cookie-free requests' );
$count = $writes;
campaign_check( orchard_page_cache_sync_rules() === $fallback && $writes === $count, 'Repeated fallback synchronization wrote rules' );
$deny_cookie_rule = false;
$config['cookie_names'] = '';
$config['cookie_exclusions'] = '';
campaign_check( orchard_page_cache_sync_rules() === 'Synchronized.' && strpos( $public_rule(), '"cookie"' ) !== false, 'Clearing the allowlist kept cookies at the edge' );
global $wpdb;
$wpdb->replace( $wpdb->options, array( 'option_name' => 'orchard_page_cache_settings', 'option_value' => maybe_serialize( $config ), 'autoload' => 'yes' ) );
wp_cache_delete( 'alloptions', 'options' );
add_action( 'update_option_orchard_page_cache_settings', static function ( $old, $value ) use ( &$config ) {
	$config = $value;
}, 10, 2 );
foreach ( array( "_ga\n_ga_ABC123" => true, '_ga_ABC123' => true, '' => false ) as $names => $edge_cookies ) {
	$count = $writes;
	update_option( 'orchard_page_cache_settings', array_merge( $config, array( 'cookie_names' => $names ) ) );
	campaign_check( $writes > $count && $edge_cookies === ( strpos( $public_rule(), 'http.cookie' ) !== false ) &&
		( strpos( $public_rule(), '"_ga=*"' ) !== false ) === ( "_ga\n_ga_ABC123" === $names ), 'Saving the cookie allowlist did not update the edge rule' );
}
$count = $writes;
update_option( 'orchard_page_cache_settings', array_merge( $config, array( 'cookie_names' => '_ga' ) ) );
update_option( 'orchard_page_cache_settings', array_merge( $config, array( 'cookie_exclusions' => '_ga' ) ) );
campaign_check( $writes > $count && strpos( $public_rule(), 'http.cookie' ) === false, 'Saving a cookie exclusion did not update the edge rule' );
$config['cookie_names'] = '';
$config['cookie_exclusions'] = '';
orchard_page_cache_sync_rules();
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
WP_CLI::success( 'Campaign rules passed setup, idempotency, path update, error recovery and cleanup.' );
