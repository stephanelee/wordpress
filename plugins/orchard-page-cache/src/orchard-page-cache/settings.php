<?php
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/cloudflare-status.php';

function orchard_page_cache_menu() {
	add_options_page( 'Orchard Page Cache', 'Orchard Page Cache', 'manage_options', 'orchard-page-cache', 'orchard_page_cache_screen' );
}

function orchard_page_cache_flags() {
	return array(
		'campaigns' => 'Share the clean page cache for recognized campaign parameters',
		'preload' => 'Warm affected URLs after public changes', 'recent_warm' => 'Include recently visited public URLs when warming',
		'media' => 'Optimize media on eligible pages', 'lazy_images' => 'Lazy-load eligible images',
		'fixed_skip' => 'Keep the first N eligible images eager', 'lazy_videos' => 'Load video metadata near the viewport',
		'lazy_iframes' => 'Lazy-load eligible iframes', 'backgrounds' => 'Defer marked background images',
		'edge' => 'Enable Cloudflare HTML headers and purge on changes', 'manage_rules' => 'Manage Orchard Cloudflare cache and campaign rules',
		'all_public_routes' => 'Apply the rule to eligible public pages across this site',
		'early' => 'Install the Orchard early-delivery drop-in', 'static_headers' => 'Install Apache browser-cache rules for public static assets',
	);
}

function orchard_page_cache_numbers() {
	return array(
		'ttl' => array( 'Disk lifetime in seconds (0 keeps the page until purge)', 0, 86400 ),
		'edge_ttl' => array( 'Cloudflare HTML lifetime in seconds', 1, 31536000 ),
		'browser_ttl' => array( 'Public HTML browser lifetime in seconds (0 requests no-store)', 0, 31536000 ),
		'warm_batch' => array( 'Maximum warm requests per run', 1, 8 ), 'eager_images' => array( 'Image count for fixed-skip mode', 0, 50 ),
		'static_ttl' => array( 'Public CSS and JavaScript browser lifetime in seconds', 0, 31536000 ),
		'media_ttl' => array( 'Public images, video, audio and fonts browser lifetime in seconds', 0, 31536000 ),
	);
}

function orchard_page_cache_text_fields() {
	return array(
		'excluded_campaign_tags' => 'Campaign tags to keep at the origin (one recognized name per line)',
		'exclusions' => 'Excluded path prefixes', 'early_paths' => 'Reviewed uniform public paths for early delivery (exact)',
		'edge_paths' => 'Public HTML paths when site-wide eligibility is off (exact)', 'cookie_names' => 'Verified non-personalizing cookie names (exact)',
		'cookie_exclusions' => 'Additional private cookie names or prefixes ending in *', 'nonce_actions' => 'Public guest token actions (orchard_public_* names)',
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
		wp_die( 'Administrator access required.', '', array( 'response' => 403 ) );
	}
	$config = orchard_page_cache_settings();
	?>
	<div class="wrap"><h1>Orchard Page Cache</h1>
	<?php if ( isset( $_GET['updated'] ) ) : ?><div class="notice notice-success"><p>Cache operation completed. Integration and worker results appear below.</p></div><?php endif; ?>
	<h2>Cloudflare CDN</h2>
	<?php orchard_page_cache_cdn_panel(); ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="orchard_page_cache_save">
		<?php wp_nonce_field( 'orchard_page_cache_save' ); ?>
		<table class="form-table" role="presentation"><tbody>
		<?php foreach ( orchard_page_cache_numbers() as $key => $spec ) : ?>
		<tr><th scope="row"><label for="orchard-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $spec[0] ); ?></label></th>
		<td><input required type="number" id="orchard-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" min="<?php echo esc_attr( $spec[1] ); ?>" max="<?php echo esc_attr( $spec[2] ); ?>" value="<?php echo esc_attr( $config[ $key ] ); ?>"></td></tr>
		<?php endforeach; ?>
		<tr><th scope="row"><label for="orchard-image-mode">Image loading method</label></th><td><select name="image_mode" id="orchard-image-mode"><option value="native" <?php selected( $config['image_mode'], 'native' ); ?>>Native browser loading</option><option value="observer" <?php selected( $config['image_mode'], 'observer' ); ?>>JavaScript source deferral with noscript fallback</option></select></td></tr>
		<?php foreach ( orchard_page_cache_flags() as $key => $label ) : ?>
		<tr><td colspan="2"><label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( $config[ $key ] ); ?>> <?php echo esc_html( $label ); ?></label></td></tr>
		<?php endforeach; ?>
		<?php foreach ( orchard_page_cache_text_fields() as $key => $label ) : ?>
		<tr><th scope="row"><label for="orchard-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th><td><textarea id="orchard-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" rows="3" cols="55"><?php echo esc_textarea( $config[ $key ] ); ?></textarea></td></tr>
		<?php endforeach; ?></tbody></table>
		<p>Use one value per line. Review README.md before enabling early delivery, token refresh, server rules or Cloudflare settings. Full cache clears purge the entire Cloudflare zone when edge mode is active.</p>
		<?php submit_button( 'Save settings' ); ?>
	</form>
	<h2>Operations</h2>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_clear', 'Clear all cached pages' ); ?>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_warm_now', 'Warm public pages now' ); ?>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_sync', 'Reconcile configured integrations' ); ?>
	<p>The recommended cache profile sets page lifetimes, targeted warming and image source deferral. It preserves exclusions, credentials and infrastructure opt-ins.</p>
	<?php orchard_page_cache_admin_form( 'orchard_page_cache_profile', 'Apply recommended cache profile' ); ?>
	<h2>Status</h2>
	<p><?php echo esc_html( orchard_page_cache_job_count( 'warm' ) . ' queued warm requests. ' . get_option( 'orchard_page_cache_warm_status', '' ) ); ?></p>
	<p>Cloudflare rules — <?php echo esc_html( get_option( 'orchard_pc_rules_status', 'Unmanaged.' ) ); ?></p>
	<p>Early delivery — <?php echo esc_html( get_option( 'orchard_pc_early_status', 'Disabled.' ) ); ?></p>
	<?php foreach ( (array) get_option( 'orchard_pc_static_status', array() ) as $dir => $status ) : ?><p><?php echo esc_html( $dir . ' — ' . $status ); ?></p><?php endforeach; ?>
	</div><?php
}

function orchard_page_cache_authorize( $action ) {
	if ( ! current_user_can( 'manage_options' ) || ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
		wp_die( 'Administrator POST required.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( $action );
}

function orchard_page_cache_admin_done() {
	wp_safe_redirect( admin_url( 'options-general.php?page=orchard-page-cache&updated=1' ) );
	exit;
}

function orchard_page_cache_save() {
	orchard_page_cache_authorize( 'orchard_page_cache_save' );
	$config = orchard_page_cache_settings();
	foreach ( orchard_page_cache_numbers() as $key => $spec ) {
		$config[ $key ] = min( $spec[2], max( $spec[1], (int) ( $_POST[ $key ] ?? $config[ $key ] ) ) );
	}
	foreach ( orchard_page_cache_flags() as $key => $label ) {
		$config[ $key ] = empty( $_POST[ $key ] ) ? 0 : 1;
	}
	foreach ( orchard_page_cache_text_fields() as $key => $label ) {
		$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
		$lines = orchard_page_cache_lines( $value );
		foreach ( $lines as $line ) {
			if ( in_array( $key, array( 'exclusions','early_paths','edge_paths' ), true ) ) {
				$valid = preg_match( '~^/[a-z0-9/_\~-]*$~iD', $line );
			} elseif ( $key === 'excluded_campaign_tags' ) {
				$valid = in_array( $line, ORCHARD_CAMPAIGN_NAMES, true );
			} elseif ( $key === 'cookie_names' ) {
				$valid = orchard_page_cache_safe_cookie_name( $line );
			} elseif ( $key === 'cookie_exclusions' ) {
				$valid = preg_match( '/^[a-z0-9_-]+\*?$/iD', $line );
			} else {
				$valid = preg_match( '/^orchard_public_[a-z][a-z0-9_]{0,48}$/D', $line );
			}
			if ( ! $valid ) {
				wp_die( esc_html( 'Invalid value for ' . $label ), '', array( 'response' => 400 ) );
			}
		}
		$config[ $key ] = implode( "\n", $lines );
	}
	$config['image_mode'] = ( $_POST['image_mode'] ?? 'native' ) === 'observer' ? 'observer' : 'native';
	if ( $config['edge'] && ! orchard_page_cache_credentials() ) {
		wp_die( 'Set the Cloudflare zone and API token constants before enabling this integration.', '', array( 'response' => 400 ) );
	}
	update_option( 'orchard_page_cache_settings', $config, false );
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
	orchard_page_cache_static_rules();
	orchard_page_cache_sync_rules();
	orchard_page_cache_admin_done();
}

function orchard_page_cache_apply_profile() {
	$config = array_replace( orchard_page_cache_settings(), array(
		'ttl' => 0, 'browser_ttl' => 60, 'edge_ttl' => 31536000, 'static_ttl' => 2592000, 'media_ttl' => 31536000,
		'campaigns' => 1, 'preload' => 1, 'recent_warm' => 1, 'media' => 1, 'lazy_images' => 1, 'image_mode' => 'observer',
		'fixed_skip' => 0, 'eager_images' => 2, 'lazy_videos' => 0, 'lazy_iframes' => 0, 'backgrounds' => 0, 'nonce_actions' => '',
	) );
	$protected = array( 'comment_*', 'woocommerce_*', 'wordpress*', 'xf_*', 'edd_*', 'jetpack*', 'yith_wcwl_session_*',
		'yith_wrvp_*', 'wpsc_*', 'ecwid*', 'ec_*', 'bookly*' );
	$config['cookie_exclusions'] = implode( "\n", array_unique( array_merge( orchard_page_cache_lines( $config['cookie_exclusions'] ), $protected ) ) );
	update_option( 'orchard_page_cache_settings', $config, false );
}

function orchard_page_cache_profile() {
	orchard_page_cache_authorize( 'orchard_page_cache_profile' );
	orchard_page_cache_apply_profile();
	orchard_page_cache_admin_done();
}
