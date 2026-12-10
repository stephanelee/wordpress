<?php
defined( 'ABSPATH' ) || exit;

( static function () {
	global $table_prefix;
	if ( ! defined( 'WP_CACHE' ) || ! WP_CACHE || ! defined( 'WP_USE_THEMES' ) || ! WP_USE_THEMES || defined( 'ORCHARD_CACHE_DIR' ) ||
		is_multisite() || wp_installing() || ( defined( 'SHORTINIT' ) && SHORTINIT ) || ( defined( 'WP_CLI' ) && WP_CLI ) ||
		defined( 'WP_HOME' ) || defined( 'WP_SITEURL' ) || defined( 'WPLANG' ) || isset( $GLOBALS['locale'] ) || isset( $GLOBALS['wp_local_package'] ) ||
		isset( $GLOBALS['wpdb'] ) || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
		( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'MYSQL_CLIENT_FLAGS' ) && MYSQL_CLIENT_FLAGS ) ||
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
	// The drop-in loads this copy before the database names the active one. Another copy would later redeclare these functions.
	$plugins = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins';
	$copies = glob( $plugins . '/*/orchard-page-cache.php', GLOB_NOSORT );
	if ( array( $plugins . '/orchard-page-cache/orchard-page-cache.php' ) !== $copies || ! is_readable( $copies[0] ) ) {
		return;
	}
	// A partially copied or mixed plugin folder must not reach code that is missing here.
	if ( ! is_readable( __DIR__ . '/request.php' ) || ! is_readable( __DIR__ . '/storage.php' ) ) {
		return;
	}
	require_once __DIR__ . '/request.php';
	require_once __DIR__ . '/storage.php';
	if ( ! function_exists( 'orchard_page_cache_fast_key' ) || ! function_exists( 'orchard_page_cache_send_early' ) ||
		! function_exists( 'orchard_page_cache_runtime_state' ) || ! is_callable( array( 'Orchard_Page_Store', 'read_body' ) ) ) {
		return;
	}
	$host = orchard_page_cache_request_value( 'HTTP_HOST' );
	$path = orchard_page_cache_request_value( 'REQUEST_URI' );
	// Leave ports, subdirectories and noncanonical hosts to WordPress. The database must confirm this origin below.
	if ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/D', $host ) || ! orchard_page_cache_public_path( $path, '' ) || ! orchard_page_cache_reload_headers_ok() ||
		! orchard_page_cache_early_headers_ok() ) {
		return;
	}
	$home = array( 'scheme' => is_ssl() ? 'https' : 'http', 'host' => $host );
	if ( ! orchard_page_cache_forwarded_headers_ok( $home ) ) {
		return;
	}
	$origin = $home['scheme'] . '://' . $host;
	$url = $origin . $path;
	// Only this lookup precedes the query. The directory chain is validated while the database works, before anything is sent.
	$content = realpath( WP_CONTENT_DIR );
	$dir = $content ? $content . '/cache/orchard-page-cache/' . $host . '/disk_cache' : '';
	$meta = $dir ? Orchard_Page_Store::manifest( $dir, orchard_page_cache_fast_key( $url ), DAY_IN_SECONDS ) : false;
	if ( ! $meta || ! isset( $meta['context'] ) || ! is_array( $meta['context'] ) ) {
		return;
	}
	$context = $meta['context'];
	if ( ! isset( $context['headers'], $context['post_id'], $context['url'], $context['rev'], $context['epoch'] ) || ! array_key_exists( 'runtime', $context ) ||
		( null !== $context['runtime'] && ! is_string( $context['runtime'] ) ) || ! is_array( $context['headers'] ) || ! is_int( $context['post_id'] ) || $context['post_id'] < 0 || $context['url'] !== $url ||
		( $context['release'] ?? '' ) !== ORCHARD_CACHE_RELEASE || ! is_string( $context['epoch'] ) || ! is_string( $context['rev'] ) ||
		! preg_match( '/^[0-9a-f-]{36}$/D', $context['epoch'] ) || ! preg_match( '/^(?:[0-9a-f-]{36})?$/D', $context['rev'] ) ) {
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
	$names = array( 'home', 'active_plugins', 'WPLANG', 'orchard_page_cache_settings', 'orchard_page_cache_epoch', 'orchard_pc_index_version',
		'orchard_pc_rules_status', 'orchard_pc_remote_rules', 'orchard_pc_release', 'orchard_page_cache_edge_wanted', 'orchard_page_cache_edge_done' );
	$driver = new mysqli_driver();
	$mode = $driver->report_mode;
	$driver->report_mode = MYSQLI_REPORT_OFF;
	$rows = array();
	$entry = false;
	$db = null;
	try {
		$db = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions -- wpdb is not loaded yet. This read-only connection closes before WordPress continues.
		// Short limits keep an unreachable or stalled server from delaying the WordPress fallback by a second full timeout.
		if ( $db && $db->options( MYSQLI_OPT_CONNECT_TIMEOUT, 2 ) && ( ! defined( 'MYSQLI_OPT_READ_TIMEOUT' ) || $db->options( MYSQLI_OPT_READ_TIMEOUT, 2 ) ) &&
			( '' === $charset || $db->options( MYSQLI_SET_CHARSET_NAME, 'utf8' === $charset ? 'utf8mb4' : $charset ) ) &&
			@$db->real_connect( $db_host, DB_USER, DB_PASSWORD, DB_NAME, $port, $socket ) ) {
			$revision = $db->real_escape_string( orchard_page_cache_revision_name( $context['epoch'], $url ) );
			$purge = $db->real_escape_string( orchard_page_cache_job_name( 'purge', $url ) );
			$locale = $db->real_escape_string( orchard_page_cache_locale_name( $context ) );
			// Match get_post() strictly even on case-insensitive, space-padding collations.
			$tail = $context['post_id'] ? "v.ID IS NOT NULL FROM {$p}options o LEFT JOIN {$p}posts v ON v.ID={$context['post_id']} AND HEX(v.post_status)=HEX('publish') AND LENGTH(v.post_password)=0" : "1 FROM {$p}options o";
			$sql = "SELECT o.option_name, o.option_value, r.option_value, q.option_name IS NOT NULL, $tail
				LEFT JOIN {$p}orchard_pc_index r ON r.option_name='$revision'
				LEFT JOIN {$p}orchard_pc_index q ON q.option_name IN ('$purge','$locale')
				WHERE o.option_name IN ('" . implode( "','", $names ) . "')";
			// The manifest fixes the epoch, revision, post and body digest, so one snapshot taken after reading it covers the body.
			$async = defined( 'MYSQLI_ASYNC' ) && $db->query( $sql, MYSQLI_ASYNC );
			$result = $async ? true : $db->query( $sql );
			$runtime = orchard_page_cache_runtime_state( false );
			$entry = $result && Orchard_Page_Store::directory( false, $home ) === $dir && false !== $runtime && $runtime === $context['runtime'] ?
				Orchard_Page_Store::read_body( $dir, $meta ) : false;
			if ( $async ) {
				$result = $db->reap_async_query();
			}
			while ( $result && ( $row = $result->fetch_row() ) ) {
				$rows[] = $row;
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
	if ( ! $entry || ! $rows ) {
		return;
	}
	$found = array();
	$pending = false;
	$visible = true;
	$rev = null;
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || count( $row ) !== 5 || ( isset( $found[ $row[0] ] ) && $found[ $row[0] ] !== $row[1] ) || ( $found && $rev !== $row[2] ) ) {
			return;
		}
		$found[ $row[0] ] = $row[1];
		$rev = $row[2];
		$pending = $pending || '1' === (string) $row[3];
		$visible = $visible && '1' === (string) $row[4];
	}
	$option = static function ( $name ) use ( $found ) {
		return $found[ $name ] ?? null;
	};
	if ( ! in_array( $option( 'home' ), array( $origin, $origin . '/' ), true ) || '1' !== $option( 'orchard_pc_index_version' ) ||
		ORCHARD_CACHE_RELEASE !== $option( 'orchard_pc_release' ) || $option( 'orchard_page_cache_epoch' ) !== $context['epoch'] || (string) $rev !== $context['rev'] ) {
		return;
	}
	$values = array();
	foreach ( array( $option( 'active_plugins' ), $option( 'orchard_page_cache_settings' ) ) as $raw ) {
		$value = is_string( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false, 'max_depth' => 2 ) ) : false;
		if ( ! is_array( $value ) || count( array_filter( $value, 'is_scalar' ) ) !== count( $value ) ) {
			return;
		}
		$values[] = $value;
	}
	list( $plugins, $config ) = $values;
	$snapshot = array( 'parsed_home' => $home, 'orchard_pc_remote_rules' => $option( 'orchard_pc_remote_rules' ), 'orchard_pc_rules_status' => $option( 'orchard_pc_rules_status' ) );
	if ( ! in_array( 'orchard-page-cache/orchard-page-cache.php', $plugins, true ) || empty( $config['early'] ) ||
		! orchard_page_cache_early_path_allowed( $path, $config, $snapshot ) ) {
		return;
	}
	if ( ! $visible ) {
		// The page lost its public visibility. Keep every cache path from replaying it on this request.
		add_filter( 'orchard_page_cache_bypass', '__return_true', PHP_INT_MAX );
		return;
	}
	$edge = orchard_page_cache_managed_edge_path( $path, $config );
	if ( $edge && ( ( $context['edge_locale'] ?? '' ) !== ( (string) $option( 'WPLANG' ) ?: 'en_US' ) || $pending ||
		(string) $option( 'orchard_page_cache_edge_wanted' ) !== (string) $option( 'orchard_page_cache_edge_done' ) ) ) {
		return;
	}
	$ttl = max( 0, min( DAY_IN_SECONDS, (int) ( $config['ttl'] ?? DAY_IN_SECONDS ) ) );
	$remaining = $ttl ? $entry[2] + $ttl - time() : 0;
	if ( ( $ttl && $remaining <= 0 ) || ! orchard_page_cache_send_early( $entry, $config, $edge, $remaining ) ) {
		return;
	}
	echo $entry[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the verified public HTML response byte for byte.
	exit;
} )();
