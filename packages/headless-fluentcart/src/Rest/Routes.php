<?php

namespace HeadlessFluentCart\Rest;

use HeadlessFluentCart\Cors;
use HeadlessFluentCart\Customer\CustomerTokens;
use HeadlessFluentCart\Plugin;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Registers Headless FluentCart's routes under headless-fluentcart/v1.
 */
final class Routes
{
    public static function register(): void
    {
        register_rest_route(Plugin::REST_NAMESPACE, '/about', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'about'],
            'permission_callback' => '__return_true',
        ]);

        ProductRoutes::register();
        CartRoutes::register();
        CheckoutRoutes::register();
        CustomerRoutes::register();
        ReviewRoutes::register();
    }

    /**
     * What an outside site checks first: that Headless FluentCart is there, and which versions answer.
     */
    public static function about(): WP_REST_Response
    {
        return new WP_REST_Response([
            'name'               => 'Headless FluentCart',
            'version'            => HEADLESS_FLUENTCART_VERSION,
            'fluentcart_version' => defined('FLUENTCART_VERSION') ? FLUENTCART_VERSION : null,
            'cart_token_header'     => Cors::CART_TOKEN_HEADER,
            'customer_token_header' => CustomerTokens::HEADER,
        ]);
    }
}
