<?php

namespace AnyPressClient\Moving;

/**
 * MemberPress's past payments into FluentCart, so FluentCart's reports (revenue, orders, refunds, top products,
 * customer lifetime value) carry on from the move: the MemberPress switch's "sales" part, run only when it is asked for
 * and FluentCart is active.
 *
 * Every completed or refunded MemberPress payment (one-time and each subscription payment) becomes a FluentCart order
 * through CourseSales, with its date, amount, tax, payment method and refund, and without emails or purchase events.
 * Each membership gets a draft FluentCart product at its current price (a subscription product for a recurring
 * membership): it records the sales and sells nothing until the owner publishes it. When billing moves the same
 * membership's Stripe subscriptions, the sales use billing's product, and each moved subscription's first payment is
 * left to billing's parent order, so it isn't counted twice.
 *
 * MemberPress keeps no refund date, so a refund is dated the day of its payment. MemberPress doesn't record whether a
 * payment was made in test mode, only its gateway, so each gateway's current mode decides: payments on a gateway in
 * test mode now stay behind. The check says so, and asks the owner to delete old test payments in MemberPress first if
 * a gateway was ever in test mode and is live now.
 */
class MemberPressSales
{
    /**
     * MemberPress's past payments in CourseSales's shape, plus the memberships they are for:
     * ['currency', 'left', 'test', 'orders' => [...], 'memberships' => id => ['id', 'title', 'price', 'interval']].
     * Each item's 'course' is the membership id.
     *
     * @param int[] $skip MemberPress payment ids billing's parent orders already record
     */
    public static function payments(array $skip = []): array
    {
        $options = (array) get_option('mepr_options', []);
        $out = ['currency' => strtoupper((string) ($options['currency_code'] ?? 'USD')), 'left' => 0, 'test' => 0, 'orders' => [], 'memberships' => []];
        $gateways = self::gateways($options);
        $skip = array_fill_keys(array_map('intval', $skip), true);
        foreach (self::rows() as $row) {
            $gateway = $gateways[(string) $row->gateway] ?? ['method' => 'offline_payment', 'title' => ucwords(str_replace(['-', '_'], ' ', (string) $row->gateway)), 'test' => false];
            if ($gateway['test']) {
                $out['test']++;
                continue;
            }
            if (isset($skip[(int) $row->id])) {
                continue;
            }
            $amount = self::cents($row->amount);
            $total = isset($row->total) && (float) $row->total > 0 ? self::cents($row->total) : $amount;
            if ($total <= 0) {
                continue;
            }
            $membership = (int) $row->product_id;
            $out['memberships'][$membership] ??= self::membership($membership, $amount);
            $out['orders'][] = [
                'id' => (int) $row->id,
                'currency' => '',
                'user_id' => (int) $row->user_id,
                'date' => (string) $row->created_at,
                'method' => $gateway['method'],
                'method_title' => $gateway['title'],
                'transaction' => (string) $row->trans_num,
                'subtotal' => $amount,
                'discount' => 0,
                'tax' => isset($row->tax_amount) && (float) $row->tax_amount > 0 ? self::cents($row->tax_amount) : max(0, $total - $amount),
                'total' => $total,
                'refunded' => $row->status === 'refunded' ? $total : 0,
                'refunds' => [],
                'items' => [['course' => $membership, 'title' => $out['memberships'][$membership]['title'], 'price' => $amount, 'total' => $amount]],
            ];
        }

        return $out;
    }

    /** Counts for the check: payments that come across and their revenue (paid less refunded, in cents). */
    public static function counts(array $sales): array
    {
        return [
            'payments' => count($sales['orders']),
            'revenue_cents' => (int) array_sum(array_map(fn ($order) => $order['total'] - $order['refunded'], $sales['orders'])),
        ];
    }

    /** Warnings for the switch's check, when sales are asked for. */
    public static function warnings(array $sales): array
    {
        if (!CourseSales::fluentcart_active()) {
            return [__('FluentCart isn\'t active, so MemberPress\'s past payments stay behind. Turn FluentCart on and run this again to bring them into FluentCart\'s reports.', 'anypress-client')];
        }
        $warnings = [sprintf(
            /* translators: %d: a number of payments. */
            _n(
                '%d past MemberPress payment comes into FluentCart as an order with its date, amount and refund, without emails. Each membership gets a draft FluentCart product that records its sales and sells nothing until you publish it.',
                '%d past MemberPress payments come into FluentCart as orders with their dates, amounts and refunds, without emails. Each membership gets a draft FluentCart product that records its sales and sells nothing until you publish it.',
                count($sales['orders']),
                'anypress-client'
            ),
            count($sales['orders'])
        ), __('MemberPress doesn\'t record whether a payment was made in test mode, so each gateway\'s current mode decides. If a gateway that is live now was ever in test mode, delete its test payments in MemberPress first so they don\'t come across as sales.', 'anypress-client')];
        if ($sales['test']) {
            $warnings[] = sprintf(
                /* translators: %d: a number of payments. */
                _n('%d payment is on a gateway that is in test mode now, so it stays behind as a test payment. If that gateway also took live payments, switch it to live first so they come across.', '%d payments are on a gateway that is in test mode now, so they stay behind as test payments. If that gateway also took live payments, switch it to live first so they come across.', (int) $sales['test'], 'anypress-client'),
                (int) $sales['test']
            );
        }

        return $warnings;
    }

    /**
     * Makes the orders (and the products and customers they need) through CourseSales, into $state['sales'].
     * Memberships whose Stripe subscriptions billing moved use billing's product, which undo leaves to billing.
     */
    public static function carry(array $sales, array &$state, callable $save): void
    {
        $billing = (array) ($state['billing']['products'] ?? []);
        $make = function (array $membership) use ($billing): array {
            if (isset($billing[$membership['id']])) {
                return (array) $billing[$membership['id']] + ['shared' => true];
            }

            return MemberPressBilling::product($membership['title'], $membership['price'], $membership['interval']);
        };
        CourseSales::carry($sales, $sales['memberships'], 'MemberPress', $state, $save, $make);
    }

    /** A membership's title, current price (cents) and FluentCart interval ('' for one-time or lifetime). */
    private static function membership(int $id, int $paid): array
    {
        $post = get_post($id);
        $price = get_post_meta($id, '_mepr_product_price', true);
        $type = (string) get_post_meta($id, '_mepr_product_period_type', true);

        return [
            'id' => $id,
            /* translators: %d: a MemberPress membership id. */
            'title' => $post ? sanitize_text_field((string) $post->post_title) : sprintf(__('Membership %d', 'anypress-client'), $id),
            'price' => $price !== '' && $price !== false ? self::cents($price) : $paid,
            'interval' => ($type !== '' && $type !== 'lifetime') ? MemberPressBilling::interval($type, max(1, (int) get_post_meta($id, '_mepr_product_period', true))) : '',
        ];
    }

    /** MemberPress's payment gateways, by id: FluentCart's payment method, its title and whether it is in test mode. */
    private static function gateways(array $options): array
    {
        $out = ['manual' => ['method' => 'offline_payment', 'title' => __('Manual', 'anypress-client'), 'test' => false]];
        foreach ((array) ($options['integrations'] ?? []) as $id => $gateway) {
            $gateway = (array) $gateway;
            $class = (string) ($gateway['gateway'] ?? '');
            $test = $gateway['test_mode'] ?? ($gateway['sandbox'] ?? false);
            $method = $class === 'MeprStripeGateway' ? 'stripe' : (strpos($class, 'MeprPayPal') === 0 ? 'paypal' : 'offline_payment');
            $out[(string) ($gateway['id'] ?? $id)] = [
                'method' => $method,
                'title' => (string) ($gateway['label'] ?? '') !== '' ? sanitize_text_field((string) $gateway['label']) : ($method === 'stripe' ? 'Stripe' : ($method === 'paypal' ? 'PayPal' : __('Offline payment', 'anypress-client'))),
                'test' => $test === true || $test === 'on' || $test === '1' || $test === 1,
            ];
        }

        return $out;
    }

    private static function cents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /*
     * Read straight from MemberPress's transactions table, like the rest of the MemberPress switch (see MemberPressImport):
     * its classes only load while MemberPress is on. Read-only, prepared, once per admin run.
     */
    private static function rows(): array
    {
        global $wpdb;

        return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE txn_type = %s AND status IN (%s, %s) ORDER BY created_at, id', $wpdb->prefix . 'mepr_transactions', 'payment', 'complete', 'refunded')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
    }
}
