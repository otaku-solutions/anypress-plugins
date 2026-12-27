<?php

namespace HeadlessFluentCart;

use FluentCart\App\Services\RateLimiter;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Limits how often one visitor may call the routes that write or look up orders, with FluentCart's own rate
 * limiter (per IP address, and per user when signed in). Reading products and carts is not limited.
 */
final class RateLimits
{
    /** Seconds in each window. */
    private const WINDOW = 60;

    public static function register(): void
    {
        add_filter('rest_pre_dispatch', [self::class, 'check'], 10, 3);
    }

    /**
     * The requests allowed per minute for each kind of call. Sites change them with the
     * headless_fluentcart_rate_limits filter; 0 turns a limit off.
     *
     * @return array<string, int>
     */
    public static function limits(): array
    {
        $limits = apply_filters('headless_fluentcart_rate_limits', [
            'place_order'   => 10,
            'confirm'       => 20,
            'order_lookup'  => 30,
            'cart_write'    => 120,
            'sign_in'       => 10,
            'account'       => 60,
            'account_write' => 20,
        ]);
        return array_map('intval', is_array($limits) ? $limits : []);
    }

    /**
     * Which limit a request falls under, or '' when it has none.
     */
    public static function bucketOf(string $method, string $route): string
    {
        $prefix = '/' . Plugin::REST_NAMESPACE . '/';
        if (strpos(strtolower($route), $prefix) !== 0) {
            return '';
        }
        $path = substr(strtolower($route), strlen($prefix));
        $method = strtoupper($method);

        if ($method === 'POST' && $path === 'checkout') {
            return 'place_order';
        }
        if ($method === 'POST' && $path === 'checkout/confirm') {
            return 'confirm';
        }
        if ($method === 'GET' && ($path === 'order' || $path === 'checkout/order')) {
            return 'order_lookup';
        }
        if ($method === 'POST' && $path === 'customer/sign-in') {
            return 'sign_in';
        }
        if (($method === 'GET' || $method === 'HEAD') && ($path === 'customer' || strpos($path, 'customer/') === 0)) {
            return 'account';
        }
        $writing = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        if ($writing && $path !== 'customer/sign-out' && ($path === 'customer' || strpos($path, 'customer/') === 0 || preg_match('#^products/[^/]+/reviews$#', $path))) {
            return 'account_write';
        }
        if ($method !== 'GET' && $method !== 'HEAD' && $method !== 'OPTIONS' && strpos($path, 'cart') === 0) {
            return 'cart_write';
        }
        return '';
    }

    /**
     * @param mixed $result
     * @return mixed
     */
    public static function check($result, $server, WP_REST_Request $request)
    {
        if ($result !== null) {
            return $result;
        }

        $bucket = self::bucketOf($request->get_method(), $request->get_route());
        $limit = $bucket !== '' ? (self::limits()[$bucket] ?? 0) : 0;
        if ($limit <= 0 || !RateLimiter::isSpamming('headless_fluentcart_' . $bucket, $limit, self::WINDOW)) {
            return $result;
        }

        $response = new WP_REST_Response([
            'code'    => 'headless_fluentcart_too_many_requests',
            'message' => __('Too many requests. Wait a minute and try again.', 'headless-fluentcart'),
            'data'    => ['status' => 429],
        ], 429);
        $response->header('Retry-After', (string) self::WINDOW);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }
}
