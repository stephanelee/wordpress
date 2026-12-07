<?php
namespace Orchard\ObjectCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Orchard_Object_Plugin {
	public static function dropin(): string {
		return WP_CONTENT_DIR . '/object-cache.php';
	}

	private static function owns(): bool {
		$target = self::dropin();
		if ( ! is_file( $target ) || is_link( $target ) ) {
			return false;
		}
		$installed = @hash_file( 'sha256', $target );
		if ( false === $installed ) {
			return false;
		}
		// Recognize previously shipped loaders when deactivating after an upgrade.
		return in_array( $installed, array(
			'cd94f26953e97609c72682ca8b4391393402055586ea8478db77380030dbeca5',
			'a62734cab76329474d53b303f429ed5da8bca31d4b2116bd77dabe77b1de6733',
			'c57d2bee10716c5baf2a9a856df248c02c86c316c634158a3bce7663321fb1f7',
			@hash_file( 'sha256', __DIR__ . '/drop-in.php' ),
		), true );
	}

	public static function enable() {
		$api = WP_PLUGIN_DIR . '/orchard-object-cache/api.php';
		if ( ! is_readable( $api ) || realpath( $api ) !== realpath( __DIR__ . '/api.php' ) ) {
			wp_die( esc_html__( 'Install Orchard Object Cache in the orchard-object-cache folder inside your WordPress plugins directory, then activate it again.', 'orchard-object-cache' ) );
		}
		$target = self::dropin();
		if ( self::owns() ) {
			self::remember_namespace();
			return;
		}
		if ( file_exists( $target ) || is_link( $target ) ) {
			wp_die( esc_html__( 'Another object-cache.php drop-in is installed. Disable it using its own plugin before activating Orchard Object Cache.', 'orchard-object-cache' ) );
		}
		if ( ! wp_is_file_mod_allowed( 'orchard_object_cache_dropin' ) ) {
			wp_die( esc_html__( 'File modifications are disabled. Install the object-cache.php drop-in for Orchard Object Cache using your deployment process.', 'orchard-object-cache' ) );
		}
		if ( ! function_exists( 'link' ) ) {
			wp_die( esc_html__( 'PHP hard links are disabled. Install the bundled drop-in.php as wp-content/object-cache.php using your deployment process, then activate Orchard Object Cache.', 'orchard-object-cache' ) );
		}
		$cache = new Orchard_Object_Cache();
		$error = $cache->health();
		if ( $error !== '' || ! $cache->flush() ) {
			wp_die( esc_html( trim( __( 'Orchard Object Cache could not enable persistent caching.', 'orchard-object-cache' ) . ' ' . self::error_message( $error ) ) ) );
		}
		// Publish a complete file atomically. link() fails if another installer wins.
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new \WP_Filesystem_Direct( null );
		$dir   = realpath( WP_CONTENT_DIR );
		$temp  = $dir ? @tempnam( $dir, '.orchard-' ) : false;
		$ready = $temp && dirname( $temp ) === $dir && $filesystem->copy( __DIR__ . '/drop-in.php', $temp, true )
			&& $filesystem->chmod( $temp, 0644 ) && @link( $temp, $target );
		if ( $temp ) {
			wp_delete_file( $temp );
		}
		if ( ! $ready && ! self::owns() ) {
			wp_die( esc_html__( 'Could not install the Orchard Object Cache drop-in. Check wp-content permissions and hard-link support.', 'orchard-object-cache' ) );
		}
		self::remember_namespace();
	}

	private static function remember_namespace() {
		$store = make_store();
		$target = $store->target_id();
		if ( '' !== $target ) {
			add_site_option( 'orchard_object_cache_uninstall_target', $target );
			if ( get_site_option( 'orchard_object_cache_uninstall_target' ) === $target ) {
				update_site_option( 'orchard_object_cache_uninstall_root', $store->namespace_key() );
			}
		}
	}

	public static function schedule_sweep() {
		if ( is_multisite() && ! is_main_site() ) {
			return;
		}
		if ( ! wp_next_scheduled( 'orchard_object_cache_sweep' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'orchard_object_cache_sweep' );
		}
	}

	public static function sweep_flushed() {
		$cache = self::active();
		if ( $cache ) {
			$cache->sweep_pending();
		}
	}

	public static function remove_recorded_namespace( ?Orchard_Object_Store $store = null ): string {
		$target = get_site_option( 'orchard_object_cache_uninstall_target' );
		if ( ! $target ) {
			return 'none';
		}
		$store   = $store ?? make_store();
		$current = $store->target_id();
		if ( '' === $current ) {
			return 'unavailable';
		}
		if ( $current !== $target ) {
			delete_site_option( 'orchard_object_cache_uninstall_target' );
			return 'changed';
		}
		if ( ! $store->retire_namespace() ) {
			return 'failed';
		}
		delete_site_option( 'orchard_object_cache_uninstall_target' );
		return 'removed';
	}

	public static function disable() {
		wp_clear_scheduled_hook( 'orchard_object_cache_sweep' );
		if ( is_multisite() && ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			wp_clear_scheduled_hook( 'orchard_object_cache_sweep' );
			restore_current_blog();
		}
		if ( ! self::owns() ) {
			return;
		}
		if ( ! wp_is_file_mod_allowed( 'orchard_object_cache_dropin' ) ) {
			wp_die( esc_html__( 'File modifications are disabled. Remove the object-cache.php drop-in for Orchard Object Cache using your deployment process.', 'orchard-object-cache' ) );
		}
		// Also cover installations upgraded from releases without an uninstall record.
		self::remember_namespace();
		wp_delete_file( self::dropin() );
		if ( file_exists( self::dropin() ) ) {
			wp_die( esc_html__( 'Could not remove the Orchard Object Cache drop-in. Check wp-content permissions.', 'orchard-object-cache' ) );
		}
	}

	public static function active(): ?Orchard_Object_Cache {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		return $cache instanceof Orchard_Object_Cache ? $cache : null;
	}

	// The drop-in records diagnostics before WordPress can safely load translations.
	public static function error_message( string $error ): string {
		return match ( $error ) {
			'The cache installation identity is unavailable.' => __( 'The cache installation identity is unavailable.', 'orchard-object-cache' ),
			'Cache recovery could not be recorded. Flush the object cache after database access is restored.' => __( 'Cache recovery could not be recorded. Flush the object cache after database access is restored.', 'orchard-object-cache' ),
			'Cache recovery could not be verified.' => __( 'Cache recovery could not be verified.', 'orchard-object-cache' ),
			'Incomplete Redis reply.' => __( 'Incomplete Redis reply.', 'orchard-object-cache' ),
			'Invalid Redis bulk header.' => __( 'Invalid Redis bulk header.', 'orchard-object-cache' ),
			'Invalid Redis bulk reply.' => __( 'Invalid Redis bulk reply.', 'orchard-object-cache' ),
			'Invalid Redis bulk terminator.' => __( 'Invalid Redis bulk terminator.', 'orchard-object-cache' ),
			'Invalid Redis connection settings.' => __( 'Invalid Redis connection settings.', 'orchard-object-cache' ),
			'PhpRedis is unavailable.' => __( 'PhpRedis is unavailable.', 'orchard-object-cache' ),
			'Redis authentication failed.' => __( 'Redis authentication failed.', 'orchard-object-cache' ),
			'Redis authentication failed. Check the ACL user and password.' => __( 'Redis authentication failed. Check the ACL user and password.', 'orchard-object-cache' ),
			'Redis command failed. Check connectivity, ACLs and memory.' => __( 'Redis command failed. Check connectivity, ACLs and memory.', 'orchard-object-cache' ),
			'Redis command failed. Check endpoint, ACLs and memory.' => __( 'Redis command failed. Check endpoint, ACLs and memory.', 'orchard-object-cache' ),
			'Redis command was not acknowledged.' => __( 'Redis command was not acknowledged.', 'orchard-object-cache' ),
			'Redis configuration error.' => __( 'Redis configuration error.', 'orchard-object-cache' ),
			'Redis connection failed.' => __( 'Redis connection failed.', 'orchard-object-cache' ),
			'Redis connection failed. Check the host and port.' => __( 'Redis connection failed. Check the host and port.', 'orchard-object-cache' ),
			'Redis database selection failed.' => __( 'Redis database selection failed.', 'orchard-object-cache' ),
			'Redis socket write failed.' => __( 'Redis socket write failed.', 'orchard-object-cache' ),
			'TLS connection failed. Check the hostname, CA and port.' => __( 'TLS connection failed. Check the hostname, CA and port.', 'orchard-object-cache' ),
			'The Redis write/read/delete check failed.' => __( 'The Redis write/read/delete check failed.', 'orchard-object-cache' ),
			'Invalid Redis signing key. Set signing_key to a non-empty string or remove it.' => __( 'Invalid Redis signing key. Set signing_key to a non-empty string or remove it.', 'orchard-object-cache' ),
			'Redis rejected the cache script because the endpoint is a Redis Cluster or a proxy that requires declared keys. Use a standalone Redis server.' => __( 'Redis rejected the cache script because the endpoint is a Redis Cluster or a proxy that requires declared keys. Use a standalone Redis server.', 'orchard-object-cache' ),
			default => $error,
		};
	}

	public static function metric_label( string $key ): string {
		return match ( $key ) {
			'status' => __( 'Status', 'orchard-object-cache' ),
			'requests' => __( 'Requests', 'orchard-object-cache' ),
			'url_prefetch_hits' => __( 'URL prefetch hits', 'orchard-object-cache' ),
			'url_prefetched' => __( 'Objects prefetched by URL', 'orchard-object-cache' ),
			'compressed_encodings' => __( 'Compressed encodings', 'orchard-object-cache' ),
			'encoded_bytes_saved' => __( 'Encoded bytes saved', 'orchard-object-cache' ),
			'local_hits' => __( 'Local hits', 'orchard-object-cache' ),
			'redis_hits' => __( 'Redis hits', 'orchard-object-cache' ),
			'misses' => __( 'Misses', 'orchard-object-cache' ),
			'prefetched' => __( 'Prefetched objects', 'orchard-object-cache' ),
			'read_ahead_hits' => __( 'Read-ahead hits', 'orchard-object-cache' ),
			'redis_calls' => __( 'Redis calls', 'orchard-object-cache' ),
			'redis_us' => __( 'Redis time (µs)', 'orchard-object-cache' ),
			'requests_20ms_plus' => __( 'Requests ≥20 ms in Redis', 'orchard-object-cache' ),
			'frontend_requests' => __( 'Front end requests', 'orchard-object-cache' ),
			'frontend_redis_us' => __( 'Front end Redis time (µs)', 'orchard-object-cache' ),
			'admin_requests' => __( 'Admin requests', 'orchard-object-cache' ),
			'admin_redis_us' => __( 'Admin Redis time (µs)', 'orchard-object-cache' ),
			'ajax_requests' => __( 'AJAX requests', 'orchard-object-cache' ),
			'ajax_redis_us' => __( 'AJAX Redis time (µs)', 'orchard-object-cache' ),
			'cron_requests' => __( 'Cron requests', 'orchard-object-cache' ),
			'cron_redis_us' => __( 'Cron Redis time (µs)', 'orchard-object-cache' ),
			'cli_requests' => __( 'WP-CLI requests', 'orchard-object-cache' ),
			'cli_redis_us' => __( 'WP-CLI Redis time (µs)', 'orchard-object-cache' ),
			'rest_requests' => __( 'REST API requests', 'orchard-object-cache' ),
			'rest_redis_us' => __( 'REST API Redis time (µs)', 'orchard-object-cache' ),
			default => $key,
		};
	}

	public static function issue(): string {
		$cache = self::active();
		return $cache ? self::error_message( $cache->health() ) : __( 'The object-cache.php drop-in for Orchard Object Cache is inactive.', 'orchard-object-cache' );
	}

	public static function current_issue(): string {
		$cache = self::active();
		return $cache ? self::error_message( $cache->connection_error() ) : __( 'The object-cache.php drop-in for Orchard Object Cache is inactive.', 'orchard-object-cache' );
	}

	public static function current_status(): string {
		$cache = self::active();
		if ( ! $cache || 'failed' === $cache->connection_state() ) {
			return self::current_issue();
		}
		if ( 'connected' === $cache->connection_state() ) {
			return __( 'Connected', 'orchard-object-cache' );
		}
		return __( 'Not contacted yet on this page load', 'orchard-object-cache' );
	}

	public static function site_tests( $tests ) {
		$tests['direct']['orchard_object_cache'] = array(
			'label' => __( 'Orchard Object Cache', 'orchard-object-cache' ),
			'test'  => array( self::class, 'site_health' ),
		);
		return $tests;
	}

	public static function site_health() {
		$issue = self::issue();
		return array(
			'test'        => 'orchard_object_cache',
			'label'       => $issue ?: __( 'Orchard Object Cache can write, read and delete persistent objects', 'orchard-object-cache' ),
			'status'      => $issue ? 'critical' : 'good',
			'badge'       => array(
				'label' => __( 'Performance', 'orchard-object-cache' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $issue ?: __( 'The Redis round trip succeeded.', 'orchard-object-cache' ) ) . '</p>',
			'actions'     => '',
		);
	}

	public static function debug_info( $info ) {
		if ( is_multisite() && ! current_user_can( 'manage_network_options' ) ) {
			return $info;
		}
		if ( $cache = self::active() ) {
			$fields = array();
			foreach ( $cache->hourly() ?? array( 'status' => __( 'Redis analytics unavailable', 'orchard-object-cache' ) ) as $key => $value ) {
				$fields[ $key ] = array(
					'label' => self::metric_label( $key ),
					'value' => $value,
				);
			}
			$info['orchard-object-cache'] = array(
				'label'  => __( 'Orchard Object Cache (current UTC hour)', 'orchard-object-cache' ),
				'fields' => $fields,
			);
		}
		return $info;
	}

	public static function prefetch() {
		$cache = self::active();
		if ( $cache ) {
			foreach ( apply_filters( 'orchard_object_cache_prefetch', array() ) as $group => $keys ) {
				$cache->prefetch( $keys, $group );
			}
		}
	}

	public static function prime_main_query( $query ) {
		if ( $query->is_main_query() ) {
			self::prepare_route( false );
		}
	}

	public static function learn_route( $template ) {
		self::prepare_route( true );
		return $template;
	}

	private static function prepare_route( bool $rendering ) {
		$cache = self::active();
		$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? filter_var( wp_unslash( $_SERVER['REQUEST_URI'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '~^/[^\x00-\x20\x7F?#]{0,2047}$~D' ) ) ) : '';
		if ( ! $cache || ! ( settings()['url_prefetch'] ?? true ) ||
			( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() || wp_doing_cron() ||
			! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) ||
			! $path ||
			! empty( $_COOKIE ) || ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['PHP_AUTH_USER'] ) || ! empty( $_SERVER['REMOTE_USER'] ) || ! empty( $_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION'] ) ||
			is_user_logged_in() || is_admin() || is_feed() || is_preview() || is_search() ||
			! ( is_singular() || is_archive() || is_home() || is_front_page() ) ) {
			return;
		}
		if ( apply_filters( 'orchard_object_cache_prefetch_url', true, $path ) ) {
			$cache->start_route( $path, $rendering );
		}
	}

	public static function record() {
		$cache = self::active();
		if ( ! $cache ) {
			return;
		}
		$cache->finish_route();
		if ( settings()['analytics'] ?? get_option( 'orchard_object_cache_analytics', true ) ) {
			$context = 'frontend';
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				$context = 'rest';
			} elseif ( wp_doing_cron() ) {
				$context = 'cron';
			} elseif ( wp_doing_ajax() ) {
				$context = 'ajax';
			} elseif ( is_admin() ) {
				$context = 'admin';
			} elseif ( defined( 'WP_CLI' ) && WP_CLI ) {
				$context = 'cli';
			}
			$cache->record( $context );
		}
	}

	public static function cli_health() {
		$error = self::issue();
		if ( $error !== '' ) {
			\WP_CLI::error( $error );
		}
		\WP_CLI::success( __( 'Orchard Object Cache passed the Redis write/read/delete check.', 'orchard-object-cache' ) );
	}

	public static function cli_sweep() {
		$cache = self::active();
		if ( ! $cache ) {
			\WP_CLI::error( __( 'Orchard Object Cache drop-in is inactive.', 'orchard-object-cache' ) );
		}
		self::report_sweep( $cache->sweep_pending( 3600.0 ) );
	}

	public static function report_sweep( ?bool $finished ) {
		if ( null === $finished ) {
			\WP_CLI::error( __( 'Redis cleanup stopped. Run wp orchard-cache health.', 'orchard-object-cache' ) );
		}
		if ( false === $finished ) {
			\WP_CLI::warning( __( 'Redis cleanup reached its time limit with jobs still queued. Run wp orchard-cache sweep again to continue.', 'orchard-object-cache' ) );
			return;
		}
		\WP_CLI::success( __( 'Queued Redis cleanup finished.', 'orchard-object-cache' ) );
	}

	public static function cli_remove_namespace( $args ) {
		if ( ! make_store()->remove_other_namespace( (string) ( $args[0] ?? '' ) ) ) {
			\WP_CLI::error( __( 'Give an old namespace key such as orchard:v1:<64 hex digits>, not the current one, and check Redis SCAN and UNLINK permissions.', 'orchard-object-cache' ) );
		}
		\WP_CLI::success( __( 'Removed the old namespace from Redis.', 'orchard-object-cache' ) );
	}

	public static function cli_stats() {
		$cache = self::active();
		if ( ! $cache ) {
			\WP_CLI::error( __( 'Orchard Object Cache drop-in is inactive.', 'orchard-object-cache' ) );
		}
		$metrics = $cache->hourly();
		if ( $metrics === null ) {
			\WP_CLI::error( __( 'Redis analytics unavailable. Run wp orchard-cache health.', 'orchard-object-cache' ) );
		}
		\WP_CLI::line( wp_json_encode( $metrics ) );
	}
}

class_alias( Orchard_Object_Plugin::class, __NAMESPACE__ . '\\Plugin' );
