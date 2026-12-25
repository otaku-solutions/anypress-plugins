<?php

namespace HeadlessFluentCart;

use WP_Error;
use WP_REST_Request;

/**
 * Keeps browsers on other sites out unless their address is on the allowed list, and lets allowed ones send and
 * read the Cart-Token header. WordPress itself answers the browser's CORS checks; this only adds to them.
 */
final class Cors
{
    public const CART_TOKEN_HEADER = 'Cart-Token';

    public static function register(): void
    {
        add_filter('rest_allowed_cors_headers', [self::class, 'allowHeaders']);
        add_filter('rest_exposed_cors_headers', [self::class, 'exposeHeaders']);
        add_filter('rest_request_before_callbacks', [self::class, 'checkOrigin'], 10, 3);
    }

    /**
     * @param list<string> $headers
     * @return list<string>
     */
    public static function allowHeaders(array $headers): array
    {
        $headers[] = self::CART_TOKEN_HEADER;
        return array_values(array_unique($headers));
    }

    /**
     * @param list<string> $headers
     * @return list<string>
     */
    public static function exposeHeaders(array $headers): array
    {
        $headers[] = self::CART_TOKEN_HEADER;
        return array_values(array_unique($headers));
    }

    /**
     * @param mixed $response
     * @param array<string, mixed> $handler
     * @return mixed
     */
    public static function checkOrigin($response, $handler, WP_REST_Request $request)
    {
        if (!self::isOurRoute($request->get_route()) || is_wp_error($response)) {
            return $response;
        }
        $origin = (string) $request->get_header('origin');
        $site = Origins::normalize((string) home_url()) ?? '';
        if (Origins::allows($origin, Settings::allowedOrigins(), $site)) {
            return $response;
        }
        return new WP_Error(
            'headless_fluentcart_origin_not_allowed',
            __('This site is not on Headless FluentCart\'s list of allowed sites.', 'headless-fluentcart'),
            ['status' => 403]
        );
    }

    public static function isOurRoute(string $route): bool
    {
        $base = '/' . Plugin::REST_NAMESPACE;
        return $route === $base || str_starts_with($route, $base . '/');
    }
}
