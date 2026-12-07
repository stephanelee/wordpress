<?php
/**
 * Plugin Name: Orchard Object Cache
 * Description: Persistent WordPress object caching with PhpRedis, URL-aware prefetch, optional compression and hourly analytics.
 * Version: 1.3.20
 * Requires at least: 6.9
 * Requires PHP: 8.0
 * Network: true
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: orchard-object-cache
 * Domain Path: /languages
 */
use Orchard\ObjectCache\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/plugin.php';

require_once __DIR__ . '/settings.php';

add_action( 'admin_post_orchard_object_cache_flush', 'orchard_object_cache_handle_flush' );
add_action( 'wp_ajax_orchard_object_cache_size', 'orchard_object_cache_size_ajax' );
add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', 'orchard_object_cache_menu' );
if ( is_multisite() ) {
	// WordPress 6.9 skips Domain Path registration for network-activated plugins.
	add_action( 'init', static function () {
		load_plugin_textdomain( 'orchard-object-cache', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	} );
	add_action( 'admin_menu', 'orchard_object_cache_site_analytics_menu' );
}
add_action( 'admin_init', 'orchard_object_cache_register_settings' );
add_action( 'admin_init', 'orchard_object_cache_privacy_content' );
add_action( is_multisite() ? 'wp_network_dashboard_setup' : 'wp_dashboard_setup', 'orchard_object_cache_dashboard_widget' );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'orchard_object_cache_plugin_links' );
add_filter( 'network_admin_plugin_action_links_' . plugin_basename( __FILE__ ), 'orchard_object_cache_plugin_links' );
register_activation_hook( __FILE__, array( Plugin::class, 'enable' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'disable' ) );
add_filter( 'site_status_tests', array( Plugin::class, 'site_tests' ) );
add_filter( 'debug_information', array( Plugin::class, 'debug_info' ) );
add_action( 'init', array( Plugin::class, 'prefetch' ), 1 );
add_action( 'pre_get_posts', array( Plugin::class, 'prime_main_query' ), PHP_INT_MAX );
add_filter( 'template_include', array( Plugin::class, 'learn_route' ), 1 );
add_action( 'shutdown', array( Plugin::class, 'record' ), PHP_INT_MAX );
add_action( 'init', array( Plugin::class, 'schedule_sweep' ) );
add_action( 'orchard_object_cache_sweep', array( Plugin::class, 'sweep_flushed' ) );
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'orchard-cache health', array( Plugin::class, 'cli_health' ) );
	WP_CLI::add_command( 'orchard-cache stats', array( Plugin::class, 'cli_stats' ) );
	WP_CLI::add_command( 'orchard-cache sweep', array( Plugin::class, 'cli_sweep' ) );
	WP_CLI::add_command( 'orchard-cache remove-namespace', array( Plugin::class, 'cli_remove_namespace' ) );
}
