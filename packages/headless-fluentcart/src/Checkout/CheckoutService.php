<?php

namespace HeadlessFluentCart\Checkout;

use FluentCart\Api\Checkout\CheckoutApi;
use FluentCart\Api\PaymentMethods;
use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\Checkout\CheckoutException;
use FluentCart\App\Services\Checkout\CheckoutService as FluentCheckout;
use FluentCart\Framework\Support\Arr;
use HeadlessFluentCart\Cart\CartView;
use HeadlessFluentCart\Cart\CustomerFields;
use WP_Error;

/**
 * Places an order from a headless cart through FluentCart's own checkout, as plain PHP: the REST routes use it,
 * and so can any other plugin that sells through Headless FluentCart.
 */
final class CheckoutService
{
    /**
     * Payment methods an outside site can finish without FluentCart's checkout page. Others are added on request.
     */
    public const SUPPORTED_METHODS = ['offline_payment', 'stripe', 'paypal', ManagedPayments::METHOD];

    /**
     * The payment methods FluentCart offers for this cart that work headless.
     *
     * @return list<array<string, string>>
     */
    public static function paymentMethods(Cart $cart): array
    {
        $methods = [];
        foreach ((array) PaymentMethods::getCheckoutMethods($cart) as $gateway) {
            if (!is_object($gateway) || !method_exists($gateway, 'getMeta')) {
                continue;
            }
            $route = (string) $gateway->getMeta('route');
            if (!in_array($route, self::SUPPORTED_METHODS, true)) {
                continue;
            }
            $method = [
                'id'           => $route,
                'title'        => wp_strip_all_tags((string) $gateway->getMeta('title')),
                'instructions' => wp_strip_all_tags((string) $gateway->getMeta('instructions')),
            ];
            if ($route === 'stripe') {
                // The card form has to be on the page before the order is placed, so Stripe.js needs the key now.
                $method['publishable_key'] = StripePayments::publishableKey();
            }
            if ($route === 'paypal') {
                // PayPal's buttons are drawn before the order is placed, so the SDK needs the client id now.
                $method['client_id'] = PayPalPayments::clientId();
            }
            $methods[] = $method;
        }
        return $methods;
    }

    /**
     * Places the order. Gives back the order and FluentCart's answer for the payment method (for Stripe, the
     * PaymentIntent to confirm in the browser; for PayPal, what PayPal's buttons approve), or a WP_Error with a
     * status and any field errors.
     *
     * @param array<string, mixed> $input payment_method, agree_terms, and any CustomerFields to change at the end
     * @return array{order: Order, gateway: array<string, mixed>}|WP_Error
     */
    public static function placeOrder(Cart $cart, array $input)
    {
        $method = sanitize_key((string) ($input['payment_method'] ?? ''));
        if ($cart->requirePayment() && !in_array($method, array_column(self::paymentMethods($cart), 'id'), true)) {
            return new WP_Error(
                'headless_fluentcart_payment_method',
                __('Choose one of the payment methods this checkout offers.', 'headless-fluentcart'),
                ['status' => 400]
            );
        }

        // The fields saved on the cart, then anything sent with the order, as FluentCart's checkout form posts them.
        $data = AddressHelper::checkoutFormFields((array) $cart->checkout_data);
        unset($data['billing_address_id'], $data['shipping_address_id']);
        $data = array_merge($data, CustomerFields::clean($input));

        $data['_fct_pay_method'] = $method;
        $data['agree_terms'] = !empty($input['agree_terms']) ? 'yes' : '';
        $data['user_tz'] = sanitize_text_field((string) ($input['user_tz'] ?? 'UTC'));
        if ($cart->requireShipping()) {
            $shipping = CartView::of($cart)['shipping'];
            $data['fc_selected_shipping_method'] = (string) ($shipping['selected_rate'] ?? '');
        }

        // FluentCart's checkout reads the request's cart.
        CartResource::primeCache($cart);

        try {
            $gateway = FluentCheckout::placeOrder($data, false, CheckoutApi::class);
        } catch (CheckoutException $exception) {
            return self::refusal($exception);
        }

        $fresh = $cart->fresh();
        $order = $fresh && $fresh->order_id ? Order::query()->find($fresh->order_id) : null;
        if (!$order) {
            return new WP_Error('headless_fluentcart_order_missing', __('The order could not be found after checkout.', 'headless-fluentcart'), ['status' => 500]);
        }

        return ['order' => $order, 'gateway' => is_array($gateway) ? $gateway : []];
    }

    /**
     * The payment step for the outside site, from FluentCart's answer when the order was placed.
     *
     * @param array<string, mixed> $gateway
     * @return array<string, mixed>
     */
    public static function nextStep(Order $order, array $gateway): array
    {
        if ($order->payment_method === 'paypal' && !in_array($order->payment_status, [Status::PAYMENT_PAID, Status::PAYMENT_AUTHORIZED], true)) {
            return PayPalPayments::nextStep($order, $gateway);
        }
        if ($order->payment_method === ManagedPayments::METHOD) {
            return ManagedPayments::nextStep($order, $gateway);
        }
        return StripePayments::nextStep($order, $gateway);
    }

    /**
     * The payment step again, for an order whose checkout answer never reached the outside site.
     *
     * @return array<string, mixed>
     */
    public static function resumeStep(Order $order): array
    {
        if ($order->payment_method === ManagedPayments::METHOD) {
            return ManagedPayments::resumeStep($order);
        }
        return $order->payment_method === 'paypal' ? PayPalPayments::resumeStep($order) : StripePayments::resumeStep($order);
    }

    private static function refusal(CheckoutException $exception): WP_Error
    {
        $payload = (array) $exception->toPayload();
        $status = (int) $exception->getStatus();
        if ($status < 400) {
            $status = 400;
        }

        $data = ['status' => $status];
        if (!empty($payload['errors']) && is_array($payload['errors'])) {
            $data['errors'] = $payload['errors'];
        }
        if (!empty($payload['reload'])) {
            // The cart changed (a price, a coupon, the tax): read it again and show the shopper before retrying.
            $data['review_cart'] = true;
        }

        $message = (string) Arr::get($payload, 'message', '');
        if ($message === '') {
            $message = __('Please check the highlighted checkout fields.', 'headless-fluentcart');
        }
        return new WP_Error((string) $exception->getErrorCode(), $message, $data);
    }
}
