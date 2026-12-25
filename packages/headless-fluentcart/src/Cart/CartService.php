<?php

namespace HeadlessFluentCart\Cart;

use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Hooks\Cart\WebCheckoutHandler;
use FluentCart\App\Models\Cart;
use WP_Error;

/**
 * The cart's steps as plain PHP, for the REST routes and for any other plugin that sells through Headless FluentCart.
 * Each step works through FluentCart's own cart code and gives back the changed cart, or a WP_Error with a status.
 */
final class CartService
{
    /**
     * Adds an item, starting a cart when there is none yet. A cart started here is taken away again if the add fails.
     *
     * @return Cart|WP_Error
     */
    public static function addItem(?Cart $cart, int $variationId, int $quantity = 1)
    {
        $isNew = !$cart;
        if (!$cart) {
            $cart = CartTokens::create();
        }
        $result = self::changeItem($cart, $variationId, $quantity, false);
        if (is_wp_error($result) && $isNew) {
            $cart->delete();
        }
        return $result;
    }

    /**
     * Sets an item's quantity; 0 takes it out.
     *
     * @return Cart|WP_Error
     */
    public static function setQuantity(Cart $cart, int $variationId, int $quantity)
    {
        return self::changeItem($cart, $variationId, $quantity, true);
    }

    /**
     * @return Cart|WP_Error
     */
    public static function removeItem(Cart $cart, int $variationId)
    {
        $result = $cart->removeItem($variationId);
        return is_wp_error($result) ? self::error($result) : $result;
    }

    /**
     * @return Cart|WP_Error
     */
    public static function applyCoupon(Cart $cart, string $code)
    {
        $result = $cart->applyCoupon($code);
        if (is_wp_error($result)) {
            return self::error($result);
        }

        foreach ((array) $cart->coupons as $applied) {
            if (strcasecmp((string) $applied, $code) === 0) {
                return $cart;
            }
        }

        // FluentCart answers each code's own reason when it refuses one.
        $message = '';
        foreach ((array) ($result['coupon_results'] ?? []) as $resultCode => $couponResult) {
            if (strcasecmp((string) $resultCode, $code) === 0 && !empty($couponResult['error'])) {
                $message = (string) $couponResult['error'];
            }
        }
        return new WP_Error(
            'headless_fluentcart_coupon_not_applied',
            $message !== '' ? $message : __('No matching coupon found for this code.', 'headless-fluentcart'),
            ['status' => 400]
        );
    }

    /**
     * @return Cart|WP_Error
     */
    public static function removeCoupon(Cart $cart, string $code)
    {
        $result = $cart->removeCoupon($code);
        return is_wp_error($result) ? self::error($result) : $result;
    }

    /**
     * Saves the shopper's email, name and addresses (any of CustomerFields::names()); FluentCart then works out tax
     * and shipping again.
     *
     * @param array<string, mixed> $fields
     * @return Cart|WP_Error
     */
    public static function updateCustomer(Cart $cart, array $fields)
    {
        $fields = CustomerFields::clean($fields);
        if (!$fields) {
            return new WP_Error('headless_fluentcart_no_fields', __('Send at least one checkout field, such as billing_email.', 'headless-fluentcart'), ['status' => 400]);
        }
        if (isset($fields['billing_email']) && !is_email($fields['billing_email'])) {
            return new WP_Error('headless_fluentcart_invalid_email', __('That email address is not valid.', 'headless-fluentcart'), ['status' => 400]);
        }
        return self::saveCheckoutFields($cart, $fields);
    }

    /**
     * @return Cart|WP_Error
     */
    public static function selectShippingRate(Cart $cart, string $rateId)
    {
        if (!$cart->requireShipping()) {
            return new WP_Error('headless_fluentcart_no_shipping', __('Nothing in this cart needs shipping.', 'headless-fluentcart'), ['status' => 400]);
        }
        return self::saveCheckoutFields($cart, ['shipping_method_id' => $rateId]);
    }

    /**
     * @param array<string, string> $changes
     * @return Cart|WP_Error
     */
    private static function saveCheckoutFields(Cart $cart, array $changes)
    {
        if ($cart->isLocked()) {
            return new WP_Error('headless_fluentcart_cart_locked', __('This cart is locked and cannot be changed.', 'headless-fluentcart'), ['status' => 409]);
        }

        // The fields already on the cart plus the changes, so FluentCart sees the whole form as its checkout page sends it.
        $all = array_merge(AddressHelper::checkoutFormFields((array) $cart->checkout_data), $changes);
        unset($all['billing_address_id'], $all['shipping_address_id']);

        // FluentCart clears any field it refuses, so the cart given back shows what it kept.
        $result = (new WebCheckoutHandler())->applyCheckoutChanges($cart, $all);
        if (is_array($result) && isset($result['cart']) && $result['cart'] instanceof Cart) {
            $cart = $result['cart'];
        }
        return $cart;
    }

    /**
     * @return Cart|WP_Error
     */
    private static function changeItem(Cart $cart, int $variationId, int $quantity, bool $setQuantity)
    {
        $result = CartResource::update(
            ['item_id' => $variationId, 'quantity' => $quantity, 'by_input' => $setQuantity],
            '',
            ['hash' => $cart->cart_hash]
        );
        if (is_wp_error($result)) {
            return self::error($result);
        }
        if (!$result instanceof Cart) {
            return new WP_Error('headless_fluentcart_cart_not_changed', __('The cart could not be changed.', 'headless-fluentcart'), ['status' => 400]);
        }

        // FluentCart's own hook, fired as its checkout page fires it after a cart change.
        do_action('fluent_cart/checkout/cart_amount_updated', ['cart' => $result]); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        return $result;
    }

    /**
     * FluentCart's own refusal, with a status a browser understands.
     */
    private static function error(WP_Error $error): WP_Error
    {
        $data = $error->get_error_data();
        if (is_array($data) && isset($data['status'])) {
            return $error;
        }
        $status = $error->get_error_code() === 'cart_locked' ? 409 : 400;
        return new WP_Error((string) $error->get_error_code(), $error->get_error_message(), ['status' => $status]);
    }
}
