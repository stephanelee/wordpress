<?php
defined( 'ABSPATH' ) || exit;

const ORCHARD_EARLY_LANGUAGES = 4;

function orchard_page_cache_managed_file( $path, $contents, $enabled, $option ) {
	$before = get_option( $option, '' );
	if ( ! $enabled && ! $before ) {
		return 'Disabled.';
	}
	clearstatcache( true, $path );
	$parent = dirname( $path );
	if ( is_link( $parent ) || ( is_dir( $parent ) && ( ! is_readable( $parent ) || ( DIRECTORY_SEPARATOR === '/' && ! is_executable( $parent ) ) ) ) ) {
		return 'The target directory is unavailable.';
	}
	if ( is_link( $path ) || ( file_exists( $path ) && ! is_file( $path ) ) ) {
		return 'An existing filesystem entry prevents setup.';
	}
	if ( file_exists( $path ) ) {
		$hash = @hash_file( 'sha256', $path );
		if ( false === $hash ) {
			return 'The file could not be verified.';
		}
		if ( $hash !== $before ) {
			if ( ! $enabled ) {
				// A replacement with different contents belongs to the administrator.
				delete_option( $option );
			}
			return 'An existing file belongs to another configuration. It was preserved.';
		}
		if ( ! $enabled ) {
			if ( ! wp_is_file_mod_allowed( 'orchard_page_cache_integrations' ) ) {
				return 'File changes are disabled for Orchard Page Cache integrations.';
			}
			if ( ! @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Require successful removal of the exact ownership-checked file on all supported WordPress versions.
				return 'The owned file could not be removed.';
			}
			delete_option( $option );
			return 'Disabled.';
		}
		// Republish a private-mode owned rule through a fresh inode. An in-place chmod
		// could change permissions on another file hard-linked to the old rule.
		$mode_ok = basename( $path ) !== '.htaccess' || ( @fileperms( $path ) & 07777 ) === 0644;
		if ( $mode_ok && $hash === hash( 'sha256', $contents ) ) {
			return 'Installed.';
		}
	} elseif ( ! $enabled ) {
		delete_option( $option );
		return 'Disabled.';
	}
	if ( ! wp_is_file_mod_allowed( 'orchard_page_cache_integrations' ) ) {
		return 'File changes are disabled for Orchard Page Cache integrations.';
	}
	$dir = realpath( $parent );
	$tmp = $dir ? @tempnam( $dir, '.orchard-' ) : false;
	if ( ! $tmp ) {
		return 'The target directory is unavailable.';
	}
	$ok = dirname( $tmp ) === $dir && @file_put_contents( $tmp, $contents ) === strlen( $contents ) && @chmod( $tmp, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set permissions on the private temporary inode before publication.
	if ( $ok ) {
		$ok = isset( $hash ) ? ( @hash_file( 'sha256', $path ) === $hash && @rename( $tmp, $path ) ) // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomically replace an ownership-checked file in the same directory.
			: ( function_exists( 'link' ) && @link( $tmp, $path ) );
	}
	if ( is_file( $tmp ) ) {
		wp_delete_file( $tmp );
	}
	if ( $ok ) {
		update_option( $option, hash( 'sha256', $contents ), false );
	}
	return $ok ? 'Installed.' : 'The owned file could not be published.';
}

function orchard_page_cache_sync_early( $enabled = null ) {
	$config = orchard_page_cache_settings();
	$enabled = $enabled === null ? (bool) $config['early'] : (bool) $enabled;
	$file = WP_CONTENT_DIR . '/advanced-cache.php';
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Quote the installation path as a PHP string literal in the owned drop-in.
	$runtime = var_export( __DIR__ . '/early.php', true );
	$code = "<?php\n// Orchard Page Cache owned drop-in, format 1.\ndefined( 'ABSPATH' ) || exit;\n";
	$code .= "add_action( 'muplugins_loaded', static function () { if ( is_file( $runtime ) ) { require $runtime; } }, PHP_INT_MAX );\n";
	$status = orchard_page_cache_managed_file( $file, $code, $enabled, 'orchard_pc_dropin_hash' );
	if ( $enabled && $status === 'Installed.' && ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) ) {
		$status = 'Installed. Set WP_CACHE to true in wp-config.php to enable early reads.';
	}
	update_option( 'orchard_pc_early_status', $status, false );
	return $status;
}

function orchard_page_cache_publish_early( $body, $type, $ctx, $headers ) {
	$config = orchard_page_cache_settings();
	if ( ! $config['early'] || has_filter( 'orchard_page_cache_bypass' ) || ! empty( $_COOKIE ) ||
		! orchard_page_cache_early_path_matches( wp_parse_url( $ctx['url'], PHP_URL_PATH ), $config['early_paths'] ) ) {
		return;
	}
	$replay = array();
	foreach ( $headers as $name => $values ) {
		if ( in_array( $name, array( 'cache-control', 'cloudflare-cdn-cache-control', 'content-type', 'x-orchard-cache', 'x-powered-by' ), true ) ) {
			continue;
		}
		if ( ! in_array( $name, array( 'link', 'x-frame-options', 'x-content-type-options', 'x-robots-tag', 'content-security-policy',
			'content-security-policy-report-only', 'referrer-policy', 'strict-transport-security', 'permissions-policy', 'vary', 'content-language' ), true ) ) {
			return;
		}
		$replay[ $name ] = $values;
	}
	$ctx['headers'] = $replay;
	$ctx['post_id'] = is_singular() ? get_queried_object_id() : 0;
	$ctx['release'] = ORCHARD_CACHE_RELEASE;
	if ( ! orchard_page_cache_claim_early_language( $ctx ) ) {
		return;
	}
	$dir = orchard_page_cache_prepare_directory();
	if ( $dir ) {
		update_option( 'orchard_pc_early_dir', $dir, true );
		Orchard_Page_Store::write( orchard_page_cache_early_key( $ctx ), $body, $type, $ctx );
	}
}

function orchard_page_cache_static_directories() {
	$upload = wp_get_upload_dir();
	return array_unique( array( WP_CONTENT_DIR . '/themes', WP_CONTENT_DIR . '/plugins', $upload['basedir'] ) );
}

// Keep previously managed directories discoverable if the upload path changes.
function orchard_page_cache_previous_static_directories() {
	return array_keys( (array) get_option( 'orchard_pc_static_status', array() ) );
}

function orchard_page_cache_remove_integrations() {
	$paths = array( WP_CONTENT_DIR . '/advanced-cache.php' => 'orchard_pc_dropin_hash' );
	foreach ( array_unique( array_merge( orchard_page_cache_static_directories(), orchard_page_cache_previous_static_directories() ) ) as $dir ) {
		$paths[ $dir . '/.htaccess' ] = 'orchard_pc_static_' . hash( 'sha256', $dir );
	}
	$failed = array();
	foreach ( $paths as $path => $option ) {
		orchard_page_cache_managed_file( $path, '', false, $option );
		if ( get_option( $option ) ) {
			$failed[ $path ] = $option;
		}
	}
	return $failed;
}

function orchard_page_cache_cleanup_warning( $failed ) {
	return sprintf(
		/* translators: %s: paths to integration files that still need cleanup. */
		__( 'Orchard Page Cache could not remove some of its files. Restore file permissions or remove them using your deployment process: %s', 'orchard-page-cache' ),
		implode( ', ', array_keys( $failed ) )
	);
}

function orchard_page_cache_keep_cleanup_record( $failed ) {
	$directories = array();
	foreach ( array_keys( $failed ) as $path ) {
		if ( '.htaccess' === basename( $path ) ) {
			$directories[ dirname( $path ) ] = 'The owned file could not be removed.';
		}
	}
	update_option( 'orchard_pc_static_status', $directories, false );
	return array_merge( array_values( $failed ), array( 'orchard_pc_static_status' ) );
}

function orchard_page_cache_settle_failed_cleanup( $plugin, $failed, $from_cli ) {
	if ( ! $failed ) {
		return array();
	}
	$warning = orchard_page_cache_cleanup_warning( $failed );
	if ( ! $from_cli ) {
		orchard_page_cache_refuse_deletion( $plugin, $warning );
	}
	WP_CLI::warning( $warning );
	return orchard_page_cache_keep_cleanup_record( $failed );
}

function orchard_page_cache_refuse_deletion( $plugin, $message ) {
	if ( wp_doing_ajax() ) {
		wp_send_json_error( array( 'delete' => 'plugin', 'slug' => dirname( $plugin ), 'plugin' => $plugin,
			'errorCode' => 'orchard_page_cache_cleanup', 'errorMessage' => $message ) );
	}
	wp_die( esc_html( $message ), esc_html__( 'Plugin deletion stopped', 'orchard-page-cache' ), array( 'back_link' => true, 'response' => 500 ) );
}

function orchard_page_cache_static_rules( $enabled = null ) {
	$config = orchard_page_cache_settings();
	$enabled = $enabled === null ? (bool) $config['static_headers'] : (bool) $enabled;
	$dirs = orchard_page_cache_static_directories();
	$css = max( 0, min( YEAR_IN_SECONDS, (int) $config['static_ttl'] ) );
	$media = max( 0, min( YEAR_IN_SECONDS, (int) $config['media_ttl'] ) );
	$rules = "# Orchard Page Cache public static assets\n<IfModule mod_headers.c>\n";
	foreach ( array( 'css|js|mjs' => $css, 'avif|gif|jpe?g|png|svg|webp|ico|mp4|webm|ogg|mp3|woff2?' => $media ) as $extensions => $ttl ) {
		$rules .= '<FilesMatch "(?i)\\.(?:' . $extensions . ')$">' . "\n" .
			'<If "-f %{REQUEST_FILENAME}">' . "\nHeader setifempty Cache-Control \"public, max-age=" . $ttl . "\"\n</If>\n</FilesMatch>\n";
	}
	$rules .= "</IfModule>\n";
	$statuses = array();
	foreach ( array_unique( array_merge( $dirs, orchard_page_cache_previous_static_directories() ) ) as $dir ) {
		$key = 'orchard_pc_static_' . hash( 'sha256', $dir );
		if ( ( ! in_array( $dir, $dirs, true ) || ! is_dir( $dir ) || is_link( $dir ) ) && ! get_option( $key ) ) {
			continue;
		}
		$statuses[ $dir ] = orchard_page_cache_managed_file( $dir . '/.htaccess', $rules, $enabled && in_array( $dir, $dirs, true ), $key );
	}
	update_option( 'orchard_pc_static_status', $statuses, false );
	return $statuses;
}

function orchard_page_cache_cf( $method, $path, $data = null ) {
	if ( ! orchard_page_cache_credentials() ) {
		return new WP_Error( 'credentials', 'Cloudflare credentials are missing.' );
	}
	$args = array( 'method' => $method, 'timeout' => 7, 'redirection' => 0, 'user-agent' => ORCHARD_HTTP_AGENT,
		'headers' => array( 'Authorization' => 'Bearer ' . ORCHARD_CF_API_TOKEN, 'Content-Type' => 'application/json' ) );
	if ( $data !== null ) {
		$args['body'] = wp_json_encode( $data );
	}
	$response = wp_remote_request( 'https://api.cloudflare.com/client/v4/zones/' . ORCHARD_CF_ZONE_ID . $path, $args );
	$code = (int) wp_remote_retrieve_response_code( $response );
	$reply = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( $code < 200 || $code >= 300 || ( $reply['success'] ?? false ) !== true ) {
		return new WP_Error( 'cf_' . $code, 'Cloudflare request failed (HTTP ' . $code . ').' );
	}
	return $reply['result'] ?? array();
}

function orchard_page_cache_edge_cookie_at( $name, $position, $count ) {
	$pattern = str_repeat( '*; ', $position - 1 ) . $name . '=*' . str_repeat( '; *', $count - $position );
	return 'http.cookie strict wildcard ' . wp_json_encode( $pattern );
}

function orchard_page_cache_edge_cookie_count( $count, $names ) {
	$positions = array( 'not http.cookie wildcard ' . wp_json_encode( '*' . str_repeat( ';*', $count ) ) );
	foreach ( range( 1, $count ) as $position ) {
		$named = array();
		foreach ( $names as $name ) {
			$named[] = orchard_page_cache_edge_cookie_at( $name, $position, $count );
		}
		$positions[] = '(' . implode( ' or ', $named ) . ')';
	}
	return '(' . implode( ' and ', $positions ) . ')';
}

function orchard_page_cache_edge_cookie_repeated( $name ) {
	return 'http.cookie strict wildcard ' . wp_json_encode( $name . '=*; ' . $name . '=*' ) .
		' or http.cookie strict wildcard ' . wp_json_encode( '*; ' . $name . '=*; ' . $name . '=*' );
}

function orchard_page_cache_edge_cookie_condition( $names, $most ) {
	$counts = array( 'len(http.cookie) eq 0' );
	foreach ( range( 1, $most ) as $count ) {
		$counts[] = orchard_page_cache_edge_cookie_count( $count, $names );
	}
	$condition = '(' . implode( ' or ', $counts ) . ')';
	if ( $most > 1 ) {
		$condition = '(' . $condition . ' and not (' . implode( ' or ', array_map( 'orchard_page_cache_edge_cookie_repeated', $names ) ) . '))';
	}
	return $condition;
}

function orchard_page_cache_rules_fit( $specs ) {
	foreach ( $specs as $spec ) {
		if ( strlen( $spec['expression'] ) > 4096 ) {
			return false;
		}
	}
	return true;
}

function orchard_page_cache_fitting_rule_specs( $config ) {
	$most_edge_cookies = orchard_page_cache_edge_cookie_names( $config ) ? 4 : 0;
	for ( $edge_cookies = $most_edge_cookies; $edge_cookies > 0; --$edge_cookies ) {
		$specs = orchard_page_cache_rule_specs( $config, $edge_cookies );
		if ( orchard_page_cache_rules_fit( $specs ) ) {
			return array( $specs, $edge_cookies );
		}
	}
	return array( orchard_page_cache_rule_specs( $config ), 0 );
}

function orchard_page_cache_rule_specs( $config, $edge_cookies = 0 ) {
	$cookie_names = $edge_cookies ? orchard_page_cache_edge_cookie_names( $config ) : array();
	$site = wp_parse_url( home_url( '/' ) );
	$root = trailingslashit( $site['path'] ?? '/' );
	$query = 'not (raw.http.request.uri contains "?")';
	$names = empty( $config['campaigns'] ) ? array() : array_map( 'wp_json_encode', orchard_page_cache_campaign_names( $config['excluded_campaign_tags'] ?? '' ) );
	if ( $names ) {
		$raw = 'raw.http.request.uri.query';
		$campaign_query = '(' . $raw . ' ne "" and not (' . $raw . ' contains ";") and not (' . $raw . ' contains "&&")' .
			' and not starts_with(' . $raw . ',"&") and not ends_with(' . $raw . ',"&")' .
			' and len(raw.http.request.uri.args.names) gt 0 and all(raw.http.request.uri.args.names[*] in {' . implode( ' ', $names ) . '}))';
		$query = '(' . $query . ' or ' . $campaign_query . ')';
	}
	$conditions = array(
		'http.host eq ' . wp_json_encode( strtolower( $site['host'] ) ), 'ssl',
		'http.request.uri.path eq raw.http.request.uri.path',
		'not (http.request.uri.path contains ".")', 'not (http.request.uri.path contains "%")', 'not (http.request.uri.path contains "//")',
	);
	if ( ! empty( $config['all_public_routes'] ) ) {
		if ( '/' !== $root ) {
			$conditions[] = 'starts_with(http.request.uri.path,' . wp_json_encode( $root, JSON_UNESCAPED_SLASHES ) . ')';
		}
	} else {
		$paths = array();
		foreach ( orchard_page_cache_lines( $config['edge_paths'] ) as $path ) {
			if ( strpos( $path, $root ) === 0 && orchard_page_cache_public_path( $path, $config['exclusions'] ) ) {
				$paths[] = wp_json_encode( $path, JSON_UNESCAPED_SLASHES );
			}
		}
		if ( ! $paths ) {
			return array();
		}
		$conditions[] = 'http.request.uri.path in {' . implode( ' ', $paths ) . '}';
	}
	// Contact pages are an additional edge exclusion, even when eligible for origin caching.
	$protected = array_merge( ORCHARD_PAGE_CACHE_PROTECTED_SEGMENTS, array( 'contact' ) );
	$excluded = orchard_page_cache_lines( $config['exclusions'] );
	foreach ( $protected as $path ) {
		$excluded[] = $root . $path;
	}
	$private = array();
	foreach ( array_unique( array_map( 'strtolower', $excluded ) ) as $prefix ) {
		$private[] = 'starts_with(lower(http.request.uri.path),' . wp_json_encode( $prefix, JSON_UNESCAPED_SLASHES ) . ')';
	}
	$conditions[] = 'not (' . implode( ' or ', $private ) . ')';
	$private_headers = ( $cookie_names ? '' : '"cookie" ' ) . '"authorization" "proxy-authorization" "x-forwarded-authorization" "x-forwarded-host" "x-forwarded-user" ' .
		'"x-remote-user" "cf-access-jwt-assertion" "cf-access-authenticated-user-email" "x-api-key" "x-auth-token" "x-wp-nonce" ' .
		'"range" "if-range" "if-match" "if-none-match" "if-modified-since" "if-unmodified-since" "x-requested-with" "origin" ' .
		'"cache-control" "pragma" "x-http-method-override" "x-original-url" "x-rewrite-url" "transfer-encoding" "content-length"';
	$navigation = '(http.request.method eq "GET" and not http.request.headers.truncated and len(http.request.headers["accept"]) eq 1 ' .
		'and (http.request.headers["accept"][0] eq "*/*" or http.request.headers["accept"][0] eq "text/html" or starts_with(http.request.headers["accept"][0],"text/html,")) ' .
		'and not (lower(http.request.headers["accept"][0]) contains "json") ' .
		'and not any(lower(http.request.headers.names[*])[*] in {' . $private_headers . '})' .
		( $cookie_names ? ' and ' . orchard_page_cache_edge_cookie_condition( $cookie_names, $edge_cookies ) : '' ) . ')';
	$scope = implode( ' and ', $conditions );
	$public = $scope . ' and http.request.uri.query eq "" and ' . $query . ' and (http.request.method eq "PURGE" or ' . $navigation . ')';
	$specs = array( 'public' => array( 'expression' => '(' . $public . ')',
		'action_parameters' => array( 'cache' => true, 'edge_ttl' => array( 'mode' => 'bypass_by_default' ),
			'browser_ttl' => array( 'mode' => 'respect_origin' ) ) ) );
	if ( $names ) {
		$args = implode( ', ', $names );
		$specs['campaign'] = array(
			'expression' => '(' . $scope . ' and ' . $navigation . ' and http.request.uri.query eq raw.http.request.uri.query and ' . $campaign_query . ')',
			'action_parameters' => array( 'uri' => array( 'query' => array(
				'expression' => 'remove_query_args(http.request.uri.query, ' . $args . ')',
			) ) ),
		);
	}
	return $specs;
}

function orchard_page_cache_sync_rules( $enable = null ) {
	$config = orchard_page_cache_settings();
	$enable = $enable === null ? ( $config['edge'] && $config['manage_rules'] ) : (bool) $enable;
	$ref = get_option( 'orchard_pc_rule_ref' );
	if ( ! $ref && ! $enable ) {
		return 'Disabled.';
	}
	if ( ! $ref ) {
		add_option( 'orchard_pc_rule_ref', 'orchard_' . str_replace( '-', '', wp_generate_uuid4() ), '', false );
		$ref = get_option( 'orchard_pc_rule_ref' );
	}
	list( $specs, $edge_cookies ) = $enable ? orchard_page_cache_fitting_rule_specs( $config ) : array( array(), 0 );
	if ( ! orchard_page_cache_rules_fit( $specs ) ) {
		return orchard_page_cache_rule_status( 'The configured paths exceed the Cloudflare expression size limit.' );
	}
	$cache = orchard_page_cache_sync_phase( $ref, $specs, false );
	if ( is_wp_error( $cache ) && $edge_cookies ) {
		$specs = orchard_page_cache_rule_specs( $config, 0 );
		$cache = orchard_page_cache_sync_phase( $ref, $specs, false );
		$edge_cookies = 0;
	}
	$cookies_skip_edge = $specs && ! $edge_cookies && orchard_page_cache_edge_cookie_names( $config );
	// A failed cache rule must not enable a new rewrite. Still clean up a retired rewrite.
	$rewrite = true;
	if ( ( isset( $specs['campaign'] ) && ! is_wp_error( $cache ) ) ||
		( ! isset( $specs['campaign'] ) && get_option( 'orchard_pc_remote_campaign' ) ) ) {
		$rewrite = orchard_page_cache_sync_phase( $ref, $specs, true );
	}
	if ( is_wp_error( $cache ) || is_wp_error( $rewrite ) ) {
		$errors = array();
		if ( is_wp_error( $cache ) ) {
			$errors[] = 'Cache Rule: ' . $cache->get_error_message();
		}
		if ( is_wp_error( $rewrite ) ) {
			$errors[] = 'Campaign URL Rewrite Rule: ' . $rewrite->get_error_message();
		}
		return orchard_page_cache_rule_status( implode( ' ', $errors ) );
	}
	if ( $cookies_skip_edge ) {
		return orchard_page_cache_rule_status( 'Synchronized. Cloudflare could not use the cookie allowlist in its rule, so requests with cookies skip the edge. Allow fewer cookie names.' );
	}
	return orchard_page_cache_rule_status( $specs ? 'Synchronized.' : ( $enable ? 'No eligible paths configured.' : 'Disabled.' ) );
}

function orchard_page_cache_sync_phase( $ref, $specs, $rewrite ) {
	$phase = $rewrite ? 'http_request_transform' : 'http_request_cache_settings';
	$role = $rewrite ? 'campaign' : 'public';
	$flag = $rewrite ? 'orchard_pc_remote_campaign' : 'orchard_pc_remote_rules';
	$wanted = isset( $specs[ $role ] );
	$ruleset = orchard_page_cache_cf( 'GET', '/rulesets/phases/' . $phase . '/entrypoint' );
	if ( is_wp_error( $ruleset ) && $ruleset->get_error_code() === 'cf_404' ) {
		if ( ! $wanted ) {
			update_option( $flag, 0, false );
			return true;
		}
		$ruleset = orchard_page_cache_cf( 'POST', '/rulesets', array( 'kind' => 'zone', 'phase' => $phase,
			'name' => $rewrite ? 'Zone URL Rewrite Rules' : 'Zone Cache Rules', 'rules' => array() ) );
	}
	if ( is_wp_error( $ruleset ) || empty( $ruleset['id'] ) ) {
		return is_wp_error( $ruleset ) ? $ruleset : new WP_Error( 'ruleset', 'Missing ruleset ID.' );
	}
	$base = '/rulesets/' . rawurlencode( $ruleset['id'] ) . '/rules';
	if ( ! $rewrite && $wanted ) {
		foreach ( $ruleset['rules'] ?? array() as $existing ) {
			if ( ! empty( $existing['enabled'] ) && ! empty( $existing['action_parameters']['cache'] ) &&
				( $existing['ref'] ?? '' ) !== $ref . '_public' ) {
				return new WP_Error( 'conflict', 'Another active cache eligibility rule requires review. Use manual rule management for a shared ruleset.' );
			}
		}
	}
	// The earlier two-rule format used the same public ref. Update it before retiring its bypass.
	foreach ( $rewrite ? array( 'campaign' ) : array( 'public', 'bypass' ) as $role ) {
		$own = null;
		foreach ( $ruleset['rules'] ?? array() as $rule ) {
			if ( ( $rule['ref'] ?? '' ) === $ref . '_' . $role ) {
				$own = $rule;
				break;
			}
		}
		if ( isset( $specs[ $role ] ) ) {
			$rule = $specs[ $role ] + array( 'action' => $rewrite ? 'rewrite' : 'set_cache_settings', 'ref' => $ref . '_' . $role,
				'description' => 'Orchard Page Cache | ' . ( $rewrite ? 'campaign URLs' : 'public HTML' ) . ' | ' . wp_parse_url( home_url(), PHP_URL_HOST ), 'enabled' => true );
			if ( ! $own && ! $rewrite ) {
				$rule['position'] = array( 'before' => '' );
			}
			if ( $own && array_intersect_key( $own, $specs[ $role ] ) == $specs[ $role ] && ! empty( $own['enabled'] ) &&
				$own['action'] === $rule['action'] && $own['description'] === $rule['description'] ) {
				continue;
			}
			update_option( $flag, 1, false );
			$result = orchard_page_cache_cf( $own ? 'PATCH' : 'POST', $base . ( $own ? '/' . rawurlencode( $own['id'] ) : '' ), $rule );
		} elseif ( $own ) {
			$result = orchard_page_cache_cf( 'DELETE', $base . '/' . rawurlencode( $own['id'] ) );
		} else {
			continue;
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
	}
	update_option( $flag, $wanted ? 1 : 0, false );
	return true;
}

function orchard_page_cache_rule_status( $message ) {
	update_option( 'orchard_pc_rules_status', $message, false );
	return $message;
}

function orchard_page_cache_claim_early_language( $ctx ) {
	$revision = hash( 'sha256', $ctx['rev'] );
	$language = hash( 'sha256', orchard_page_cache_early_language() );
	$prefix   = 'orchard_pc_v2_' . $ctx['epoch'] . '_lang_' . hash( 'sha256', $ctx['url'] ) . '_';
	for ( $slot = 0; $slot < ORCHARD_EARLY_LANGUAGES; ++$slot ) {
		if ( orchard_page_cache_claim_language_slot( $prefix . $slot, $revision, $language ) ) {
			return true;
		}
	}
	return false;
}

function orchard_page_cache_claim_language_slot( $name, $revision, $language ) {
	global $wpdb;
	$claim = $revision . ':' . $language;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim one of a fixed number of plugin-owned language slots.
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}orchard_pc_index (option_name, option_value) VALUES (%s, %s)", $name, $claim ) );
	$held = orchard_page_cache_index_get( $name );
	if ( $held === $claim ) {
		return true;
	}
	if ( ! is_string( $held ) || 0 === strpos( $held, $revision . ':' ) ) {
		return false;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Take over a slot left by an earlier revision of the same URL.
	$wpdb->update( $wpdb->prefix . 'orchard_pc_index', array( 'option_value' => $claim ), array( 'option_name' => $name, 'option_value' => $held ) );
	return orchard_page_cache_index_get( $name ) === $claim;
}

function orchard_page_cache_delete_options( array $prefixes, array $kept ) {
	global $wpdb;
	$like  = implode( ' OR ', array_fill( 0, count( $prefixes ), 'option_name LIKE %s' ) );
	$args  = array_map( static function ( $prefix ) use ( $wpdb ) {
		return $wpdb->esc_like( $prefix ) . '%';
	}, $prefixes );
	$after = '';
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Enumerate owned keys in bounded batches during uninstall.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE ($like) AND option_name > %s ORDER BY option_name LIMIT 250", array_merge( $args, array( $after ) ) ) );
		foreach ( array_diff( $names, $kept ) as $name ) {
			if ( ! delete_option( $name ) ) {
				return false;
			}
		}
		$after = $names ? end( $names ) : $after;
	} while ( count( $names ) === 250 );
	return true;
}
