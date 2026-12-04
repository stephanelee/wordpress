<?php
defined( 'ABSPATH' ) || exit;

final class Orchard_Page_Delivery {
	const STAGING = 'private, no-store, orchard-pending';
	private static $key = '';
	private static $settings = array();
	private static $context = array();
	private static $initial = array();
	private static $streamed = false;
	private static $guest_nonce = false;
	private static $page_list_registered = true;

	public static function observe_page_list( $args ) {
		if ( ( $args['post_type'] ?? '' ) === 'page' ) {
			// Register before get_pages() reads the list, including when it returns no pages.
			self::$page_list_registered = orchard_page_cache_register_dependency(
				self::$context['epoch'], ORCHARD_PAGE_LIST_DEPENDENCY, self::$context['url']
			);
			remove_filter( 'get_pages_query_args', array( __CLASS__, 'observe_page_list' ), PHP_INT_MAX );
		}
		return $args;
	}

	public static function observe_guest_nonce( $uid ) {
		// Core prepares nonces for registered scripts even when it never prints those scripts.
		// Only exempt direct calls inside those registration functions. A plugin running
		// on a registration hook can still generate and encode its own nonce.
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

	public static function stage() {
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
		$relative = substr( $uri, strlen( $base ) );
		if ( preg_match( '~(?:^|/)(?:wp-admin|wp-login|wp-json|wp-content|wp-includes|feed|search|preview|embed|trackback|checkout|cart|basket|my-account|account|login|logout|register|wc-api)(?:/|$)~i', $relative ) ) {
			return false;
		}
		if ( ! orchard_page_cache_public_path( $uri, self::$settings['exclusions'] ) ) {
			return false;
		}
		return $uri;
	}

	private static function candidate() {
		if ( self::$guest_nonce || ( orchard_page_cache_request_value( 'REQUEST_METHOD' ) ) !== 'GET' || ! orchard_page_cache_cookies_ok( self::$settings['cookie_names'], self::$settings['cookie_exclusions'] ) || is_user_logged_in() ||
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
			'HTTP_X_HTTP_METHOD_OVERRIDE', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_ORIGINAL_URL', 'HTTP_X_REWRITE_URL', 'HTTP_CACHE_CONTROL', 'HTTP_PRAGMA' ) as $header ) {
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
		if ( ! $epoch ) {
			return;
		}
		$url = orchard_page_cache_request_url( $path );
		if ( ! orchard_page_cache_register_child( $epoch, $url ) ) {
			self::private_response();
			return;
		}
		self::$context = array( 'url' => $url, 'epoch' => $epoch, 'rev' => orchard_page_cache_revision( $url, $epoch ) );
		self::$context['variant'] = hash( 'sha256', wp_json_encode( array( self::$initial, determine_locale() ) ) );
		$ttl = max( 0, min( DAY_IN_SECONDS, (int) self::$settings['ttl'] ) );
		$entry = Orchard_Page_Store::lookup_variant( self::$context, $ttl, self::$key );
		if ( '' === self::$key ) {
			self::private_response();
			return;
		}
		if ( false !== $entry ) {
			header( 'Content-Type: ' . $entry[1] );
			orchard_page_cache_recent( $url );
			self::public_response( 'HIT', $ttl ? max( 1, $entry[2] + $ttl - time() ) : 0 );
			echo $entry[0]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replay the verified public HTML response byte for byte.
			exit;
		}
		// Only a clean render can fill the shared entry. Themes can echo campaign values.
		if ( ( orchard_page_cache_request_value( 'QUERY_STRING' ) ) !== '' ) {
			if ( self::$settings['preload'] && ! get_option( orchard_page_cache_job_name( 'warm', $url ) ) ) {
				orchard_page_cache_queue( 'warm', $url );
				orchard_page_cache_schedule( 'orchard_page_cache_warm', 1 );
			}
			self::private_response();
			return;
		}
		add_filter( 'get_pages_query_args', array( __CLASS__, 'observe_page_list' ), PHP_INT_MAX );
		ob_start( array( __CLASS__, 'finish' ), Orchard_Page_Store::LIMIT + 1 );
	}

	private static function private_response() {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private, no-store' );
			header( 'Cloudflare-CDN-Cache-Control: no-store' );
			header( 'X-Orchard-Cache: BYPASS' );
		}
	}

	private static function public_response( $state, $ttl ) {
		header( 'X-Orchard-Cache: ' . $state );
		orchard_page_cache_browser_headers( (int) self::$settings['browser_ttl'], $ttl );
		$edge_ttl = max( 1, (int) self::$settings['edge_ttl'] );
		$edge_ttl = $ttl ? min( $edge_ttl, $ttl ) : $edge_ttl;
		$edge = ( orchard_page_cache_request_value( 'QUERY_STRING' ) ) === '' && self::$settings['edge'] && orchard_page_cache_credentials() && ! orchard_page_cache_edge_pending()
			&& orchard_page_cache_context_current( self::$context );
		header( 'Cloudflare-CDN-Cache-Control: ' . ( $edge ? 'public, max-age=' . $edge_ttl : 'no-store' ) );
	}

	public static function finish( $html, $phase ) {
		if ( ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) || ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			self::$streamed = true;
			self::private_response();
			return $html;
		}
		try {
			$headers = self::headers();
			$fatal = error_get_last();
			if ( self::$streamed || ( $fatal && in_array( $fatal['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) ||
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A query prevents storage; no query values are processed.
				! empty( $_GET ) || ! self::candidate() || ! self::safe_headers( $headers ) || $headers !== self::$initial ||
				strlen( $html ) > Orchard_Page_Store::LIMIT || ! preg_match( '/<html[\s>]/i', $html ) ||
				! orchard_page_cache_complete_html( $html ) || self::has_token( $html ) ) {
				self::private_response();
				return $html;
			}
			$body = self::$settings['media'] ? self::optimize( $html ) : $html;
			if ( ! self::$page_list_registered || ! orchard_page_cache_context_current( self::$context ) ) {
				self::private_response();
				return $body;
			}
			if ( Orchard_Page_Store::write( self::$key, $body, self::type( $headers ), self::$context ) ) {
				orchard_page_cache_recent( self::$context['url'] );
				orchard_page_cache_publish_early( $body, self::type( $headers ), self::$context, $headers );
				self::public_response( 'MISS', max( 0, min( DAY_IN_SECONDS, (int) self::$settings['ttl'] ) ) );
			} else {
				self::private_response();
			}
			return $body;
		} catch ( Throwable $error ) {
			self::private_response();
			return $html;
		}
	}

	private static function has_token( $html ) {
		// Themes commonly use filemtime() as the version of their CSS and JavaScript.
		// Ignore that public timestamp only when it matches the actual on-disk asset.
		$prefix = trailingslashit( get_template_directory_uri() );
		$pattern = '~' . preg_quote( $prefix, '~' ) . '([a-zA-Z0-9_/-]+(?:[.][a-zA-Z0-9_-]+)*[.](?:css|js))[?]ver=([0-9]{10})(?=["\x27])~';
		$dir = get_template_directory();
		$html = preg_replace_callback( $pattern, static function ( $asset ) use ( $dir ) {
			$mtime = @filemtime( $dir . '/' . $asset[1] );
			return false !== $mtime && (string) $mtime === $asset[2] ? substr( $asset[0], 0, -10 ) : $asset[0];
		}, $html );
		if ( null === $html ) {
			return true;
		}
		// wp_create_nonce() returns ten hexadecimal characters, including under custom field names.
		return preg_match( '/(?<![0-9a-f])[0-9a-f]{10}(?![0-9a-f])|(?:_wpnonce|wp-rest-nonce|csrf[_-]?token|\bnonce[\s\x22\x27]*[:=])/i', $html ) === 1;
	}

	private static function optimize( $html ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		$images = 0;
		$observe_video = false;
		$background_rules = array();
		while ( $tags->next_tag() ) {
			$name = $tags->get_tag();
			$background = $tags->get_attribute( 'data-orchard-background' );
			if ( self::$settings['backgrounds'] && is_string( $background ) &&
				preg_match( '~^/(?!/)[a-z0-9_./%-]+\.(?:avif|jpe?g|png|gif|webp)$~iD', $background ) &&
				$tags->get_attribute( 'data-orchard-keep' ) === null ) {
				$class = 'orchard-bg-' . substr( hash( 'sha256', $background ), 0, 16 );
				$tags->add_class( 'orchard-deferred-bg' );
				$tags->add_class( $class );
				$background_rules[ $class ] = '.' . $class . '{background-image:url("' . $background . '")}';
			}
			if ( $name === 'IMG' ) {
				++$images;
				$loading = $tags->get_attribute( 'loading' );
				$eligible_loading = $loading === null || ( self::$settings['image_mode'] === 'observer' && strtolower( (string) $loading ) === 'lazy' );
				if ( self::$settings['lazy_images'] && $images > ( self::$settings['fixed_skip'] ? (int) self::$settings['eager_images'] : 0 ) && $eligible_loading && $tags->get_attribute( 'data-orchard-keep' ) === null &&
					strtolower( (string) $tags->get_attribute( 'fetchpriority' ) ) !== 'high' &&
					! preg_match( '/hero|logo|banner|above-fold|skip-lazy/i', (string) $tags->get_attribute( 'class' ) ) ) {
					$tags->set_attribute( 'loading', 'lazy' );
					if ( self::$settings['image_mode'] === 'observer' ) {
						$tags->set_attribute( 'data-orchard-image', '' );
					}
				}
			} elseif ( $name === 'IFRAME' && self::$settings['lazy_iframes'] && $tags->get_attribute( 'loading' ) === null &&
				$tags->get_attribute( 'data-orchard-keep' ) === null ) {
				$tags->set_attribute( 'loading', 'lazy' );
			} elseif ( $name === 'VIDEO' && self::$settings['lazy_videos'] && $tags->get_attribute( 'autoplay' ) === null &&
				$tags->get_attribute( 'data-orchard-keep' ) === null && strtolower( (string) $tags->get_attribute( 'loading' ) ) !== 'eager' &&
				strtolower( (string) $tags->get_attribute( 'fetchpriority' ) ) !== 'high' ) {
				$preload = $tags->get_attribute( 'preload' );
				if ( $preload === null || strtolower( (string) $preload ) === 'metadata' ) {
					$tags->set_attribute( 'preload', 'none' );
					$tags->set_attribute( 'data-orchard-preload', 'metadata' );
					$observe_video = true;
				}
			}
		}
		$result = $tags->get_updated_html();
		if ( self::$settings['image_mode'] === 'observer' && strpos( $result, 'data-orchard-image' ) !== false ) {
			$result = orchard_page_cache_defer_images( $result );
		}
		if ( $background_rules && false !== ( $head = stripos( $result, '</head>' ) ) ) {
			$style = '<style>' . implode( '', $background_rules ) . '.orchard-observe-bg .orchard-deferred-bg:not([data-orchard-ready]){background-image:none!important}</style>';
			$script = '<script src="' . esc_url( plugins_url( 'backgrounds.js', __FILE__ ) ) . '"></script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Media is discovered in completed HTML after footer scripts have printed; keep the local URL escaped.
			$result = substr_replace( $result, $style . $script, $head, 0 );
		}
		if ( $observe_video || strpos( $result, 'data-orchard-image' ) !== false ) {
			$script = '<script defer src="' . esc_url( plugins_url( 'video.js', __FILE__ ) ) . '"></script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Media is discovered in completed HTML after footer scripts have printed; keep the local URL escaped.
			// The closing body tag is optional. Anchor at the document end so script
			// text containing a literal closing tag cannot become the insertion point.
			if ( ! preg_match( '~(?:</body>\s*(?:<!--[^<>]*-->\s*)*)?</html>\s*(?:<!--[^<>]*-->\s*)*$~iD', $result, $end, PREG_OFFSET_CAPTURE ) ) {
				return $html;
			}
			$result = substr_replace( $result, $script, $end[0][1], 0 );
		}
		return $result;
	}
}
