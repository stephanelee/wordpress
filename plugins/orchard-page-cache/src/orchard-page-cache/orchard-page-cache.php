<?php
/**
 * Plugin Name: Orchard Page Cache
 * Description: Disk caching for public HTML, native media loading controls and optional Cloudflare integration.
 * Version: 1.2.34
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: orchard-page-cache
 * Domain Path: /languages
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/metadata.php';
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
		'ttl' => DAY_IN_SECONDS, 'edge_ttl' => 31536000, 'browser_ttl' => 60, 'media' => 1, 'edge' => 0, 'exclusions' => '',
		'campaigns' => 1, 'excluded_campaign_tags' => '', 'preload' => 1, 'warm_batch' => 3, 'recent_warm' => 1, 'early' => 0, 'early_paths' => '',
		'manage_rules' => (int) $fresh, 'all_public_routes' => (int) $fresh, 'edge_paths' => '', 'cookie_names' => '', 'cookie_exclusions' => '',
		'nonce_actions' => '', 'eager_images' => 2, 'fixed_skip' => 1, 'image_mode' => 'viewport', 'lazy_images' => 1, 'lazy_videos' => 1,
		'lazy_iframes' => 0, 'backgrounds' => 0, 'static_headers' => 0, 'static_ttl' => 2592000, 'media_ttl' => 31536000,
	) );
}

function orchard_page_cache_activate() {
	if ( is_multisite() ) {
		wp_die( esc_html__( 'Orchard Page Cache requires a single-site installation.', 'orchard-page-cache' ) );
	}
	if ( ! orchard_page_cache_install_index() ) {
		wp_die( esc_html__( 'Orchard Page Cache could not create its database index. Check database permissions and retry activation.', 'orchard-page-cache' ) );
	}
	orchard_page_cache_prepare_directory();
	$config = orchard_page_cache_settings();
	if ( $config['early'] ) {
		orchard_page_cache_sync_early();
	}
	Orchard_Page_Store::clean_old_default();
	orchard_page_cache_remove_static_rules();
	if ( $config['edge'] && $config['manage_rules'] ) {
		orchard_page_cache_sync_rules();
	}
	wp_set_options_autoload( array( 'orchard_page_cache_settings', 'orchard_pc_early_dir' ), true );
	update_option( 'orchard_pc_release', ORCHARD_CACHE_RELEASE, true );
	add_option( 'orchard_page_cache_epoch', wp_generate_uuid4(), '', true );
	if ( ! wp_next_scheduled( 'orchard_page_cache_maintenance' ) ) {
		wp_schedule_event( time() + 600, 'hourly', 'orchard_page_cache_maintenance' );
	}
}

function orchard_page_cache_upgrade() {
	if ( get_option( 'orchard_pc_release' ) !== ORCHARD_CACHE_RELEASE && orchard_page_cache_install_index() ) {
		wp_set_options_autoload( array( 'orchard_page_cache_settings', 'orchard_pc_early_dir' ), true );
		update_option( 'orchard_pc_release', ORCHARD_CACHE_RELEASE, true );
		orchard_page_cache_invalidate();
		Orchard_Page_Store::clean_old_default();
		orchard_page_cache_remove_static_rules();
		$config = orchard_page_cache_settings();
		if ( $config['early'] ) {
			orchard_page_cache_sync_early();
		}
		if ( $config['edge'] && $config['manage_rules'] ) {
			orchard_page_cache_schedule( 'orchard_page_cache_sync_cloudflare_rules', 1 );
		}
	}
}

function orchard_page_cache_deactivate() {
	$managed = get_option( 'orchard_pc_remote_rules' ) || get_option( 'orchard_pc_remote_campaign' );
	$warnings = array();
	if ( $managed ) {
		$status = orchard_page_cache_sync_rules( false );
		if ( $status !== 'Disabled.' ) {
			$warnings[] = orchard_page_cache_status_text( $status );
		}
	}
	$failed = orchard_page_cache_remove_integrations();
	remove_action( 'deactivated_plugin', 'orchard_page_cache_content_changed', 10 );
	orchard_page_cache_invalidate( $managed );
	remove_action( 'shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX );
	orchard_page_cache_purge_edge();
	wp_clear_scheduled_hook( 'orchard_page_cache_warm' );
	wp_clear_scheduled_hook( 'orchard_page_cache_maintenance' );
	wp_clear_scheduled_hook( 'orchard_page_cache_sync_cloudflare_rules' );
	wp_clear_scheduled_hook( 'orchard_page_cache_purge_edge' );
	wp_unschedule_hook( 'orchard_page_cache_author_batch' );
	Orchard_Page_Store::collect( true );
	if ( orchard_page_cache_full_pending() ) {
		$warnings[] = __( 'Cloudflare has not confirmed the cache purge.', 'orchard-page-cache' );
	}
	if ( $warnings ) {
		$warnings = array( sprintf(
			/* translators: %s: Cloudflare rule or cache purge status. */
			__( 'Cloudflare cleanup needs attention. %s Check the Orchard Page Cache rules in Cloudflare and purge cached HTML.', 'orchard-page-cache' ),
			implode( ' ', $warnings )
		) );
	}
	if ( $failed ) {
		$warnings[] = orchard_page_cache_cleanup_warning( $failed );
	}
	if ( $warnings ) {
		$message = implode( ' ', $warnings );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::warning( $message );
		} elseif ( is_admin() && ! wp_doing_ajax() ) {
			// By the redirect, WordPress has saved the plugin as inactive.
			add_filter( 'wp_redirect', static function ( $location ) use ( $message ) {
				if ( wp_parse_url( $location, PHP_URL_PATH ) === wp_parse_url( self_admin_url( 'plugins.php' ), PHP_URL_PATH ) ) {
					wp_die( esc_html( $message ) . '<p><a href="' . esc_url( $location ) . '">' . esc_html__( 'Return to Plugins', 'orchard-page-cache' ) . '</a></p>',
						esc_html__( 'Orchard Page Cache deactivated', 'orchard-page-cache' ), array( 'response' => 200 ) );
				}
				return $location;
			} );
		}
	}
}

register_activation_hook( __FILE__, 'orchard_page_cache_activate' );
register_deactivation_hook( __FILE__, 'orchard_page_cache_deactivate' );

if ( ! is_multisite() ) {
	orchard_page_cache_guest_register();
	add_action( 'init', 'orchard_page_cache_upgrade' );
	add_action( 'plugins_loaded', array( 'Orchard_Page_Delivery', 'observe_dependencies' ), 0 );
	add_filter( 'nonce_user_logged_out', array( 'Orchard_Page_Delivery', 'observe_guest_nonce' ) );
	add_action( 'template_redirect', array( 'Orchard_Page_Delivery', 'start' ), PHP_INT_MAX );
	orchard_page_cache_register_maintenance();
	add_action( 'orchard_page_cache_sync_cloudflare_rules', 'orchard_page_cache_sync_rules' );
	add_action( 'wp_dashboard_setup', 'orchard_page_cache_dashboard_widget' );
	add_action( 'orchard_page_cache_maintenance', 'orchard_page_cache_check_cdn', 20 );
	add_action( 'admin_post_orchard_page_cache_check_cdn', 'orchard_page_cache_check_cdn_now' );
	add_action( 'admin_menu', 'orchard_page_cache_menu' );
	add_action( 'admin_notices', 'orchard_page_cache_storage_notice' );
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
