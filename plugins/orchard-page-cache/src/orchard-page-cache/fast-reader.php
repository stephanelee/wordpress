<?php
defined( 'ABSPATH' ) || exit;

( static function () {
	global $table_prefix;
	if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE || ! defined( 'WP_USE_THEMES' ) || ! WP_USE_THEMES || defined( 'ORCHARD_CACHE_DIR' ) ||
		is_multisite() || wp_installing() || ( defined( 'SHORTINIT' ) && SHORTINIT ) || ( defined( 'WP_CLI' ) && WP_CLI ) ||
		defined( 'WP_HOME' ) || defined( 'WP_SITEURL' ) || defined( 'WPLANG' ) || isset( $GLOBALS['locale'] ) || isset( $GLOBALS['wp_local_package'] ) ||
		isset( $GLOBALS['wpdb'] ) || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
		( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'MYSQL_CLIENT_FLAGS' ) && MYSQL_CLIENT_FLAGS ) ||
		! defined( 'DB_HOST' ) || ! defined( 'DB_USER' ) || ! defined( 'DB_PASSWORD' ) || ! defined( 'DB_NAME' ) ||
		! class_exists( 'mysqli' ) || ! is_string( $table_prefix ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $table_prefix ) || headers_sent() ||
		! isset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ||
		// phpcs:ignore WordPress.Security.NonceVerification -- Any form data, query or cookie sends the request through WordPress.
		! empty( $_POST ) || ! empty( $_GET ) || ! empty( $_COOKIE ) || isset( $_SERVER['HTTP_COOKIE'] ) || ! empty( $_SERVER['CONTENT_LENGTH'] ) ||
		( isset( $_SERVER['QUERY_STRING'] ) && '' !== $_SERVER['QUERY_STRING'] ) ) {
		return;
	}
	foreach ( array( 'REMOTE_USER', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST', 'REDIRECT_HTTP_AUTHORIZATION' ) as $name ) {
		if ( isset( $_SERVER[ $name ] ) && '' !== $_SERVER[ $name ] ) {
			return;
		}
	}
	// Only wp-config.php can register callbacks this early. Any of them may expect the rest of WordPress to run.
	foreach ( (array) ( $GLOBALS['wp_filter'] ?? array() ) as $hook ) {
		if ( ! $hook instanceof WP_Hook || $hook->has_filters() ) {
			return;
		}
	}
	if ( wp_doing_cron() || wp_doing_ajax() || is_admin() ) {
		return;
	}
	$mu = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
	if ( is_link( $mu ) || file_exists( WP_CONTENT_DIR . '/db.php' ) || is_link( WP_CONTENT_DIR . '/db.php' ) ) {
		return;
	}
	if ( is_dir( $mu ) ) {
		$files = @scandir( $mu );
		if ( false === $files || array() !== preg_grep( '/\.php$/iD', $files ) ) {
			return;
		}
	}
	if ( ! is_readable( __DIR__ . '/disk-store.php' ) || ! is_readable( __DIR__ . '/orchard-page-cache.php' ) ||
		! is_readable( __DIR__ . '/verified-early.php' ) ||
		! is_readable( __DIR__ . '/request.php' ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Lookup uses exact request bytes. The shared reader checks the canonical URL and headers.
	$host = $_SERVER['HTTP_HOST'];
	$path = $_SERVER['REQUEST_URI'];
	$language = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '';
	// phpcs:enable WordPress.Security.ValidatedSanitizedInput
	if ( ! is_string( $host ) || ! preg_match( '/^[a-z0-9.-]+$/D', $host ) || ! is_string( $path ) || ! is_string( $language ) ) {
		return;
	}
	$home = array( 'scheme' => is_ssl() ? 'https' : 'http', 'host' => $host );
	$origin = $home['scheme'] . '://' . $host;
	$url = $origin . $path;
	$store = require __DIR__ . '/disk-store.php';
	$dir = $store::directory( false, $home );
	$entry = $dir ? $store::read_at( $dir, $store::fast_key( $url, $language ), 0 ) : false;
	$context = $entry[3] ?? null;
	if ( ! isset( $context['post_id'], $context['epoch'], $context['rev'] ) || ! array_key_exists( 'runtime', $context ) ||
		! is_int( $context['post_id'] ) || $context['post_id'] < 0 || ( $context['url'] ?? null ) !== $url ||
		! is_string( $context['epoch'] ) || ! preg_match( '/^[0-9a-f-]{36}$/D', $context['epoch'] ) || ! is_string( $context['rev'] ) ) {
		return;
	}
	$db_host = DB_HOST;
	$port = null;
	$socket = null;
	if ( ! is_string( $db_host ) || false !== strpos( $db_host, '[' ) || substr_count( $db_host, ':' ) > 1 || 0 === strpos( $db_host, 'p:' ) ) {
		return;
	}
	$colon = strpos( $db_host, ':' );
	if ( false !== $colon ) {
		$rest = substr( $db_host, $colon + 1 );
		$db_host = substr( $db_host, 0, $colon );
		if ( '' !== $rest && '/' === $rest[0] ) {
			$socket = $rest;
		} elseif ( ctype_digit( $rest ) ) {
			$port = (int) $rest;
		} elseif ( '' !== $rest ) {
			return;
		}
	}
	$charset = defined( 'DB_CHARSET' ) && is_string( DB_CHARSET ) && preg_match( '/^[A-Za-z0-9_]+$/D', DB_CHARSET ) ? DB_CHARSET : '';
	$p = $table_prefix;
	$names = array( 'home', 'siteurl', 'orchard_pc_early_dir', 'active_plugins', 'WPLANG', 'orchard_page_cache_settings', 'orchard_page_cache_epoch', 'orchard_pc_index_version',
		'orchard_pc_rules_status', 'orchard_pc_remote_rules', 'orchard_pc_release', 'orchard_page_cache_edge_wanted', 'orchard_page_cache_edge_done' );
	$driver = new mysqli_driver();
	$mode = $driver->report_mode;
	$driver->report_mode = MYSQLI_REPORT_OFF;
	$rows = array();
	$db = null;
	try {
		$db = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions -- wpdb is not loaded yet. This read-only connection closes before WordPress continues.
		if ( $db && $db->options( MYSQLI_OPT_CONNECT_TIMEOUT, 2 ) && ( ! defined( 'MYSQLI_OPT_READ_TIMEOUT' ) || $db->options( MYSQLI_OPT_READ_TIMEOUT, 2 ) ) &&
			( '' === $charset || $db->options( MYSQLI_SET_CHARSET_NAME, 'utf8' === $charset ? 'utf8mb4' : $charset ) ) &&
			@$db->real_connect( $db_host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket ) ) {
			// Only the validated table prefix, integer post ID, hex digest and UUID enter this statement.
			$suffix = hash( 'sha256', $url );
			$prefix = 'orchard_pc_v2_' . $context['epoch'];
			$post_id = $context['post_id'];
			$result = $db->query( "SELECT o.option_name, o.option_value, r.option_value AS revision,
				( $post_id=0 OR EXISTS (SELECT 1 FROM {$p}posts WHERE ID=$post_id AND HEX(post_status)=HEX('publish') AND LENGTH(post_password)=0) ) AS visible,
				EXISTS (SELECT 1 FROM {$p}orchard_pc_index WHERE option_name IN ('orchard_pc_purge_$suffix','{$prefix}_l_$suffix')) AS pending
				FROM {$p}options o LEFT JOIN {$p}orchard_pc_index r ON o.option_name='orchard_page_cache_epoch' AND r.option_name='{$prefix}_r_$suffix'
				WHERE o.option_name IN ('" . implode( "','", $names ) . "')" );
			while ( $result && ( $row = $result->fetch_assoc() ) ) {
				$rows[ $row['option_name'] ] = $row;
			}
		}
	} catch ( Throwable $error ) {
		$rows = array();
	} finally {
		if ( $db ) {
			@$db->close();
		}
		$driver->report_mode = $mode;
	}
	$epoch = $rows['orchard_page_cache_epoch'] ?? null;
	if ( ! $epoch ) {
		return;
	}
	$options = array_column( $rows, 'option_value', 'option_name' );
	if ( ! in_array( $options['home'] ?? '', array( $origin, $origin . '/' ), true ) || empty( $options['siteurl'] ) ||
		$dir !== ( $options['orchard_pc_early_dir'] ?? null ) || '1' !== ( $options['orchard_pc_index_version'] ?? '' ) ||
		$context['epoch'] !== $epoch['option_value'] || $context['rev'] !== (string) $epoch['revision'] ) {
		return;
	}
	foreach ( array( 'active_plugins', 'orchard_page_cache_settings' ) as $name ) {
		$value = @unserialize( $options[ $name ] ?? '', array( 'allowed_classes' => false, 'max_depth' => 2 ) );
		if ( ! is_array( $value ) || count( array_filter( $value, 'is_scalar' ) ) !== count( $value ) ) {
			return;
		}
		$options[ $name ] = $value;
	}
	if ( ! in_array( 'orchard-page-cache/orchard-page-cache.php', $options['active_plugins'], true ) || empty( $options['orchard_page_cache_settings']['early'] ) ) {
		return;
	}
	if ( '1' !== (string) $epoch['visible'] ) {
		add_filter( 'orchard_page_cache_bypass', '__return_true', PHP_INT_MAX );
		return;
	}
	$runtime = $store::runtime_state( false );
	if ( false === $runtime || $context['runtime'] !== $runtime ) {
		return;
	}
	$options['parsed_home'] = $home;
	$options['request_url'] = $url;
	$options['revision'] = $context['rev'];
	$options['entry'] = $entry;
	$options['edge_ready'] = '0' === (string) $epoch['pending'] &&
		( $options['orchard_page_cache_edge_wanted'] ?? '' ) === ( $options['orchard_page_cache_edge_done'] ?? '' );
	$orchard_page_cache_snapshot = $options;
	require __DIR__ . '/verified-early.php';
} )();
