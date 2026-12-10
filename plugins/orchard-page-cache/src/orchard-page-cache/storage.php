<?php
defined( 'ABSPATH' ) || exit;

function orchard_page_cache_prepare_directory() {
	return Orchard_Page_Store::directory( true );
}

class_alias( get_class( require __DIR__ . '/disk-store.php' ), 'Orchard_Page_Store' );
