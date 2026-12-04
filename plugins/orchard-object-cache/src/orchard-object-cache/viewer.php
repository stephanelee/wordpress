<?php
/** Read-only Redis browser for the installation administrator. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function orchard_object_cache_browse_button( $label, $cursor = '0', $offset = 0, $hash = '' ) {
	echo '<form method="post" action="' . esc_url( orchard_object_cache_settings_url() ) . '">';
	echo '<input type="hidden" name="orchard_browse_nonce" value="' . esc_attr( wp_create_nonce( 'orchard_browse_redis' ) ) . '">';
	echo '<input type="hidden" name="orchard_cursor" value="' . esc_attr( $cursor ) . '">';
	echo '<input type="hidden" name="orchard_offset" value="' . esc_attr( (string) $offset ) . '">';
	echo '<input type="hidden" name="orchard_hash" value="' . esc_attr( base64_encode( $hash ) ) . '">';
	echo '<button type="submit" class="button">' . esc_html( $label ) . '</button></form>';
}

function orchard_object_cache_preview_text( $bytes ) {
	if ( ! preg_match( '//u', $bytes ) || preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $bytes ) ) {
		return 'Base64: ' . base64_encode( $bytes );
	}
	return $bytes;
}

function orchard_object_cache_redis_viewer() {
	if ( ! current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' ) ) {
		return;
	}
	echo '<h2>Redis contents</h2>';
	orchard_object_cache_browse_button( 'Show Redis contents' );
	if ( ! isset( $_POST['orchard_cursor'] ) ) {
		return;
	}
	check_admin_referer( 'orchard_browse_redis', 'orchard_browse_nonce' );
	$cursor  = wp_unslash( $_POST['orchard_cursor'] );
	$offset  = isset( $_POST['orchard_offset'] ) ? wp_unslash( $_POST['orchard_offset'] ) : '0';
	$encoded = isset( $_POST['orchard_hash'] ) ? wp_unslash( $_POST['orchard_hash'] ) : '';
	$hash    = is_string( $encoded ) && strlen( $encoded ) <= 684 ? base64_decode( $encoded, true ) : false;
	if ( ! is_string( $cursor ) || ! preg_match( '/^\d{1,20}$/D', $cursor ) ||
		! is_string( $offset ) || ! preg_match( '/^\d{1,10}$/D', $offset ) || false === $hash ) {
		echo '<p>Invalid Redis page. Select Show Redis contents to start again.</p>';
		return;
	}
	$store = Orchard\ObjectCache\make_store();
	$page  = $store->browse( $cursor, (int) $offset, $hash );
	if ( null === $page ) {
		echo '<p>' . esc_html( $store->error ) . '</p>';
		return;
	}
	list( $next, $skip, $rows ) = $page;
	if ( '' !== $hash ) {
		echo '<p>Hash <code>' . esc_html( orchard_object_cache_preview_text( $hash ) ) . '</code></p>';
	}
	if ( $rows ) {
		echo '<table class="widefat striped"><thead><tr><th>' . ( '' === $hash ? 'Redis key' : 'Hash field' ) . '</th><th>Type</th><th>Value preview</th></tr></thead><tbody>';
		foreach ( $rows as list( $name, $kind, $value, $truncated, $target ) ) {
			echo '<tr><td><code>' . esc_html( orchard_object_cache_preview_text( $name ) ) . '</code></td><td>' . esc_html( $kind ) . '</td><td>';
			if ( 'hash' === $kind ) {
				echo esc_html( $value . ' fields' );
				if ( '' !== $target ) {
					orchard_object_cache_browse_button( 'Show fields', '0', 0, $target );
				}
			} else {
				echo '<code>' . esc_html( orchard_object_cache_preview_text( $value ) ) . ( $truncated ? '…' : '' ) . '</code>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	} else {
		echo '<p>No entries in this scan page.</p>';
	}
	if ( '0' !== (string) $next || $skip ) {
		orchard_object_cache_browse_button( 'Next page', $next, $skip, $hash );
	}
}
