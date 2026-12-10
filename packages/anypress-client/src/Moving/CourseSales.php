<?php

namespace AnyPressClient\Moving;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderOperation;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\ProductMeta;

/**
 * A course plugin's past sales into FluentCart, so FluentCart's reports (revenue, orders, refunds, top products,
 * customer lifetime value) carry on from the day the courses moved: the course switch's sales part, run when FluentCart
 * is active and the source has paid orders.
 *
 * Each sold course gets a FluentCart product made by FluentCommunity's own paywall flow (its "create product" and "add
 * paywall" routes, the ones behind the course editor's Paywall tab): FluentCommunity links the product to the course
 * with a FluentCart integration feed, so a new purchase enrols the buyer and a refund takes access away, and the
 * course's lock screen offers it. A course that wasn't published gets its product as a draft and no paywall.
 *
 * MemberPress's past payments come through here too (MemberPressSales), with a draft product per membership instead.
 *
 * Each paid order (refunded ones too) becomes a FluentCart order through FluentCart's models, with its original date,
 * amounts, payment method and refunds: a charge transaction, one refund transaction per refund, and the order's
 * operations row marked as already emailed and recorded, so opening its receipt later sends nothing and fires no
 * purchase event. Nothing here goes through checkout, so no email is sent, nobody is enrolled again and no automation
 * starts. Buyers keep their FluentCart customer if they have one, else get a new one; customer totals are recounted.
 *
 * Everything made is recorded in $state['sales'] as it goes, so undo takes out exactly that, even after a failure.
 */
class CourseSales
{
    private const PAYWALL_ROUTE = '/fluent-community/v2/cart';

    public static function fluentcart_active(): bool
    {
        return defined('FLUENTCART_VERSION') && class_exists(Order::class);
    }

    /** The store's currency in FluentCart. */
    private static function store_currency(): string
    {
        return class_exists('\FluentCart\App\Modules\MultiCurrency\Services\BaseCurrency') ? strtoupper((string) \FluentCart\App\Modules\MultiCurrency\Services\BaseCurrency::get()) : '';
    }

    /**
     * Counts for the check: orders that come across and their revenue (paid less refunded, in cents), plus paid orders
     * that stay behind.
     */
    public static function counts(array $sales): array
    {
        $paid = array_sum(array_map(fn ($order) => self::currency($order, $sales) === self::store_currency() ? $order['total'] - $order['refunded'] : 0, $sales['orders']));

        return ['orders' => count($sales['orders']), 'revenue_cents' => (int) $paid, 'orders_left' => (int) $sales['left']];
    }

    /**
     * The currency a sale was made in: its own, else the source's, else the store's. Revenue is only compared in the
     * store's currency, since amounts in different currencies don't add up.
     */
    private static function currency(array $sale, array $sales): string
    {
        foreach ([$sale['currency'] ?? '', $sales['currency'] ?? '', self::store_currency()] as $code) {
            if ((string) $code !== '') {
                return strtoupper((string) $code);
            }
        }

        return '';
    }

    /** Warnings for the check, when the source has sales. */
    public static function warnings(array $sales, string $plugin): array
    {
        if (!$sales['orders']) {
            return [];
        }
        if (!self::fluentcart_active()) {
            /* translators: %s: a plugin name such as Tutor LMS. */
            return [sprintf(__('FluentCart isn\'t active, so %s\'s past sales stay behind. Turn FluentCart on and run this again to bring them into FluentCart\'s reports.', 'anypress-client'), $plugin)];
        }
        $warnings = [sprintf(
            /* translators: 1: a number of orders, 2: a plugin name. */
            _n(
                '%1$d paid order from %2$s comes into FluentCart with its date, amounts and refunds, without emails. Each sold course gets a FluentCart product at its current price, linked to the course, so new buyers are enrolled when they pay.',
                '%1$d paid orders from %2$s come into FluentCart with their dates, amounts and refunds, without emails. Each sold course gets a FluentCart product at its current price, linked to the course, so new buyers are enrolled when they pay.',
                count($sales['orders']),
                'anypress-client'
            ),
            count($sales['orders']),
            $plugin
        )];
        $store = self::store_currency();
        $currencies = array_unique(array_map(fn ($sale) => self::currency($sale, $sales), $sales['orders']));
        foreach ($currencies as $currency) {
            if ($currency === '' || $store === '' || strcasecmp($currency, $store) === 0) {
                continue;
            }
            $warnings[] = sprintf(
                /* translators: 1: a plugin name, 2 and 3: currency codes such as USD. */
                __('%1$s sold in %2$s and FluentCart is set to %3$s. The orders keep %2$s; set FluentCart\'s currency to %2$s first if the reports should add them up with new sales.', 'anypress-client'),
                $plugin,
                $currency,
                $store
            );
        }
        if ($sales['left']) {
            $warnings[] = sprintf(
                /* translators: 1: a number of orders, 2: a plugin name. */
                _n('%1$d paid order is for something other than a course (a subscription plan or a bundle) and stays in %2$s.', '%1$d paid orders are for something other than a course (a subscription plan or a bundle) and stay in %2$s.', (int) $sales['left'], 'anypress-client'),
                (int) $sales['left'],
                $plugin
            );
        }

        return $warnings;
    }

    /** FluentCart's own counts, for the before and after columns. */
    public static function target_counts(): array
    {
        if (!self::fluentcart_active()) {
            return ['orders' => 0, 'revenue_cents' => 0];
        }

        return [
            'orders' => (int) Order::query()->count(),
            'revenue_cents' => (int) Order::query()->where('currency', self::store_currency())->sum('total_paid') - (int) Order::query()->where('currency', self::store_currency())->sum('total_refund'),
        ];
    }

    /**
     * Makes the products, customers and orders.
     *
     * @param array         $courses source course id => ['id' => FluentCommunity course id, 'title', 'description', 'privacy', 'status', 'price' (cents)]
     * @param callable      $save    saves $state
     * @param callable|null $make    for sales of something other than a course (a MemberPress membership): given the
     *                               $courses entry, returns its FluentCart ['product', 'variation', 'shared' => true when
     *                               undo must leave the product, as it belongs to another part of the switch]
     */
    public static function carry(array $sales, array $courses, string $source, array &$state, callable $save, ?callable $make = null): void
    {
        $state['sales'] = ['products' => [], 'customers' => [], 'orders' => [], 'recount' => [], 'no_buyer' => 0];
        foreach ($sales['orders'] as $sale) {
            $items = array_values(array_filter($sale['items'], fn ($item) => isset($courses[$item['course']])));
            if (!$items) {
                continue;
            }
            $customer = self::customer((int) $sale['user_id'], $state, $save);
            if (!$customer) {
                // The buyer's WordPress account is gone, so there is no one to give the order to.
                $state['sales']['no_buyer']++;
                continue;
            }
            foreach ($items as $item) {
                if (isset($state['sales']['products'][$item['course']])) {
                    continue;
                }
                if ($make) {
                    $state['sales']['products'][$item['course']] = $make($courses[$item['course']]) + ['paywall' => false];
                    $save();
                } else {
                    self::product($courses[$item['course']], (int) $item['course'], $state, $save);
                }
            }
            self::order($sale, $items, $customer, self::currency($sale, $sales), $source, $state, $save);
            $state['sales']['recount'][] = $customer;
            $save();
        }
        $state['sales']['recount'] = array_values(array_unique($state['sales']['recount']));
        foreach ($state['sales']['recount'] as $id) {
            $found = Customer::find($id);
            if ($found) {
                $found->recountStat();
            }
        }
        $save();
    }

    /** One order with its items, charge and refunds, recorded for undo before its items are written. */
    private static function order(array $sale, array $items, int $customer, string $currency, string $source, array &$state, callable $save): void
    {
        $products = $state['sales']['products'];
        $refunded = min((int) $sale['refunded'], (int) $sale['total']);
        $payment = $refunded <= 0 ? 'paid' : ($refunded >= (int) $sale['total'] ? 'refunded' : 'partially_refunded');
        $last_refund = $sale['refunds'] ? max(array_column($sale['refunds'], 'date')) : null;
        $refunds = $sale['refunds'];
        $listed = array_sum(array_map(fn ($refund) => (int) $refund['amount'], $refunds));
        if ($refunded > $listed) {
            // The source holds a refunded total without the refund itself: the rest as one refund, on the latest date known.
            $refunds[] = ['amount' => $refunded - $listed, 'date' => $last_refund ?: $sale['date'], 'reason' => __('Refund total from the source, without its own date', 'anypress-client')];
        }
        $order = Order::create([
            'status' => $payment === 'refunded' ? 'canceled' : 'completed',
            'type' => 'payment',
            'fulfillment_type' => 'digital',
            'customer_id' => $customer,
            'payment_method' => $sale['method'],
            'payment_method_title' => $sale['method_title'],
            'payment_status' => $payment,
            'currency' => $currency,
            'subtotal' => (int) $sale['subtotal'],
            'coupon_discount_total' => (int) $sale['discount'],
            'tax_total' => (int) $sale['tax'],
            'total_amount' => (int) $sale['total'],
            'total_paid' => (int) $sale['total'],
            'total_refund' => $refunded,
            'mode' => 'live',
            'completed_at' => $sale['date'],
            'refunded_at' => $refunded > 0 ? ($last_refund ?: $sale['date']) : null,
            'created_at' => $sale['date'],
            'updated_at' => $last_refund ?: $sale['date'],
            /* translators: 1: a plugin name such as Tutor LMS, 2: its order number. */
            'note' => sprintf(__('Moved from %1$s, order #%2$s', 'anypress-client'), $source, $sale['id']),
            'config' => ['moved_from' => $source, 'source_order_id' => $sale['id']],
        ]);
        $order_id = (int) $order->id;
        $state['sales']['orders'][] = $order_id;
        $save();
        // Its receipt has been sent and its sale recorded long ago: opening it now must not fire a purchase event.
        OrderOperation::query()->where('order_id', $order_id)->update(['created_via' => 'migration', 'emails_sent' => 1, 'sales_recorded' => 1]);
        $left = $refunded;
        foreach ($items as $index => $item) {
            $product = $products[$item['course']];
            $line = (int) $item['total'];
            // The refund spread over the lines in order, as far as each line goes.
            $line_refund = min($left, $line);
            $left -= $line_refund;
            OrderItem::create([
                'order_id' => $order_id,
                'post_id' => $product['product'],
                'object_id' => $product['variation'],
                'post_title' => (string) $item['title'],
                'title' => (string) $item['title'],
                'fulfillment_type' => 'digital',
                'payment_type' => 'onetime',
                'quantity' => 1,
                'unit_price' => (int) $item['price'],
                'subtotal' => (int) $item['price'],
                'discount_total' => max(0, (int) $item['price'] - $line),
                'line_total' => $line,
                'refund_total' => $line_refund,
                'cart_index' => $index + 1,
                'other_info' => ['payment_type' => 'onetime'],
                'created_at' => $sale['date'],
            ]);
        }
        self::transaction($order_id, 'charge', 'succeeded', (int) $sale['total'], $sale['date'], $sale, $currency);
        foreach ($refunds as $refund) {
            self::transaction($order_id, 'refund', 'refunded', (int) $refund['amount'], $refund['date'], $sale, $currency, (string) $refund['reason']);
        }
    }

    private static function transaction(int $order_id, string $type, string $status, int $total, string $date, array $sale, string $currency, string $reason = ''): void
    {
        OrderTransaction::create([
            'order_id' => $order_id,
            'order_type' => 'payment',
            'transaction_type' => $type,
            'vendor_charge_id' => $type === 'charge' ? (string) $sale['transaction'] : '',
            'payment_method' => $sale['method'],
            'payment_mode' => 'live',
            'currency' => $currency,
            'status' => $status,
            'total' => $total,
            'meta' => $reason !== '' ? ['reason' => $reason] : [],
            'created_at' => $date,
        ]);
    }

    /**
     * The course's product, made and linked by FluentCommunity's own paywall routes: published with a paywall on the
     * course for a published course, else a draft.
     */
    private static function product(array $course, int $source_id, array &$state, callable $save): void
    {
        $made = self::call('POST', '/products/create', ['title' => $course['title'], 'price' => $course['price'] / 100]);
        $id = (int) ($made['product']['ID'] ?? $made['product']['id'] ?? 0);
        if (!$id) {
            throw new \RuntimeException(sprintf('FluentCommunity made no product for "%s".', esc_html($course['title'])));
        }
        $variation = \FluentCart\App\Models\ProductVariation::where('post_id', $id)->orderBy('id')->first();
        // Recorded at once, so undo finds the product even if linking it to the course fails.
        $state['sales']['products'][$source_id] = ['product' => $id, 'variation' => $variation ? (int) $variation->id : 0, 'paywall' => false];
        $save();
        if ($course['status'] === 'published' && $course['privacy'] === 'private') {
            self::call('POST', "/spaces/{$course['id']}/paywalls", ['cart_product_id' => $id]);
            // The lock screen shows paywalls only when the course says so (the Paywall tab's switch).
            CourseImport::call('PUT', "/{$course['id']}", [
                'title' => $course['title'],
                'description' => $course['description'],
                'privacy' => $course['privacy'],
                'status' => $course['status'],
                'course_type' => 'self_paced',
                'settings' => ['show_paywalls' => 'yes', 'show_lessons' => 'yes'],
            ]);
            $state['sales']['products'][$source_id]['paywall'] = true;
            $save();
        } elseif ($course['status'] !== 'published') {
            wp_update_post(['ID' => $id, 'post_status' => 'draft']);
        }
    }

    /** The buyer's FluentCart customer: theirs if they have one, else a new one (remembered for undo). */
    private static function customer(int $user_id, array &$state, callable $save): int
    {
        $user = get_userdata($user_id);
        if (!$user) {
            return 0;
        }
        $found = Customer::where('user_id', $user_id)->first() ?: Customer::where('email', $user->user_email)->first();
        if ($found) {
            return (int) $found->id;
        }
        $made = Customer::create([
            'user_id' => $user_id,
            'email' => $user->user_email,
            'first_name' => (string) $user->first_name,
            'last_name' => (string) $user->last_name,
            'status' => 'active',
        ]);
        $state['sales']['customers'][] = (int) $made->id;
        $save();

        return (int) $made->id;
    }

    /**
     * Takes out what carry() made: the orders with their items, transactions and operations rows, the customers it
     * made, and the products with their integration feeds. Customers that were there before are recounted.
     */
    public static function remove(array $sales, bool $dry_run): array
    {
        $orders = array_map('intval', (array) ($sales['orders'] ?? []));
        $customers = array_map('intval', (array) ($sales['customers'] ?? []));
        $products = array_values(array_filter(array_map(fn ($p) => empty($p['shared']) ? (int) ($p['product'] ?? 0) : 0, (array) ($sales['products'] ?? []))));
        if (!self::fluentcart_active()) {
            if ($orders || $customers || $products) {
                throw new \RuntimeException(esc_html__('FluentCart is off, so the orders, customers and products this switch added to it can\'t be taken out. Turn FluentCart on and undo again.', 'anypress-client'));
            }

            return ['orders' => 0, 'customers' => 0, 'products' => 0];
        }
        // FluentCart won't delete a product with an order on hold or processing (a checkout made since the switch).
        // Stop before anything changes, so undo can run again once those orders are dealt with.
        if ($products) {
            $open = array_map('intval', Order::query()->whereIn('status', ['on-hold', 'processing'])->pluck('id')->toArray());
            $open = array_diff($open, $orders);
            if ($open && OrderItem::query()->whereIn('post_id', $products)->whereIn('order_id', $open)->exists()) {
                throw new \RuntimeException(esc_html__('A course product this switch made has an order on hold or processing in FluentCart. Complete or cancel that order, then undo again.', 'anypress-client'));
            }
        }
        $removed = [
            'orders' => $orders ? Order::whereIn('id', $orders)->count() : 0,
            'customers' => $customers ? Customer::whereIn('id', $customers)->count() : 0,
            'products' => count(array_filter($products, fn ($id) => get_post($id) !== null)),
        ];
        if ($dry_run) {
            return $removed;
        }
        if ($orders) {
            OrderTransaction::whereIn('order_id', $orders)->delete();
            OrderItem::whereIn('order_id', $orders)->delete();
            OrderOperation::whereIn('order_id', $orders)->delete();
            Order::whereIn('id', $orders)->delete();
        }
        $kept = array_diff(array_map('intval', (array) ($sales['recount'] ?? [])), $customers);
        foreach ($customers as $id) {
            // A customer the switch made who has bought something since keeps their record.
            if (Order::query()->where('customer_id', $id)->exists()) {
                $kept[] = $id;
                $removed['customers']--;
            } else {
                Customer::where('id', $id)->delete();
            }
        }
        foreach ($products as $id) {
            if (get_post($id) === null) {
                continue;
            }
            $deleted = \FluentCart\Api\Resource\ProductResource::delete($id);
            if (is_wp_error($deleted)) {
                $removed['products']--;
                continue;
            }
            // The paywall link and FluentCommunity's created_from note, which FluentCart's own product delete leaves.
            ProductMeta::where('object_id', $id)->where(fn ($q) => $q->where('object_type', 'product_integration')->orWhere(fn ($n) => $n->whereNull('object_type')->where('meta_key', 'created_from')))->delete();
        }
        foreach (array_unique($kept) as $id) {
            $found = Customer::find($id);
            if ($found) {
                $found->recountStat();
            }
        }

        return $removed;
    }

    /** Calls one of FluentCommunity's FluentCart (paywall) routes as the signed-in administrator. */
    private static function call(string $method, string $path, array $body): array
    {
        $request = new \WP_REST_Request($method, self::PAYWALL_ROUTE . $path);
        $request->set_body_params($body);
        $response = rest_do_request($request);
        $data = json_decode((string) wp_json_encode(rest_get_server()->response_to_data($response, false)), true) ?: [];
        if ($response->is_error()) {
            throw new \RuntimeException(sprintf('FluentCommunity refused %s %s: %s', esc_html($method), esc_html($path), esc_html((string) wp_json_encode($data))));
        }

        return $data;
    }
}
