<?php
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/cloudflare-status.php';
require_once __DIR__ . '/guide.php';

// Statuses are stored in English for ownership checks and translated on display.
function orchard_page_cache_status_text( $status ) {
	switch ( $status ) {
		case 'Installed.':
			return __( 'Installed.', 'orchard-page-cache' );
		case 'Disabled.':
			return __( 'Disabled.', 'orchard-page-cache' );
		case 'Synchronized.':
			return __( 'Synchronized.', 'orchard-page-cache' );
		case 'Unmanaged.':
			return __( 'Unmanaged.', 'orchard-page-cache' );
		case 'No eligible paths configured.':
			return __( 'No eligible paths configured.', 'orchard-page-cache' );
		case 'Skipped an ineligible URL.':
			return __( 'Skipped an ineligible URL.', 'orchard-page-cache' );
		case 'Request failed':
			return __( 'Request failed', 'orchard-page-cache' );
		case 'No Cloudflare edge header':
			return __( 'No Cloudflare edge header', 'orchard-page-cache' );
		case 'No cache status':
			return __( 'No cache status', 'orchard-page-cache' );
		case 'Cloudflare credentials are missing or invalid.':
			return __( 'Cloudflare credentials are missing or invalid.', 'orchard-page-cache' );
		case 'Purge paused until Cloudflare credentials are restored.':
			return __( 'Purge paused until Cloudflare credentials are restored.', 'orchard-page-cache' );
		case 'Cloudflare could not be reached.':
			return __( 'Cloudflare could not be reached.', 'orchard-page-cache' );
		case 'Cloudflare credentials are missing.':
			return __( 'Cloudflare credentials are missing.', 'orchard-page-cache' );
		case 'Missing ruleset ID.':
			return __( 'Missing ruleset ID.', 'orchard-page-cache' );
		case 'Another active cache eligibility rule requires review. Use manual rule management for a shared ruleset.':
			return __( 'Another active cache eligibility rule requires review. Use manual rule management for a shared ruleset.', 'orchard-page-cache' );
		case 'The configured paths exceed the Cloudflare expression size limit.':
			return __( 'The configured paths exceed the Cloudflare expression size limit.', 'orchard-page-cache' );
		case 'An existing filesystem entry prevents setup.':
			return __( 'An existing filesystem entry prevents setup.', 'orchard-page-cache' );
		case 'An existing file belongs to another configuration. It was preserved.':
			return __( 'An existing file belongs to another configuration. It was preserved.', 'orchard-page-cache' );
		case 'The owned file could not be removed.':
			return __( 'The owned file could not be removed.', 'orchard-page-cache' );
		case 'File changes are disabled for Orchard Page Cache integrations.':
			return __( 'File changes are disabled for Orchard Page Cache integrations.', 'orchard-page-cache' );
		case 'The file could not be verified.':
			return __( 'The file could not be verified.', 'orchard-page-cache' );
		case 'The target directory is unavailable.':
			return __( 'The target directory is unavailable.', 'orchard-page-cache' );
		case 'The owned file could not be published.':
			return __( 'The owned file could not be published.', 'orchard-page-cache' );
		case 'Installed. Set WP_CACHE to true in wp-config.php to enable early reads.':
			return __( 'Installed. Set WP_CACHE to true in wp-config.php to enable early reads.', 'orchard-page-cache' );
	}
	if ( preg_match( '~^Warmed (.+)$~D', $status, $match ) ) {
		/* translators: public URL. */
		return sprintf( __( 'Warmed %s', 'orchard-page-cache' ), $match[1] );
	}
	if ( preg_match( '~^Retry pending for (.+)$~D', $status, $match ) ) {
		/* translators: public URL. */
		return sprintf( __( 'Retry pending for %s', 'orchard-page-cache' ), $match[1] );
	}
	if ( preg_match( '~^Fetched; cache fill unconfirmed for (.+)$~D', $status, $match ) ) {
		/* translators: public URL. */
		return sprintf( __( 'Fetched; cache fill unconfirmed for %s', 'orchard-page-cache' ), $match[1] );
	}
	if ( preg_match( '~^Fetch failed \((\d+)\) (.+)$~D', $status, $match ) ) {
		/* translators: 1: HTTP status, 2: public URL. */
		return sprintf( __( 'Fetch failed (%1$d) %2$s', 'orchard-page-cache' ), $match[1], $match[2] );
	}
	if ( preg_match( '~^Cloudflare did not confirm the purge \(HTTP (\d+)\)\.$~D', $status, $match ) ) {
		/* translators: HTTP status. */
		return sprintf( __( 'Cloudflare did not confirm the purge (HTTP %d).', 'orchard-page-cache' ), $match[1] );
	}
	if ( preg_match( '~^Cloudflare request failed \(HTTP (\d+)\)\.$~D', $status, $match ) ) {
		/* translators: HTTP status. */
		return sprintf( __( 'Cloudflare request failed (HTTP %d).', 'orchard-page-cache' ), $match[1] );
	}
	if ( preg_match( '~^Cache Rule: (.+?) Campaign URL Rewrite Rule: (.+)$~D', $status, $match ) ) {
		/* translators: 1: cache rule error, 2: rewrite rule error. */
		return sprintf( __( 'Cache Rule: %1$s Campaign URL Rewrite Rule: %2$s', 'orchard-page-cache' ), orchard_page_cache_status_text( $match[1] ), orchard_page_cache_status_text( $match[2] ) );
	}
	if ( preg_match( '~^Cache Rule: (.+)$~D', $status, $match ) ) {
		/* translators: cache rule error. */
		return sprintf( __( 'Cache Rule: %s', 'orchard-page-cache' ), orchard_page_cache_status_text( $match[1] ) );
	}
	if ( preg_match( '~^Campaign URL Rewrite Rule: (.+)$~D', $status, $match ) ) {
		/* translators: rewrite rule error. */
		return sprintf( __( 'Campaign URL Rewrite Rule: %s', 'orchard-page-cache' ), orchard_page_cache_status_text( $match[1] ) );
	}
	return $status;
}

function orchard_page_cache_menu() {
	add_options_page( __( 'Orchard Page Cache', 'orchard-page-cache' ), __( 'Orchard Page Cache', 'orchard-page-cache' ), 'manage_options', 'orchard-page-cache', 'orchard_page_cache_screen' );
	orchard_page_cache_guide_menu();
}

function orchard_page_cache_flags() {
	return array(
		'campaigns' => __( 'Share the clean page cache for recognized campaign parameters', 'orchard-page-cache' ),
		'preload' => __( 'Warm affected URLs after public changes', 'orchard-page-cache' ), 'recent_warm' => __( 'Include recently visited public URLs when warming', 'orchard-page-cache' ),
		'media' => __( 'Optimize media on eligible pages', 'orchard-page-cache' ), 'lazy_images' => __( 'Lazy-load eligible images', 'orchard-page-cache' ),
		'fixed_skip' => __( 'Keep the first N eligible images eager', 'orchard-page-cache' ), 'lazy_videos' => __( 'Load video metadata near the viewport', 'orchard-page-cache' ),
		'lazy_iframes' => __( 'Lazy-load eligible iframes', 'orchard-page-cache' ), 'backgrounds' => __( 'Defer marked background images', 'orchard-page-cache' ),
		'edge' => __( 'Enable Cloudflare HTML headers and purge on changes', 'orchard-page-cache' ), 'manage_rules' => __( 'Manage Orchard Cloudflare cache and campaign rules', 'orchard-page-cache' ),
		'all_public_routes' => __( 'Apply the rule to eligible public pages across this site', 'orchard-page-cache' ),
		'early' => __( 'Install the Orchard early-delivery drop-in', 'orchard-page-cache' ), 'static_headers' => __( 'Show Apache browser-cache rules for public static assets', 'orchard-page-cache' ),
	);
}

function orchard_page_cache_numbers() {
	return array(
		'ttl' => array( __( 'Disk lifetime in seconds (0 keeps the page until purge)', 'orchard-page-cache' ), 0, 86400 ),
		'edge_ttl' => array( __( 'Cloudflare HTML lifetime in seconds', 'orchard-page-cache' ), 1, 31536000 ),
		'browser_ttl' => array( __( 'Public HTML browser lifetime in seconds (0 requests no-store)', 'orchard-page-cache' ), 0, 31536000 ),
		'warm_batch' => array( __( 'Maximum warm requests per run', 'orchard-page-cache' ), 1, 8 ), 'eager_images' => array( __( 'Image count for fixed-skip mode', 'orchard-page-cache' ), 0, 50 ),
		'static_ttl' => array( __( 'Public CSS and JavaScript browser lifetime in seconds', 'orchard-page-cache' ), 0, 31536000 ),
		'media_ttl' => array( __( 'Public images, video, audio and fonts browser lifetime in seconds', 'orchard-page-cache' ), 0, 31536000 ),
	);
}

function orchard_page_cache_text_fields() {
	return array(
		'excluded_campaign_tags' => __( 'Campaign tags to keep at the origin (one recognized name per line)', 'orchard-page-cache' ),
		'exclusions' => __( 'Excluded path prefixes', 'orchard-page-cache' ), 'early_paths' => __( 'Reviewed uniform public paths for early delivery (exact or a section such as /news/*)', 'orchard-page-cache' ),
		'edge_paths' => __( 'Public HTML paths when site-wide eligibility is off (exact)', 'orchard-page-cache' ), 'cookie_names' => __( 'Verified non-personalizing cookie names (exact)', 'orchard-page-cache' ),
		'cookie_exclusions' => __( 'Additional private cookie names or prefixes ending in *', 'orchard-page-cache' ), 'nonce_actions' => __( 'Public guest token actions (orchard_public_* names)', 'orchard-page-cache' ),
	);
}

function orchard_page_cache_admin_form( $action, $label ) {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
		<?php wp_nonce_field( $action ); submit_button( $label, 'secondary' ); ?>
	</form>
	<?php
}

function orchard_page_cache_screen() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Administrator access required.', 'orchard-page-cache' ), '', array( 'response' => 403 ) );
	}
	$config = orchard_page_cache_settings();
	?>
	<div class="wrap"><h1><?php esc_html_e( 'Orchard Page Cache', 'orchard-page-cache' ); ?></h1>
	<p><a href="<?php echo esc_url( orchard_page_cache_guide_url( 'settings.md' ) ); ?>"><?php esc_html_e( 'Orchard Page Cache settings guide', 'orchard-page-cache' ); ?></a>
		(<a href="<?php echo esc_url( orchard_page_cache_guide_file_url( 'settings' ) ); ?>"><?php esc_html_e( 'Markdown file', 'orchard-page-cache' ); ?></a>)</p>
	<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success notice after the admin redirect. ?>
	<?php if ( isset( $_GET['updated'] ) ) : ?><div class="notice notice-success"><p><?php esc_html_e( 'Cache operation completed. Integration and worker results appear below.', 'orchard-page-cache' ); ?></p></div><?php endif; ?>
	<h2><?php esc_html_e( 'Cloudflare CDN', 'orchard-page-cache' ); ?></h2>
	<?php orchard_page_cache_cdn_panel(); ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="orchard_page_cache_save">
		<?php wp_nonce_field( 'orchard_page_cache_save' ); ?>
		<table class="form-table" role="presentation"><tbody>
		<?php foreach ( orchard_page_cache_numbers() as $key => $spec ) : ?>
		<tr><th scope="row"><label for="orchard-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $spec[0] ); ?></label></th>
		<td><input required type="number" id="orchard-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" min="<?php echo esc_attr( $spec[1] ); ?>" max="<?php echo esc_attr( $spec[2] ); ?>" value="<?php echo esc_attr( $config[ $key ] ); ?>"></td></tr>
		<?php endforeach; ?>
		<tr><th scope="row"><label for="orchard-image-mode"><?php esc_html_e( 'Image loading method', 'orchard-page-cache' ); ?></label></th><td>
			<select name="image_mode" id="orchard-image-mode">
				<option value="native" <?php selected( $config['image_mode'], 'native' ); ?>><?php esc_html_e( 'Native browser loading', 'orchard-page-cache' ); ?></option>
				<option value="viewport" <?php selected( $config['image_mode'], 'viewport' ); ?>><?php esc_html_e( 'Automatic viewport detection', 'orchard-page-cache' ); ?></option>
				<option value="observer" <?php selected( $config['image_mode'], 'observer' ); ?>><?php esc_html_e( 'JavaScript source deferral with noscript fallback', 'orchard-page-cache' ); ?></option>
			</select>
		</td></tr>
		<?php foreach ( orchard_page_cache_flags() as $key => $label ) : ?>
		<tr><td colspan="2"><label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( $config[ $key ] ); ?>> <?php echo esc_html( $label ); ?></label></td></tr>
		<?php endforeach; ?>
		<?php foreach ( orchard_page_cache_text_fields() as $key => $label ) : ?>
		<tr><th scope="row"><label for="orchard-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th><td><textarea id="orchard-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" rows="3" cols="55"><?php echo esc_textarea( $config[ $key ] ); ?></textarea></td></tr>
		<?php endforeach; ?></tbody></table>
		<p><?php esc_html_e( 'Use one value per line. Full cache clears purge the entire Cloudflare zone when edge mode is active.', 'orchard-page-cache' ); ?>
			<a href="<?php echo esc_url( orchard_page_cache_guide_url( 'operations.md' ) ); ?>"><?php esc_html_e( 'Review the operations guide before enabling early delivery, token refresh, server rules or Cloudflare settings.', 'orchard-page-cache' ); ?></a></p>
		<?php submit_button( __( 'Save settings', 'orchard-page-cache' ) ); ?>
	</form>
	<?php if ( $config['static_headers'] ) : ?>
		<h2><?php esc_html_e( 'Apache rules for public static assets', 'orchard-page-cache' ); ?></h2>
		<p><?php esc_html_e( 'Apply these rules through your server configuration for directories containing only public assets. Review each directory before applying the rules.', 'orchard-page-cache' ); ?></p>
		<ul><?php foreach ( orchard_page_cache_static_directories() as $dir ) : ?><li><code><?php echo esc_html( $dir ); ?></code></li><?php endforeach; ?></ul>
		<pre><?php echo esc_html( orchard_page_cache_static_rules( $config ) ); ?></pre>
	<?php endif; ?>
	<h2><?php esc_html_e( 'Operations', 'orchard-page-cache' ); ?></h2>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_clear', __( 'Clear all cached pages', 'orchard-page-cache' ) ); ?>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_warm_now', __( 'Warm public pages now', 'orchard-page-cache' ) ); ?>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_sync', __( 'Reconcile configured integrations', 'orchard-page-cache' ) ); ?>
	<p><?php esc_html_e( 'The recommended cache profile sets page lifetimes, targeted warming and automatic viewport detection for images. It preserves exclusions, credentials and infrastructure opt-ins.', 'orchard-page-cache' ); ?></p>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_profile', __( 'Apply recommended cache profile', 'orchard-page-cache' ) ); ?>
	<h2><?php esc_html_e( 'Status', 'orchard-page-cache' ); ?></h2>
	<?php $count = orchard_page_cache_job_count( 'warm' ); ?>
	<p><?php echo esc_html( sprintf(
		/* translators: %d: number of queued requests. */
		_n( '%d queued warm request.', '%d queued warm requests.', $count, 'orchard-page-cache' ), $count ) . ' ' . orchard_page_cache_status_text( get_option( 'orchard_page_cache_warm_status', '' ) ) ); ?></p>
	<p><?php esc_html_e( 'Cloudflare rules —', 'orchard-page-cache' ); ?> <?php echo esc_html( orchard_page_cache_status_text( get_option( 'orchard_pc_rules_status', 'Unmanaged.' ) ) ); ?></p>
	<p><?php esc_html_e( 'Early delivery —', 'orchard-page-cache' ); ?> <?php echo esc_html( orchard_page_cache_status_text( get_option( 'orchard_pc_early_status', 'Disabled.' ) ) ); ?></p>
	<?php foreach ( (array) get_option( 'orchard_pc_static_status', array() ) as $dir => $status ) : ?><p><?php echo esc_html( $dir . ' — ' . orchard_page_cache_status_text( $status ) ); ?></p><?php endforeach; ?>
	</div><?php
}

function orchard_page_cache_storage_notice() {
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'settings_page_orchard-page-cache' ), true ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$dir = orchard_page_cache_prepare_directory();
	if ( $dir && wp_is_writable( $dir ) ) {
		return;
	}
	$parent = defined( 'ORCHARD_CACHE_DIR' ) ? ORCHARD_CACHE_DIR : WP_CONTENT_DIR . '/cache';
	echo '<div class="notice notice-warning"><p>' . esc_html( sprintf(
		/* translators: %s: configured parent of the page cache directory. */
		__( 'Orchard Page Cache cannot prepare writable disk storage under %s. Check directory permissions and the .htaccess guard. Creating the guard requires hard-link support. You can set ORCHARD_CACHE_DIR to a writable private parent on a filesystem that supports hard links.', 'orchard-page-cache' ),
		is_string( $parent ) ? $parent : 'ORCHARD_CACHE_DIR'
	) ) . '</p></div>';
}

function orchard_page_cache_require_admin_post() {
	if ( ! current_user_can( 'manage_options' ) || ( orchard_page_cache_request_value( 'REQUEST_METHOD' ) ) !== 'POST' ) {
		wp_die( esc_html__( 'Administrator POST required.', 'orchard-page-cache' ), '', array( 'response' => 403 ) );
	}
}

function orchard_page_cache_authorize( $action ) {
	orchard_page_cache_require_admin_post();
	check_admin_referer( $action );
}

function orchard_page_cache_admin_done() {
	wp_safe_redirect( admin_url( 'options-general.php?page=orchard-page-cache&updated=1' ) );
	exit;
}

function orchard_page_cache_save() {
	orchard_page_cache_require_admin_post();
	check_admin_referer( 'orchard_page_cache_save' );
	$config = orchard_page_cache_settings();
	foreach ( orchard_page_cache_numbers() as $key => $spec ) {
		$config[ $key ] = min( $spec[2], max( $spec[1], intval( wp_unslash( $_POST[ $key ] ?? $config[ $key ] ) ) ) );
	}
	foreach ( orchard_page_cache_flags() as $key => $label ) {
		$config[ $key ] = empty( $_POST[ $key ] ) ? 0 : 1;
	}
	foreach ( orchard_page_cache_text_fields() as $key => $label ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each submitted line must pass its field-specific allowlist below.
		$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
		$lines = orchard_page_cache_lines( $value );
		foreach ( $lines as $line ) {
			if ( in_array( $key, array( 'exclusions','early_paths','edge_paths' ), true ) ) {
				$valid = preg_match( '~^/[a-z0-9/_\~-]*$~iD', $line );
				if ( ! $valid && 'early_paths' === $key ) {
					$valid = preg_match( '~^/[a-z0-9_\~-]+(?:/[a-z0-9_\~-]+)*/\*$~iD', $line );
				}
			} elseif ( $key === 'excluded_campaign_tags' ) {
				$valid = in_array( $line, ORCHARD_CAMPAIGN_NAMES, true );
			} elseif ( $key === 'cookie_names' ) {
				$valid = orchard_page_cache_safe_cookie_name( $line );
			} elseif ( $key === 'cookie_exclusions' ) {
				$valid = preg_match( '/^[a-z0-9_-]+\*?$/iD', $line );
			} else {
				$valid = orchard_page_cache_guest_name( $line );
			}
			if ( ! $valid ) {
				wp_die( esc_html( sprintf(
					/* translators: %s: setting label. */
					__( 'Invalid value for %s', 'orchard-page-cache' ), $label ) ), '', array( 'response' => 400 ) );
			}
		}
		$config[ $key ] = implode( "\n", $lines );
	}
	$image_mode = isset( $_POST['image_mode'] ) && is_string( $_POST['image_mode'] ) ? sanitize_key( wp_unslash( $_POST['image_mode'] ) ) : '';
	if ( in_array( $image_mode, array( 'viewport', 'native', 'observer' ), true ) ) {
		$config['image_mode'] = $image_mode;
	}
	if ( $config['edge'] && ! orchard_page_cache_credentials() ) {
		wp_die( esc_html__( 'Set the Cloudflare zone and API token constants before enabling this integration.', 'orchard-page-cache' ), '', array( 'response' => 400 ) );
	}
	update_option( 'orchard_page_cache_settings', $config, true );
	orchard_page_cache_admin_done();
}

function orchard_page_cache_clear() {
	orchard_page_cache_authorize( 'orchard_page_cache_clear' );
	orchard_page_cache_invalidate();
	orchard_page_cache_admin_done();
}

function orchard_page_cache_warm_now() {
	orchard_page_cache_authorize( 'orchard_page_cache_warm_now' );
	orchard_page_cache_seed_warm();
	orchard_page_cache_warm( true );
	orchard_page_cache_admin_done();
}

function orchard_page_cache_sync() {
	orchard_page_cache_authorize( 'orchard_page_cache_sync' );
	orchard_page_cache_sync_early();
	orchard_page_cache_remove_static_rules();
	orchard_page_cache_sync_rules();
	orchard_page_cache_admin_done();
}

function orchard_page_cache_apply_profile() {
	$config = array_replace( orchard_page_cache_settings(), array(
		'ttl' => DAY_IN_SECONDS, 'browser_ttl' => 60, 'edge_ttl' => 31536000, 'static_ttl' => 2592000, 'media_ttl' => 31536000,
		'campaigns' => 1, 'preload' => 1, 'recent_warm' => 1, 'media' => 1, 'lazy_images' => 1, 'image_mode' => 'viewport',
		'fixed_skip' => 1, 'eager_images' => 2, 'lazy_videos' => 0, 'lazy_iframes' => 0, 'backgrounds' => 0, 'nonce_actions' => '',
	) );
	$protected = array( 'comment_*', 'woocommerce_*', 'wordpress*', 'xf_*', 'edd_*', 'jetpack*', 'yith_wcwl_session_*',
		'yith_wrvp_*', 'wpsc_*', 'ecwid*', 'ec_*', 'bookly*' );
	$config['cookie_exclusions'] = implode( "\n", array_unique( array_merge( orchard_page_cache_lines( $config['cookie_exclusions'] ), $protected ) ) );
	update_option( 'orchard_page_cache_settings', $config, true );
}

function orchard_page_cache_profile() {
	orchard_page_cache_authorize( 'orchard_page_cache_profile' );
	orchard_page_cache_apply_profile();
	orchard_page_cache_admin_done();
}
