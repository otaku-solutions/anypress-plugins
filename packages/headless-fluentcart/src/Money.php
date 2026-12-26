<?php

namespace HeadlessFluentCart;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\Cart;

/**
 * The currency amounts are in. Amounts themselves are whole numbers in the currency's smallest unit, as
 * FluentCart keeps them.
 */
final class Money
{
    public static function currency(?Cart $cart): string
    {
        $held = null;
        $cartCurrency = '\FluentCart\App\Modules\MultiCurrency\Services\CartCurrency';
        if ($cart && class_exists($cartCurrency) && method_exists($cartCurrency, 'heldCurrency')) {
            $held = $cartCurrency::heldCurrency($cart);
        }
        if (is_string($held) && $held !== '') {
            return strtoupper($held);
        }
        return strtoupper((string) Helper::shopConfig('currency'));
    }
}
