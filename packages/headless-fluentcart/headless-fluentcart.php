<?php

/*
Plugin Name: Headless FluentCart
Description: Open REST routes for running a FluentCart shop from a site built outside WordPress: products, cart, checkout and orders, with FluentCart doing the work.
Author: Otaku Solutions
Version: 0.8.0
Author URI: https://otakusolutions.io
Requires at least: 6.9
Requires PHP: 8.1
Requires Plugins: fluent-cart
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Text Domain: headless-fluentcart
Update URI: https://github.com/otaku-solutions/anypress-plugins
*/

if (!defined('ABSPATH')) {
    exit;
}

define('HEADLESS_FLUENTCART_VERSION', '0.8.0');

add_action('plugins_loaded', static function () {
    if (!is_readable(__DIR__ . '/vendor/autoload.php')) {
        add_action('admin_notices', static function () {
            if (current_user_can('activate_plugins')) {
                echo '<div class="notice notice-error"><p>' . esc_html__('Headless FluentCart is missing some of its files. Install it again from its download.', 'headless-fluentcart') . '</p></div>';
            }
        });
        return;
    }
    require_once __DIR__ . '/vendor/autoload.php';
    \HeadlessFluentCart\Updates::register(__FILE__);
    \HeadlessFluentCart\Plugin::start();
}, 20);
