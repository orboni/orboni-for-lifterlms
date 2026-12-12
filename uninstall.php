<?php

// Deleted from the Plugins screen: the gateway's settings go (the secret key
// with them), its read-backs are unscheduled, and an order's lock left by a
// request that died goes. Orders keep their notes, transactions and Orboni's
// session ids, which are the site's records. On a network, only the site it
// is deleted from.
defined('WP_UNINSTALL_PLUGIN') || exit;

foreach (['enabled', 'title', 'description', 'logging_enabled', 'display_order', 'secret_key', 'webhook_secret'] as $orboni_llms_field) {
    delete_option('llms_gateway_orboni_'.$orboni_llms_field);
}

wp_unschedule_hook('orboni_lifterlms_check_order');

// The orders' locks (Orboni_LLMS_Lock): rows of the options table, left only by a request that died holding one.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own rows, gone with it.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_lifterlms_lock_').'%'));
