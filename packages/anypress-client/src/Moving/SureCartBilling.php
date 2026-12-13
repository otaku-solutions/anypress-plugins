<?php

namespace AnyPressClient\Moving;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;

/**
 * SureCart's subscriptions into FluentCart, the SureCart switch's billing part.
 *
 * SureCart runs its subscriptions itself: it charges the customer's saved card on each renewal date through the
 * store's payment processor. So each one comes across as a FluentCart subscription that FluentCart bills itself, due
 * on SureCart's next renewal date. When SureCart saved the card in Stripe and FluentCart's Stripe is connected to that
 * same Stripe account, FluentCart's own SystemChargeService turns it into an automatic one (as FluentCart's own
 * WooCommerce migrator does with Woo's Stripe cards): FluentCart charges the saved card off-session on that date,
 * without the customer doing anything. Otherwise it stays "pay by invoice" and FluentCart emails a payment link.
 *
 * Nothing is charged or changed in SureCart or Stripe here; the saved card is only looked up in Stripe, through
 * FluentCart's own Stripe API class with FluentCart's keys.
 */
class SureCartBilling
{
    /** SureCart subscriptions that still bill. */
    public const STATUSES = ['active', 'trialing', 'past_due'];

    private string $mode;
    private array $counts = ['stripe' => 0, 'invoice' => 0];
    /** SureCart subscriptions paid by invoice, by id. */
    private array $by_invoice = [];

    public function __construct(string $mode)
    {
        $this->mode = $mode;
    }

    /** FluentCart can bill subscriptions itself and its Stripe is on with a secret key for this mode. */
    public static function stripe_ready(string $mode): bool
    {
        if (!class_exists('FluentCart\App\Modules\PaymentMethods\StripeGateway\StripeSettingsBase')) {
            return false;
        }
        // Older FluentCart releases have no store-billed subscriptions.
        if (!method_exists('\FluentCart\App\Modules\Subscriptions\Services\SystemChargeService', 'promoteToSystem')) {
            return false;
        }
        $settings = new \FluentCart\App\Modules\PaymentMethods\StripeGateway\StripeSettingsBase();

        return $settings->isActive() && (string) $settings->getApiKey($mode) !== '';
    }

    /** How many subscriptions charge a saved Stripe card, and how many are paid by invoice. */
    public function counts(): array
    {
        return $this->counts;
    }

    /** The SureCart subscriptions paid by invoice, as FluentCart can't charge their saved payment method. */
    public function by_invoice(): array
    {
        return $this->by_invoice;
    }

    /**
     * Makes the FluentCart subscription for a SureCart one (and its first order when $first_order is 0), then switches it
     * to charging the saved Stripe card when it can. $tax is SureCart's tax on it (SureCartImport::renewal_tax()): each
     * renewal carries the same rate, on top of the price or included in it. Returns the FluentCart subscription's id.
     *
     * Each record is written into $state and saved ($save) as soon as it exists, so undo finds it even when a later
     * write fails.
     */
    public function carry(array $item, int $customer, int $first_order, string $interval, array &$state, callable $save, array $tax = []): int
    {
        $price = (array) ($item['price'] ?? []);
        $quantity = max(1, (int) ($item['quantity'] ?? 1));
        // A pay-what-you-want price bills the amount agreed on the subscription, not the price's own.
        $unit = !empty($price['ad_hoc']) && is_numeric($item['ad_hoc_amount'] ?? null) ? (int) $item['ad_hoc_amount'] : (int) ($price['amount'] ?? 0);
        $amount = $unit * $quantity;
        // FluentCart charges recurring_total; recurring_tax_total is the tax in it (as FluentCart's checkout stores them).
        $rate = (float) ($tax['rate'] ?? 0);
        $inclusive = !empty($tax['inclusive']);
        $tax_total = $rate > 0 ? (int) round($inclusive ? $amount * $rate / (1 + $rate) : $amount * $rate) : 0;
        $currency = strtoupper((string) ($item['currency'] ?? ($price['currency'] ?? 'usd')));
        $started = SureCartImport::date($item['created_at'] ?? null, gmdate('Y-m-d H:i:s'));
        $product = (int) ($state['products'][(string) ($price['product'] ?? '')] ?? 0);
        $variation = (int) ($state['variations'][(string) ($price['id'] ?? '')] ?? 0);
        $title = $product ? get_the_title($product) : (string) ($price['name'] ?? 'SureCart subscription');
        $made_order = 0;
        $parent = $first_order;
        if (!$parent) {
            // SureCart's first order wasn't among the paid ones (made through its API, or free): a record of it.
            $order = Order::create([
                'status' => 'completed',
                'type' => 'subscription',
                'fulfillment_type' => 'digital',
                'customer_id' => $customer,
                'payment_method' => 'stripe',
                'payment_method_title' => 'SureCart',
                'payment_status' => 'paid',
                'currency' => $currency,
                'subtotal' => 0,
                'total_amount' => 0,
                'total_paid' => 0,
                'mode' => $this->mode,
                'tax_behavior' => $inclusive ? 2 : ($tax_total > 0 ? 1 : 0),
                'completed_at' => $started,
                'created_at' => $started,
                'note' => sprintf('SureCart subscription %s', (string) $item['id']),
                'config' => ['surecart_subscription_id' => (string) $item['id']],
            ]);
            $made_order = (int) $order->id;
            $parent = $made_order;
            $state['orders'][] = $made_order;
            $state['records'][] = $made_order;
            $save();
        }
        if (!OrderItem::where('order_id', $parent)->where('payment_type', 'subscription')->exists()) {
            OrderItem::create([
                'order_id' => $parent,
                'post_id' => $product,
                'object_id' => $variation,
                'post_title' => $title,
                'title' => (string) ($price['name'] ?? ''),
                'fulfillment_type' => 'digital',
                'payment_type' => 'subscription',
                'quantity' => $quantity,
                'unit_price' => $unit,
                'subtotal' => $made_order ? 0 : $amount,
                'line_total' => $made_order ? 0 : $amount,
                'other_info' => ['payment_type' => 'subscription', 'repeat_interval' => $interval],
            ]);
        }
        $trialing = ($item['status'] ?? '') === 'trialing';
        $next = SureCartImport::date($trialing ? ($item['trial_end_at'] ?? $item['current_period_end_at'] ?? null) : ($item['current_period_end_at'] ?? null));
        $paid = $trialing ? 0 : 1;
        $remaining = $item['remaining_period_count'] ?? null;
        $subscription = Subscription::create([
            'customer_id' => $customer,
            'parent_order_id' => $parent,
            'product_id' => $product,
            'variation_id' => $variation,
            'item_name' => $title,
            'currency' => $currency,
            'quantity' => $quantity,
            'billing_interval' => $interval,
            'signup_fee' => 0,
            'recurring_amount' => $amount,
            'recurring_tax_total' => $tax_total,
            'recurring_total' => $inclusive ? $amount : $amount + $tax_total,
            'bill_times' => is_numeric($remaining) ? $paid + (int) $remaining : 0,
            'bill_count' => $paid,
            'collection_method' => 'manual',
            'trial_days' => $trialing ? max(0, (int) ($price['trial_duration_days'] ?? 0)) : 0,
            'trial_ends_at' => $trialing ? $next : null,
            'next_billing_date' => $next !== '' ? $next : null,
            'vendor_customer_id' => '',
            'vendor_subscription_id' => '',
            'current_payment_method' => 'stripe',
            'status' => (string) $item['status'],
            'config' => ['surecart_subscription_id' => (string) $item['id'], 'migrated_from' => 'surecart'],
        ]);
        $state['subscriptions'][] = (int) $subscription->id;
        $save();
        OrderTransaction::where('order_id', $parent)->update(['subscription_id' => (int) $subscription->id]);

        $card = $this->stripe_card((array) ($item['payment_method'] ?? []));
        if ($card && \FluentCart\App\Modules\Subscriptions\Services\SystemChargeService::promoteToSystem($subscription, $card['method'], $card['customer'], 'stripe')) {
            $this->counts['stripe']++;
        } else {
            $this->counts['invoice']++;
            $this->by_invoice[] = (string) $item['id'];
        }

        return (int) $subscription->id;
    }

    /**
     * The saved card behind a SureCart payment method, when SureCart saved it in Stripe and FluentCart's Stripe can
     * see it (same Stripe account): ['method' => FluentCart's active_payment_method, 'customer' => Stripe customer id].
     */
    private function stripe_card(array $method): ?array
    {
        $id = (string) ($method['external_payment_method_id'] ?? '');
        if (($method['processor_type'] ?? '') !== 'stripe' || strpos($id, 'pm_') !== 0 || !self::stripe_ready($this->mode)) {
            return null;
        }
        $found = (new \FluentCart\App\Modules\PaymentMethods\StripeGateway\API\API())->getStripeObject('payment_methods/' . rawurlencode($id), [], $this->mode);
        if (is_wp_error($found) || empty($found['customer']) || !is_string($found['customer'])) {
            return null;
        }
        $card = (array) ($found['card'] ?? []);
        $details = array_filter([
            'type' => 'card',
            'payment_method_id' => $id,
            'brand' => (string) ($card['brand'] ?? ''),
            'last4' => (string) ($card['last4'] ?? ''),
            'exp_month' => isset($card['exp_month']) ? (int) $card['exp_month'] : null,
            'exp_year' => isset($card['exp_year']) ? (int) $card['exp_year'] : null,
        ], fn ($value) => $value !== null && $value !== '');

        return [
            'method' => ['method' => 'stripe', 'type' => 'card', 'vendor_method_id' => $id, 'details' => $details],
            'customer' => (string) $found['customer'],
        ];
    }

    /**
     * Takes out what the switch made: subscriptions, orders with their items and payments, customers it made and its
     * products. A subscription FluentCart has already renewed is kept, with its first order, customer and product:
     * those renewals are real payments, and undo never deletes them. $kept_ids gets the ids of the subscriptions kept
     * (in a dry run too).
     */
    public static function remove(array $state, bool $dry_run, string $kept_option, string $source_key = 'surecart_subscription_id', ?array &$kept_ids = null): array
    {
        $subscriptions = array_map('intval', (array) ($state['subscriptions'] ?? []));
        $orders = array_map('intval', (array) ($state['orders'] ?? []));
        $customers = array_map('intval', array_values((array) ($state['customers'] ?? [])));
        $products = array_map('intval', array_values((array) ($state['products'] ?? [])));
        $keep = ['subscriptions' => [], 'orders' => [], 'customers' => [], 'products' => []];
        // Only a paid renewal FluentCart recorded since counts (not one the switch brought across): an open renewal
        // invoice FluentCart made ahead of the due date goes with its order.
        $renewed = $orders ? Order::whereIn('parent_id', $orders)->whereNotIn('id', $orders)->where('type', 'renewal')->whereIn('payment_status', ['paid', 'partially_refunded', 'refunded'])->pluck('parent_id')->all() : [];
        if ($renewed) {
            foreach (Subscription::whereIn('id', $subscriptions ?: [0])->whereIn('parent_order_id', $renewed)->get() as $subscription) {
                $keep['subscriptions'][] = (int) $subscription->id;
                $keep['orders'][] = (int) $subscription->parent_order_id;
                $keep['customers'][] = (int) $subscription->customer_id;
                $keep['products'][] = (int) $subscription->product_id;
            }
        }
        // A kept subscription keeps its earlier renewals the switch brought across too, and every order whose payment
        // is tied to it (FluentCart counts its payments from those).
        if ($keep['orders']) {
            $keep['orders'] = array_merge($keep['orders'], array_map('intval', Order::whereIn('parent_id', $keep['orders'])->pluck('id')->all()), array_map('intval', OrderTransaction::whereIn('subscription_id', $keep['subscriptions'])->pluck('order_id')->all()));
        }
        $subscriptions = array_values(array_diff($subscriptions, $keep['subscriptions']));
        $orders = array_values(array_diff($orders, $keep['orders']));
        if ($orders) {
            $orders = array_values(array_unique(array_merge($orders, array_map('intval', Order::whereIn('parent_id', $orders)->where('type', 'renewal')->pluck('id')->all()))));
        }
        // A customer with an order or subscription the switch didn't make stays.
        $customers = array_values(array_filter(array_diff($customers, $keep['customers']), fn ($id) => !Order::where('customer_id', $id)->whereNotIn('id', $orders ?: [0])->exists()));
        // A product a subscription outside this undo uses (one an earlier undo kept, reused by this run) stays too.
        $products = array_values(array_filter(array_diff($products, $keep['products']), fn ($id) => !Subscription::where('product_id', $id)->whereNotIn('id', $subscriptions ?: [0])->exists()));
        // FluentCart won't delete a product with an order on hold or processing (a checkout made since the switch).
        // Stop before anything changes, so undo can run again once those orders are dealt with.
        if ($products) {
            $open = array_diff(array_map('intval', Order::query()->whereIn('status', ['on-hold', 'processing'])->pluck('id')->toArray()), $orders);
            if ($open && OrderItem::query()->whereIn('post_id', $products)->whereIn('order_id', $open)->exists()) {
                throw new \RuntimeException(esc_html__('A product this switch made has an order on hold or processing in FluentCart. Complete or cancel that order, then undo again.', 'anypress-client'));
            }
        }
        $removed = [
            'products' => count(array_filter($products, fn ($id) => get_post($id) !== null)),
            'customers' => $customers ? Customer::whereIn('id', $customers)->count() : 0,
            'orders' => $orders ? Order::whereIn('id', $orders)->count() : 0,
            'subscriptions' => $subscriptions ? Subscription::whereIn('id', $subscriptions)->count() : 0,
            'kept' => count($keep['subscriptions']),
        ];
        $kept_ids = $keep['subscriptions'];
        if ($dry_run) {
            return $removed;
        }
        // The subscriptions kept, by mode and the source's subscription id (in config, under $source_key), so running
        // the switch again doesn't make them twice.
        if ($keep['subscriptions']) {
            $kept = (array) get_option($kept_option, []);
            foreach (Subscription::whereIn('id', $keep['subscriptions'])->get() as $subscription) {
                $kept[(string) ($state['mode'] ?? 'live') . ':' . (string) ($subscription->config[$source_key] ?? '')] = (int) $subscription->id;
            }
            update_option($kept_option, $kept, false);
        }
        if ($subscriptions) {
            \FluentCart\App\Models\SubscriptionMeta::whereIn('subscription_id', $subscriptions)->delete();
            Subscription::whereIn('id', $subscriptions)->delete();
        }
        if ($orders) {
            \FluentCart\App\Models\OrderOperation::whereIn('order_id', $orders)->delete();
            \FluentCart\App\Models\OrderMeta::whereIn('order_id', $orders)->delete();
            OrderTransaction::whereIn('order_id', $orders)->delete();
            OrderItem::whereIn('order_id', $orders)->delete();
            Order::whereIn('id', $orders)->delete();
        }
        if ($customers) {
            Customer::whereIn('id', $customers)->delete();
        }
        $refused = [];
        foreach ($products as $id) {
            if (get_post($id) !== null && is_wp_error(\FluentCart\Api\Resource\ProductResource::delete($id))) {
                $refused[] = $id;
            }
        }
        // The undo record stays (NativeImport keeps it on this error), so Undo can run again for these products.
        if ($refused) {
            /* translators: %s: a list of FluentCart product ids. */
            throw new \RuntimeException(esc_html(sprintf(__('Everything else was taken out, but FluentCart would not delete products %s. Undo again to retry them.', 'anypress-client'), implode(', ', $refused))));
        }

        return $removed;
    }
}
