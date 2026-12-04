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
		/* translators: %s: Base64-encoded binary data. */
		return sprintf( __( 'Base64: %s', 'orchard-object-cache' ), base64_encode( $bytes ) );
	}
	return $bytes;
}

function orchard_object_cache_redis_viewer() {
	if ( ! current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' ) ) {
		return;
	}
	echo '<h2>' . esc_html__( 'Redis contents', 'orchard-object-cache' ) . '</h2>';
	orchard_object_cache_browse_button( __( 'Show Redis contents', 'orchard-object-cache' ) );
	if ( ! isset( $_POST['orchard_cursor'] ) ) {
		return;
	}
	check_admin_referer( 'orchard_browse_redis', 'orchard_browse_nonce' );
	$cursor  = filter_var( wp_unslash( $_POST['orchard_cursor'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[0-9]{1,20}$/D' ) ) );
	$offset  = isset( $_POST['orchard_offset'] ) ? filter_var( wp_unslash( $_POST['orchard_offset'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[0-9]{1,10}$/D' ) ) ) : '0';
	$encoded = isset( $_POST['orchard_hash'] ) ? filter_var( wp_unslash( $_POST['orchard_hash'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '~^[A-Za-z0-9+/]{0,684}={0,2}$~D' ) ) ) : '';
	$hash    = is_string( $encoded ) && strlen( $encoded ) <= 684 ? base64_decode( $encoded, true ) : false;
	if ( false === $cursor || false === $offset || false === $hash ) {
		echo '<p>' . esc_html__( 'Invalid Redis page. Select Show Redis contents to start again.', 'orchard-object-cache' ) . '</p>';
		return;
	}
	$store = Orchard\ObjectCache\make_store();
	$page  = $store->browse( $cursor, (int) $offset, $hash );
	if ( null === $page ) {
		echo '<p>' . esc_html( Orchard\ObjectCache\Plugin::error_message( $store->error ) ) . '</p>';
		return;
	}
	list( $next, $skip, $rows ) = $page;
	if ( '' !== $hash ) {
		/* translators: %s: Redis hash name, enclosed in a code element. */
		echo '<p>' . sprintf( esc_html__( 'Hash %s', 'orchard-object-cache' ), '<code>' . esc_html( orchard_object_cache_preview_text( $hash ) ) . '</code>' ) . '</p>';
	}
	if ( $rows ) {
		echo '<table class="widefat striped"><thead><tr><th>' . ( '' === $hash ? esc_html__( 'Redis key', 'orchard-object-cache' ) : esc_html__( 'Hash field', 'orchard-object-cache' ) ) . '</th><th>' . esc_html__( 'Type', 'orchard-object-cache' ) . '</th><th>' . esc_html__( 'Value preview', 'orchard-object-cache' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as list( $name, $kind, $value, $truncated, $target ) ) {
			echo '<tr><td><code>' . esc_html( orchard_object_cache_preview_text( $name ) ) . '</code></td><td>' . esc_html( 'field' === $kind ? __( 'Field', 'orchard-object-cache' ) : $kind ) . '</td><td>';
			if ( 'hash' === $kind ) {
				/* translators: %s: Number of fields in a Redis hash. */
				echo esc_html( sprintf( _n( '%s field', '%s fields', (int) $value, 'orchard-object-cache' ), number_format_i18n( $value ) ) );
				if ( '' !== $target ) {
					orchard_object_cache_browse_button( __( 'Show fields', 'orchard-object-cache' ), '0', 0, $target );
				}
			} else {
				echo '<code>' . esc_html( orchard_object_cache_preview_text( $value ) ) . ( $truncated ? '…' : '' ) . '</code>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	} else {
		echo '<p>' . esc_html__( 'No entries in this scan page.', 'orchard-object-cache' ) . '</p>';
	}
	if ( '0' !== (string) $next || $skip ) {
		orchard_object_cache_browse_button( __( 'Next page', 'orchard-object-cache' ), $next, $skip, $hash );
	}
}
