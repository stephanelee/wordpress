<?php
// Orchard Page Cache owned drop-in. The normal reader runs after must-use plugins.
defined( 'ABSPATH' ) || exit;

( static function () {
	$late = static function () {
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			if ( is_string( $plugin ) && preg_match( '~^[^/\\\\:]+/orchard-page-cache[.]php$~D', $plugin ) && 0 === validate_file( $plugin ) ) {
				$runtime = WP_PLUGIN_DIR . '/' . dirname( $plugin ) . '/early.php';
				if ( is_file( $runtime ) ) {
					wp_register_plugin_realpath( WP_PLUGIN_DIR . '/' . $plugin );
					require $runtime;
				}
				return;
			}
		}
	};
	if ( ! defined( 'ORCHARD_PAGE_CACHE_FAST_BOOTSTRAP' ) || true !== ORCHARD_PAGE_CACHE_FAST_BOOTSTRAP ) {
		add_action( 'muplugins_loaded', $late, PHP_INT_MAX );
		return;
	}

	$plugins = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins';
	if ( is_readable( $plugins . '/orchard-page-cache/fast-reader.php' ) ) {
		require $plugins . '/orchard-page-cache/fast-reader.php';
	}

	// wpdb is initialized at this point. Never change WordPress's object-cache decision.
	$read = static function ( $enabled ) use ( $late, $plugins, &$read ) {
		remove_filter( 'enable_loading_object_cache_dropin', $read, PHP_INT_MAX );
		$file = $plugins . '/orchard-page-cache/bootstrap-reader.php';
		if ( $enabled && ! has_filter( 'enable_loading_object_cache_dropin' ) && ! has_action( 'muplugins_loaded' ) && is_readable( $file ) ) {
			require $file;
		}
		add_action( 'muplugins_loaded', $late, PHP_INT_MAX );
		return $enabled;
	};
	add_filter( 'enable_loading_object_cache_dropin', $read, PHP_INT_MAX );
} )();
