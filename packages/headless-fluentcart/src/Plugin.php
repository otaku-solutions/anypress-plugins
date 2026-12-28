<?php

namespace HeadlessFluentCart;

use HeadlessFluentCart\Cart\CartTokens;
use HeadlessFluentCart\Checkout\StripePayments;
use HeadlessFluentCart\Customer\CustomerTokens;
use HeadlessFluentCart\Rest\Routes;

/**
 * Starts the plugin once FluentCart is there: the settings screen, the routes and the cross-site rules.
 */
final class Plugin
{
    public const REST_NAMESPACE = 'headless-fluentcart/v1';

    public static function start(): void
    {
        if (!defined('FLUENTCART_VERSION')) {
            add_action('admin_notices', [self::class, 'missingFluentCartNotice']);
            return;
        }

        Settings::register();
        Cors::register();
        CartTokens::register();
        CustomerTokens::register();
        StripePayments::register();
        Webhooks::register();
        RateLimits::register();
        add_action('rest_api_init', [Routes::class, 'register']);
    }

    public static function missingFluentCartNotice(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        echo '<div class="notice notice-warning"><p>' . esc_html__('Headless FluentCart needs FluentCart. Install and turn on FluentCart to use it.', 'headless-fluentcart') . '</p></div>';
    }
}
