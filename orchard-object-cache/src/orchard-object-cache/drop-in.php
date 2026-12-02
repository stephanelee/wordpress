<?php
/**
 * Orchard Object Cache drop-in for wp-content/object-cache.php.
 * Description: Loads the Orchard persistent object cache during WordPress bootstrap.
 */
if (defined('ABSPATH')) {
    $orchard_dir = defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins';
    $orchard_api = $orchard_dir . '/orchard-object-cache/api.php';
    if (is_readable($orchard_api)) {
        require_once $orchard_api;
    }
    unset($orchard_dir, $orchard_api);
}
