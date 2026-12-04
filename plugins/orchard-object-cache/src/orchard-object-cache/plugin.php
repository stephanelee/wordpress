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
		$installed = hash_file( 'sha256', $target );
		// Recognize both previously shipped loader files during upgrades.
		return $installed === 'cd94f26953e97609c72682ca8b4391393402055586ea8478db77380030dbeca5' || $installed === 'a62734cab76329474d53b303f429ed5da8bca31d4b2116bd77dabe77b1de6733' || $installed === hash_file( 'sha256', __DIR__ . '/drop-in.php' );
	}

	public static function enable() {
		$target = self::dropin();
		if ( self::owns() ) {
			return;
		}
		if ( file_exists( $target ) || is_link( $target ) ) {
			wp_die( 'Another object-cache.php drop-in is installed. Disable it using its own plugin before activating Orchard.' );
		}
		if ( ! wp_is_file_mod_allowed( 'orchard_object_cache_dropin' ) ) {
			wp_die( 'File modifications are disabled. Install the Orchard object-cache.php drop-in using your deployment process.' );
		}
		$cache = new Orchard_Object_Cache();
		$error = $cache->health();
		if ( $error !== '' || ! $cache->flush() ) {
			wp_die( esc_html( 'Orchard could not enable persistent caching. ' . $error ) );
		}
		// Publish a complete file atomically. link() fails if another installer wins.
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new \WP_Filesystem_Direct( null );
		$temp  = @tempnam( WP_CONTENT_DIR, '.orchard-' );
		$ready = $temp && $filesystem->copy( __DIR__ . '/drop-in.php', $temp, true )
			&& $filesystem->chmod( $temp, 0644 ) && @link( $temp, $target );
		if ( $temp ) {
			wp_delete_file( $temp );
		}
		if ( ! $ready && ! self::owns() ) {
			wp_die( 'Could not install the Orchard drop-in. Check wp-content permissions and hard-link support.' );
		}
	}

	public static function disable() {
		if ( ! self::owns() ) {
			return;
		}
		if ( ! wp_is_file_mod_allowed( 'orchard_object_cache_dropin' ) ) {
			wp_die( 'File modifications are disabled. Remove the Orchard object-cache.php drop-in using your deployment process.' );
		}
		wp_delete_file( self::dropin() );
		if ( file_exists( self::dropin() ) ) {
			wp_die( 'Could not remove the Orchard drop-in. Check wp-content permissions.' );
		}
	}

	public static function active(): ?Orchard_Object_Cache {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		return $cache instanceof Orchard_Object_Cache ? $cache : null;
	}

	public static function limit_revision_comparison( $query ) {
		$parent = (int) $query->get( 'post_parent' );
		if ( 'revision' !== $query->get( 'post_type' ) || $parent <= 0
			|| 'inherit' !== $query->get( 'post_status' ) || 'DESC' !== $query->get( 'order' )
			|| 'date ID' !== $query->get( 'orderby' ) || -1 !== (int) $query->get( 'posts_per_page' )
			|| $query->get( 'post__in' ) || $query->get( 'fields' ) || ! self::active() ) {
			return;
		}

		// Only core's save-time comparison needs this shortcut. The editor and retention queries need the full history.
		$stack = array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 18 ), 'function' );
		$frame = array_search( 'wp_get_post_revisions', $stack, true );
		if ( false === $frame || 'wp_save_post_revision' !== ( $stack[ $frame + 1 ] ?? '' ) ) {
			return;
		}

		// Match core's latest non-autosave selection, including its date/ID tie-break.
		global $wpdb;
		$latest = $wpdb->get_var( $wpdb->prepare(
			"SELECT ID FROM $wpdb->posts WHERE post_parent = %d AND post_type = 'revision'
			 AND post_status = 'inherit' AND BINARY post_name LIKE %s ORDER BY post_date DESC, ID DESC LIMIT 1",
			$parent, '%' . $wpdb->esc_like( $parent . '-revision' ) . '%'
		) );
		if ( '' === $wpdb->last_error ) {
			$query->set( 'post__in', array( (int) $latest ) );
			$query->set( 'posts_per_page', 1 );
		}
	}

	public static function issue(): string {
		$cache = self::active();
		return $cache ? $cache->health() : 'The Orchard object-cache.php drop-in is inactive.';
	}

	public static function site_tests( $tests ) {
		$tests['direct']['orchard_object_cache'] = array(
			'label' => 'Orchard Object Cache',
			'test'  => array( self::class, 'site_health' ),
		);
		return $tests;
	}

	public static function site_health() {
		$issue = self::issue();
		return array(
			'test'        => 'orchard_object_cache',
			'label'       => $issue ?: 'Orchard can write, read and delete persistent objects',
			'status'      => $issue ? 'critical' : 'good',
			'badge'       => array(
				'label' => 'Performance',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $issue ?: 'The Redis round trip succeeded.' ) . '</p>',
			'actions'     => '',
		);
	}

	public static function debug_info( $info ) {
		if ( $cache = self::active() ) {
			$fields = array();
			foreach ( $cache->hourly() ?? array( 'status' => 'Redis analytics unavailable' ) as $key => $value ) {
				$fields[ $key ] = array(
					'label' => ucwords( str_replace( '_', ' ', $key ) ),
					'value' => $value,
				);
			}
			$info['orchard-object-cache'] = array(
				'label'  => 'Orchard Object Cache (current UTC hour)',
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
		$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( ! $cache || ! ( settings()['url_prefetch'] ?? true ) ||
			( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() || wp_doing_cron() ||
			! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) ||
			! str_starts_with( $path, '/' ) || strlen( $path ) > 2048 || str_contains( $path, '?' ) ||
			! empty( $_COOKIE ) || ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['PHP_AUTH_USER'] ) ||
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
		\WP_CLI::success( 'Orchard Redis write/read/delete check passed.' );
	}

	public static function cli_stats() {
		$cache = self::active();
		if ( ! $cache ) {
			\WP_CLI::error( 'Orchard drop-in is inactive.' );
		}
		$metrics = $cache->hourly();
		if ( $metrics === null ) {
			\WP_CLI::error( 'Redis analytics unavailable. Run wp orchard-cache health.' );
		}
		\WP_CLI::line( wp_json_encode( $metrics ) );
	}
}

class_alias( Orchard_Object_Plugin::class, __NAMESPACE__ . '\\Plugin' );
