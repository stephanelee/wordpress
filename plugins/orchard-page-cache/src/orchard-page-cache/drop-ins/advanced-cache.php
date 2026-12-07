<?php
// Orchard Page Cache owned drop-in. WordPress defines plugin directories before muplugins_loaded.
defined( 'ABSPATH' ) || exit;

add_action( 'muplugins_loaded', static function () {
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
}, PHP_INT_MAX );
