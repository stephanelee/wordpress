<?php
defined( 'ABSPATH' ) || exit;

final class Orchard_Page_Delivery {
	const FIELDS_BEFORE_WHOLE_OBJECT = 8;
	const DEPENDENCY_LIMIT          = 512;
	const STAGING = 'private, no-store, orchard-pending';
	const HEX_TOKEN_WITH_LETTER = '/(?<![a-zA-Z0-9])(?=[0-9]{0,9}[a-f])[a-f0-9]{10}(?![a-zA-Z0-9])/';
	const PUBLISHED_NUMBER_FIELDS = 'telephone|faxNumber|phone|timestamp|ts|time|created|modified';
	const PUBLISHED_NUMBER_ATTRIBUTES = array( 'data-timestamp', 'data-ts', 'data-time', 'data-created', 'data-modified', 'data-telephone', 'data-phone' );
	private static $key = '';
	private static $settings = array();
	private static $context = array();
	private static $initial = array();
	private static $guest_nonce = false;
	private static $dependencies_registered = true;

	private static $observed = array();
	private static $uniform_locale = true;
	private static $object_keys = array();
	private static $dependency_limit = false;
	private static $meta_serials = array();
	private static $page_content_serial;
	private static $initial_epoch;
	private static $page_sources = array();
	private static $page_query_dependencies = array();
	private static $listings = array();

	public static function observe_dependencies() {
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && 'GET' === orchard_page_cache_request_value( 'REQUEST_METHOD' ) ) {
			self::$initial_epoch = get_option( 'orchard_page_cache_epoch' );
			self::observe_meta_serial( 'render' );
			// The main query may fetch a page before the template reveals that it uses the body.
			self::$page_content_serial = (string) get_option( orchard_page_cache_meta_serial_name( 'page_content' ), '' );
			add_action( 'orchard_page_cache_read_page_content', array( __CLASS__, 'read_page_content' ) );
			add_filter( 'post_password_required', array( __CLASS__, 'observe_content_password_check' ), 0, 2 );
			add_filter( 'post_content', array( __CLASS__, 'observe_page_content' ), 0, 2 );
			add_filter( 'post_excerpt', array( __CLASS__, 'observe_page_content' ), 0, 2 );
			add_filter( 'get_post_modified_time', array( __CLASS__, 'observe_modified_time' ), 0 );
			foreach ( array( 'post', 'term', 'comment', 'user' ) as $type ) {
				add_filter( "get_{$type}_metadata", array( __CLASS__, 'observe_meta' ), 0, 5 );
			}
			add_filter( 'posts_pre_query', array( __CLASS__, 'observe_page_query' ), PHP_INT_MAX, 2 );
			add_action( 'pre_get_terms', array( __CLASS__, 'observe_term_listing' ), PHP_INT_MAX );
			add_filter( 'get_meta_sql', array( __CLASS__, 'observe_meta_query' ), 0, 3 );
		}
	}

	private static function dependency( $name, $metadata = true, $reader_revision = null ) {
		if ( isset( self::$observed[ $name ] ) || ! self::$dependencies_registered ) {
			return;
		}
		if ( count( self::$observed ) >= self::DEPENDENCY_LIMIT ) {
			self::$dependencies_registered = false;
			self::$dependency_limit = true;
			return;
		}
		self::$observed[ $name ] = $metadata;
		if ( ! $metadata ) {
			self::$dependencies_registered = orchard_page_cache_register_dependency( self::$context['epoch'], $name, self::$context['url'], $reader_revision );
		} else {
			foreach ( self::metadata_serials( $name ) as $serial_type ) {
				self::observe_meta_serial( $serial_type );
			}
		}
	}

	private static function metadata_serials( $name ) {
		if ( 0 === strpos( $name, 'term-list' ) ) {
			return array( 'term' );
		}
		$type = strstr( $name, '/', true );
		if ( ! in_array( $type, array( 'term', 'comment', 'user' ), true ) ) {
			return array( 'post' );
		}
		if ( 'comment' === $type ) {
			return array( 'comment' );
		}
		if ( 0 === strpos( $name, $type . '/meta-query/' ) ) {
			$key = (string) substr( $name, strlen( $type ) + 12 );
		} elseif ( 0 === strpos( $name, $type . '/meta/' ) ) {
			$rest  = (string) substr( $name, strlen( $type ) + 6 );
			$slash = strpos( $rest, '/' );
			$key   = false === $slash ? '' : (string) substr( $rest, $slash + 1 );
		} else {
			return array( $type );
		}
		if ( '' === $key ) {
			return array( $type, $type . '_private' );
		}
		return orchard_page_cache_private_meta_key( $type, $key ) ? array( $type . '_private' ) : array( $type );
	}

	private static function observe_meta_serial( $type ) {
		if ( ! isset( self::$meta_serials[ $type ] ) ) {
			self::$meta_serials[ $type ] = (string) get_option( orchard_page_cache_meta_serial_name( $type ), '' );
		}
	}

	public static function observe_meta( $value, $id, $key, $single, $type ) {
		if ( ! self::$dependencies_registered ) {
			return $value;
		}
		$object = orchard_page_cache_meta_prefix( $type ) . 'meta/' . $id . '/';
		if ( isset( self::$observed[ $object ] ) ) {
			return $value;
		}
		$name = $object . strtolower( (string) $key );
		if ( ! isset( self::$observed[ $name ] ) ) {
			self::$object_keys[ $object ] = ( self::$object_keys[ $object ] ?? 0 ) + 1;
			if ( self::$object_keys[ $object ] > self::FIELDS_BEFORE_WHOLE_OBJECT ) {
				self::dependency( $object );
				return $value;
			}
		}
		self::dependency( $name );
		return $value;
	}

	public static function observe_meta_query( $sql, $queries, $type ) {
		if ( in_array( $type, array( 'post', 'term', 'comment', 'user' ), true ) ) {
			self::query_dependencies( $queries, orchard_page_cache_meta_prefix( $type ) . 'meta-query/' );
		}
		return $sql;
	}

	private static function query_dependencies( $queries, $prefix ) {
		foreach ( $queries as $clause ) {
			if ( ! is_array( $clause ) ) {
				continue;
			}
			if ( isset( $clause['key'] ) || isset( $clause['value'] ) ) {
				$key = $clause['key'] ?? '';
				$exact = is_string( $key ) && '=' === ( $clause['compare_key'] ?? '=' );
				self::dependency( $prefix . ( $exact ? strtolower( $key ) : '' ) );
			} else {
				self::query_dependencies( $clause, $prefix );
			}
		}
	}

	public static function observe_term_listing( $query ) {
		if ( ! empty( $query->query_vars['object_ids'] ) ) {
			return;
		}
		$taxonomies = (array) ( $query->query_vars['taxonomy'] ?? array() );
		$lists_empty_terms = empty( $query->query_vars['hide_empty'] );
		foreach ( $taxonomies ? $taxonomies : array( '' ) as $taxonomy ) {
			self::dependency( 'term-list/' . $taxonomy );
			if ( $lists_empty_terms ) {
				self::dependency( 'term-list-all/' . $taxonomy );
			}
		}
	}

	public static function observe_author_link( $url, $id ) {
		self::dependency( 'author/' . $id, false );
		return $url;
	}

	public static function observe_post_link( $url, $post ) {
		self::dependency( 'author/' . $post->post_author, false );
		return $url;
	}

	public static function observe_content_password_check( $required, $post ) {
		if ( $post instanceof WP_Post && 'page' === $post->post_type && ! isset( self::$page_sources[ $post->ID ] ) ) {
			// Core also checks passwords when resolving a Navigation Link block's URL.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Identify the direct caller without inspecting arguments.
			$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 );
			foreach ( $frames as $i => $frame ) {
				if ( 'post_password_required' === $frame['function'] ) {
					if ( in_array( $frames[ $i + 1 ]['function'] ?? '', array( 'get_the_content', 'get_the_excerpt' ), true ) ) {
						self::read_page_content( $post );
					}
					break;
				}
			}
		}
		return $required;
	}

	public static function observe_page_content( $value, $source ) {
		self::read_page_content( $source );
		return $value;
	}

	public static function observe_modified_time( $value ) {
		// Core passes the GMT flag to this filter. The source post is available on the getter itself.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Read the source argument from the core getter, including calls made through template tags.
		foreach ( debug_backtrace( 0, 8 ) as $frame ) {
			if ( 'get_post_modified_time' === $frame['function'] && ! isset( $frame['class'] ) ) {
				self::read_page_content( $frame['args'][2] ?? null );
				break;
			}
		}
		return $value;
	}

	public static function read_page_content( $source ) {
		$page = get_post( $source );
		if ( ! self::$dependencies_registered || ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || isset( self::$page_sources[ $page->ID ] ) ) {
			return;
		}
		if ( count( self::$page_sources ) >= self::DEPENDENCY_LIMIT ) {
			self::$dependency_limit = true;
			self::$dependencies_registered = false;
			return;
		}
		// Permalink filters may themselves read the source content.
		self::$page_sources[ $page->ID ] = true;
		if ( self::$context ) {
			self::register_page_reader( $page->ID );
		}
	}

	private static function register_page_reader( $id ) {
		$url = get_permalink( $id );
		if ( $url && self::$context['url'] !== $url ) {
			self::dependency( $url, false, self::$context['rev'] );
			self::$meta_serials['page_content'] = self::$page_content_serial;
		}
	}

	public static function observe_page_list( $args ) {
		if ( ( $args['post_type'] ?? '' ) === 'page' ) {
			// Register before the query, so an empty list still depends on pages.
			self::$dependencies_registered = self::$dependencies_registered && orchard_page_cache_register_dependency(
				self::$context['epoch'], ORCHARD_PAGE_LIST_DEPENDENCY, self::$context['url']
			);
			remove_filter( 'get_pages_query_args', array( __CLASS__, 'observe_page_list' ), PHP_INT_MAX );
		}
		return $args;
	}

	private static function query_includes_pages( $query ) {
		$types = $query->get( 'post_type' );
		if ( $types ) {
			if ( is_array( $types ) && 1 === count( $types ) ) {
				$types = reset( $types );
			}
			return in_array( 'page', (array) $types, true ) || ( 'any' === $types && ! get_post_type_object( 'page' )->exclude_from_search );
		}
		if ( ! $query->is_tax() ) {
			return $query->is_page();
		}
		// WP_Query infers types from queried taxonomies and falls back to all searchable types.
		$searchable = get_post_types( array( 'exclude_from_search' => false ) );
		$taxonomies = array_keys( $query->tax_query->queried_terms );
		if ( ! in_array( 'page', $searchable, true ) ) {
			return false;
		}
		if ( array_intersect( $taxonomies, get_object_taxonomies( 'page' ) ) ) {
			return true;
		}
		foreach ( $searchable as $type ) {
			$registered = 'attachment' === $type ? get_taxonomies_for_attachments() : get_object_taxonomies( $type );
			if ( array_intersect( $taxonomies, $registered ) ) {
				return false;
			}
		}
		return true;
	}

	public static function observe_page_query( $posts, $query ) {
		global $wpdb;
		if ( ! self::query_includes_pages( $query ) ) {
			return $posts;
		}
		// Core qualifies the columns used for matching and ordering, including relevance and date filters.
		// Skip quoted values so a search term that looks like a column cannot register a dependency.
		$literals = <<<'REGEX'
'(?:[^'\\]++|\\.|'')*+'|"(?:[^"\\]++|\\.|"")*+"
REGEX;
		$pattern = '~(?:' . $literals . ')(*SKIP)(*F)|(?<![\w$])`?' . preg_quote( $wpdb->posts, '~' ) . '`?\s*\.\s*`?(post_\w+)\b`?~is';
		$matched = preg_match_all( $pattern, $query->request, $columns );
		$fields  = false === $matched ? array_keys( ORCHARD_PAGE_QUERY_DEPENDENCIES ) : array_map( 'strtolower', $columns[1] );
		foreach ( $fields as $field ) {
			if ( isset( ORCHARD_PAGE_QUERY_DEPENDENCIES[ $field ] ) ) {
				self::$page_query_dependencies[ $field ] = ORCHARD_PAGE_QUERY_DEPENDENCIES[ $field ];
			}
		}
		return $posts;
	}

	public static function observe_listing_block( $pre_render, $block ) {
		$name = $block['blockName'] ?? '';
		if ( in_array( $name, array( 'core/query', 'core/latest-posts' ), true ) ) {
			// Register before the query, so an empty listing still depends on posts.
			self::register_listing( ORCHARD_POST_LIST_DEPENDENCY );
		} elseif ( 'core/latest-comments' === $name ) {
			self::register_listing( ORCHARD_COMMENT_LIST_DEPENDENCY );
		}
		return $pre_render;
	}

	public static function observe_adjacent_post( $excluded_terms ) {
		self::register_listing( ORCHARD_ADJACENT_POST_DEPENDENCY );
		return $excluded_terms;
	}

	public static function observe_post_widget( $args ) {
		self::register_listing( ORCHARD_POST_LIST_DEPENDENCY );
		return $args;
	}

	public static function observe_comment_widget( $args ) {
		self::register_listing( ORCHARD_COMMENT_LIST_DEPENDENCY );
		return $args;
	}

	private static function register_listing( $dependency ) {
		if ( isset( self::$listings[ $dependency ] ) ) {
			return;
		}
		self::$listings[ $dependency ] = true;
		self::$dependencies_registered = self::$dependencies_registered && orchard_page_cache_register_dependency(
			self::$context['epoch'], $dependency, self::$context['url']
		);
	}

	public static function observe_guest_nonce( $uid ) {
		// Core makes nonces for registered scripts it may never print. Exempt only direct calls
		// from those functions: a plugin on the same hook can still print its own nonce.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Determine whether core registered a nonce or the response actually generated one. Arguments are excluded.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 10 );
		foreach ( $frames as $index => $frame ) {
			if ( $frame['function'] === 'wp_create_nonce' ) {
				$caller = $frames[ $index + 1 ]['function'] ?? '';
				$core = in_array( $caller, array( 'wp_default_scripts', 'wp_default_packages_inline_scripts' ), true );
				if ( ! $core ) {
					self::$guest_nonce = true;
				}
				break;
			}
		}
		return $uid;
	}

	private static function stage() {
		if ( headers_sent() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$headers = self::headers();
		foreach ( array( 'Cache-Control', 'Cloudflare-CDN-Cache-Control' ) as $name ) {
			if ( ! isset( $headers[ strtolower( $name ) ] ) ) {
				header( $name . ': ' . self::STAGING );
			}
		}
		header( 'X-Orchard-Cache: BYPASS' );
	}

	private static function headers() {
		$result = array();
		foreach ( headers_list() as $line ) {
			$parts = explode( ':', $line, 2 );
			if ( count( $parts ) === 2 ) {
				$result[ strtolower( trim( $parts[0] ) ) ][] = trim( $parts[1] );
			}
		}
		return $result;
	}

	private static function path() {
		$uri = orchard_page_cache_request_path( self::$settings['campaigns'], self::$settings['excluded_campaign_tags'] );
		if ( false === $uri ) {
			return false;
		}
		$home = wp_parse_url( home_url( '/' ) );
		$host = $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		if ( strtolower( orchard_page_cache_request_value( 'HTTP_HOST' ) ) !== strtolower( $host ) ||
			( is_ssl() ? 'https' : 'http' ) !== $home['scheme'] ) {
			return false;
		}
		$base = rtrim( $home['path'] ?? '', '/' );
		if ( $base && $uri !== $base && strpos( $uri, $base . '/' ) !== 0 ) {
			return false;
		}
		if ( ! orchard_page_cache_public_path( $uri, self::$settings['exclusions'] ) ) {
			return false;
		}
		return $uri;
	}

	private static function candidate() {
		if ( self::$guest_nonce || did_filter( 'wp_is_mobile' ) > 0 || isset( $_SERVER['HTTP_DNT'] ) || isset( $_SERVER['HTTP_SEC_GPC'] ) || ! orchard_page_cache_reload_headers_ok() || ! orchard_page_cache_forwarded_headers_ok( null, true ) || ( orchard_page_cache_request_value( 'REQUEST_METHOD' ) ) !== 'GET' || ! orchard_page_cache_cookies_ok( self::$settings['cookie_names'], self::$settings['cookie_exclusions'] ) || is_user_logged_in() ||
			( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || is_admin() || wp_doing_ajax() || wp_doing_cron() ||
			( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ||
			is_preview() || is_search() || is_feed() || is_embed() || is_trackback() || is_404() || is_customize_preview() ||
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Any submitted form bypasses caching; no form values are processed.
			! ( is_home() || is_front_page() || is_singular() || is_archive() ) || ! empty( $_POST ) ) {
			return false;
		}
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_PW',
			'PHP_AUTH_DIGEST', 'REMOTE_USER', 'HTTP_PROXY_AUTHORIZATION', 'HTTP_X_FORWARDED_AUTHORIZATION',
			'HTTP_X_API_KEY', 'HTTP_X_AUTH_TOKEN', 'HTTP_X_FORWARDED_USER', 'HTTP_X_REMOTE_USER',
			'HTTP_CF_ACCESS_JWT_ASSERTION', 'HTTP_CF_ACCESS_AUTHENTICATED_USER_EMAIL',
			'HTTP_TRANSFER_ENCODING', 'HTTP_ORIGIN', 'HTTP_RANGE', 'HTTP_IF_RANGE', 'HTTP_IF_MATCH',
			'HTTP_IF_NONE_MATCH', 'HTTP_IF_MODIFIED_SINCE', 'HTTP_IF_UNMODIFIED_SINCE', 'HTTP_X_WP_NONCE', 'HTTP_X_REQUESTED_WITH',
			'HTTP_X_HTTP_METHOD_OVERRIDE', 'HTTP_X_METHOD_OVERRIDE', 'HTTP_X_HTTP_METHOD',
			'HTTP_FORWARDED', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_HOST', 'HTTP_X_ORIGINAL_HOST',
			'HTTP_X_FORWARDED_PREFIX', 'HTTP_X_FORWARDED_SCHEME', 'HTTP_X_ORIGINAL_URL', 'HTTP_X_REWRITE_URL' ) as $header ) {
			if ( isset( $_SERVER[ $header ] ) && $_SERVER[ $header ] !== '' ) {
				return false;
			}
		}
		$accept = orchard_page_cache_request_value( 'HTTP_ACCEPT', '*/*' );
		if ( ( isset( $_SERVER['CONTENT_LENGTH'] ) && (int) $_SERVER['CONTENT_LENGTH'] !== 0 ) ||
			( stripos( $accept, 'text/html' ) === false && trim( $accept ) !== '*/*' ) ||
			stripos( $accept, 'json' ) !== false || preg_match( '~text/html\s*;\s*q=0(?:\.0*)?(?:\s*[,;]|$)~i', $accept ) ) {
			return false;
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( ! ( $post instanceof WP_Post ) || $post->post_password !== '' || ! is_post_publicly_viewable( $post ) ) {
				return false;
			}
		}
		foreach ( array( 'is_cart', 'is_checkout', 'is_account_page' ) as $conditional ) {
			if ( function_exists( $conditional ) && $conditional() ) {
				return false;
			}
		}
		return true;
	}

	private static function type( $headers ) {
		$types = $headers['content-type'] ?? array();
		if ( count( $types ) !== 1 || ! preg_match( '/^text\/html(?:\s*;\s*charset=[a-z0-9._-]+)?$/iD', $types[0] ) ) {
			return false;
		}
		return $types[0];
	}

	private static function safe_headers( $headers ) {
		if ( headers_sent() || http_response_code() !== 200 || ! self::type( $headers ) ) {
			return false;
		}
		foreach ( array( 'set-cookie', 'x-wp-nonce', 'location', 'content-range', 'content-disposition', 'content-encoding',
			'content-length', 'refresh', 'etag', 'last-modified', 'expires', 'pragma', 'surrogate-control',
			'cdn-cache-control', 'www-authenticate', 'x-accel-redirect', 'x-sendfile' ) as $name ) {
			if ( isset( $headers[ $name ] ) ) {
				return false;
			}
		}
		foreach ( array( 'cache-control', 'cloudflare-cdn-cache-control' ) as $name ) {
			foreach ( $headers[ $name ] ?? array() as $value ) {
				if ( $value !== self::STAGING && strtolower( $value ) !== 'public' ) {
					return false;
				}
			}
		}
		foreach ( $headers['vary'] ?? array() as $vary ) {
			if ( strtolower( trim( $vary ) ) !== 'accept-encoding' ) {
				return false;
			}
		}
		foreach ( array( 'content-security-policy', 'content-security-policy-report-only' ) as $name ) {
			if ( stripos( implode( ' ', $headers[ $name ] ?? array() ), 'nonce-' ) !== false ) {
				return false;
			}
		}
		return true;
	}

	public static function start() {
		$headers = self::headers();
		if ( is_feed() || is_robots() || is_trackback() || is_favicon() || get_query_var( 'sitemap' ) || get_query_var( 'sitemap-stylesheet' ) ||
			( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! self::type( $headers ) ) {
			if ( ! headers_sent() && ! isset( $headers['cloudflare-cdn-cache-control'] ) && ! empty( orchard_page_cache_settings()['edge'] ) ) {
				header( 'Cloudflare-CDN-Cache-Control: no-store' );
			}
			return;
		}
		self::stage();
		self::$settings = orchard_page_cache_settings();
		if ( ! self::candidate() || ! ( $path = self::path() ) || apply_filters( 'orchard_page_cache_bypass', false, $path ) ) {
			self::private_response();
			return;
		}
		self::$initial = self::headers();
		if ( ! self::safe_headers( self::$initial ) ) {
			self::private_response();
			return;
		}
		$epoch = get_option( 'orchard_page_cache_epoch' );
		if ( ! $epoch || ! get_option( 'orchard_pc_index_version' ) ) {
			return;
		}
		global $wpdb;
		$url = orchard_page_cache_request_url( $path );
		list( $revision, $sampled_at ) = orchard_page_cache_request_state( $url, $epoch, self::$settings['recent_warm'] );
		self::$context = array( 'url' => $url, 'epoch' => $epoch, 'rev' => $revision, 'post_id' => is_singular() ? get_queried_object_id() : 0 );
		if ( $wpdb->last_error ) {
			self::private_response();
			return;
		}
		$replayed_headers = array_diff_key( self::$initial, array_flip( array( 'server-timing', 'x-request-id' ) ) );
		self::$context['variant'] = hash( 'sha256', wp_json_encode( array( $replayed_headers, determine_locale() ) ) );
		self::$uniform_locale = self::uniform_locale();
		$ttl = max( 0, min( DAY_IN_SECONDS, (int) self::$settings['ttl'] ) );
		$entry = Orchard_Page_Store::lookup_variant( self::$context, $ttl, self::$key );
		if ( '' === self::$key ) {
			self::private_response();
			return;
		}
		if ( false !== $entry && ( $entry[3]['post_id'] ?? null ) === self::$context['post_id'] ) {
			orchard_page_cache_recent( $url, $sampled_at );
			// A pending purge can block edge caching while the origin entry remains current.
			$edge = self::edge_current();
			if ( ! $edge && ! orchard_page_cache_context_current( self::$context ) ) {
				self::private_response();
				return;
			}
			$remaining = $ttl ? $entry[2] + $ttl - time() : 0;
			if ( $ttl && $remaining <= 0 ) {
				self::private_response();
				return;
			}
			header( 'Content-Type: ' . $entry[1] );
			self::public_response( 'HIT', $remaining, $edge );
			echo $entry[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the verified public HTML response byte for byte.
			exit;
		}
		if ( ! orchard_page_cache_register_child( $epoch, $url ) ) {
			self::private_response();
			return;
		}
		// Themes can echo campaign values, so only a render without a query string is stored.
		if ( ( orchard_page_cache_request_value( 'QUERY_STRING' ) ) !== '' ) {
			if ( self::$settings['preload'] && ! orchard_page_cache_index_get( orchard_page_cache_job_name( 'warm', $url ) ) ) {
				orchard_page_cache_queue( 'warm', $url );
				orchard_page_cache_schedule( 'orchard_page_cache_warm', 1 );
			}
			self::private_response();
			return;
		}
		foreach ( array_keys( self::$page_sources ) as $id ) {
			self::register_page_reader( $id );
		}
		add_filter( 'author_link', array( __CLASS__, 'observe_author_link' ), 0, 2 );
		add_filter( 'post_link', array( __CLASS__, 'observe_post_link' ), 0, 2 );
		add_filter( 'pre_render_block', array( __CLASS__, 'observe_listing_block' ), 0, 2 );
		add_filter( 'widget_posts_args', array( __CLASS__, 'observe_post_widget' ), 0 );
		add_filter( 'get_previous_post_excluded_terms', array( __CLASS__, 'observe_adjacent_post' ), 0 );
		add_filter( 'get_next_post_excluded_terms', array( __CLASS__, 'observe_adjacent_post' ), 0 );
		add_filter( 'widget_comments_args', array( __CLASS__, 'observe_comment_widget' ), 0 );
		add_filter( 'get_pages_query_args', array( __CLASS__, 'observe_page_list' ), PHP_INT_MAX );
		if ( self::$settings['media'] ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_media' ) );
		}
		add_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'prepare_output' ), PHP_INT_MAX );
	}

	public static function enqueue_media() {
		$observer = self::$settings['lazy_images'] && 'observer' === self::$settings['image_mode'];
		if ( self::$settings['lazy_images'] && 'viewport' === self::$settings['image_mode'] ) {
			wp_enqueue_script( 'orchard-page-cache-viewport', plugins_url( 'viewport.js', __FILE__ ), array(), substr( hash_file( 'sha256', __DIR__ . '/viewport.js' ), 0, 8 ), array( 'strategy' => 'defer' ) );
		}
		if ( $observer || self::$settings['lazy_videos'] ) {
			wp_enqueue_script( 'orchard-page-cache-media', plugins_url( 'video.js', __FILE__ ), array(), ORCHARD_CACHE_RELEASE, array( 'strategy' => 'defer' ) );
		}
		if ( $observer || self::$settings['backgrounds'] ) {
			wp_enqueue_style( 'orchard-page-cache-media', plugins_url( 'media.css', __FILE__ ), array(), ORCHARD_CACHE_RELEASE );
		}
		if ( self::$settings['backgrounds'] ) {
			// Enable the observer CSS before the browser discovers background images.
			wp_enqueue_script( 'orchard-page-cache-backgrounds', plugins_url( 'backgrounds.js', __FILE__ ), array(), ORCHARD_CACHE_RELEASE, false );
		}
	}

	private static function register_metadata() {
		if ( ! self::$meta_serials ) {
			return true;
		}
		if ( ! orchard_page_cache_register_dependencies( self::$context['epoch'], array_keys( self::$observed, true, true ), self::$context['url'] ) ) {
			return false;
		}
		return self::meta_serials_unchanged();
	}

	private static function meta_serials_unchanged() {
		global $wpdb;
		$names = array();
		foreach ( array_keys( self::$meta_serials ) as $type ) {
			$names[ orchard_page_cache_meta_serial_name( $type ) ] = self::$meta_serials[ $type ];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Compare against the committed serials, bypassing the request-local option cache.
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE 'orchard\\_pc\\_meta\\_serial%'", OBJECT_K );
		if ( $wpdb->last_error ) {
			return false;
		}
		foreach ( $names as $name => $serial ) {
			if ( ( isset( $rows[ $name ] ) ? (string) $rows[ $name ]->option_value : '' ) !== $serial ) {
				return false;
			}
		}
		return true;
	}

	private static function uniform_locale() {
		if ( empty( self::$settings['edge'] ) && empty( self::$settings['early'] ) ) {
			return true;
		}
		$path = (string) wp_parse_url( self::$context['url'], PHP_URL_PATH );
		if ( apply_filters( 'orchard_page_cache_negotiated_locale', false, $path ) ) {
			return false;
		}
		$name = orchard_page_cache_locale_name( self::$context );
		$seen = (string) orchard_page_cache_index_get( $name );
		$locale = determine_locale();
		if ( $locale === orchard_page_cache_site_locale() || $locale === apply_filters( 'orchard_page_cache_url_locale', '', $path ) ) {
			return '' === $seen;
		}
		if ( '' === $seen && orchard_page_cache_index_set( $name, '1' ) ) {
			orchard_page_cache_invalidate_urls( array( self::$context['url'] ) );
		}
		return false;
	}

	private static function private_response( $token = false ) {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private, no-store' );
			header( 'Cloudflare-CDN-Cache-Control: no-store' );
			header( 'X-Orchard-Cache: BYPASS' );
			if ( $token || self::$guest_nonce ) {
				header( 'X-Orchard-Bypass: token' );
			} elseif ( self::$dependency_limit ) {
				header( 'X-Orchard-Bypass: dependencies' );
			} elseif ( did_filter( 'wp_is_mobile' ) > 0 ) {
				header( 'X-Orchard-Bypass: mobile' );
			}
		}
	}

	private static function edge_current() {
		return ( orchard_page_cache_request_value( 'QUERY_STRING' ) ) === '' && self::$settings['edge'] && self::$uniform_locale && orchard_page_cache_credentials() && orchard_page_cache_context_current( self::$context, true );
	}

	private static function public_response( $state, $ttl, $edge ) {
		header( 'X-Orchard-Cache: ' . $state );
		orchard_page_cache_browser_headers( (int) self::$settings['browser_ttl'], $ttl );
		orchard_page_cache_edge_headers( $edge, self::$settings['edge_ttl'], $ttl );
	}

	private static function validate_output( $html, $headers ) {
		$fatal = error_get_last();
		if ( ( $fatal && in_array( $fatal['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) ||
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A query prevents storage; no query values are processed.
			! empty( $_GET ) || ! self::candidate() || ! self::safe_headers( $headers ) || $headers !== self::$initial ||
			strlen( $html ) > Orchard_Page_Store::LIMIT || ! preg_match( '/<html[\s>]/i', $html ) ||
			! orchard_page_cache_complete_html( $html ) ) {
			self::private_response();
			return false;
		}
		if ( self::has_token( $html ) ) {
			self::private_response( true );
			return false;
		}
		return true;
	}

	public static function prepare_output( $html ) {
		try {
			if ( ! self::validate_output( $html, self::headers() ) ) {
				return $html;
			}
			$body = self::$settings['media'] ? self::optimize( $html ) : $html;
			// Later enhancement filters can still change the HTML or send headers.
			add_action( 'wp_finalized_template_enhancement_output_buffer', array( __CLASS__, 'publish_output' ), PHP_INT_MAX );
			return $body;
		} catch ( Throwable $error ) {
			self::private_response();
			return $html;
		}
	}

	public static function publish_output( $body ) {
		try {
			$headers = self::headers();
			if ( ! self::validate_output( $body, $headers ) ) {
				return;
			}
			if ( is_page() ) {
				self::$meta_serials['page_content'] = self::$page_content_serial;
			}
			foreach ( self::$page_query_dependencies as $dependency ) {
				self::dependency( $dependency, false, self::$context['rev'] );
				self::$meta_serials['page_content'] = self::$page_content_serial;
			}
			if ( self::$context['epoch'] !== self::$initial_epoch || ! self::$dependencies_registered || ! self::register_metadata() || ! orchard_page_cache_context_current( self::$context ) ) {
				self::private_response();
				return;
			}
			if ( Orchard_Page_Store::write( self::$key, $body, self::type( $headers ), self::$context ) ) {
				orchard_page_cache_recent( self::$context['url'] );
				if ( self::$uniform_locale ) {
					orchard_page_cache_publish_early( $body, self::type( $headers ), self::$context, $headers );
				}
				self::public_response( 'MISS', max( 0, min( DAY_IN_SECONDS, (int) self::$settings['ttl'] ) ), self::edge_current() );
			} else {
				self::private_response();
			}
		} catch ( Throwable $error ) {
			self::private_response();
		}
	}

	private static function has_token( $html ) {
		if ( preg_match( '/(?:_wpnonce|wp-rest-nonce|csrf[_-]?token|\bnonce[\s\x22\x27]*[:=])/i', $html ) ) {
			return true;
		}
		$token = '/(?<![a-zA-Z0-9])[a-f0-9]{10}(?![a-zA-Z0-9])/';
		if ( ! preg_match( $token, $html ) ) {
			return false;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_token() ) {
			if ( '#text' === $tags->get_token_type() ) {
				if ( preg_match( self::HEX_TOKEN_WITH_LETTER, $tags->get_modifiable_text() ) ) {
					return true;
				}
				continue;
			}
			if ( preg_match( $token, self::without_published_numbers( $tags->get_modifiable_text() ) ) ) {
				return true;
			}
			foreach ( $tags->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
				$value = $tags->get_attribute( $name );
				if ( ! is_string( $value ) || ! preg_match( $token, $value ) ) {
					continue;
				}
				if ( in_array( $name, self::PUBLISHED_NUMBER_ATTRIBUTES, true ) && preg_match( '/^[0-9]{10}$/D', $value ) ) {
					continue;
				}
				if ( 'A' === $tags->get_tag() && 'href' === $name && preg_match( '/^tel:\+?[0-9]{10}$/iD', $value ) ) {
					continue;
				}
				if ( ( 'SCRIPT' === $tags->get_tag() && 'src' === $name ) || ( 'LINK' === $tags->get_tag() && 'href' === $name ) ) {
					$value = self::without_asset_timestamp( $value );
				}
				if ( preg_match( $token, $value ) ) {
					return true;
				}
			}
		}
		return $tags->paused_at_incomplete_token();
	}

	private static function without_published_numbers( $text ) {
		return preg_replace( '/(["\'](?:' . self::PUBLISHED_NUMBER_FIELDS . ')["\']\s*:\s*["\']?)[0-9]{10}(?![a-zA-Z0-9])/i', '$1', $text );
	}

	private static function without_asset_timestamp( $url ) {
		$uploads = wp_get_upload_dir();
		$roots = array( get_template_directory_uri() => get_template_directory(),
			get_stylesheet_directory_uri() => get_stylesheet_directory(), plugins_url() => WP_PLUGIN_DIR,
			$uploads['baseurl'] => $uploads['basedir'] );
		foreach ( $roots as $base => $dir ) {
			$prefix = trailingslashit( $base );
			if ( strpos( $url, $prefix ) !== 0 || ! preg_match( '~^([a-zA-Z0-9_/-]+(?:[.][a-zA-Z0-9_-]+)*[.](?:css|js))[?]ver=([0-9]{10})$~D', substr( $url, strlen( $prefix ) ), $asset ) ) {
				continue;
			}
			$mtime = @filemtime( $dir . '/' . $asset[1] );
			if ( false !== $mtime && (string) $mtime === $asset[2] ) {
				return substr( $url, 0, -10 );
			}
		}
		return $url;
	}

	private static function optimize( $html ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		$images = 0;
		$media_script = wp_script_is( 'orchard-page-cache-media', 'done' );
		$media_style = wp_style_is( 'orchard-page-cache-media', 'done' );
		$observer = $media_script && $media_style && 'observer' === self::$settings['image_mode'];
		$viewport = 'viewport' === self::$settings['image_mode'] && wp_script_is( 'orchard-page-cache-viewport', 'done' );
		$template_depth = 0;
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$name = $tags->get_tag();
			if ( 'TEMPLATE' === $name ) {
				$template_depth = $tags->is_tag_closer() ? max( 0, $template_depth - 1 ) : $template_depth + 1;
				continue;
			}
			if ( $tags->is_tag_closer() || $template_depth > 0 ) {
				continue;
			}
			$background = $tags->get_attribute( 'data-orchard-background' );
			if ( self::$settings['backgrounds'] && $media_style && is_string( $background ) &&
				preg_match( '~^/(?!/)[a-z0-9_./%-]+\.(?:avif|jpe?g|png|gif|webp)$~iD', $background ) &&
				$tags->get_attribute( 'data-orchard-keep' ) === null ) {
				$tags->add_class( 'orchard-deferred-bg' );
				$tags->set_attribute( 'style', (string) $tags->get_attribute( 'style' ) . ';--orchard-background:url("' . $background . '")' );
			}
			if ( $name === 'IMG' ) {
				$loading = $tags->get_attribute( 'loading' );
				$eligible_loading = $loading === null || ( ( $observer || $viewport ) && strtolower( (string) $loading ) === 'lazy' );
				if ( self::$settings['lazy_images'] && $eligible_loading && $tags->get_attribute( 'data-orchard-keep' ) === null &&
					strtolower( (string) $tags->get_attribute( 'fetchpriority' ) ) !== 'high' &&
					! preg_match( '/hero|logo|banner|above-fold|skip-lazy/i', (string) $tags->get_attribute( 'class' ) ) ) {
					if ( $viewport ) {
						$tags->set_attribute( 'data-orchard-viewport', '' );
						if ( null !== $loading ) {
							continue;
						}
					}
					++$images;
					if ( $images > ( self::$settings['fixed_skip'] ? (int) self::$settings['eager_images'] : 0 ) ) {
						$tags->set_attribute( 'loading', 'lazy' );
						if ( $observer ) {
							$tags->set_attribute( 'data-orchard-image', '' );
						}
					}
				}
			} elseif ( $name === 'IFRAME' && self::$settings['lazy_iframes'] && $tags->get_attribute( 'loading' ) === null &&
				$tags->get_attribute( 'data-orchard-keep' ) === null ) {
				$tags->set_attribute( 'loading', 'lazy' );
			} elseif ( $name === 'VIDEO' && $media_script && self::$settings['lazy_videos'] && $tags->get_attribute( 'autoplay' ) === null &&
				$tags->get_attribute( 'data-orchard-keep' ) === null && strtolower( (string) $tags->get_attribute( 'loading' ) ) !== 'eager' &&
				strtolower( (string) $tags->get_attribute( 'fetchpriority' ) ) !== 'high' ) {
				$preload = $tags->get_attribute( 'preload' );
				if ( $preload === null || strtolower( (string) $preload ) === 'metadata' ) {
					$tags->set_attribute( 'preload', 'none' );
					$tags->set_attribute( 'data-orchard-preload', 'metadata' );
				}
			}
		}
		$result = $tags->get_updated_html();
		if ( $observer && strpos( $result, 'data-orchard-image' ) !== false ) {
			$result = orchard_page_cache_defer_images( $result );
		}
		return $result;
	}
}
