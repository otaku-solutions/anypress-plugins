<?php

namespace AnyPressClient\Moving;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;

/**
 * A SureCart store into FluentCart. SureCart keeps its store on its own servers and reads it through its plugin, so
 * this reads it the same way, with SureCart's own PHP models and the connection already saved in SureCart's settings:
 * products and their prices become draft FluentCart products (one variation per price, one-time or subscription),
 * customers become FluentCart customers (linked to the WordPress user with the same email), paid orders come across
 * with their items, payment and any refund, and subscriptions come across with their renewal date (SureCartBilling).
 * FluentCart's own models write it all; SureCart is only read, and nothing is charged or emailed.
 *
 * Mode picks SureCart's live or test data. Undo deletes only what the switch made, except a subscription FluentCart
 * has already renewed.
 */
class SureCartImport extends NativeImport
{
    private const PER_PAGE = 100;
    /** SureCart's billing periods, as FluentCart's intervals: [interval, count] => interval. */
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
    private ?array $counts = null;
    private string $problem = '';

    public function key(): string
    {
        return 'surecart';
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
                'description' => 'Which SureCart data to bring across: "live" (real orders, the default) or "test" (orders placed in SureCart\'s test mode, to try the switch).',
            ],
        ];
    }

    public function configure(array $input): void
    {
        $mode = ($input['mode'] ?? 'live') === 'test' ? 'test' : 'live';
        if ($mode !== $this->mode) {
            $this->mode = $mode;
            $this->counts = null;
        }
    }

    /** SureCart's plugin is active and connected to a SureCart store. */
    public static function surecart_ready(): bool
    {
        return defined('SURECART_PLUGIN_FILE') && class_exists('SureCart\Models\ApiToken') && (string) \SureCart\Models\ApiToken::get() !== '';
    }

    protected function sources(): array
    {
        if ($this->counts === null) {
            $this->counts = [];
            $this->problem = '';
            if (defined('SURECART_PLUGIN_FILE') && !self::surecart_ready()) {
                $this->problem = __('SureCart is active but not connected to a SureCart store. Connect it in SureCart\'s settings first.', 'anypress-client');
            } elseif (self::surecart_ready()) {
                try {
                    $this->counts = [
                        'products' => $this->total('Product', ['archived' => false]),
                        'customers' => $this->total('Customer', ['live_mode' => $this->mode === 'live']),
                        'orders' => $this->total('Order', ['live_mode' => $this->mode === 'live', 'status' => ['paid']]),
                        'subscriptions' => $this->total('Subscription', ['live_mode' => $this->mode === 'live', 'status' => SureCartBilling::STATUSES]),
                    ];
                } catch (\RuntimeException $error) {
                    $this->problem = $error->getMessage();
                    $this->counts = [];
                }
            }
        }

        return ['surecart' => ['name' => 'SureCart', 'found' => (bool) $this->counts, 'counts' => $this->counts]];
    }

    protected function source_problem(): string
    {
        return $this->problem;
    }

    protected function target_counts(): array
    {
        if ($this->target_version() === '') {
            return ['products' => 0, 'customers' => 0, 'orders' => 0, 'subscriptions' => 0];
        }

        return [
            'products' => (int) (wp_count_posts('fluent-products')->publish ?? 0) + (int) (wp_count_posts('fluent-products')->draft ?? 0),
            'customers' => (int) Customer::query()->count(),
            // Without the records of a subscription's first order the switch makes when SureCart had no paid one.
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
            $warnings[] = __('Test mode: SureCart\'s test orders and subscriptions come across as FluentCart test orders. Undo takes them out before you move the live store.', 'anypress-client');
        }
        if (!SureCartBilling::stripe_ready($this->mode)) {
            $warnings[] = __('FluentCart\'s Stripe isn\'t connected for this mode (or this FluentCart release can not bill saved cards itself), so subscriptions come across as "pay by invoice": FluentCart emails a payment link at each renewal. To keep charging saved cards, update FluentCart and connect its Stripe to the same Stripe account SureCart uses before running this.', 'anypress-client');
        }
        $warnings[] = __('SureCart keeps renewing its subscriptions until you stop them. Before the first renewal date FluentCart shows, cancel each subscription in SureCart (at the end of the period, without a refund) or disconnect SureCart\'s payment processor, so nobody is charged twice.', 'anypress-client');

        return $warnings;
    }

    protected function compare_keys(): array
    {
        return ['products' => 'products', 'customers' => 'customers', 'orders' => 'orders', 'subscriptions' => 'subscriptions'];
    }

    protected function lost(string $source): array
    {
        return [
            __('Coupons, order bumps, upsells, affiliates, licences, downloads and shipping settings stay in SureCart: set them up again in FluentCart.', 'anypress-client'),
            __('Product options (such as size or colour) come across as one variation per SureCart price, not as options.', 'anypress-client'),
            __('Product photos and pages built with SureCart\'s blocks stay as they are: add the photos to the FluentCart products and swap the blocks for FluentCart\'s.', 'anypress-client'),
            __('Subscriptions paid with PayPal or anything but a Stripe card come across as "pay by invoice": FluentCart emails a payment link at each renewal.', 'anypress-client'),
        ];
    }

    protected function import(string $source, array $before): array
    {
        $state = $this->state();
        $state += ['mode' => $this->mode, 'products' => [], 'customers' => [], 'orders' => [], 'records' => [], 'subscriptions' => [], 'variations' => [], 'physical' => []];
        $save = function () use (&$state) {
            update_option($this->option(), $state, false);
        };
        $skipped = 0;
        $fixed = [];

        // Products: one FluentCart product per SureCart product, one variation per price.
        $prices = [];
        foreach ($this->each('Price', ['archived' => false]) as $price) {
            $prices[(string) ($price['product'] ?? '')][] = $price;
        }
        foreach ($this->each('Product', ['archived' => false]) as $product) {
            $made = self::product($product, $prices[(string) $product['id']] ?? []);
            if (!$made) {
                $skipped++;
                continue;
            }
            $state['products'][(string) $product['id']] = $made['product'];
            $state['variations'] += $made['variations'];
            if (!empty($product['shipping_enabled'])) {
                $state['physical'][(string) $product['id']] = true;
            }
            $save();
        }

        // Customers of this mode, also those with no paid order or subscription.
        $live = $this->mode === 'live';
        foreach ($this->each('Customer', ['live_mode' => $live]) as $customer) {
            if (!self::customer($customer, [], $state)) {
                $skipped++;
                continue;
            }
            $save();
        }

        // Orders, each with its customer: paid checkouts with their line items, payment and refunds.
        $orders = [];
        foreach ($this->each('Order', ['live_mode' => $live, 'status' => ['paid']], ['checkout', 'checkout.line_items', 'line_item.price', 'checkout.charge', 'checkout.customer', 'checkout.payment_method', 'payment_method.card']) as $order) {
            $checkout = (array) ($order['checkout'] ?? []);
            $customer = self::customer((array) ($checkout['customer'] ?? []), $checkout, $state);
            if (!$customer) {
                $skipped++;
                continue;
            }
            $orders[(string) $order['id']] = $this->order($order, $checkout, $customer, $state, $save);
        }

        // Subscriptions, each on its first order (made here when SureCart's order wasn't among the paid ones).
        $billing = new SureCartBilling($this->mode);
        $kept = (array) get_option($this->kept_option(), []);
        $retained = 0;
        foreach ($this->each('Subscription', ['live_mode' => $live, 'status' => SureCartBilling::STATUSES], ['customer', 'price', 'purchase', 'payment_method', 'payment_method.card']) as $item) {
            $customer = self::customer((array) ($item['customer'] ?? []), [], $state);
            $price = (array) ($item['price'] ?? []);
            $interval = self::interval((string) ($price['recurring_interval'] ?? ''), (int) ($price['recurring_interval_count'] ?? 1));
            if (!$customer || $interval === '') {
                $skipped++;
                if ($interval === '') {
                    /* translators: 1: a SureCart subscription id, 2: its billing period, such as "2 week". */
                    $fixed[] = sprintf(__('SureCart subscription %1$s bills every %2$s, which FluentCart has no interval for, so it stays in SureCart.', 'anypress-client'), (string) $item['id'], (int) ($price['recurring_interval_count'] ?? 1) . ' ' . (string) ($price['recurring_interval'] ?? ''));
                }
                continue;
            }
            // Set to end with its period: FluentCart has no "cancel at period end", so it isn't made to renew.
            if (!empty($item['cancel_at_period_end'])) {
                $skipped++;
                /* translators: 1: a SureCart subscription id, 2: a date. */
                $fixed[] = sprintf(__('SureCart subscription %1$s was set to end on %2$s, so it isn\'t brought across to renew.', 'anypress-client'), (string) $item['id'], self::date($item['current_period_end_at'] ?? null, '?'));
                continue;
            }
            // Kept by an earlier undo because FluentCart had already renewed it: it is billing there already.
            $held = (int) ($kept[$this->mode . ':' . (string) $item['id']] ?? 0);
            if ($held && Subscription::find($held)) {
                $retained++;
                continue;
            }
            $first = (string) ($item['purchase']['initial_order'] ?? '');
            $billing->carry($item, $customer, $orders[$first] ?? 0, $interval, $state, $save);
        }
        if ($retained) {
            /* translators: %d: a number of subscriptions. */
            $fixed[] = sprintf(__('%d subscriptions were already in FluentCart (kept by an earlier undo after a renewal), so they weren\'t made again.', 'anypress-client'), $retained);
        }
        $counts = $billing->counts();
        if ($counts['stripe'] || $counts['invoice']) {
            /* translators: 1: a number of subscriptions charged to a saved card, 2: a number paid by invoice. */
            $fixed[] = sprintf(__('%1$d subscriptions keep charging the customer\'s saved Stripe card; %2$d are paid by invoice (FluentCart emails a payment link at each renewal).', 'anypress-client'), $counts['stripe'], $counts['invoice']);
        }
        foreach (array_unique(array_values($state['customers'])) as $id) {
            $made = Customer::find((int) $id);
            if ($made) {
                $made->recountStat();
            }
        }

        return ['mode' => $this->mode, 'products' => $state['products'], 'variations' => $state['variations'], 'customers' => $state['customers'], 'orders' => $state['orders'], 'records' => $state['records'], 'physical' => $state['physical'], 'subscriptions' => $state['subscriptions'], 'skipped' => $skipped, 'fixed' => $fixed];
    }

    protected function remove(array $state, bool $dry_run): array
    {
        if ($this->target_version() === '') {
            return ['products' => 0, 'customers' => 0, 'orders' => 0, 'subscriptions' => 0, 'kept' => 0];
        }

        return SureCartBilling::remove($state, $dry_run, $this->kept_option());
    }

    /** Where undo remembers the subscriptions it kept, by mode and SureCart id. */
    private function kept_option(): string
    {
        return $this->option() . '_kept';
    }

    /** FluentCart's interval for a SureCart billing period ('month', 1 => 'monthly'), or '' when it has none. */
    public static function interval(string $interval, int $count): string
    {
        return self::INTERVALS[$interval . ':' . max(1, $count)] ?? '';
    }

    /** A Unix time from SureCart as a UTC date for FluentCart, or $fallback. */
    public static function date($time, string $fallback = ''): string
    {
        return is_numeric($time) && (int) $time > 0 ? gmdate('Y-m-d H:i:s', (int) $time) : $fallback;
    }

    /**
     * A draft FluentCart product for a SureCart product and its prices, made by FluentCart's own bulk insert.
     *
     * @return array{product: int, variations: array<string, int>}|null
     */
    public static function product(array $product, array $prices): ?array
    {
        $variants = [];
        $ids = [];
        usort($prices, fn ($a, $b) => (int) ($a['position'] ?? 0) <=> (int) ($b['position'] ?? 0));
        foreach ($prices as $price) {
            $interval = self::interval((string) ($price['recurring_interval'] ?? ''), (int) ($price['recurring_interval_count'] ?? 1));
            $recurring = (string) ($price['recurring_interval'] ?? '') !== '';
            if ($recurring && $interval === '') {
                continue;
            }
            $info = $recurring
                ? array_filter([
                    'payment_type' => 'subscription',
                    'repeat_interval' => $interval,
                    'times' => (int) ($price['recurring_period_count'] ?? 0) ?: '',
                    'trial_days' => min(365, (int) ($price['trial_duration_days'] ?? 0)) ?: '',
                    'manage_setup_fee' => !empty($price['setup_fee_enabled']) ? 'yes' : 'no',
                    'signup_fee' => !empty($price['setup_fee_enabled']) ? (int) ($price['setup_fee_amount'] ?? 0) : null,
                    'signup_fee_name' => !empty($price['setup_fee_enabled']) ? ((string) ($price['setup_fee_name'] ?? '') ?: __('Setup fee', 'anypress-client')) : null,
                ], fn ($value) => $value !== null)
                : ['payment_type' => 'onetime'];
            $amount = (int) ($price['amount'] ?? 0);
            if (!empty($price['ad_hoc'])) {
                $amount = (int) ($price['ad_hoc_min_amount'] ?? $amount);
            }
            $variants[] = [
                'variation_title' => (string) ($price['name'] ?? '') ?: ($recurring ? ucfirst(str_replace('_', ' ', $interval)) : __('One payment', 'anypress-client')),
                'item_price' => $amount,
                'compare_price' => max(0, (int) ($price['scratch_amount'] ?? 0)),
                'other_info' => $info,
            ];
            $ids[] = (string) $price['id'];
        }
        if (!$variants) {
            return null;
        }
        $result = (new \FluentCart\App\Services\BulkProductInsertService())->insertChunk([[
            '_cid' => 'surecart',
            'post_title' => (string) ($product['name'] ?? 'SureCart product'),
            'post_content' => (string) ($product['description'] ?? ''),
            'post_status' => 'draft',
            'detail' => ['fulfillment_type' => !empty($product['shipping_enabled']) ? 'physical' : 'digital', 'variation_type' => count($variants) > 1 ? 'simple_variations' : 'simple'],
            'variants' => $variants,
        ]]);
        $id = (int) ($result['created'][0]['id'] ?? 0);
        if (!$id) {
            return null;
        }
        $variations = [];
        foreach (\FluentCart\App\Models\ProductVariation::where('post_id', $id)->orderBy('serial_index')->orderBy('id')->get() as $index => $variation) {
            if (isset($ids[$index])) {
                $variations[$ids[$index]] = (int) $variation->id;
            }
        }
        update_post_meta($id, '_surecart_product_id', (string) $product['id']);

        return ['product' => $id, 'variations' => $variations];
    }

    /**
     * The FluentCart customer for a SureCart customer (or a checkout's email): one with the same email if there is
     * one, else a new one linked to the WordPress user with that email (remembered for undo).
     */
    public static function customer(array $customer, array $checkout, array &$state): int
    {
        $email = sanitize_email((string) ($customer['email'] ?? ($checkout['email'] ?? '')));
        if ($email === '') {
            return 0;
        }
        if (isset($state['customers'][$email])) {
            return (int) $state['customers'][$email];
        }
        $found = Customer::where('email', $email)->first();
        if ($found) {
            return (int) $found->id;
        }
        $user = get_user_by('email', $email);
        $address = (array) ($customer['billing_address'] ?? ($checkout['billing_address'] ?? []));
        $made = Customer::create([
            'user_id' => $user ? (int) $user->ID : null,
            'email' => $email,
            'first_name' => (string) ($customer['first_name'] ?? ($checkout['first_name'] ?? '')),
            'last_name' => (string) ($customer['last_name'] ?? ($checkout['last_name'] ?? '')),
            'status' => 'active',
            'country' => (string) ($address['country'] ?? ''),
            'city' => (string) ($address['city'] ?? ''),
            'state' => (string) ($address['state'] ?? ''),
            'postcode' => (string) ($address['postal_code'] ?? ''),
        ]);
        $state['customers'][$email] = (int) $made->id;

        return (int) $made->id;
    }

    /** One paid SureCart order as a FluentCart order with its items, its payment and any refund. */
    private function order(array $order, array $checkout, int $customer, array &$state, callable $save): int
    {
        $products = $state['products'];
        $variations = $state['variations'];
        $lines = (array) ($checkout['line_items']['data'] ?? []);
        $physical = fn ($line) => !empty($state['physical'][(string) ($line['price']['product'] ?? '')]);
        $recurring = (bool) array_filter($lines, fn ($line) => (string) ($line['price']['recurring_interval'] ?? '') !== '');
        $currency = strtoupper((string) ($checkout['currency'] ?? 'usd'));
        $total = (int) ($checkout['paid_amount'] ?? ($checkout['total_amount'] ?? 0));
        $refunded = min($total, (int) ($checkout['refunded_amount'] ?? 0));
        $date = self::date($checkout['paid_at'] ?? null, self::date($order['created_at'] ?? null, gmdate('Y-m-d H:i:s')));
        $charge = (array) ($checkout['charge'] ?? []);
        $method = (array) ($checkout['payment_method'] ?? []);
        $stripe = ($method['processor_type'] ?? '') === 'stripe';
        $made = Order::create([
            'status' => 'completed',
            'type' => $recurring ? 'subscription' : 'payment',
            'fulfillment_type' => array_filter($lines, $physical) ? 'physical' : 'digital',
            'customer_id' => $customer,
            'payment_method' => $stripe ? 'stripe' : 'offline_payment',
            'payment_method_title' => $stripe ? 'Stripe' : 'SureCart',
            'payment_status' => $refunded >= $total && $total > 0 ? 'refunded' : ($refunded > 0 ? 'partially_refunded' : 'paid'),
            'currency' => $currency,
            'subtotal' => (int) ($checkout['subtotal_amount'] ?? $total),
            'coupon_discount_total' => (int) ($checkout['discount_amount'] ?? 0),
            'shipping_total' => (int) ($checkout['shipping_amount'] ?? 0),
            'tax_total' => (int) ($checkout['tax_amount'] ?? 0),
            'total_amount' => (int) ($checkout['total_amount'] ?? $total),
            'total_paid' => $total,
            'total_refund' => $refunded,
            'mode' => $this->mode,
            'completed_at' => $date,
            'created_at' => $date,
            'note' => sprintf('SureCart order %s', (string) ($order['number'] ?? $order['id'])),
            'config' => ['surecart_order_id' => (string) $order['id'], 'surecart_checkout_id' => (string) ($checkout['id'] ?? '')],
        ]);
        $state['orders'][] = (int) $made->id;
        $save();
        foreach ($lines as $line) {
            $price = (array) ($line['price'] ?? []);
            $price_id = (string) ($price['id'] ?? '');
            $quantity = max(1, (int) ($line['quantity'] ?? 1));
            $subtotal = (int) ($line['subtotal_amount'] ?? 0);
            OrderItem::create([
                'order_id' => (int) $made->id,
                'post_id' => (int) ($products[(string) ($price['product'] ?? '')] ?? 0),
                'object_id' => (int) ($variations[$price_id] ?? 0),
                'post_title' => isset($products[(string) ($price['product'] ?? '')]) ? get_the_title((int) $products[(string) $price['product']]) : (string) ($price['name'] ?? ''),
                'title' => (string) ($price['name'] ?? ''),
                'fulfillment_type' => $physical($line) ? 'physical' : 'digital',
                'payment_type' => (string) ($price['recurring_interval'] ?? '') !== '' ? 'subscription' : 'onetime',
                'quantity' => $quantity,
                'unit_price' => (int) round($subtotal / $quantity),
                'subtotal' => $subtotal,
                'tax_amount' => (int) ($line['tax_amount'] ?? 0),
                'discount_total' => (int) ($line['discount_amount'] ?? 0),
                'line_total' => (int) ($line['total_amount'] ?? $subtotal),
                'other_info' => ['surecart_line_item' => (string) ($line['id'] ?? '')],
            ]);
        }
        if ($total > 0) {
            OrderTransaction::create([
                'order_id' => (int) $made->id,
                'order_type' => $recurring ? 'subscription' : 'payment',
                'vendor_charge_id' => (string) ($charge['external_charge_id'] ?? '') ?: (string) ($charge['id'] ?? ''),
                'payment_method' => $stripe ? 'stripe' : 'offline_payment',
                'payment_mode' => $this->mode,
                'payment_method_type' => (string) ($method['type'] ?? 'card'),
                'card_last_4' => (string) ($method['card']['last4'] ?? ''),
                'card_brand' => (string) ($method['card']['brand'] ?? ''),
                'currency' => $currency,
                'transaction_type' => 'charge',
                'status' => 'succeeded',
                'total' => $total,
                'created_at' => $date,
                'meta' => ['surecart_charge_id' => (string) ($charge['id'] ?? '')],
            ]);
        }

        return (int) $made->id;
    }

    /** How many records SureCart has for a query, from its first page. */
    private function total(string $model, array $where): int
    {
        $page = $this->page($model, $where, [], 1, 1);

        return (int) ($page->pagination->count ?? 0);
    }

    /** Every record for a query, page by page, as arrays. */
    private function each(string $model, array $where, array $with = []): \Generator
    {
        for ($number = 1; $number <= 10000; $number++) {
            $page = $this->page($model, $where, $with, $number, self::PER_PAGE);
            foreach ((array) ($page->data ?? []) as $item) {
                yield (array) json_decode((string) wp_json_encode($item), true);
            }
            if (count((array) ($page->data ?? [])) < self::PER_PAGE) {
                return;
            }
        }
    }

    /** One page through SureCart's own model, such as \SureCart\Models\Order. */
    private function page(string $model, array $where, array $with, int $number, int $per_page)
    {
        $class = '\\SureCart\\Models\\' . $model;
        $query = $class::where($where);
        if ($with) {
            $query = $query->with($with);
        }
        $page = $query->paginate(['page' => $number, 'per_page' => $per_page]);
        if (is_wp_error($page)) {
            /* translators: 1: what was being read, such as Order, 2: SureCart's error message. */
            throw new \RuntimeException(esc_html(sprintf(__('SureCart could not be read (%1$s): %2$s', 'anypress-client'), $model, $page->get_error_message())));
        }

        return $page;
    }
}
