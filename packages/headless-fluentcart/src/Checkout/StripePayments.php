<?php

namespace HeadlessFluentCart\Checkout;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\API\API;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Confirmations;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\StripeHelper;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\StripeSettingsBase;
use FluentCart\Framework\Support\Arr;
use WP_Error;

/**
 * Stripe for an outside site: the PaymentIntent FluentCart made for the order, and its confirmation through
 * FluentCart's own Stripe code, which checks the intent with Stripe before it marks anything paid.
 */
final class StripePayments
{
    private const SETUP_INTENT_META = '_headless_fluentcart_setup_intent';

    public const MARK_PAID_FILTER = 'headless_fluentcart_mark_paid_by_stripe_intent';

    public static function register(): void
    {
        add_filter(self::MARK_PAID_FILTER, [self::class, 'markPaidFilter'], 10, 3);
    }

    /**
     * For other plugins, without depending on this class:
     * apply_filters('headless_fluentcart_mark_paid_by_stripe_intent', null, $order, 'pi_...') gives back the order,
     * or a WP_Error saying why the intent cannot pay it.
     *
     * @param mixed $result
     * @param mixed $order
     * @param mixed $intentId
     * @return mixed
     */
    public static function markPaidFilter($result, $order, $intentId)
    {
        if (!$order instanceof Order || !is_string($intentId)) {
            return $result;
        }
        return self::markPaidByIntent($order, $intentId);
    }

    /**
     * The payment step for the outside site, from FluentCart's answer when the order was placed.
     *
     * @param array<string, mixed> $gateway
     * @return array<string, mixed>
     */
    public static function nextStep(Order $order, array $gateway): array
    {
        if (in_array($order->payment_status, [Status::PAYMENT_PAID, Status::PAYMENT_AUTHORIZED], true)) {
            return ['type' => 'none'];
        }

        if (Arr::get($gateway, 'nextAction') !== 'stripe') {
            $instructions = '';
            if ($order->payment_method === 'offline_payment') {
                $instructions = __('Pay as the store explains; the order waits until the store marks it paid.', 'headless-fluentcart');
            }
            return ['type' => 'none', 'instructions' => $instructions];
        }

        if (Arr::get($gateway, 'actionName') === 'redirect') {
            return ['type' => 'redirect', 'url' => (string) Arr::get($gateway, 'payment_args.checkout_url', '')];
        }

        $subscription = (array) Arr::get($gateway, 'payment_args.vendor_subscription_info', []);
        if ($subscription) {
            $secret = (string) Arr::get($subscription, 'clientSecret', '');
            $kind = Arr::get($subscription, 'type') === 'setup' ? 'setup' : 'payment';
        } else {
            $secret = (string) Arr::get($gateway, 'response.client_secret', '');
            $kind = strpos((string) Arr::get($gateway, 'response.id', ''), 'seti_') === 0 ? 'setup' : 'payment';
        }

        $intentId = self::intentIdOf($secret);
        if ($kind === 'setup' && $intentId !== '') {
            // FluentCart forgets a setup intent once it is confirmed; keep it so a repeated confirm can be checked.
            $order->updateMeta(self::SETUP_INTENT_META, $intentId);
        }

        return [
            'type'            => 'stripe',
            'intent_type'     => $kind,
            'client_secret'   => $secret,
            'intent_id'       => $intentId,
            'publishable_key' => self::publishableKey(),
        ];
    }

    /**
     * The payment step again, for an order whose checkout answer never reached the outside site: the intent
     * FluentCart made for it is read back from Stripe, so the browser can still confirm it.
     *
     * @return array<string, mixed>
     */
    public static function resumeStep(Order $order): array
    {
        if ($order->payment_method !== 'stripe' || in_array($order->payment_status, [Status::PAYMENT_PAID, Status::PAYMENT_AUTHORIZED], true)) {
            return self::nextStep($order, []);
        }

        $transaction = OrderTransaction::query()
            ->where('order_id', $order->id)
            ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
            ->orderBy('id', 'DESC')
            ->first();
        $intentId = $transaction ? (string) $transaction->vendor_charge_id : '';
        if (!preg_match('/\A(pi|seti)_[A-Za-z0-9]+\z/', $intentId)) {
            $intentId = (string) $order->getMeta(self::SETUP_INTENT_META, '');
        }
        if (!preg_match('/\A(pi|seti)_[A-Za-z0-9]+\z/', $intentId)) {
            return ['type' => 'none'];
        }

        $setup = strpos($intentId, 'seti_') === 0;
        $intent = (new API())->getStripeObject(($setup ? 'setup_intents/' : 'payment_intents/') . $intentId);
        $secret = is_wp_error($intent) ? '' : (string) Arr::get((array) $intent, 'client_secret', '');
        if ($secret === '') {
            return ['type' => 'none'];
        }

        return [
            'type'            => 'stripe',
            'intent_type'     => $setup ? 'setup' : 'payment',
            'client_secret'   => $secret,
            'intent_id'       => $intentId,
            'publishable_key' => self::publishableKey(),
        ];
    }

    /**
     * After Stripe.js confirms the payment in the browser: FluentCart asks Stripe for the intent and records the
     * payment when Stripe says it succeeded. Stripe's webhook records it too, so a missed call is not lost.
     *
     * @return Order|WP_Error the order as it stands after the check
     */
    public static function confirm(Order $order, string $intentId)
    {
        if (!preg_match('/\A(pi|seti)_[A-Za-z0-9]+\z/', $intentId)) {
            return new WP_Error('headless_fluentcart_intent', __('That is not a Stripe payment id.', 'headless-fluentcart'), ['status' => 400]);
        }

        $transaction = self::transactionOf($order, $intentId);
        if (!$transaction) {
            return new WP_Error('headless_fluentcart_intent', __('That payment does not belong to this order.', 'headless-fluentcart'), ['status' => 404]);
        }

        // FluentCart lets go of a setup intent once it has confirmed it, so a second call for the setup intent this
        // order was given only reads the order back. Its paid field says what FluentCart recorded.
        if (strpos($intentId, 'seti_') === 0 && (string) $transaction->vendor_charge_id !== $intentId) {
            if ((string) $order->getMeta(self::SETUP_INTENT_META, '') !== $intentId) {
                return new WP_Error('headless_fluentcart_intent', __('That payment does not belong to this order.', 'headless-fluentcart'), ['status' => 404]);
            }
            return $order;
        }

        $result = (new Confirmations())->confirmIntent($intentId, (string) $transaction->uuid);
        $order = Order::query()->find($order->id);
        if ((int) ($result['code'] ?? 500) >= 400) {
            return new WP_Error(
                'headless_fluentcart_payment_not_confirmed',
                (string) Arr::get($result, 'body.message', __('The payment could not be confirmed.', 'headless-fluentcart')),
                ['status' => 402, 'transaction_status' => Arr::get($result, 'body.transaction_status')]
            );
        }
        return $order ?: new WP_Error('headless_fluentcart_order_missing', __('The order could not be found.', 'headless-fluentcart'), ['status' => 404]);
    }

    /**
     * Marks an order paid by a PaymentIntent made outside FluentCart's checkout, for example one an AI assistant's
     * checkout created from a Stripe shared payment token. The intent must have succeeded on this store's Stripe
     * account for exactly the order's amount and currency, and not already pay another order. The intent FluentCart
     * made for the order, if any, is cancelled so it can never be charged as well; when Stripe already took that one,
     * the order is left as it is and the answer says so.
     *
     * @return Order|WP_Error
     */
    public static function markPaidByIntent(Order $order, string $intentId)
    {
        if (!preg_match('/\Api_[A-Za-z0-9]+\z/', $intentId)) {
            return new WP_Error('headless_fluentcart_intent', __('That is not a Stripe PaymentIntent id.', 'headless-fluentcart'), ['status' => 400]);
        }
        if ($order->payment_method !== 'stripe') {
            return new WP_Error('headless_fluentcart_not_stripe', __('This order is not paid with Stripe.', 'headless-fluentcart'), ['status' => 409]);
        }

        $transaction = OrderTransaction::query()
            ->where('order_id', $order->id)
            ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
            ->orderBy('id', 'DESC')
            ->first();
        if (!$transaction) {
            return new WP_Error('headless_fluentcart_no_payment', __('This order has no payment to record.', 'headless-fluentcart'), ['status' => 409]);
        }
        if ($transaction->status === Status::TRANSACTION_SUCCEEDED) {
            return (string) $transaction->vendor_charge_id === $intentId
                ? $order
                : new WP_Error('headless_fluentcart_already_paid', __('This order is already paid.', 'headless-fluentcart'), ['status' => 409]);
        }

        $usedElsewhere = OrderTransaction::query()
            ->where('vendor_charge_id', $intentId)
            ->where('id', '!=', $transaction->id)
            ->exists();
        if ($usedElsewhere) {
            return new WP_Error('headless_fluentcart_intent_used', __('That payment already pays another order.', 'headless-fluentcart'), ['status' => 409]);
        }

        $intent = (new API())->getStripeObject('payment_intents/' . $intentId);
        if (is_wp_error($intent)) {
            return new WP_Error('headless_fluentcart_stripe', $intent->get_error_message(), ['status' => 502]);
        }

        // FluentCart keeps cents; Stripe counts zero-decimal currencies in whole units.
        $amount = (int) $transaction->total;
        if (StripeHelper::isZeroDecimal((string) $transaction->currency)) {
            $amount = (int) round($amount / 100);
        }
        $problem = self::intentProblem((array) $intent, $amount, (string) $transaction->currency);
        if ($problem !== '') {
            return new WP_Error('headless_fluentcart_intent_mismatch', $problem, ['status' => 409]);
        }

        $previous = (string) $transaction->vendor_charge_id;
        if ($previous !== '' && $previous !== $intentId && strpos($previous, 'pi_') === 0) {
            $released = self::releaseIntent($previous);
            if (is_wp_error($released)) {
                return $released;
            }
        }

        $transaction->update(['vendor_charge_id' => $intentId]);
        return self::confirm($order, $intentId);
    }

    /**
     * Why an outside intent cannot pay this charge, or '' when it can. $amount is in Stripe's units.
     *
     * @param array<string, mixed> $intent
     */
    public static function intentProblem(array $intent, int $amount, string $currency): string
    {
        if (($intent['object'] ?? '') !== 'payment_intent') {
            return __('Stripe did not answer with a PaymentIntent.', 'headless-fluentcart');
        }
        if (($intent['status'] ?? '') !== 'succeeded') {
            return __('The payment has not succeeded in Stripe.', 'headless-fluentcart');
        }
        if (strtolower((string) ($intent['currency'] ?? '')) !== strtolower($currency)) {
            return __('The payment is in another currency than the order.', 'headless-fluentcart');
        }
        $received = (int) ($intent['amount_received'] ?? $intent['amount'] ?? 0);
        if ($received !== $amount) {
            return __('The payment is not for the order total.', 'headless-fluentcart');
        }
        return '';
    }

    /**
     * Makes sure the intent FluentCart made for the order can never be charged: cancels it, or refuses when Stripe
     * already took that payment (the buyer would then have paid twice, which needs a person to refund one).
     *
     * @return true|WP_Error
     */
    private static function releaseIntent(string $intentId)
    {
        $api = new API();
        $intent = $api->getStripeObject('payment_intents/' . $intentId);
        if (is_wp_error($intent)) {
            return new WP_Error('headless_fluentcart_stripe', $intent->get_error_message(), ['status' => 502]);
        }

        $status = (string) Arr::get((array) $intent, 'status', '');
        if ($status === 'canceled') {
            return true;
        }
        if (in_array($status, ['succeeded', 'processing', 'requires_capture'], true)) {
            return new WP_Error(
                'headless_fluentcart_paid_twice',
                __('Stripe already took the payment FluentCart made for this order, so the order is not moved to the other payment. Refund one of the two in Stripe.', 'headless-fluentcart'),
                ['status' => 409, 'intent_id' => $intentId]
            );
        }

        $canceled = $api->createStripeObject('payment_intents/' . $intentId . '/cancel');
        if (is_wp_error($canceled) || Arr::get((array) $canceled, 'status') !== 'canceled') {
            return new WP_Error(
                'headless_fluentcart_cancel_failed',
                __('The payment FluentCart made for this order could not be cancelled in Stripe, so the order keeps it.', 'headless-fluentcart'),
                ['status' => 502, 'intent_id' => $intentId]
            );
        }
        return true;
    }

    public static function intentIdOf(string $clientSecret): string
    {
        $position = strpos($clientSecret, '_secret_');
        return $position === false ? '' : substr($clientSecret, 0, $position);
    }

    private static function transactionOf(Order $order, string $intentId): ?OrderTransaction
    {
        $query = OrderTransaction::query()->where('order_id', $order->id);
        if (strpos($intentId, 'seti_') === 0) {
            // A setup intent (a free trial) is confirmed by the transaction FluentCart handed out with it.
            return $query->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)->orderBy('id', 'DESC')->first();
        }
        return $query->where('vendor_charge_id', $intentId)->first();
    }

    /**
     * The shop's Stripe publishable key, for Stripe.js on the outside site.
     */
    public static function publishableKey(): string
    {
        return (string) (new StripeSettingsBase())->getPublicKey();
    }
}
