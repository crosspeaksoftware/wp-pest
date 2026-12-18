<?php

/** Plugin Name: WP Pest Integration Fixture */
define('WP_PEST_TEST_ADMIN_AT_PLUGIN_LOAD', is_admin());

define('WP_PEST_SHARED_AT_PLUGIN_LOAD', defined('WP_PEST_TEST_SHARED') ? WP_PEST_TEST_SHARED : null);

// Expose the user resolved by WordPress's normal browser-cookie authentication.
add_action('template_redirect', static function () {
    if (! isset($_GET['wp_pest_auth_probe'])) {
        return;
    }
    $user = wp_get_current_user();
    $state = [
        'id' => $user->ID,
        'login' => $user->user_login,
        'roles' => $user->roles,
        'manage_options' => current_user_can('manage_options'),
        'edit_posts' => current_user_can('edit_posts'),
    ];
    echo '<!doctype html><html><body><pre id="wp-pest-user">'.esc_html(wp_json_encode($state)).'</pre></body></html>';
    exit;
});
