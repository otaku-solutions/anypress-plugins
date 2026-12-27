<?php

namespace HeadlessFluentCart\Checkout;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\Framework\Support\Arr;
use StripeManagedPaymentsFluentCart\MOR\API;
use StripeManagedPaymentsFluentCart\MOR\Confirmations;
use WP_Error;

/**
 * Stripe Managed Payments (FluentCart's free add-on, Stripe as the seller of record) for an outside site: the
 * shopper pays on Stripe's own checkout page, and the add-on's own code confirms the payment, from the page Stripe
 * sends the shopper back to, from Stripe's webhook, or from /checkout/confirm.
 */
final class ManagedPayments
{
    public const METHOD = 'stripe_managed_payments';

    /**
     * The payment step for the outside site, from the add-on's answer when the order was placed.
     *
     * @param array<string, mixed> $gateway
     * @return array<string, mixed>
     */
    public static function nextStep(Order $order, array $gateway): array
    {
        if (self::isPaid($order) || Arr::get($gateway, 'nextAction') !== self::METHOD) {
            return ['type' => 'none'];
        }
        $url = (string) Arr::get($gateway, 'payment_args.checkout_url', '');
        return self::isStripeUrl($url) ? ['type' => 'redirect', 'url' => $url] : ['type' => 'none'];
    }

    /**
     * The payment step again, for an order whose checkout answer never reached the outside site: Stripe's
     * checkout page for it, while Stripe still keeps it open.
     *
     * @return array<string, mixed>
     */
    public static function resumeStep(Order $order): array
    {
        $transaction = self::chargeOf($order);
        if (self::isPaid($order) || !$transaction || !class_exists(API::class)) {
            return ['type' => 'none'];
        }
        $sessionId = (string) Arr::get((array) $transaction->meta, 'session_id', '');
        if (!API::isSafeId($sessionId)) {
            return ['type' => 'none'];
        }
        $session = (new API())->getObject('checkout/sessions/' . $sessionId, self::modeOf($transaction));
        if (is_wp_error($session) || Arr::get($session, 'id') !== $sessionId || Arr::get($session, 'status') !== 'open') {
            return ['type' => 'none'];
        }
        $url = (string) Arr::get($session, 'url', '');
        return self::isStripeUrl($url) ? ['type' => 'redirect', 'url' => $url] : ['type' => 'none'];
    }

    /**
     * Asks Stripe about the order's checkout session through the add-on and records the payment if Stripe has it.
     *
     * @return Order|WP_Error
     */
    public static function confirm(Order $order)
    {
        $transaction = self::chargeOf($order);
        if (!$transaction) {
            return new WP_Error('headless_fluentcart_no_payment', __('This order has no payment to confirm.', 'headless-fluentcart'), ['status' => 409]);
        }
        if (!self::isPaid($order)) {
            if (!class_exists(Confirmations::class)) {
                return new WP_Error('headless_fluentcart_no_payment', __('This order has no payment to confirm.', 'headless-fluentcart'), ['status' => 409]);
            }
            $sessionId = (string) Arr::get((array) $transaction->meta, 'session_id', '');
            if ($sessionId !== '' && $transaction->status !== Status::TRANSACTION_SUCCEEDED) {
                (new Confirmations())->confirmByCheckoutSession($sessionId, $transaction);
            }
        }

        $fresh = Order::query()->find($order->id);
        if (!$fresh) {
            return new WP_Error('headless_fluentcart_order_missing', __('The order could not be found.', 'headless-fluentcart'), ['status' => 404]);
        }
        if (!self::isPaid($fresh)) {
            return new WP_Error(
                'headless_fluentcart_payment_not_confirmed',
                __('Stripe has not taken this payment yet. Send the shopper to the payment page again, or ask again shortly.', 'headless-fluentcart'),
                ['status' => 402]
            );
        }
        return $fresh;
    }

    /**
     * Only Stripe's own checkout pages are handed to the outside site to send the shopper to.
     */
    public static function isStripeUrl(string $url): bool
    {
        return wp_parse_url($url, PHP_URL_SCHEME) === 'https' && wp_parse_url($url, PHP_URL_HOST) === 'checkout.stripe.com';
    }

    private static function isPaid(Order $order): bool
    {
        // Refunded orders were paid first, as the order view counts them.
        return in_array($order->payment_status, [Status::PAYMENT_PAID, Status::PAYMENT_AUTHORIZED, Status::PAYMENT_PARTIALLY_REFUNDED, Status::PAYMENT_REFUNDED], true);
    }

    private static function modeOf(OrderTransaction $transaction): string
    {
        return $transaction->payment_mode === 'test' ? 'test' : 'live';
    }

    private static function chargeOf(Order $order): ?OrderTransaction
    {
        return OrderTransaction::query()
            ->where('order_id', $order->id)
            ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
            ->orderBy('id', 'DESC')
            ->first();
    }
}
