<?php

namespace HeadlessFluentCart\Rest;

use FluentCart\App\Models\Order;
use HeadlessFluentCart\Cart\CartTokens;
use HeadlessFluentCart\Cart\CartView;
use HeadlessFluentCart\Checkout\CheckoutService;
use HeadlessFluentCart\Checkout\OrderKeys;
use HeadlessFluentCart\Checkout\OrderView;
use HeadlessFluentCart\Checkout\ManagedPayments;
use HeadlessFluentCart\Checkout\PayPalPayments;
use HeadlessFluentCart\Checkout\StripePayments;
use HeadlessFluentCart\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Checkout: the payment methods for a cart, placing the order, confirming a Stripe or PayPal payment, and the order itself
 * for the thank-you page.
 */
final class CheckoutRoutes
{
    private const ORDER_ARGS = [
        'order' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
        'key'   => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
    ];

    public static function register(): void
    {
        register_rest_route(Plugin::REST_NAMESPACE, '/checkout', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [self::class, 'show'],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [self::class, 'place'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'payment_method' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_key'],
                    'agree_terms'    => ['type' => 'boolean', 'default' => false],
                ],
            ],
        ]);

        register_rest_route(Plugin::REST_NAMESPACE, '/checkout/order', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'placed'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(Plugin::REST_NAMESPACE, '/checkout/confirm', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'confirm'],
            'permission_callback' => '__return_true',
            'args'                => self::ORDER_ARGS + [
                'intent_id'              => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                'paypal_order_id'        => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                'paypal_subscription_id' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                'paypal_setup_token'     => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);

        register_rest_route(Plugin::REST_NAMESPACE, '/order', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'order'],
            'permission_callback' => '__return_true',
            'args'                => self::ORDER_ARGS,
        ]);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function show(WP_REST_Request $request)
    {
        $cart = CartRoutes::requireCart($request);
        if (is_wp_error($cart)) {
            return $cart;
        }
        return self::noStore([
            'cart'            => CartView::of($cart),
            'payment_methods' => CheckoutService::paymentMethods($cart),
        ]);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function place(WP_REST_Request $request)
    {
        $cart = CartRoutes::requireCart($request);
        if (is_wp_error($cart)) {
            return $cart;
        }

        $input = $request->get_json_params();
        $input = is_array($input) ? $input : $request->get_body_params();
        $input['payment_method'] = (string) $request['payment_method'];
        $input['agree_terms'] = (bool) $request['agree_terms'];

        $result = CheckoutService::placeOrder($cart, $input);
        if (is_wp_error($result)) {
            return $result;
        }

        $order = $result['order'];
        return self::noStore(OrderView::of($order, CheckoutService::nextStep($order, $result['gateway'])), 201);
    }

    /**
     * The order a cart became, with its payment step, for when the answer to POST /checkout was lost.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function placed(WP_REST_Request $request)
    {
        $order = CartTokens::orderOf(trim((string) $request->get_header('cart_token')));
        if (!$order) {
            return new WP_Error('headless_fluentcart_order_not_found', __('This Cart-Token has no order yet.', 'headless-fluentcart'), ['status' => 404]);
        }
        return self::noStore(OrderView::of($order, CheckoutService::resumeStep($order)));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function confirm(WP_REST_Request $request)
    {
        $order = self::orderOf($request);
        if (is_wp_error($order)) {
            return $order;
        }
        if ($order->payment_method === 'paypal') {
            $result = PayPalPayments::confirm($order, [
                'paypal_order_id'        => (string) $request['paypal_order_id'],
                'paypal_subscription_id' => (string) $request['paypal_subscription_id'],
                'paypal_setup_token'     => (string) $request['paypal_setup_token'],
            ]);
        } elseif ($order->payment_method === ManagedPayments::METHOD) {
            $result = ManagedPayments::confirm($order);
        } else {
            $result = StripePayments::confirm($order, (string) $request['intent_id']);
        }
        return is_wp_error($result) ? $result : self::noStore(OrderView::of($result));
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function order(WP_REST_Request $request)
    {
        $order = self::orderOf($request);
        return is_wp_error($order) ? $order : self::noStore(OrderView::of($order));
    }

    /**
     * @return Order|WP_Error
     */
    private static function orderOf(WP_REST_Request $request)
    {
        $order = OrderKeys::find((string) $request['order'], (string) $request['key']);
        if (!$order) {
            return new WP_Error('headless_fluentcart_order_not_found', __('No order has this id and key.', 'headless-fluentcart'), ['status' => 404]);
        }
        return $order;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function noStore(array $data, int $status = 200): WP_REST_Response
    {
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }
}
