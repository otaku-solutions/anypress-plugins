<?php

namespace HeadlessFluentCart\Checkout;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;

/**
 * An order is read with its uuid and its key: the hash of the order's payment, which FluentCart also puts in its own
 * receipt link. Only the buyer who placed the order is given both.
 */
final class OrderKeys
{
    public static function keyOf(Order $order): string
    {
        $transaction = OrderTransaction::query()
            ->where('order_id', $order->id)
            ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
            ->orderBy('id', 'ASC')
            ->first();
        return $transaction ? (string) $transaction->uuid : '';
    }

    public static function find(string $uuid, string $key): ?Order
    {
        if (!self::isWellFormed($uuid) || !self::isWellFormed($key)) {
            return null;
        }

        $order = Order::query()->where('uuid', $uuid)->first();
        if (!$order) {
            return null;
        }

        $expected = self::keyOf($order);
        return $expected !== '' && hash_equals($expected, $key) ? $order : null;
    }

    public static function isWellFormed(string $value): bool
    {
        return (bool) preg_match('/\A[a-zA-Z0-9-]{8,64}\z/', $value);
    }
}
