<?php

namespace HeadlessFluentCart\Cart;

use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Cart;
use FluentCart\Framework\Support\Arr;
use HeadlessFluentCart\Money;

/**
 * The whole cart as the outside site draws it. Every amount comes from FluentCart, in the currency's smallest
 * unit (cents), as FluentCart stores it.
 */
final class CartView
{
    /**
     * @return array<string, mixed>
     */
    public static function of(?Cart $cart): array
    {
        if (!$cart) {
            return self::empty();
        }

        $checkout = (array) $cart->checkout_data;
        $items = [];
        foreach ((array) $cart->cart_data as $item) {
            $items[] = self::item((array) $item);
        }

        $shippingTotal = (int) $cart->getShippingTotal();
        $total = (int) $cart->getEstimatedTotal();
        $taxTotal = (int) Arr::get($checkout, 'tax_data.tax_total', 0);
        $discountTotal = 0;
        foreach ((array) $cart->cart_data as $item) {
            $discountTotal += (int) Arr::get($item, 'discount_total', 0);
        }

        $needsShipping = (bool) $cart->requireShipping();

        return [
            'items'             => $items,
            'items_count'       => array_sum(array_map(static fn ($item) => (int) $item['quantity'], $items)),
            'coupons'           => array_values(array_map('strval', (array) $cart->coupons)),
            'totals'            => [
                'currency'       => Money::currency($cart),
                'subtotal'       => (int) $cart->getItemsSubtotal(),
                'discount'       => $discountTotal,
                'shipping'       => $shippingTotal,
                'fees'           => (int) $cart->getFeeTotal(),
                'tax'            => $taxTotal,
                'total'          => $total,
                'recurring'      => (int) $cart->getEstimatedRecurringTotal(),
            ],
            'needs_shipping'    => $needsShipping,
            'has_subscription'  => (bool) $cart->hasSubscription(),
            'needs_payment'     => (bool) $cart->requirePayment(),
            'customer'          => self::customer($checkout),
            'shipping'          => $needsShipping ? self::shipping($cart, $checkout) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function empty(): array
    {
        return [
            'items'            => [],
            'items_count'      => 0,
            'coupons'          => [],
            'totals'           => [
                'currency'  => Money::currency(null),
                'subtotal'  => 0,
                'discount'  => 0,
                'shipping'  => 0,
                'fees'      => 0,
                'tax'       => 0,
                'total'     => 0,
                'recurring' => 0,
            ],
            'needs_shipping'   => false,
            'has_subscription' => false,
            'needs_payment'    => false,
            'customer'         => (object) [],
            'shipping'         => null,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function item(array $item): array
    {
        $otherInfo = (array) Arr::get($item, 'other_info', []);
        $isSubscription = Arr::get($otherInfo, 'payment_type') === 'subscription';

        return [
            'id'           => (int) Arr::get($item, 'object_id', Arr::get($item, 'id')),
            'product_id'   => (int) Arr::get($item, 'post_id'),
            'name'         => (string) Arr::get($item, 'post_title', ''),
            'variation'    => (string) Arr::get($item, 'title', ''),
            'quantity'     => (int) Arr::get($item, 'quantity', 0),
            'unit_price'   => (int) Arr::get($item, 'unit_price', Arr::get($item, 'price', 0)),
            'subtotal'     => (int) Arr::get($item, 'subtotal', 0),
            'discount'     => (int) Arr::get($item, 'discount_total', 0),
            'total'        => (int) Arr::get($item, 'line_total', Arr::get($item, 'subtotal', 0)),
            'image'        => (string) Arr::get($item, 'featured_media', ''),
            'subscription' => $isSubscription ? Arr::only($otherInfo, ['repeat_interval', 'trial_days', 'signup_fee', 'times']) : null,
        ];
    }

    /**
     * The checkout fields the cart holds (email, name, addresses), saved ids left out.
     *
     * @param array<string, mixed> $checkout
     * @return object
     */
    private static function customer(array $checkout): object
    {
        $fields = AddressHelper::checkoutFormFields($checkout);
        unset($fields['billing_address_id'], $fields['shipping_address_id']);
        return (object) $fields;
    }

    /**
     * Shipping choices for the address on the cart, and the one chosen.
     *
     * @param array<string, mixed> $checkout
     * @return array<string, mixed>
     */
    private static function shipping(Cart $cart, array $checkout): array
    {
        $address = (array) $cart->getShippingAddress();
        $country = (string) Arr::get($address, 'country', '');
        $selected = (string) Arr::get($checkout, 'shipping_data.shipping_method_id', '');

        $rates = [];
        $message = '';
        if ($country !== '') {
            $methods = AddressHelper::getShippingMethods($country, Arr::get($address, 'state') ?: null, null, (array) $cart->cart_data);
            if (is_wp_error($methods)) {
                $message = $methods->get_error_message();
            } else {
                foreach ((array) $methods as $method) {
                    $method = (array) $method;
                    $rates[] = [
                        'id'             => (string) Arr::get($method, 'id', ''),
                        'name'           => (string) Arr::get($method, 'title', ''),
                        'description'    => (string) Arr::get($method, 'description', ''),
                        'price'          => (int) Arr::get($method, 'cost', 0),
                        'estimated_days' => (int) Arr::get($method, 'estimated_days', 0),
                    ];
                }
                $selected = (string) CartHelper::resolveAutoSelectShippingMethod($cart, (array) $methods, $selected);
            }
        } else {
            $message = __('Add a shipping address to see the shipping choices.', 'headless-fluentcart');
        }

        return [
            'selected_rate' => $selected !== '' ? $selected : null,
            'rates'         => $rates,
            'message'       => $message,
        ];
    }
}
