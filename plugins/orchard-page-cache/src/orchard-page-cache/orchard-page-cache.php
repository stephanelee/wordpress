<?php
/**
 * Plugin Name: Orchard Page Cache
 * Description: Disk caching for public HTML, native media loading controls and optional Cloudflare integration.
 * Version: 1.2.16
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: orchard-page-cache
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/request.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/changes.php';
require_once __DIR__ . '/integrations.php';
require_once __DIR__ . '/guest.php';
require_once __DIR__ . '/images.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/delivery.php';
require_once __DIR__ . '/maintenance.php';
require_once __DIR__ . '/settings.php';

function orchard_page_cache_settings() {
	$saved = get_option( 'orchard_page_cache_settings', false );
	$fresh = false === $saved;
	return wp_parse_args( (array) ( $saved ?: array() ), array(
		'ttl' => 0, 'edge_ttl' => 31536000, 'browser_ttl' => 60, 'media' => 1, 'edge' => 0, 'exclusions' => '',
		'campaigns' => 1, 'excluded_campaign_tags' => '', 'preload' => 1, 'warm_batch' => 3, 'recent_warm' => 1, 'early' => 0, 'early_paths' => '',
		'manage_rules' => (int) $fresh, 'all_public_routes' => (int) $fresh, 'edge_paths' => '', 'cookie_names' => '', 'cookie_exclusions' => '',
		'nonce_actions' => '', 'eager_images' => 2, 'fixed_skip' => 1, 'image_mode' => 'native', 'lazy_images' => 1, 'lazy_videos' => 1,
		'lazy_iframes' => 0, 'backgrounds' => 0, 'static_headers' => 0, 'static_ttl' => 2592000, 'media_ttl' => 31536000,
	) );
}

function orchard_page_cache_activate() {
	if ( is_multisite() ) {
		wp_die( esc_html__( 'Orchard Page Cache requires a single-site installation.', 'orchard-page-cache' ) );
	}
	orchard_page_cache_prepare_directory();
	$config = orchard_page_cache_settings();
	if ( $config['early'] ) {
		orchard_page_cache_sync_early();
	}
	if ( $config['static_headers'] ) {
		orchard_page_cache_static_rules();
	}
	if ( $config['edge'] && $config['manage_rules'] ) {
		orchard_page_cache_sync_rules();
	}
	update_option( 'orchard_pc_release', ORCHARD_CACHE_RELEASE, false );
	add_option( 'orchard_page_cache_epoch', wp_generate_uuid4(), '', false );
	if ( ! wp_next_scheduled( 'orchard_page_cache_maintenance' ) ) {
		wp_schedule_event( time() + 600, 'hourly', 'orchard_page_cache_maintenance' );
	}
}

function orchard_page_cache_upgrade() {
	if ( get_option( 'orchard_pc_release' ) !== ORCHARD_CACHE_RELEASE ) {
		update_option( 'orchard_pc_release', ORCHARD_CACHE_RELEASE, false );
		orchard_page_cache_invalidate();
		$config = orchard_page_cache_settings();
		if ( $config['edge'] && $config['manage_rules'] ) {
			orchard_page_cache_schedule( 'orchard_page_cache_sync_cloudflare_rules', 1 );
		}
	}
}

function orchard_page_cache_deactivate() {
	if ( get_option( 'orchard_pc_remote_rules' ) || get_option( 'orchard_pc_remote_campaign' ) ) {
		$status = orchard_page_cache_sync_rules( false );
		if ( $status !== 'Disabled.' ) {
			wp_die( esc_html( sprintf(
				/* translators: %s: Cloudflare rule status. */
				__( 'Cloudflare rule removal needs attention. %s Restore the required Cloudflare rule permissions and retry deactivation. If the rules were removed manually, use the recovery command in docs/operations.md.', 'orchard-page-cache' ), orchard_page_cache_status_text( $status ) ) ) );
		}
	}
	remove_action( 'deactivated_plugin', 'orchard_page_cache_content_changed', 10 );
	orchard_page_cache_invalidate();
	remove_action( 'shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX );
	orchard_page_cache_purge_edge();
	orchard_page_cache_sync_early( false );
	orchard_page_cache_static_rules( false );
	wp_clear_scheduled_hook( 'orchard_page_cache_warm' );
	wp_clear_scheduled_hook( 'orchard_page_cache_maintenance' );
	wp_clear_scheduled_hook( 'orchard_page_cache_sync_cloudflare_rules' );
	wp_clear_scheduled_hook( 'orchard_page_cache_purge_edge' );
	Orchard_Page_Store::collect( true );
}

register_activation_hook( __FILE__, 'orchard_page_cache_activate' );
register_deactivation_hook( __FILE__, 'orchard_page_cache_deactivate' );

if ( ! is_multisite() ) {
	orchard_page_cache_guest_register();
	add_action( 'init', 'orchard_page_cache_upgrade' );
	add_filter( 'nonce_user_logged_out', array( 'Orchard_Page_Delivery', 'observe_guest_nonce' ) );
	add_action( 'plugins_loaded', array( 'Orchard_Page_Delivery', 'stage' ), -100 );
	add_action( 'template_redirect', array( 'Orchard_Page_Delivery', 'start' ), PHP_INT_MAX );
	orchard_page_cache_register_maintenance();
	add_action( 'orchard_page_cache_sync_cloudflare_rules', 'orchard_page_cache_sync_rules' );
	add_action( 'wp_dashboard_setup', 'orchard_page_cache_dashboard_widget' );
	add_action( 'orchard_page_cache_maintenance', 'orchard_page_cache_check_cdn', 20 );
	add_action( 'admin_post_orchard_page_cache_check_cdn', 'orchard_page_cache_check_cdn_now' );
	add_action( 'admin_menu', 'orchard_page_cache_menu' );
	add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), static function ( $links ) {
		if ( current_user_can( 'manage_options' ) ) {
			$url = admin_url( 'options-general.php?page=orchard-page-cache' );
			$links = array( 'settings' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'orchard-page-cache' ) . '</a>' ) + $links;
		}
		return $links;
	} );
	add_action( 'admin_post_orchard_page_cache_save', 'orchard_page_cache_save' );
	add_action( 'admin_post_orchard_page_cache_clear', 'orchard_page_cache_clear' );
	add_action( 'admin_post_orchard_page_cache_warm_now', 'orchard_page_cache_warm_now' );
	add_action( 'admin_post_orchard_page_cache_sync', 'orchard_page_cache_sync' );
	add_action( 'admin_post_orchard_page_cache_profile', 'orchard_page_cache_profile' );
}
