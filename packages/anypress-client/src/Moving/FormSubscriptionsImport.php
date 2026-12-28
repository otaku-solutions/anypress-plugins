<?php

namespace AnyPressClient\Moving;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentForm\App\Models\Form as FormModel;
use FluentForm\App\Models\Submission as FormSubmission;
use FluentForm\App\Models\Subscription as FormSubscription;
use FluentForm\App\Models\Transaction as FormTransaction;

/**
 * Fluent Forms' payment subscriptions into FluentCart. A form with a subscription field takes recurring payments
 * through Stripe Billing: Fluent Forms keeps each subscription, and the payments Stripe makes for it, in its own
 * payment tables. This reads them through Fluent Forms' own models and gives each active Stripe subscription a
 * FluentCart subscription with the same Stripe subscription id, on a draft product for its form (one variation per
 * plan), with its first payment as the subscription's order and each later payment as a renewal of it. Stripe goes on
 * charging; once FluentCart's Stripe webhook is on the same Stripe account, FluentCart records each new renewal.
 *
 * Nothing is written to Fluent Forms or Stripe. Mode picks Fluent Forms' live or test payments. Undo deletes only what
 * the switch made, except a subscription FluentCart has recorded a new renewal for.
 */
class FormSubscriptionsImport extends NativeImport
{
    /** Fluent Forms' subscription statuses that are still billing. */
    private const STATUSES = ['active', 'trialling', 'failing'];
    /** Fluent Forms' payment statuses for money that was taken (a refunded payment was taken first). */
    private const PAID = ['paid', 'refunded', 'partially-refunded'];
    /** Fluent Forms' billing intervals, as FluentCart's. */
    private const INTERVALS = ['day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'year' => 'yearly'];

    private string $mode = 'live';

    public function key(): string
    {
        return 'form-subscriptions';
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
                'description' => 'Which Fluent Forms subscriptions to bring across: "live" (real payments, the default) or "test" (ones paid in Stripe\'s test mode, to try the switch).',
            ],
        ];
    }

    public function configure(array $input): void
    {
        $this->mode = ($input['mode'] ?? 'live') === 'test' ? 'test' : 'live';
    }

    protected function sources(): array
    {
        $subscriptions = $this->subscriptions();
        $counts = [
            'products' => count(array_unique(array_map(fn ($s) => (int) $s->form_id, $subscriptions))),
            'customers' => count(array_unique(array_filter(array_map(fn ($s) => strtolower(self::email($s)), $subscriptions)))),
            'subscriptions' => count($subscriptions),
            'payments' => array_sum(array_map(fn ($s) => count(self::payments($s)), $subscriptions)),
        ];

        return ['fluentform' => ['name' => 'Fluent Forms', 'found' => (bool) array_filter($counts), 'counts' => array_filter($counts) ? $counts : []]];
    }

    protected function target_counts(): array
    {
        if ($this->target_version() === '') {
            return ['products' => 0, 'customers' => 0, 'subscriptions' => 0, 'payments' => 0];
        }

        return [
            'products' => (int) (wp_count_posts('fluent-products')->publish ?? 0) + (int) (wp_count_posts('fluent-products')->draft ?? 0),
            'customers' => (int) Customer::query()->count(),
            'subscriptions' => (int) Subscription::query()->count(),
            // Without the records of a first payment the switch makes when Fluent Forms had none.
            'payments' => (int) Order::query()->whereIn('type', ['subscription', 'renewal'])->whereNotIn('id', array_map('intval', (array) ($this->state()['records'] ?? [])) ?: [0])->count(),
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
            $warnings[] = __('Test mode: Fluent Forms\' test subscriptions come across as FluentCart test orders. Undo takes them out before you move the live ones.', 'anypress-client');
        }
        $warnings[] = __('Stripe keeps charging the subscriptions either way. For FluentCart to record those renewals, connect FluentCart\'s Stripe to the same Stripe account Fluent Forms uses and add FluentCart\'s webhook in Stripe, and leave Fluent Forms\' webhook in place for any payment forms you keep. While both webhooks are on, Fluent Forms also notes each renewal on its old entry; FluentCart\'s record is the one to go by.', 'anypress-client');

        return $warnings;
    }

    protected function compare_keys(): array
    {
        return ['products' => 'products', 'customers' => 'customers', 'subscriptions' => 'subscriptions', 'payments' => 'payments'];
    }

    protected function lost(string $source): array
    {
        return [
            __('One-time form payments, and the forms themselves, stay in Fluent Forms: the forms keep working there.', 'anypress-client'),
            __('Subscriptions paid with PayPal or anything but Stripe, and cancelled or finished ones, stay in Fluent Forms.', 'anypress-client'),
            __('Coupons and tax settings stay in Fluent Forms: a payment comes across with the amount and tax it had.', 'anypress-client'),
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
        $kept = (array) get_option($this->kept_option(), []);
        $retained = 0;
        $carried = 0;

        foreach ($this->subscriptions() as $subscription) {
            $interval = self::INTERVALS[(string) $subscription->billing_interval] ?? '';
            if ($interval === '') {
                $skipped++;
                /* translators: 1: a Fluent Forms subscription id, 2: its billing interval. */
                $fixed[] = sprintf(__('Fluent Forms subscription %1$d bills every %2$s, which FluentCart has no interval for, so it stays in Fluent Forms.', 'anypress-client'), (int) $subscription->id, (string) $subscription->billing_interval);
                continue;
            }
            $held = (int) ($kept[$this->mode . ':' . (int) $subscription->id] ?? 0);
            if ($held && Subscription::find($held)) {
                $retained++;
                continue;
            }
            $customer = self::customer($subscription, $state);
            $save();
            if (!$customer) {
                $skipped++;
                /* translators: %d: a Fluent Forms subscription id. */
                $fixed[] = sprintf(__('Fluent Forms subscription %d has no email to match a customer to, so it stays in Fluent Forms.', 'anypress-client'), (int) $subscription->id);
                continue;
            }
            $variation = $this->variation($subscription, $interval, $state, $save);
            if (!$variation) {
                $skipped++;
                /* translators: %d: a Fluent Forms subscription id. */
                $fixed[] = sprintf(__('FluentCart couldn\'t make a product for Fluent Forms subscription %d, so it stays in Fluent Forms.', 'anypress-client'), (int) $subscription->id);
                continue;
            }
            $this->carry($subscription, $customer, $variation, $interval, $state, $save);
            $carried++;
        }
        if ($carried) {
            /* translators: %d: a number of subscriptions. */
            $fixed[] = sprintf(__('%d Stripe subscriptions came across with their Stripe subscription id and their payments: Stripe goes on charging them, and FluentCart records each renewal once its Stripe is connected to the same account.', 'anypress-client'), $carried);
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

        return SureCartBilling::remove($state, $dry_run, $this->kept_option(), 'fluentform_subscription_id');
    }

    /** Where undo remembers the subscriptions it kept, by mode and Fluent Forms id. */
    private function kept_option(): string
    {
        return $this->option() . '_kept';
    }

    /**
     * Fluent Forms' Stripe subscriptions of this mode that are still billing, oldest first. A subscription's mode is
     * its payments' (Fluent Forms records it on each); one with no payment yet goes by Fluent Forms' Stripe setting.
     *
     * @return array<int, FormSubscription>
     */
    private function subscriptions(): array
    {
        // Fluent Forms makes its payment tables when its payment module is first set up.
        if (!class_exists(FormSubscription::class) || !class_exists(\FluentForm\App\Modules\Payments\PaymentHelper::class) || !\FluentForm\App\Modules\Payments\PaymentHelper::hasPaymentSettings()) {
            return [];
        }
        $stripe = \FluentForm\App\Modules\Payments\PaymentMethods\Stripe\StripeSettings::class;
        $settings = class_exists($stripe) ? (array) $stripe::getSettings() : [];
        $default = ($settings['payment_mode'] ?? 'live') === 'test' ? 'test' : 'live';
        $found = [];
        foreach (FormSubscription::query()->whereIn('status', self::STATUSES)->orderBy('id')->get() as $subscription) {
            if (strpos((string) $subscription->vendor_subscription_id, 'sub_') !== 0) {
                continue;
            }
            $payment = FormTransaction::query()->where('subscription_id', $subscription->id)->orderBy('id')->first();
            $mode = $payment ? ((string) $payment->payment_mode === 'test' ? 'test' : 'live') : self::livemode($subscription, $default);
            if ($mode === $this->mode) {
                $found[] = $subscription;
            }
        }

        return $found;
    }

    /**
     * The mode of a subscription with no payment yet (a trial), from the Stripe invoice Fluent Forms kept when it was
     * made, which says whether it was live; Fluent Forms' Stripe setting only when that invoice isn't there.
     */
    private static function livemode(FormSubscription $subscription, string $fallback): string
    {
        $invoice = self::invoice($subscription);
        $invoice = is_object($invoice) ? (array) $invoice : $invoice;
        if (is_array($invoice) && array_key_exists('livemode', $invoice)) {
            return $invoice['livemode'] ? 'live' : 'test';
        }

        return $fallback;
    }

    /**
     * A subscription's payments that took money, oldest first: its first payment, then each renewal.
     *
     * @return array<int, FormTransaction>
     */
    private static function payments(FormSubscription $subscription): array
    {
        return FormTransaction::query()
            ->where('subscription_id', $subscription->id)
            ->where('transaction_type', '!=', 'refund')
            ->whereIn('status', self::PAID)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** The subscriber's email: the payer's on a payment, else the WordPress user's who sent the form. */
    private static function email(FormSubscription $subscription): string
    {
        $payment = FormTransaction::query()->where('subscription_id', $subscription->id)->whereNotNull('payer_email')->where('payer_email', '!=', '')->orderBy('id')->first();
        if ($payment) {
            return sanitize_email((string) $payment->payer_email);
        }
        $submission = FormSubmission::find((int) $subscription->submission_id);
        $user = $submission && $submission->user_id ? get_userdata((int) $submission->user_id) : false;

        return $user ? sanitize_email((string) $user->user_email) : '';
    }

    /**
     * The FluentCart customer for a subscriber: one with the same email if there is one, else a new one linked to the
     * WordPress user with that email (remembered for undo).
     */
    private static function customer(FormSubscription $subscription, array &$state): int
    {
        $email = self::email($subscription);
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
        $payment = FormTransaction::query()->where('subscription_id', $subscription->id)->orderBy('id')->first();
        $name = trim((string) ($payment->payer_name ?? ''));
        $user = get_user_by('email', $email);
        if ($name === '' && $user) {
            $name = trim($user->first_name . ' ' . $user->last_name);
        }
        $parts = explode(' ', $name, 2);
        $made = Customer::create([
            'user_id' => $user ? (int) $user->ID : null,
            'email' => $email,
            'first_name' => $parts[0] ?? '',
            'last_name' => $parts[1] ?? '',
            'status' => 'active',
        ]);
        $state['customers'][$key] = (int) $made->id;

        return (int) $made->id;
    }

    /**
     * The FluentCart variation for a subscription's plan, on a draft product for its form made by FluentCart's own
     * bulk insert. Each form is one product; each plan of it (name, amount, interval, trial, sign-up fee, number of
     * payments) a variation, added to the form's product when a later subscription has a plan it doesn't yet have.
     */
    private function variation(FormSubscription $subscription, string $interval, array &$state, callable $save): int
    {
        $form = (int) $subscription->form_id;
        $times = (int) $subscription->bill_times;
        $trial = (int) $subscription->trial_days;
        $fee = max(0, (int) $subscription->initial_amount);
        $plan = implode(':', [$form, (string) $subscription->element_id, (string) $subscription->plan_name, (int) $subscription->recurring_amount, $interval, $trial, $fee, $times]);
        if (isset($state['variations'][$plan])) {
            return (int) $state['variations'][$plan];
        }
        $info = array_filter([
            'payment_type' => 'subscription',
            'repeat_interval' => $interval,
            'times' => $times > 1 ? $times : '',
            'trial_days' => min(365, $trial) ?: '',
            'manage_setup_fee' => $fee > 0 ? 'yes' : 'no',
            'signup_fee' => $fee > 0 ? $fee : null,
            'signup_fee_name' => $fee > 0 ? __('Sign-up fee', 'anypress-client') : null,
        ], fn ($value) => $value !== null);
        $title = trim((string) $subscription->plan_name) ?: trim((string) $subscription->item_name) ?: ucfirst($interval);
        $price = (int) $subscription->recurring_amount;
        if (isset($state['products'][$form])) {
            $product = (int) $state['products'][$form];
            $made = \FluentCart\App\Models\ProductVariation::create([
                'post_id' => $product,
                'variation_title' => $title,
                'item_price' => $price,
                'payment_type' => 'subscription',
                'serial_index' => \FluentCart\App\Models\ProductVariation::where('post_id', $product)->count() + 1,
                'stock_status' => 'in-stock',
                'fulfillment_type' => 'digital',
                'other_info' => $info,
            ]);
            \FluentCart\App\Models\ProductDetail::where('post_id', $product)->update(['variation_type' => 'simple_variations']);
            $state['variations'][$plan] = (int) $made->id;
            $save();

            return (int) $made->id;
        }
        $name = FormModel::find($form);
        $result = (new \FluentCart\App\Services\BulkProductInsertService())->insertChunk([[
            '_cid' => 'fluentform',
            'post_title' => $name ? (string) $name->title : (string) $subscription->item_name,
            'post_content' => '',
            'post_status' => 'draft',
            'detail' => ['fulfillment_type' => 'digital', 'variation_type' => 'simple'],
            'variants' => [['variation_title' => $title, 'item_price' => $price, 'other_info' => $info]],
        ]]);
        $product = (int) ($result['created'][0]['id'] ?? 0);
        if (!$product) {
            return 0;
        }
        update_post_meta($product, '_fluentform_form_id', $form);
        $state['products'][$form] = $product;
        $state['variations'][$plan] = (int) \FluentCart\App\Models\ProductVariation::where('post_id', $product)->value('id');
        $save();

        return (int) $state['variations'][$plan];
    }

    /** The Stripe invoice Fluent Forms kept on a subscription when it was made (its model may unserialize it already). */
    private static function invoice(FormSubscription $subscription): mixed
    {
        $kept = $subscription->vendor_response;

        return is_string($kept) ? maybe_unserialize($kept) : $kept;
    }

    /**
     * The subscription's first billing period, from the Stripe invoice Fluent Forms kept when it was made: Stripe's own
     * billing dates, which differ from the first payment's date when the plan has a billing anchor of its own. Empty
     * when that invoice isn't there.
     *
     * @return array{0?: int, 1?: int} its start and end
     */
    private static function period(FormSubscription $subscription): array
    {
        $invoice = json_decode((string) wp_json_encode(self::invoice($subscription)), true);
        $period = is_array($invoice) ? ($invoice['lines']['data'][0]['period'] ?? []) : [];
        $start = $period['start'] ?? 0;
        $end = $period['end'] ?? 0;

        return is_numeric($start) && is_numeric($end) && (int) $end > 0 ? [(int) $start, (int) $end] : [];
    }

    /**
     * The next billing date after the last payment, counted in whole periods from the anchor (from its first period
     * on, or with $from 0 from the anchor itself), as Stripe bills:
     * a monthly plan that started on 31 January renews on 28 February, then 31 March (not 28 March).
     */
    private static function after(string $anchor, string $last, string $unit, int $from = 1): int|false
    {
        $start = strtotime($anchor . ' UTC');
        $paid = strtotime($last . ' UTC');
        if ($start === false || $paid === false) {
            return false;
        }
        for ($count = $from; $count < 1000; $count++) {
            if ($unit === 'month' || $unit === 'year') {
                $day = (int) gmdate('j', $start);
                $first = strtotime(gmdate('Y-m-01 H:i:s', $start) . ' UTC +' . $count . ' ' . $unit);
                $next = $first + (min($day, (int) gmdate('t', $first)) - 1) * DAY_IN_SECONDS;
            } else {
                $next = strtotime('+' . $count . ' ' . $unit, $start);
            }
            if ($next > $paid) {
                return $next;
            }
        }

        return false;
    }

    /**
     * How much of a payment was refunded. Fluent Forms keeps refunds per form entry, not per charge, and every payment
     * of a subscription shares one entry, so the entry's refunds go first to the payments it marks fully refunded and
     * the rest to its partly refunded ones, oldest first, as Fluent Forms itself counts them.
     */
    private static function refunded(FormTransaction $payment): int
    {
        $status = (string) $payment->status;
        if (!in_array($status, ['refunded', 'partially-refunded'], true)) {
            return 0;
        }
        // Shared out of the entry's refunds, so the shares never add up to more than was refunded.
        $charges = FormTransaction::query()->where('submission_id', $payment->submission_id)->where('transaction_type', '!=', 'refund')->whereIn('status', self::PAID)->orderBy('id')->get()->all();
        $pool = (int) FormTransaction::query()->where('submission_id', $payment->submission_id)->where('transaction_type', 'refund')->sum('payment_total');
        foreach (['refunded', 'partially-refunded'] as $kind) {
            foreach ($charges as $charge) {
                if ((string) $charge->status !== $kind) {
                    continue;
                }
                $share = min((int) $charge->payment_total, max(0, $pool));
                if ((int) $charge->id === (int) $payment->id) {
                    return $share;
                }
                $pool -= $share;
            }
        }

        return 0;
    }

    /** A Fluent Forms payment (or, with none, a record of the first) as a FluentCart order of this type, with its item. */
    private function order(FormSubscription $subscription, ?FormTransaction $payment, string $type, int $parent_order, int $customer, int $variation, string $interval, array &$state, callable $save): int
    {
        $total = $payment ? (int) $payment->payment_total : (int) $subscription->recurring_amount + (int) $subscription->recurring_tax;
        $tax = $type === 'subscription' && $payment && (int) $subscription->initial_tax ? (int) $subscription->initial_tax : (int) $subscription->recurring_tax;
        $tax = min($tax, $total);
        $currency = strtoupper((string) ($payment->currency ?? '') ?: 'USD');
        $date = $payment && $payment->created_at ? gmdate('Y-m-d H:i:s', strtotime((string) $payment->created_at . ' UTC')) : gmdate('Y-m-d H:i:s', strtotime((string) $subscription->created_at . ' UTC') ?: time());
        $refunded = $payment ? min($total, self::refunded($payment)) : 0;
        $product = (int) ($state['products'][(int) $subscription->form_id] ?? 0);
        $title = trim((string) $subscription->item_name) ?: get_the_title($product);
        $made = Order::create([
            'parent_id' => $parent_order ?: null,
            'status' => 'completed',
            'type' => $type,
            'fulfillment_type' => 'digital',
            'customer_id' => $customer,
            'payment_method' => 'stripe',
            'payment_method_title' => 'Stripe',
            'payment_status' => $refunded >= $total && $total > 0 ? 'refunded' : ($refunded > 0 ? 'partially_refunded' : 'paid'),
            'currency' => $currency,
            'subtotal' => $total - $tax,
            'tax_total' => $tax,
            'total_amount' => $total,
            'total_paid' => $payment ? $total : 0,
            'total_refund' => $refunded,
            'mode' => $this->mode,
            'completed_at' => $date,
            'created_at' => $date,
            'note' => $payment ? sprintf('Fluent Forms payment %d', (int) $payment->id) : sprintf('Fluent Forms subscription %d (%s)', (int) $subscription->id, (string) $subscription->vendor_subscription_id),
            'config' => ['fluentform_subscription_id' => (int) $subscription->id, 'fluentform_transaction_id' => $payment ? (int) $payment->id : 0],
        ]);
        $state['orders'][] = (int) $made->id;
        if (!$payment) {
            $state['records'][] = (int) $made->id;
        }
        $save();
        $quantity = max(1, (int) $subscription->quantity);
        OrderItem::create([
            'order_id' => (int) $made->id,
            'post_id' => $product,
            'object_id' => $variation,
            'post_title' => $product ? get_the_title($product) : $title,
            'title' => $title,
            'fulfillment_type' => 'digital',
            'payment_type' => 'subscription',
            'quantity' => $quantity,
            'unit_price' => (int) round(($total - $tax) / $quantity),
            'subtotal' => $total - $tax,
            'tax_amount' => $tax,
            'line_total' => $total,
            'other_info' => ['payment_type' => 'subscription', 'repeat_interval' => $interval],
        ]);

        return (int) $made->id;
    }

    /**
     * A Fluent Forms Stripe subscription as a FluentCart subscription with the same Stripe ids, on an order for its
     * first payment (or a record of it when Fluent Forms has none), with each later payment as a renewal of it.
     */
    private function carry(FormSubscription $subscription, int $customer, int $variation, string $interval, array &$state, callable $save): void
    {
        $payments = self::payments($subscription);
        $first = array_shift($payments);
        $parent = $this->order($subscription, $first, 'subscription', 0, $customer, $variation, $interval, $state, $save);
        $orders = [$parent => $first];
        foreach ($payments as $payment) {
            $orders[$this->order($subscription, $payment, 'renewal', $parent, $customer, $variation, $interval, $state, $save)] = $payment;
        }
        $status = (string) $subscription->status === 'trialling' ? 'trialing' : (string) $subscription->status;
        $last = $payments ? end($payments) : $first;
        $from = $last && $last->created_at ? (string) $last->created_at : (string) $subscription->created_at;
        $unit = (string) array_search($interval, self::INTERVALS, true);
        $period = self::period($subscription);
        $anchor = $first && $first->created_at ? (string) $first->created_at : (string) $subscription->created_at;
        if ($period) {
            // A first period of one whole interval counts on from its start (so a plan begun on 31 January renews on
            // 31 March); a shorter one, up to the plan's own billing anchor, counts on from its end.
            $start = gmdate('Y-m-d H:i:s', $period[0]);
            $whole = self::after($start, $start, $unit) === $period[1];
            $next = $whole ? self::after($start, $from, $unit) : self::after(gmdate('Y-m-d H:i:s', $period[1]), $from, $unit, 0);
        } else {
            $next = self::after($anchor, $from, $unit);
        }
        if ($status === 'trialing') {
            $next = strtotime((string) $subscription->created_at . ' UTC +' . (int) $subscription->trial_days . ' days');
        }
        $made = Subscription::create([
            'customer_id' => $customer,
            'parent_order_id' => $parent,
            'product_id' => (int) ($state['products'][(int) $subscription->form_id] ?? 0),
            'variation_id' => $variation,
            'item_name' => trim((string) $subscription->item_name) ?: (string) $subscription->plan_name,
            'quantity' => max(1, (int) $subscription->quantity),
            'billing_interval' => $interval,
            'signup_fee' => max(0, (int) $subscription->initial_amount),
            'recurring_amount' => (int) $subscription->recurring_amount,
            'recurring_tax_total' => (int) $subscription->recurring_tax,
            'recurring_total' => (int) $subscription->recurring_amount + (int) $subscription->recurring_tax,
            'bill_times' => (int) $subscription->bill_times,
            'bill_count' => max((int) $subscription->bill_count, count(array_filter($orders))),
            'collection_method' => 'automatic',
            'trial_days' => $status === 'trialing' ? (int) $subscription->trial_days : 0,
            'next_billing_date' => $next ? gmdate('Y-m-d H:i:s', $next) : null,
            'vendor_customer_id' => (string) $subscription->vendor_customer_id,
            'vendor_plan_id' => '',
            'vendor_subscription_id' => (string) $subscription->vendor_subscription_id,
            'current_payment_method' => 'stripe',
            'status' => $status,
            'config' => ['fluentform_subscription_id' => (int) $subscription->id, 'currency' => strtoupper((string) ($first->currency ?? '') ?: 'USD'), 'migrated_from' => 'fluentform'],
        ]);
        $state['subscriptions'][] = (int) $made->id;
        $save();
        foreach ($orders as $order => $payment) {
            if (!$payment) {
                continue;
            }
            OrderTransaction::create([
                'order_id' => $order,
                'order_type' => $order === $parent ? 'subscription' : 'renewal',
                'subscription_id' => (int) $made->id,
                'vendor_charge_id' => (string) $payment->charge_id,
                'payment_method' => 'stripe',
                'payment_mode' => $this->mode,
                'payment_method_type' => 'card',
                'card_last_4' => (string) $payment->card_last_4,
                'card_brand' => (string) $payment->card_brand,
                'currency' => strtoupper((string) $payment->currency ?: 'USD'),
                'transaction_type' => 'charge',
                'status' => 'succeeded',
                'total' => (int) $payment->payment_total,
                'created_at' => gmdate('Y-m-d H:i:s', strtotime((string) $payment->created_at . ' UTC') ?: time()),
                'meta' => ['fluentform_transaction_id' => (int) $payment->id],
            ]);
        }
    }
}
