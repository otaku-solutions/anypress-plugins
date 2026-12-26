<?php

namespace HeadlessFluentCart\Cart;

use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;

/**
 * Carts found by a Cart-Token header instead of a browser cookie.
 *
 * Each headless cart is an ordinary FluentCart cart in its own cart group, so FluentCart's own code prices,
 * taxes and checks it. The token is the cart's hash: long and random, and FluentCart only finds a cart by its
 * hash for the groups listed in its hash_resolvable_cart_groups filter, which is where this group is added.
 */
final class CartTokens
{
    public const GROUP = 'headless';

    public static function register(): void
    {
        add_filter('fluent_cart/cart/hash_resolvable_cart_groups', [self::class, 'addGroup']);
    }

    /**
     * @param mixed $groups
     * @return list<string>
     */
    public static function addGroup($groups): array
    {
        $groups = array_map('strval', (array) $groups);
        $groups[] = self::GROUP;
        return array_values(array_unique($groups));
    }

    public static function isWellFormed(string $token): bool
    {
        return (bool) preg_match('/\A[a-f0-9]{64}\z/', $token);
    }

    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * The open headless cart for a token, made the request's cart so FluentCart's own hooks see it.
     */
    public static function find(string $token): ?Cart
    {
        if (!self::isWellFormed($token)) {
            return null;
        }

        $cart = Cart::query()
            ->where('cart_hash', $token)
            ->where('cart_group', self::GROUP)
            ->where('stage', '!=', 'completed')
            ->first();

        if (!$cart) {
            return null;
        }

        $cart->refreshStaleDynamicFees();
        CartResource::primeCache($cart);

        return $cart;
    }

    /**
     * The order a headless cart became, open or completed, so a lost checkout answer can be read back.
     */
    public static function orderOf(string $token): ?Order
    {
        if (!self::isWellFormed($token)) {
            return null;
        }

        $cart = Cart::query()
            ->where('cart_hash', $token)
            ->where('cart_group', self::GROUP)
            ->first();

        if (!$cart || !$cart->order_id) {
            return null;
        }

        return Order::query()->find($cart->order_id);
    }

    /**
     * A new, empty headless cart with a fresh token.
     */
    public static function create(): Cart
    {
        $cart = new Cart();
        $cart->cart_data = [];
        $cart->cart_group = self::GROUP;
        $cart->cart_hash = self::newToken();
        $cart = CartHelper::addCommonCartData($cart);
        $cart->save();

        CartResource::primeCache($cart);

        return $cart;
    }
}
