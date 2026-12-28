<?php

namespace HeadlessFluentCart\Checkout;

use FluentCart\Api\CurrencySettings;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\API\API;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\PayPal;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\PayPalSettingsBase;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\Processor;
use FluentCart\Framework\Support\Arr;
use WP_Error;

/**
 * PayPal for an outside site: what FluentCart made at PayPal for the order (a PayPal order, a billing plan for a
 * subscription, or a setup token to save the buyer's PayPal for a free trial), shown with PayPal's own buttons on the
 * outside site, then confirmed through FluentCart's own PayPal code, which asks PayPal and takes the money itself.
 */
final class PayPalPayments
{
    /**
     * The payment step for the outside site, from FluentCart's answer when the order was placed.
     *
     * @param array<string, mixed> $gateway
     * @return array<string, mixed>
     */
    public static function nextStep(Order $order, array $gateway): array
    {
        if (Arr::get($gateway, 'nextAction') !== 'paypal') {
            return ['type' => 'none'];
        }
        $transaction = self::chargeOf($order);
        if (!$transaction) {
            return ['type' => 'none'];
        }

        $response = (array) Arr::get($gateway, 'response', []);
        if (!empty($response['planId'])) {
            return self::subscriptionStep($transaction, (string) $response['planId'], (string) Arr::get($response, 'brandName', ''));
        }
        if (!empty($response['setupTokenId'])) {
            return self::setupStep((string) $response['setupTokenId']);
        }
        if (!empty($response['paypalOrderId'])) {
            return self::orderStep($transaction, (string) $response['paypalOrderId']);
        }
        return ['type' => 'none'];
    }

    /**
     * The payment step again, for an order whose checkout answer never reached the outside site.
     *
     * @return array<string, mixed>
     */
    public static function resumeStep(Order $order): array
    {
        if (in_array($order->payment_status, [Status::PAYMENT_PAID, Status::PAYMENT_AUTHORIZED], true)) {
            return ['type' => 'none'];
        }
        $transaction = self::chargeOf($order);
        if (!$transaction || $transaction->status === Status::TRANSACTION_SUCCEEDED) {
            return ['type' => 'none'];
        }

        $meta = (array) ($transaction->meta ?? []);
        $subscription = self::subscriptionOf($transaction);
        if ($subscription && (string) $subscription->vendor_plan_id !== '' && (string) $subscription->vendor_subscription_id === '') {
            return self::subscriptionStep($transaction, (string) $subscription->vendor_plan_id, (new PayPalSettingsBase())->getBrandName([
                'order'        => $order,
                'subscription' => $subscription,
            ]));
        }
        if (!empty($meta['paypal_setup_token_id'])) {
            return self::setupStep((string) $meta['paypal_setup_token_id']);
        }
        if (!empty($meta['paypal_order_id'])) {
            return self::orderStep($transaction, (string) $meta['paypal_order_id']);
        }
        return ['type' => 'none'];
    }

    /**
     * After the buyer approves in PayPal's buttons: FluentCart asks PayPal, checks the approval belongs to this
     * order's payment, takes the money (or activates the subscription, or saves the buyer's PayPal for a trial) and
     * records it. Exactly one of the ids is sent, as the buttons give it.
     *
     * @param array{paypal_order_id?: string, paypal_subscription_id?: string, paypal_setup_token?: string} $ids
     * @return Order|WP_Error the order as it stands after the check
     */
    public static function confirm(Order $order, array $ids)
    {
        $transaction = self::chargeOf($order);
        if (!$transaction) {
            return new WP_Error('headless_fluentcart_no_payment', __('This order has no payment to confirm.', 'headless-fluentcart'), ['status' => 409]);
        }

        $orderId = (string) ($ids['paypal_order_id'] ?? '');
        $subscriptionId = (string) ($ids['paypal_subscription_id'] ?? '');
        $setupToken = (string) ($ids['paypal_setup_token'] ?? '');

        if ($subscriptionId !== '') {
            if (!self::isPayPalId($subscriptionId)) {
                return self::badId();
            }
            $result = (new PayPal())->confirmSubscription($subscriptionId, (string) $transaction->uuid);
        } elseif ($setupToken !== '') {
            if (!self::isPayPalId($setupToken)) {
                return self::badId();
            }
            $result = self::confirmSetup($transaction, $setupToken);
        } elseif ($orderId !== '') {
            if (!self::isPayPalId($orderId)) {
                return self::badId();
            }
            // FluentCart looks the payment up by the PayPal order's own reference, so a PayPal order made for
            // another order would confirm that one and leave this one unpaid: refuse it here instead.
            $stored = (string) Arr::get((array) ($transaction->meta ?? []), 'paypal_order_id', '');
            $result = $stored !== '' && $stored !== $orderId
                ? ['code' => 422, 'body' => ['message' => __('That PayPal approval does not belong to this order.', 'headless-fluentcart')]]
                : (new PayPal())->confirmSinglePayment($orderId, (string) $transaction->uuid);
        } else {
            return new WP_Error('headless_fluentcart_paypal_id', __('Send the PayPal order, subscription or setup token id the buttons gave back.', 'headless-fluentcart'), ['status' => 400]);
        }

        $fresh = Order::query()->find($order->id);
        $code = (int) ($result['code'] ?? 500);
        if ($code >= 400) {
            // A second confirm of a payment already recorded is an answer, not a failure.
            if ($fresh && in_array($fresh->payment_status, [Status::PAYMENT_PAID, Status::PAYMENT_AUTHORIZED], true)) {
                return $fresh;
            }
            return new WP_Error(
                'headless_fluentcart_payment_not_confirmed',
                (string) Arr::get($result, 'body.message', __('The payment could not be confirmed.', 'headless-fluentcart')),
                ['status' => 402]
            );
        }
        return $fresh ?: new WP_Error('headless_fluentcart_order_missing', __('The order could not be found.', 'headless-fluentcart'), ['status' => 404]);
    }

    /**
     * The shop's PayPal client id, for PayPal's JavaScript SDK on the outside site.
     */
    public static function clientId(): string
    {
        return (string) (new PayPalSettingsBase())->getPublicKey();
    }

    /**
     * PayPal's JavaScript SDK address for this step: capture in the shop's currency, or vault for a subscription.
     *
     * @param array<string, string> $query
     */
    private static function sdkUrl(array $query): string
    {
        $url = add_query_arg(array_merge(['client-id' => self::clientId()], $query), 'https://www.paypal.com/sdk/js');
        // FluentCart's own filter for its PayPal SDK address, so the outside site loads what FluentCart's checkout would.
        return (string) apply_filters('fluent_cart/payments/paypal_sdk_src', $url, []); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
    }

    /**
     * @return array<string, mixed>
     */
    private static function orderStep(OrderTransaction $transaction, string $paypalOrderId): array
    {
        $currency = strtoupper((string) $transaction->currency);
        return [
            'type'            => 'paypal',
            'flow'            => 'order',
            'paypal_order_id' => $paypalOrderId,
            'client_id'       => self::clientId(),
            'sdk_url'         => self::sdkUrl(['currency' => $currency, 'intent' => 'capture']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function subscriptionStep(OrderTransaction $transaction, string $planId, string $brandName): array
    {
        $subscription = self::subscriptionOf($transaction);
        return [
            'type'       => 'paypal',
            'flow'       => 'subscription',
            'plan_id'    => $planId,
            // PayPal's subscription must carry this, so FluentCart can tie it to the order.
            'custom_id'  => $subscription ? (string) $subscription->uuid : '',
            'brand_name' => $brandName,
            'client_id'  => self::clientId(),
            'sdk_url'    => self::sdkUrl(['vault' => 'true', 'intent' => 'subscription']),
        ];
    }

    /**
     * A free trial where the shop bills renewals itself: the buyer's PayPal is saved with a setup token, which
     * PayPal's buttons need a fresh user id token for.
     *
     * @return array<string, mixed>
     */
    private static function setupStep(string $setupTokenId): array
    {
        $idToken = API::getUserIdToken();
        return [
            'type'           => 'paypal',
            'flow'           => 'setup',
            'setup_token_id' => $setupTokenId,
            'user_id_token'  => is_wp_error($idToken) ? '' : (string) $idToken,
            'client_id'      => self::clientId(),
            'sdk_url'        => self::sdkUrl(['currency' => strtoupper((string) CurrencySettings::get('currency')), 'intent' => 'capture']),
        ];
    }

    /**
     * FluentCart's own vault confirmation, which its AJAX action wraps: the setup token must be the one stored on this
     * order's payment, checked again under FluentCart's lock.
     *
     * @return array{code: int, body: array<string, mixed>}
     */
    private static function confirmSetup(OrderTransaction $transaction, string $setupToken): array
    {
        $stored = static fn (OrderTransaction $t): string => (string) Arr::get((array) ($t->meta ?? []), 'paypal_setup_token_id', '');
        if ($stored($transaction) !== $setupToken) {
            return ['code' => 422, 'body' => ['message' => __('That PayPal approval does not belong to this order.', 'headless-fluentcart')]];
        }
        if (!Processor::acquireVaultTransactionLock((string) $transaction->uuid)) {
            return ['code' => 409, 'body' => ['message' => __('The payment is already being confirmed. Try again in a moment.', 'headless-fluentcart')]];
        }
        try {
            $fresh = OrderTransaction::query()->find($transaction->id);
            if (!$fresh || $stored($fresh) !== $setupToken) {
                $result = new WP_Error('stale_setup_token', __('This PayPal approval is no longer valid. Please try again.', 'headless-fluentcart'));
            } else {
                $result = (new Processor())->confirmVaultSetup($fresh, $setupToken);
            }
        } finally {
            Processor::releaseVaultTransactionLock((string) $transaction->uuid);
        }
        if (is_wp_error($result)) {
            return ['code' => 422, 'body' => ['message' => $result->get_error_message()]];
        }
        return ['code' => 200, 'body' => []];
    }

    private static function chargeOf(Order $order): ?OrderTransaction
    {
        return OrderTransaction::query()
            ->where('order_id', $order->id)
            ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
            ->orderBy('id', 'DESC')
            ->first();
    }

    private static function subscriptionOf(OrderTransaction $transaction): ?Subscription
    {
        return $transaction->subscription_id ? Subscription::query()->find($transaction->subscription_id) : null;
    }

    public static function isPayPalId(string $id): bool
    {
        return (bool) preg_match('/\A[A-Za-z0-9_-]{6,64}\z/', $id);
    }

    private static function badId(): WP_Error
    {
        return new WP_Error('headless_fluentcart_paypal_id', __('That is not a PayPal id.', 'headless-fluentcart'), ['status' => 400]);
    }
}
