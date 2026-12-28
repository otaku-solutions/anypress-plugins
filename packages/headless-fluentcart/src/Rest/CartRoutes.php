<?php

namespace HeadlessFluentCart\Rest;

use FluentCart\App\Models\Cart;
use HeadlessFluentCart\Cart\CartService;
use HeadlessFluentCart\Cart\CartTokens;
use HeadlessFluentCart\Cart\CartView;
use HeadlessFluentCart\Cors;
use HeadlessFluentCart\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The cart, found by its Cart-Token header. Every write answers with the whole cart, as FluentCart prices it.
 */
final class CartRoutes
{
    public static function register(): void
    {
        $id = ['type' => 'integer', 'required' => true, 'minimum' => 1, 'sanitize_callback' => 'absint'];
        $code = ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'];

        self::route('/cart', WP_REST_Server::READABLE, 'show');
        self::route('/cart/items', WP_REST_Server::CREATABLE, 'addItem', [
            'id'       => $id,
            'quantity' => ['type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint'],
        ]);
        self::route('/cart/items/(?P<id>[0-9]+)', WP_REST_Server::EDITABLE, 'updateItem', [
            'id'       => $id,
            'quantity' => ['type' => 'integer', 'required' => true, 'minimum' => 0, 'sanitize_callback' => 'absint'],
        ]);
        self::route('/cart/items/(?P<id>[0-9]+)', WP_REST_Server::DELETABLE, 'removeItem', ['id' => $id]);
        self::route('/cart/coupons', WP_REST_Server::CREATABLE, 'applyCoupon', ['code' => $code]);
        self::route('/cart/coupons/(?P<code>[^/]+)', WP_REST_Server::DELETABLE, 'removeCoupon', ['code' => $code]);
        self::route('/cart/customer', WP_REST_Server::EDITABLE, 'updateCustomer');
        self::route('/cart/shipping-rate', WP_REST_Server::EDITABLE, 'selectShippingRate', ['rate_id' => $code]);
    }

    /**
     * @param array<string, array<string, mixed>> $args
     */
    private static function route(string $path, string $methods, string $callback, array $args = []): void
    {
        register_rest_route(Plugin::REST_NAMESPACE, $path, [
            'methods'             => $methods,
            'callback'            => [self::class, $callback],
            'permission_callback' => '__return_true',
            'args'                => $args,
        ]);
    }

    public static function show(WP_REST_Request $request): WP_REST_Response
    {
        return self::respond(self::cartOf($request));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function addItem(WP_REST_Request $request)
    {
        return self::answer(CartService::addItem(self::cartOf($request), (int) $request['id'], (int) $request['quantity']));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function updateItem(WP_REST_Request $request)
    {
        $cart = self::requireCart($request);
        return is_wp_error($cart) ? $cart : self::answer(CartService::setQuantity($cart, (int) $request['id'], (int) $request['quantity']));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function removeItem(WP_REST_Request $request)
    {
        $cart = self::requireCart($request);
        return is_wp_error($cart) ? $cart : self::answer(CartService::removeItem($cart, (int) $request['id']));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function applyCoupon(WP_REST_Request $request)
    {
        $cart = self::requireCart($request);
        return is_wp_error($cart) ? $cart : self::answer(CartService::applyCoupon($cart, (string) $request['code']));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function removeCoupon(WP_REST_Request $request)
    {
        $cart = self::requireCart($request);
        return is_wp_error($cart) ? $cart : self::answer(CartService::removeCoupon($cart, (string) $request['code']));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function updateCustomer(WP_REST_Request $request)
    {
        $cart = self::requireCart($request);
        if (is_wp_error($cart)) {
            return $cart;
        }
        $params = $request->get_json_params();
        return self::answer(CartService::updateCustomer($cart, is_array($params) ? $params : $request->get_body_params()));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function selectShippingRate(WP_REST_Request $request)
    {
        $cart = self::requireCart($request);
        return is_wp_error($cart) ? $cart : self::answer(CartService::selectShippingRate($cart, (string) $request['rate_id']));
    }

    /**
     * @param Cart|WP_Error $result
     * @return WP_REST_Response|WP_Error
     */
    private static function answer($result)
    {
        return is_wp_error($result) ? $result : self::respond($result);
    }

    public static function cartOf(WP_REST_Request $request): ?Cart
    {
        $token = trim((string) $request->get_header('cart_token'));
        return $token !== '' ? CartTokens::find($token) : null;
    }

    /**
     * @return Cart|WP_Error
     */
    public static function requireCart(WP_REST_Request $request)
    {
        $cart = self::cartOf($request);
        if (!$cart) {
            return new WP_Error(
                'headless_fluentcart_cart_not_found',
                __('No open cart has this Cart-Token. Add an item to start a new cart.', 'headless-fluentcart'),
                ['status' => 404]
            );
        }
        return $cart;
    }

    private static function respond(?Cart $cart): WP_REST_Response
    {
        $response = new WP_REST_Response(CartView::of($cart));
        $response->header('Cache-Control', 'no-store, private');
        if ($cart) {
            $response->header(Cors::CART_TOKEN_HEADER, (string) $cart->cart_hash);
        }
        return $response;
    }
}
