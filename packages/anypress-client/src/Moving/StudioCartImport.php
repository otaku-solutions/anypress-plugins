<?php

namespace AnyPressClient\Moving;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;

/**
 * A StudioCart shop into FluentCart. StudioCart keeps its products, orders and subscriptions as WordPress posts
 * (sc_product, sc_order, sc_subscription) with their details in post meta named "_sc_" plus the field, so this reads
 * them with WordPress's own functions and works with StudioCart switched off. Its products and payment plans become
 * draft FluentCart products (one variation per plan), its buyers FluentCart customers, its paid orders FluentCart
 * orders with their payment and any refund, and its Stripe subscriptions FluentCart subscriptions.
 *
 * StudioCart bills subscriptions through Stripe Billing: Stripe holds the subscription and charges on its own schedule.
 * So, as the MemberPress switch does, each one gets a FluentCart subscription with the same Stripe subscription id, and
 * FluentCart's Stripe webhook records each renewal Stripe charges. Nothing is charged or changed in Stripe. PayPal and
 * other gateways' subscriptions stay in StudioCart. FluentCart's own models write everything; StudioCart is only read.
 *
 * Mode picks StudioCart's live or test orders. Undo deletes only what the switch made, except a subscription
 * FluentCart has already recorded a renewal for.
 */
class StudioCartImport extends NativeImport
{
    /** StudioCart's subscription statuses that are still billing. */
    public const STATUSES = ['active', 'trialing', 'past_due'];
    /** StudioCart's order statuses that were paid (refunded ones were paid first). */
    private const PAID = ['paid', 'completed', 'refunded'];
    /** StudioCart's billing periods, as FluentCart's intervals: [interval, frequency] => interval. */
    private const INTERVALS = [
        'day:1' => 'daily',
        'week:1' => 'weekly',
        'month:1' => 'monthly',
        'month:3' => 'quarterly',
        'month:6' => 'half_yearly',
        'month:12' => 'yearly',
        'year:1' => 'yearly',
    ];

    private string $mode = 'live';

    public function key(): string
    {
        return 'studiocart';
    }

    public function target_name(): string
    {
        return 'FluentCart';
    }

    protected function target_file(): string
    {
        return 'fluent-cart/fluent-cart.php';
    }

    protected function target_version(): string
    {
        return defined('FLUENTCART_VERSION') && class_exists(Subscription::class) ? (string) FLUENTCART_VERSION : '';
    }

    public function inputs(): array
    {
        return [
            'mode' => [
                'type' => 'string',
                'enum' => ['live', 'test'],
                'default' => 'live',
                'description' => 'Which StudioCart orders to bring across: "live" (real orders, the default) or "test" (orders placed in StudioCart\'s test mode, to try the switch).',
            ],
        ];
    }

    public function configure(array $input): void
    {
        $this->mode = ($input['mode'] ?? 'live') === 'test' ? 'test' : 'live';
    }

    protected function sources(): array
    {
        if (!self::present()) {
            return ['studiocart' => ['name' => 'StudioCart', 'found' => false, 'counts' => []]];
        }
        $counts = [
            'products' => count(self::posts('sc_product', ['publish', 'draft', 'private'])),
            'customers' => count($this->emails()),
            'orders' => count($this->orders()),
            'subscriptions' => count($this->subscriptions()),
        ];

        return ['studiocart' => ['name' => 'StudioCart', 'found' => (bool) array_filter($counts), 'counts' => array_filter($counts) ? $counts : []]];
    }

    protected function target_counts(): array
    {
        if ($this->target_version() === '') {
            return ['products' => 0, 'customers' => 0, 'orders' => 0, 'subscriptions' => 0];
        }

        return [
            'products' => (int) (wp_count_posts('fluent-products')->publish ?? 0) + (int) (wp_count_posts('fluent-products')->draft ?? 0),
            'customers' => (int) Customer::query()->count(),
            // Without the records of a subscription's first order the switch makes when StudioCart had no paid one.
            'orders' => (int) Order::query()->whereIn('type', ['payment', 'subscription'])->whereNotIn('id', array_map('intval', (array) ($this->state()['records'] ?? [])) ?: [0])->count(),
            'subscriptions' => (int) Subscription::query()->count(),
        ];
    }

    protected function target_blocker(array $counts): string
    {
        return '';
    }

    protected function target_warnings(): array
    {
        $warnings = [];
        if ($this->mode === 'test') {
            $warnings[] = __('Test mode: StudioCart\'s test orders and subscriptions come across as FluentCart test orders. Undo takes them out before you move the live shop.', 'anypress-client');
        }
        $warnings[] = __('Stripe keeps charging the subscriptions either way. For FluentCart to record those renewals, connect FluentCart\'s Stripe to the same Stripe account StudioCart uses and add FluentCart\'s webhook in Stripe, then switch StudioCart\'s Stripe off so a renewal isn\'t recorded twice.', 'anypress-client');

        return $warnings;
    }

    protected function compare_keys(): array
    {
        return ['products' => 'products', 'customers' => 'customers', 'orders' => 'orders', 'subscriptions' => 'subscriptions'];
    }

    protected function lost(string $source): array
    {
        return [
            __('Coupons, order bumps and upsell offers, checkout pages and their forms, integrations and tax rates stay in StudioCart: set them up again in FluentCart.', 'anypress-client'),
            __('Order bumps bought with an order come across inside its total, not as items of their own.', 'anypress-client'),
            __('Subscriptions paid with PayPal or anything but Stripe stay in StudioCart, which keeps billing them.', 'anypress-client'),
        ];
    }

    protected function import(string $source, array $before): array
    {
        $state = $this->state();
        $state += ['mode' => $this->mode, 'products' => [], 'variations' => [], 'customers' => [], 'orders' => [], 'records' => [], 'subscriptions' => []];
        $save = function () use (&$state) {
            update_option($this->option(), $state, false);
        };
        $skipped = 0;
        $fixed = [];

        // Subscriptions an earlier undo kept (FluentCart had recorded a renewal) keep their product and paid orders:
        // reuse those instead of making them twice.
        $kept = (array) get_option($this->kept_option(), []);
        $reuse = [];
        $firsts = [];
        foreach ($kept as $key => $held) {
            $key = (string) $key;
            $subscription = strpos($key, $this->mode . ':') === 0 ? Subscription::find((int) $held) : null;
            if (!$subscription) {
                continue;
            }
            $source = self::meta((int) substr($key, strlen($this->mode) + 1));
            $reuse[(int) ($source['product_id'] ?? 0)] = (int) $subscription->product_id;
            $firsts[(int) ($source['first_order'] ?? 0)] = (int) $subscription->parent_order_id;
            // Its other paid orders were kept with it too.
            $paid = OrderTransaction::where('subscription_id', (int) $subscription->id)->pluck('order_id')->all();
            foreach (Order::whereIn('id', $paid ?: [0])->get() as $made) {
                $from = (int) ($made->config['studiocart_order_id'] ?? 0);
                if ($from) {
                    $firsts[$from] = (int) $made->id;
                }
            }
        }

        foreach (self::posts('sc_product', ['publish', 'draft', 'private']) as $id) {
            $made = self::product($id, (int) ($reuse[$id] ?? 0));
            if (!$made) {
                $skipped++;
                continue;
            }
            $state['products'][$id] = $made['product'];
            $state['variations'] += $made['variations'];
            $save();
        }

        $orders = [];
        $bills = [];
        foreach ($this->orders() as $id) {
            if (!empty($firsts[$id])) {
                $orders[$id] = $firsts[$id];
                continue;
            }
            $meta = self::meta($id);
            $customer = self::customer($meta, $state);
            $save();
            if (!$customer) {
                $skipped++;
                continue;
            }
            $orders[$id] = $this->order($id, $meta, $customer, $state, $save);
            $paid_for = (int) ($meta['subscription_id'] ?? 0);
            if ($paid_for) {
                $bills[$paid_for][] = $orders[$id];
            }
        }

        $retained = 0;
        $carried = 0;
        foreach ($this->subscriptions() as $id) {
            $meta = self::meta($id);
            $interval = self::interval((string) ($meta['sub_interval'] ?? ''), (int) ($meta['sub_frequency'] ?? 1));
            if (self::stripe_id($meta) === '') {
                $skipped++;
                /* translators: %d: a StudioCart subscription id. */
                $fixed[] = sprintf(__('StudioCart subscription %d isn\'t billed through Stripe, so it stays in StudioCart.', 'anypress-client'), $id);
                continue;
            }
            if ($interval === '') {
                $skipped++;
                /* translators: 1: a StudioCart subscription id, 2: its billing period, such as "2 week". */
                $fixed[] = sprintf(__('StudioCart subscription %1$d bills every %2$s, which FluentCart has no interval for, so it stays in StudioCart.', 'anypress-client'), $id, (int) ($meta['sub_frequency'] ?? 1) . ' ' . (string) ($meta['sub_interval'] ?? ''));
                continue;
            }
            $customer = self::customer($meta, $state);
            $save();
            if (!$customer) {
                $skipped++;
                continue;
            }
            $held = (int) ($kept[$this->mode . ':' . $id] ?? 0);
            if ($held && Subscription::find($held)) {
                $retained++;
                continue;
            }
            $this->carry($id, $meta, $customer, (int) ($orders[(int) ($meta['first_order'] ?? 0)] ?? 0), (array) ($bills[$id] ?? []), $interval, $state, $save);
            $carried++;
        }
        if ($carried) {
            /* translators: %d: a number of subscriptions. */
            $fixed[] = sprintf(__('%d Stripe subscriptions came across with their Stripe subscription id: Stripe goes on charging them, and FluentCart records each renewal once its Stripe is connected to the same account.', 'anypress-client'), $carried);
        }
        if ($retained) {
            /* translators: %d: a number of subscriptions. */
            $fixed[] = sprintf(__('%d subscriptions were already in FluentCart (kept by an earlier undo after a renewal), so they weren\'t made again.', 'anypress-client'), $retained);
        }
        foreach (array_unique(array_values($state['customers'])) as $id) {
            $made = Customer::find((int) $id);
            if ($made) {
                $made->recountStat();
            }
        }

        return ['mode' => $this->mode, 'products' => $state['products'], 'variations' => $state['variations'], 'customers' => $state['customers'], 'orders' => $state['orders'], 'records' => $state['records'], 'subscriptions' => $state['subscriptions'], 'skipped' => $skipped, 'fixed' => $fixed];
    }

    protected function remove(array $state, bool $dry_run): array
    {
        if ($this->target_version() === '') {
            return ['products' => 0, 'customers' => 0, 'orders' => 0, 'subscriptions' => 0, 'kept' => 0];
        }

        return SureCartBilling::remove($state, $dry_run, $this->kept_option(), 'studiocart_subscription_id');
    }

    /** Where undo remembers the subscriptions it kept, by mode and StudioCart id. */
    private function kept_option(): string
    {
        return $this->option() . '_kept';
    }

    /** FluentCart's interval for a StudioCart billing period ('month', 1 => 'monthly'), or '' when it has none. */
    public static function interval(string $interval, int $frequency): string
    {
        return self::INTERVALS[strtolower($interval) . ':' . max(1, $frequency)] ?? '';
    }

    /** A StudioCart amount (a decimal such as "49.00") in cents. */
    public static function cents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /** A StudioCart time (a Unix time or a date) as a UTC date for FluentCart, or $fallback. */
    public static function date($time, string $fallback = ''): string
    {
        if (is_numeric($time) && (int) $time > 0) {
            return gmdate('Y-m-d H:i:s', (int) $time);
        }
        $parsed = is_string($time) && $time !== '' ? strtotime($time) : false;

        return $parsed ? gmdate('Y-m-d H:i:s', $parsed) : $fallback;
    }

    /**
     * The ids of a StudioCart post type's posts in these statuses, oldest first. WordPress only queries statuses it
     * knows, and StudioCart registers its own ("paid", "active"...) only while it is on, so they are registered here
     * for this request when it is off.
     */
    /**
     * Whether this site has StudioCart data to move: StudioCart is active, or its orders, subscriptions or products are
     * still there with it switched off (wp_count_posts() can't tell then: it answers nothing for a post type that isn't
     * registered).
     */
    public static function present(): bool
    {
        return defined('NCS_CART_VERSION') || self::posts('sc_order', self::PAID, 1) !== [] || self::posts('sc_subscription', self::STATUSES, 1) !== [] || self::posts('sc_product', ['publish', 'draft', 'private'], 1) !== [];
    }

    private static function posts(string $type, array $statuses, int $limit = -1): array
    {
        foreach ($statuses as $status) {
            if (!get_post_status_object($status)) {
                register_post_status($status, ['internal' => true]);
            }
        }

        return array_map('intval', get_posts([
            'post_type' => $type,
            'post_status' => $statuses,
            'numberposts' => $limit,
            'orderby' => 'ID',
            'order' => 'ASC',
            'fields' => 'ids',
        ]));
    }

    /** A StudioCart post's "_sc_" meta, without the prefix, each value unserialized. */
    private static function meta(int $id): array
    {
        $meta = [];
        foreach ((array) get_post_meta($id) as $key => $values) {
            if (strpos((string) $key, '_sc_') === 0) {
                $meta[substr((string) $key, 4)] = maybe_unserialize($values[0] ?? '');
            }
        }
        $meta['status'] = (string) get_post_status($id);

        return $meta;
    }

    /** Whether a StudioCart order or subscription belongs to this mode (StudioCart leaves it blank on live ones). */
    private function in_mode(int $id): bool
    {
        $mode = (string) get_post_meta($id, '_sc_gateway_mode', true);

        return ($mode === 'test' ? 'test' : 'live') === $this->mode;
    }

    /** Paid StudioCart orders of this mode. */
    private function orders(): array
    {
        return array_values(array_filter(self::posts('sc_order', self::PAID), [$this, 'in_mode']));
    }

    /** StudioCart subscriptions of this mode that are still billing. */
    private function subscriptions(): array
    {
        return array_values(array_filter(self::posts('sc_subscription', self::STATUSES), [$this, 'in_mode']));
    }

    /**
     * A StudioCart subscription's Stripe subscription id, or '' when it isn't billed through Stripe. StudioCart keeps it
     * in "subscription_id" (older versions also in "stripe_subscription_id"); before Stripe answers that holds a
     * placeholder, so only a "sub_" id counts.
     */
    public static function stripe_id(array $meta): string
    {
        if (!in_array((string) ($meta['pay_method'] ?? 'stripe'), ['stripe', ''], true)) {
            return '';
        }
        foreach (['stripe_subscription_id', 'subscription_id'] as $key) {
            $id = (string) ($meta[$key] ?? '');
            if (strpos($id, 'sub_') === 0) {
                return $id;
            }
        }

        return '';
    }

    /** The emails of this mode's buyers and subscribers. */
    private function emails(): array
    {
        $emails = [];
        $stripe = array_filter($this->subscriptions(), static fn (int $id): bool => self::stripe_id(self::meta($id)) !== '');
        foreach (array_merge($this->orders(), $stripe) as $id) {
            $email = sanitize_email((string) get_post_meta($id, '_sc_email', true));
            if ($email !== '') {
                $emails[strtolower($email)] = true;
            }
        }

        return array_keys($emails);
    }

    /**
     * A draft FluentCart product for a StudioCart product and its payment plans, made by FluentCart's own bulk insert.
     *
     * @return array{product: int, variations: array<string, int>}|null
     */
    public static function product(int $id, int $existing = 0): ?array
    {
        $variants = [];
        $ids = [];
        foreach ((array) get_post_meta($id, '_sc_pay_options', true) as $plan) {
            $plan = (array) $plan;
            $type = (string) ($plan['product_type'] ?? '');
            $recurring = $type === 'recurring';
            $interval = $recurring ? self::interval((string) ($plan['interval'] ?? ''), (int) ($plan['frequency'] ?? 1)) : '';
            if ($recurring && $interval === '') {
                continue;
            }
            $installments = (int) ($plan['installments'] ?? 0);
            $fee = self::cents($plan['sign_up_fee'] ?? 0);
            $info = $recurring
                ? array_filter([
                    'payment_type' => 'subscription',
                    'repeat_interval' => $interval,
                    'times' => $installments > 1 ? $installments : '',
                    'trial_days' => min(365, (int) ($plan['trial_days'] ?? 0)) ?: '',
                    'manage_setup_fee' => $fee > 0 ? 'yes' : 'no',
                    'signup_fee' => $fee > 0 ? $fee : null,
                    'signup_fee_name' => $fee > 0 ? __('Sign-up fee', 'anypress-client') : null,
                ], fn ($value) => $value !== null)
                : ['payment_type' => 'onetime'];
            $variants[] = [
                'variation_title' => (string) ($plan['option_name'] ?? '') ?: ($recurring ? ucfirst(str_replace('_', ' ', $interval)) : __('One payment', 'anypress-client')),
                'item_price' => $type === 'free' ? 0 : self::cents($plan['price'] ?? 0),
                'other_info' => $info,
            ];
            $ids[] = $id . ':' . (string) ($plan['option_id'] ?? count($ids));
        }
        if (!$variants) {
            return null;
        }
        if ($existing && get_post($existing)) {
            // The plans' variations as this switch made them, by plan, so a plan StudioCart has moved since still
            // finds its own variation.
            $made = array_map('intval', (array) get_post_meta($existing, '_studiocart_variations', true));

            return ['product' => $existing, 'variations' => $made ?: self::variations($existing, $ids)];
        }
        $result = (new \FluentCart\App\Services\BulkProductInsertService())->insertChunk([[
            '_cid' => 'studiocart',
            'post_title' => (string) get_the_title($id) ?: 'StudioCart product',
            'post_content' => (string) get_post_field('post_content', $id),
            'post_status' => 'draft',
            'detail' => ['fulfillment_type' => 'digital', 'variation_type' => count($variants) > 1 ? 'simple_variations' : 'simple'],
            'variants' => $variants,
        ]]);
        $made = (int) ($result['created'][0]['id'] ?? 0);
        if (!$made) {
            return null;
        }
        update_post_meta($made, '_studiocart_product_id', $id);
        $variations = self::variations($made, $ids);
        update_post_meta($made, '_studiocart_variations', $variations);

        return ['product' => $made, 'variations' => $variations];
    }

    /**
     * A FluentCart product's variations by the StudioCart plans they were made from, in the order they were made.
     *
     * @param array<int, string> $ids The plans' keys, in order.
     * @return array<string, int>
     */
    private static function variations(int $product, array $ids): array
    {
        $variations = [];
        foreach (\FluentCart\App\Models\ProductVariation::where('post_id', $product)->orderBy('serial_index')->orderBy('id')->get() as $index => $variation) {
            if (isset($ids[$index])) {
                $variations[$ids[$index]] = (int) $variation->id;
            }
        }

        return $variations;
    }

    /**
     * The FluentCart customer for a StudioCart order or subscription's buyer: one with the same email if there is one,
     * else a new one linked to the WordPress user with that email (remembered for undo).
     */
    public static function customer(array $meta, array &$state): int
    {
        $email = sanitize_email((string) ($meta['email'] ?? ''));
        if ($email === '') {
            return 0;
        }
        $key = strtolower($email);
        if (isset($state['customers'][$key])) {
            return (int) $state['customers'][$key];
        }
        $found = Customer::where('email', $email)->first();
        if ($found) {
            return (int) $found->id;
        }
        $user = get_user_by('email', $email);
        $made = Customer::create([
            'user_id' => $user ? (int) $user->ID : null,
            'email' => $email,
            'first_name' => (string) ($meta['first_name'] ?? ($meta['firstname'] ?? '')),
            'last_name' => (string) ($meta['last_name'] ?? ($meta['lastname'] ?? '')),
            'status' => 'active',
            'country' => (string) ($meta['country'] ?? ''),
            'city' => (string) ($meta['city'] ?? ''),
            'state' => (string) ($meta['state'] ?? ''),
            'postcode' => (string) ($meta['zip'] ?? ''),
        ]);
        $state['customers'][$key] = (int) $made->id;

        return (int) $made->id;
    }

    /** The refunded amount of a StudioCart order, in cents: its refund log, or all of it when it is marked refunded. */
    private static function refunded(array $meta, int $total): int
    {
        $refunded = 0;
        foreach ((array) ($meta['refund_log'] ?? []) as $refund) {
            $refunded += self::cents(((array) $refund)['amount'] ?? 0);
        }
        if (!$refunded && ($meta['status'] ?? '') === 'refunded') {
            $refunded = $total;
        }

        return min($total, $refunded);
    }

    /** One paid StudioCart order as a FluentCart order with its item, its payment and any refund. */
    private function order(int $id, array $meta, int $customer, array &$state, callable $save): int
    {
        $product = (int) ($meta['product_id'] ?? 0);
        $variation = (int) ($state['variations'][$product . ':' . (string) ($meta['option_id'] ?? '')] ?? 0);
        $recurring = (int) ($meta['subscription_id'] ?? 0) > 0;
        $total = self::cents($meta['amount'] ?? 0);
        $tax = self::cents($meta['tax_amount'] ?? 0);
        $shipping = self::cents($meta['shipping_amount'] ?? 0);
        $subtotal = max(0, $total - $tax - $shipping);
        $refunded = self::refunded($meta, $total);
        $date = (string) get_post_field('post_date_gmt', $id) ?: gmdate('Y-m-d H:i:s');
        $stripe = ($meta['pay_method'] ?? '') === 'stripe';
        $currency = strtoupper((string) ($meta['currency'] ?? '') ?: 'USD');
        $title = (string) ($meta['item_name'] ?? '') ?: (string) ($meta['product_name'] ?? '') ?: get_the_title($id);
        $made = Order::create([
            'status' => 'completed',
            'type' => $recurring ? 'subscription' : 'payment',
            'fulfillment_type' => 'digital',
            'customer_id' => $customer,
            'payment_method' => $stripe ? 'stripe' : 'offline_payment',
            'payment_method_title' => $stripe ? 'Stripe' : 'StudioCart',
            'payment_status' => $refunded >= $total && $total > 0 ? 'refunded' : ($refunded > 0 ? 'partially_refunded' : 'paid'),
            'currency' => $currency,
            'subtotal' => $subtotal,
            'shipping_total' => $shipping,
            'tax_total' => $tax,
            'total_amount' => $total,
            'total_paid' => $total,
            'total_refund' => $refunded,
            'mode' => $this->mode,
            'completed_at' => $date,
            'created_at' => $date,
            'note' => sprintf('StudioCart order %d', $id),
            'config' => ['studiocart_order_id' => $id],
        ]);
        $state['orders'][] = (int) $made->id;
        $save();
        $quantity = max(1, (int) ($meta['quantity'] ?? 1));
        OrderItem::create([
            'order_id' => (int) $made->id,
            'post_id' => (int) ($state['products'][$product] ?? 0),
            'object_id' => $variation,
            'post_title' => isset($state['products'][$product]) ? get_the_title((int) $state['products'][$product]) : $title,
            'title' => $title,
            'fulfillment_type' => 'digital',
            'payment_type' => $recurring ? 'subscription' : 'onetime',
            'quantity' => $quantity,
            'unit_price' => (int) round($subtotal / $quantity),
            'subtotal' => $subtotal,
            'tax_amount' => $tax,
            'line_total' => $total,
            'other_info' => ['studiocart_order_id' => $id],
        ]);
        if ($total > 0) {
            OrderTransaction::create([
                'order_id' => (int) $made->id,
                'order_type' => $recurring ? 'subscription' : 'payment',
                'vendor_charge_id' => (string) ($meta['transaction_id'] ?? ''),
                'payment_method' => $stripe ? 'stripe' : 'offline_payment',
                'payment_mode' => $this->mode,
                'payment_method_type' => $stripe ? 'card' : (string) ($meta['pay_method'] ?? ''),
                'currency' => $currency,
                'transaction_type' => 'charge',
                'status' => 'succeeded',
                'total' => $total,
                'created_at' => $date,
                'meta' => ['studiocart_order_id' => $id],
            ]);
        }

        return (int) $made->id;
    }

    /**
     * A StudioCart Stripe subscription as a FluentCart subscription with the same Stripe subscription id, on its first
     * order (or on a record of it made here when that order wasn't among the paid ones). $bills are the FluentCart orders
     * made from its paid StudioCart orders: their payments are tied to it, as FluentCart counts its payments from them.
     */
    private function carry(int $id, array $meta, int $customer, int $first, array $bills, string $interval, array &$state, callable $save): void
    {
        $product = (int) ($meta['product_id'] ?? 0);
        $variation = (int) ($state['variations'][$product . ':' . (string) ($meta['option_id'] ?? '')] ?? 0);
        $quantity = max(1, (int) ($meta['quantity'] ?? 1));
        $amount = self::cents($meta['sub_amount'] ?? 0);
        $tax = self::cents($meta['tax_amount'] ?? 0);
        $currency = strtoupper((string) ($meta['currency'] ?? '') ?: 'USD');
        $title = (string) ($meta['sub_item_name'] ?? '') ?: (string) ($meta['item_name'] ?? '') ?: (string) ($meta['product_name'] ?? '') ?: get_the_title($id);
        $started = (string) get_post_field('post_date_gmt', $id) ?: gmdate('Y-m-d H:i:s');
        $paid = $first > 0;
        if (!$first) {
            $record = Order::create([
                'status' => 'completed',
                'type' => 'subscription',
                'fulfillment_type' => 'digital',
                'customer_id' => $customer,
                'payment_method' => 'stripe',
                'payment_method_title' => 'Stripe',
                'payment_status' => 'paid',
                'currency' => $currency,
                'subtotal' => $amount,
                'tax_total' => $tax,
                'total_amount' => $amount + $tax,
                'total_paid' => 0,
                'mode' => $this->mode,
                'completed_at' => $started,
                'created_at' => $started,
                'note' => sprintf('StudioCart subscription %d (%s)', $id, self::stripe_id($meta)),
                'config' => ['studiocart_subscription_id' => $id],
            ]);
            $first = (int) $record->id;
            $state['orders'][] = $first;
            $state['records'][] = $first;
            $save();
            OrderItem::create([
                'order_id' => $first,
                'post_id' => (int) ($state['products'][$product] ?? 0),
                'object_id' => $variation,
                'post_title' => $title,
                'title' => $title,
                'fulfillment_type' => 'digital',
                'payment_type' => 'subscription',
                'quantity' => $quantity,
                'unit_price' => (int) round($amount / $quantity),
                'subtotal' => $amount,
                'tax_amount' => $tax,
                'line_total' => $amount + $tax,
                'other_info' => ['payment_type' => 'subscription', 'repeat_interval' => $interval],
            ]);
        }
        $installments = (int) ($meta['sub_installments'] ?? 0);
        $status = in_array($meta['status'] ?? '', ['trialing', 'past_due'], true) ? (string) $meta['status'] : 'active';
        $trialing = $status === 'trialing';
        $subscription = Subscription::create([
            'customer_id' => $customer,
            'parent_order_id' => $first,
            'product_id' => (int) ($state['products'][$product] ?? 0),
            'variation_id' => $variation,
            'item_name' => $title,
            'quantity' => $quantity,
            'billing_interval' => $interval,
            'signup_fee' => 0,
            'recurring_amount' => $amount,
            'recurring_tax_total' => $tax,
            'recurring_total' => $amount + $tax,
            'bill_times' => $installments > 1 ? $installments : 0,
            'bill_count' => max($paid ? 1 : 0, count($bills)),
            'collection_method' => 'automatic',
            'trial_days' => $trialing ? (int) ($meta['free_trial_days'] ?? 0) : 0,
            'next_billing_date' => self::date($meta['sub_next_bill_date'] ?? null) ?: null,
            'vendor_customer_id' => (string) ($meta['stripe_customer_id'] ?? '') ?: (string) ($meta['customer_id'] ?? '') ?: (string) ($meta['sub_customer_id'] ?? ''),
            'vendor_plan_id' => '',
            'vendor_subscription_id' => self::stripe_id($meta),
            'current_payment_method' => 'stripe',
            'status' => $status,
            'config' => ['studiocart_subscription_id' => $id, 'currency' => $currency, 'migrated_from' => 'studiocart'],
        ]);
        $state['subscriptions'][] = (int) $subscription->id;
        $save();
        if ($bills) {
            OrderTransaction::whereIn('order_id', $bills)->update(['subscription_id' => (int) $subscription->id]);
        }
    }
}
