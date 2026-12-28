<?php

namespace HeadlessFluentCart;

use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;
use HeadlessFluentCart\Checkout\OrderView;

/**
 * Tells the outside site about orders and subscriptions, at the address in Settings. Each webhook is a JSON POST
 * signed with the shared secret: the Headless-FluentCart-Signature header is "t=<unix time>,v1=<hex HMAC-SHA256 of
 * '<t>.<body>'>". It is sent in the background after FluentCart's own event, and tried again later when the site does
 * not answer with a 2xx.
 */
final class Webhooks
{
    public const SEND_HOOK = 'headless_fluentcart_send_webhook';
    public const SIGNATURE_HEADER = 'Headless-FluentCart-Signature';
    public const RETRY_DELAYS = [60, 300, 1800, 7200, 21600];

    /**
     * FluentCart's events and the webhook each one sends.
     */
    private const EVENTS = [
        'fluent_cart/order_created'                  => 'order.created',
        'fluent_cart/order_paid'                     => 'order.paid',
        'fluent_cart/order_refunded'                 => 'order.refunded',
        'fluent_cart/order_canceled'                 => 'order.canceled',
        'fluent_cart/subscription_activated'         => 'subscription.updated',
        'fluent_cart/subscription_renewed'           => 'subscription.updated',
        'fluent_cart/subscription_updated'           => 'subscription.updated',
        'fluent_cart/subscription_paused'            => 'subscription.updated',
        'fluent_cart/subscription_resumed'           => 'subscription.updated',
        'fluent_cart/subscription_reactivated'       => 'subscription.updated',
        'fluent_cart/subscription_canceled'          => 'subscription.updated',
        'fluent_cart/subscription_eot'               => 'subscription.updated',
        'fluent_cart/subscription_expired_validity'  => 'subscription.updated',
        'fluent_cart/subscription_renewal_failed'    => 'subscription.updated',
    ];

    public static function register(): void
    {
        foreach (array_keys(self::EVENTS) as $hook) {
            add_action($hook, [self::class, 'onEvent'], 20, 1);
        }
        add_action(self::SEND_HOOK, [self::class, 'deliver'], 10, 1);
    }

    /**
     * @param mixed $data FluentCart's event data
     */
    public static function onEvent($data): void
    {
        $hook = (string) current_action();
        $type = self::EVENTS[$hook] ?? '';
        if ($type === '' || Settings::get()['webhook_url'] === '' || !is_array($data)) {
            return;
        }

        if (strpos($type, 'subscription.') === 0) {
            $subscription = $data['subscription'] ?? null;
            $objectId = $subscription instanceof Subscription ? (int) $subscription->id : 0;
        } else {
            $order = $data['order'] ?? null;
            $objectId = $order instanceof Order ? (int) $order->id : 0;
        }
        if (!$objectId) {
            return;
        }

        self::schedule([
            'id'        => wp_generate_uuid4(),
            'type'      => $type,
            'object_id' => $objectId,
            'created'   => time(),
            'attempt'   => 1,
        ], 0);
    }

    /**
     * Sends one webhook; schedules the next try when the site does not take it.
     *
     * @param mixed $delivery
     */
    public static function deliver($delivery): void
    {
        if (!is_array($delivery) || empty($delivery['type']) || empty($delivery['object_id'])) {
            return;
        }
        $settings = Settings::get();
        if ($settings['webhook_url'] === '' || $settings['webhook_secret'] === '') {
            return;
        }

        $object = self::objectOf((string) $delivery['type'], (int) $delivery['object_id']);
        if ($object === null) {
            return;
        }

        $body = (string) wp_json_encode([
            'id'      => (string) ($delivery['id'] ?? ''),
            'type'    => (string) $delivery['type'],
            'created' => (int) ($delivery['created'] ?? time()),
            'data'    => $object,
        ]);
        $time = time();

        $response = wp_safe_remote_post($settings['webhook_url'], [
            'timeout'     => 10,
            'redirection' => 0,
            'headers'     => [
                'Content-Type'                 => 'application/json',
                'User-Agent'                   => 'Headless FluentCart/' . HEADLESS_FLUENTCART_VERSION,
                'Headless-FluentCart-Event'    => (string) $delivery['type'],
                'Headless-FluentCart-Delivery' => (string) ($delivery['id'] ?? ''),
                self::SIGNATURE_HEADER         => self::signature($body, $settings['webhook_secret'], $time),
            ],
            'body'        => $body,
        ]);

        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            return;
        }

        $attempt = (int) ($delivery['attempt'] ?? 1);
        $delay = self::retryDelay($attempt);
        if ($delay !== null) {
            $delivery['attempt'] = $attempt + 1;
            self::schedule($delivery, $delay);
        }
    }

    /**
     * The signature header for a body, as the outside site checks it.
     */
    public static function signature(string $body, string $secret, int $time): string
    {
        return 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret);
    }

    /**
     * Seconds until the next try after a failed one, or null when the webhook is given up.
     */
    public static function retryDelay(int $attempt): ?int
    {
        return self::RETRY_DELAYS[$attempt - 1] ?? null;
    }

    /**
     * @return array<string, mixed>|null the order or subscription as it is now
     */
    private static function objectOf(string $type, int $id): ?array
    {
        if (strpos($type, 'subscription.') === 0) {
            $subscription = Subscription::query()->find($id);
            if (!$subscription) {
                return null;
            }
            $order = Order::query()->find($subscription->parent_order_id);
            return [
                'subscription' => [
                    'id'                => (string) $subscription->uuid,
                    'status'            => (string) $subscription->status,
                    'name'              => (string) $subscription->item_name,
                    'variation_id'      => (int) $subscription->variation_id,
                    'billing_interval'  => (string) $subscription->billing_interval,
                    'recurring_total'   => (int) $subscription->recurring_total,
                    'currency'          => strtoupper((string) $subscription->currency),
                    'bill_count'        => (int) $subscription->bill_count,
                    'next_billing_date' => (string) $subscription->next_billing_date,
                    'canceled_at'       => (string) $subscription->canceled_at,
                ],
                'order'        => $order ? OrderView::of($order) : null,
            ];
        }

        $order = Order::query()->find($id);
        return $order ? ['order' => OrderView::of($order)] : null;
    }

    /**
     * @param array<string, mixed> $delivery
     */
    private static function schedule(array $delivery, int $delay): void
    {
        // FluentCart ships Action Scheduler; plain WP-Cron is the fallback.
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + $delay, self::SEND_HOOK, [$delivery], 'headless-fluentcart');
            return;
        }
        wp_schedule_single_event(time() + $delay, self::SEND_HOOK, [$delivery]);
    }
}
