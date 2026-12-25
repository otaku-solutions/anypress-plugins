<?php

namespace HeadlessFluentCart\Checkout;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\Framework\Support\Arr;

/**
 * An order as the outside site shows it on its thank-you page. Amounts are in the currency's smallest unit (cents),
 * as FluentCart stores them.
 */
final class OrderView
{
    /**
     * @param array<string, mixed>|null $payment the next payment step, when the order was just placed
     * @return array<string, mixed>
     */
    public static function of(Order $order, ?array $payment = null): array
    {
        $items = [];
        foreach ($order->order_items as $item) {
            $items[] = [
                'id'         => (int) $item->object_id,
                'product_id' => (int) $item->post_id,
                'name'       => (string) $item->post_title,
                'variation'  => (string) $item->title,
                'quantity'   => (int) $item->quantity,
                'unit_price' => (int) $item->unit_price,
                'total'      => (int) $item->line_total,
            ];
        }

        return [
            'id'             => (string) $order->uuid,
            'key'            => OrderKeys::keyOf($order),
            'number'         => (string) ($order->receipt_number ?: $order->invoice_no ?: $order->id),
            'status'         => (string) $order->status,
            'payment_status' => (string) $order->payment_status,
            'paid'           => in_array($order->payment_status, [Status::PAYMENT_PAID, Status::PAYMENT_PARTIALLY_REFUNDED, Status::PAYMENT_REFUNDED], true),
            'payment_method' => (string) $order->payment_method,
            'type'           => (string) $order->type,
            'email'          => (string) Arr::get((array) $order->customer, 'email', ''),
            'items'          => $items,
            'totals'         => [
                'currency' => strtoupper((string) $order->currency),
                'subtotal' => (int) $order->subtotal,
                'discount' => (int) $order->coupon_discount_total + (int) $order->manual_discount_total,
                'shipping' => (int) $order->shipping_total,
                'tax'      => (int) $order->tax_total,
                'total'    => (int) $order->total_amount,
                'paid'     => (int) $order->total_paid,
            ],
            'created_at'     => (string) $order->created_at,
            'payment'        => $payment,
        ];
    }
}
