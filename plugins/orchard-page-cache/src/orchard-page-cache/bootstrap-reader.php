<?php
defined( 'ABSPATH' ) || exit;

// Only run before object-cache initialization on explicitly opted-in, uncomplicated sites.
( static function () {
	global $wpdb;
	if ( ! doing_filter( 'enable_loading_object_cache_dropin' ) || is_multisite() || wp_installing() || ( defined( 'SHORTINIT' ) && SHORTINIT ) || ( defined( 'WP_CLI' ) && WP_CLI ) ||
		defined( 'WP_HOME' ) || defined( 'WP_SITEURL' ) || defined( 'WPLANG' ) || isset( $GLOBALS['locale'] ) || isset( $GLOBALS['wp_local_package'] ) ||
		! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] || ! empty( $_COOKIE ) || isset( $_SERVER['HTTP_COOKIE'] ) ||
		( isset( $_SERVER['QUERY_STRING'] ) && '' !== $_SERVER['QUERY_STRING'] ) ||
		! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || isset( $_SERVER['HTTP_RANGE'] ) || ! empty( $_SERVER['REMOTE_USER'] ) ||
		! empty( $_SERVER['PHP_AUTH_USER'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ||
		! isset( $wpdb->options ) || function_exists( 'wp_cache_init' ) || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
		return;
	}
	$mu = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
	if ( is_link( $mu ) ) {
		return;
	}
	if ( is_dir( $mu ) ) {
		$files = @scandir( $mu );
		if ( false === $files || array() !== preg_grep( '/\.php$/iD', $files ) ) {
			return;
		}
	}
	foreach ( array( 'all', 'shutdown', 'wp_doing_cron', 'wp_doing_ajax', 'log_query_custom_data', 'pre_option', 'pre_wp_load_alloptions', 'pre_cache_alloptions', 'alloptions', 'locale', 'determine_locale', 'pre_determine_locale',
		'orchard_page_cache_bypass', 'orchard_page_cache_negotiated_locale' ) as $hook ) {
		if ( has_filter( $hook ) ) {
			return;
		}
	}
	// wpdb can install its own placeholder filter while connecting. Other query callbacks may need wp_cache_*().
	if ( has_filter( 'query' ) ) {
		foreach ( $GLOBALS['wp_filter']['query']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( array( $wpdb, 'remove_placeholder_escape' ) !== $callback['function'] ) {
					return;
				}
			}
		}
	}
	$names = array( 'home', 'siteurl', 'active_plugins', 'WPLANG', 'orchard_page_cache_settings', 'orchard_page_cache_epoch',
		'orchard_pc_index_version', 'orchard_pc_early_dir', 'orchard_pc_rules_status', 'orchard_pc_remote_rules', 'orchard_pc_release' );
	foreach ( $names as $name ) {
		if ( has_filter( 'pre_option_' . $name ) || has_filter( 'option_' . $name ) || has_filter( 'default_option_' . $name ) ) {
			return;
		}
	}
	// A custom object cache can register access checks or change option values.
	$object = WP_CONTENT_DIR . '/object-cache.php';
	if ( is_link( $object ) ) {
		return;
	}
	if ( file_exists( $object ) ) {
		// Pin reviewed Orchard Object Cache loaders, including the legacy loader retained on upgrades.
		if ( ! is_file( $object ) || ! in_array( @hash_file( 'sha256', $object ), array(
			'f9d17b5449f730b427f0d65d685d94812d12e573a16707042d4b1b4341b1cc33',
			'a62734cab76329474d53b303f429ed5da8bca31d4b2116bd77dabe77b1de6733',
		), true ) ) {
			return;
		}
		// The loader delegates to these files before WordPress reaches the usual reader.
		$runtime = ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins' ) . '/orchard-object-cache/';
		$verified = array(
			'api.php' => '583cc61c8bd550e012747df670df2af1e8e562c828fb5a5620019c006f611ad9',
			'bootstrap.php' => '306b83300c80df818307e0f7fc7a0787cffcea295d1a57989826a459f257c693',
			'cache.php' => '5cceeeb92e166367ccfbf2c15e9a397c2f103de20c3a40be6c7db2d7f60999bd',
			'storage.php' => 'e6474df29aa590b173406752dd7e7a900dd2ba070042739c386ac47bbfdffe11',
			'connection.php' => 'dc0cf1eac8557d8026dc2e6905ffc10b2c168c25e96ec4106fbadcae8e515fbf',
		);
		foreach ( $verified as $file => $digest ) {
			// PHP resolves __DIR__ at the symlink target, which could load different siblings.
			$path = $runtime . $file;
			if ( is_link( $path ) || ! is_file( $path ) || $digest !== @hash_file( 'sha256', $path ) ) {
				return;
			}
		}
	}
	// The request URL is only a lookup hint. The reader checks it against the canonical site URL.
	if ( ! isset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['HTTP_HOST'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Hash the exact request bytes before WordPress adds slashes.
	$host = $_SERVER['HTTP_HOST'];
	$origin = ( is_ssl() ? 'https://' : 'http://' ) . $host;
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compare the raw URI to the verified request path below.
	$url = $origin . $_SERVER['REQUEST_URI'];
	// Join only the epoch row to its URL revision. The final check repeats both after reading the body.
	$slots = implode( ',', array_fill( 0, count( $names ), '%s' ) );
	$previous = $wpdb->suppress_errors();
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed placeholders above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT o.option_name, o.option_value, r.option_value AS revision FROM $wpdb->options o
			LEFT JOIN {$wpdb->prefix}orchard_pc_index r ON o.option_name='orchard_page_cache_epoch'
			AND r.option_name=CONCAT('orchard_pc_v2_',o.option_value,'_r_',%s)
			WHERE o.option_name IN ($slots)", array_merge( array( hash( 'sha256', $url ) ), $names ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed placeholders above.
	} finally {
		$wpdb->suppress_errors( $previous );
	}
	if ( $wpdb->last_error || ! $rows ) {
		return;
	}
	$options = array_column( $rows, 'option_value', 'option_name' );
	// wp_parse_url() is not loaded yet. Leave ports, subdirectories and noncanonical hosts to WordPress.
	if ( ! preg_match( '/^[a-zA-Z0-9.-]+$/D', $host ) ||
		! in_array( $options['home'] ?? '', array( $origin, $origin . '/' ), true ) ) {
		return;
	}
	$options['parsed_home'] = array( 'scheme' => is_ssl() ? 'https' : 'http', 'host' => $host );
	$options['request_url'] = $url;
	$options['revision'] = (string) ( array_column( $rows, 'revision', 'option_name' )['orchard_page_cache_epoch'] ?? '' );
	if ( empty( $options['siteurl'] ) || empty( $options['home'] ) || '1' !== ( $options['orchard_pc_index_version'] ?? '' ) ) {
		return;
	}
	foreach ( array( 'active_plugins', 'orchard_page_cache_settings' ) as $name ) {
		$value = @unserialize( $options[ $name ] ?? '', array( 'allowed_classes' => false, 'max_depth' => 2 ) );
		if ( ! is_array( $value ) || count( array_filter( $value, 'is_scalar' ) ) !== count( $value ) ) {
			return;
		}
		$options[ $name ] = $value;
	}
	if ( ! is_readable( __DIR__ . '/orchard-page-cache.php' ) ||
		! in_array( 'orchard-page-cache/orchard-page-cache.php', $options['active_plugins'], true ) || empty( $options['orchard_page_cache_settings']['early'] ) ) {
		return;
	}
	$orchard_page_cache_snapshot = $options;
	require __DIR__ . '/early.php';
} )();
