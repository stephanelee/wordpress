<?php
defined( 'ABSPATH' ) || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restore the core template-loader variable that themes can read in this scope.
$template = Orchard_Page_Delivery::selected_template();
$orchard_capture_level = ob_get_level() + 1;
$orchard_capture_active = true;
$orchard_capture_complete = false;
$orchard_capture_streamed = false;
ob_start( static function ( $html, $phase ) use ( &$orchard_capture_active, &$orchard_capture_complete, &$orchard_capture_streamed ) {
	if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
		$orchard_capture_active = false;
	}
	if ( ! $orchard_capture_complete || $orchard_capture_streamed || ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
		$orchard_capture_streamed = true;
		return $html;
	}
	return Orchard_Page_Delivery::finish( $html );
}, Orchard_Page_Store::LIMIT + 1 );
try {
	include $template;
	$orchard_capture_complete = true;
} finally {
	if ( $orchard_capture_active && ob_get_level() === $orchard_capture_level ) {
		ob_end_flush();
	} else {
		// A template may leave a nested buffer open. Pass through when PHP unwinds it.
		$orchard_capture_complete = false;
	}
}
