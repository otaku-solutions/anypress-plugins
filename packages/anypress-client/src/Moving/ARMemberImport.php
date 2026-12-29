<?php

namespace AnyPressClient\Moving;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;

/**
 * ARMember memberships into FluentCart, keeping each member's dates. ARMember keeps its plans in its own table
 * (arm_subscription_plans), every payment in its payment log (arm_payment_log) and each member's plan in user meta
 * ("arm_user_plan_" plus the plan id: start, end, next due date, payment cycle, gateway and subscription id). This reads
 * them as they are, so it works with ARMember switched off (ARMember Lite left wordpress.org in 2025). Its paid plans
 * become draft FluentCart products (one variation per payment cycle), its members FluentCart customers, its paid
 * payments FluentCart orders on their own dates, and each running recurring plan a FluentCart subscription that started
 * when the member joined and is next due when ARMember had it due, with the renewals already paid counted.
 *
 * How a subscription goes on being paid depends on how ARMember collected it:
 * - Stripe auto-debit (ARMember Pro): Stripe holds the subscription and goes on charging it. As with the StudioCart and
 *   MemberPress switches, the FluentCart subscription gets the same Stripe subscription id, and FluentCart's Stripe
 *   webhook records each renewal. Nothing is charged or changed in Stripe.
 * - Manual (ARMember's "semi-automatic" payments, the member pays each period): FluentCart bills it the same way, as a
 *   manual subscription, from its next due date.
 * - Auto-debit on PayPal or other gateways: the gateway holds it and only ARMember hears about the renewals, so it stays
 *   in ARMember and is listed.
 * A plan the member has cancelled (it runs to its end date and stops) isn't made a FluentCart subscription: it is
 * listed. FluentCart's own models write everything; ARMember is only read. Undo deletes only what the switch made,
 * except a subscription FluentCart has already recorded a renewal for.
 */
class ARMemberImport extends NativeImport
{
    /** ARMember's payment log statuses that mean paid (gateways write success or completed, bank transfer 1). */
    private const PAID = ['success', 'completed', '1'];
    /** ARMember's billing periods, as FluentCart's intervals: [type, length] => interval. */
    private const INTERVALS = [
        'D:1' => 'daily',
        'W:1' => 'weekly',
        'M:1' => 'monthly',
        'M:3' => 'quarterly',
        'M:6' => 'half_yearly',
        'M:12' => 'yearly',
        'Y:1' => 'yearly',
    ];
    private const GATEWAYS = ['stripe' => 'Stripe', 'paypal' => 'PayPal', 'bank_transfer' => 'Bank Transfer', 'authorize_net' => 'Authorize.Net', '2checkout' => '2Checkout'];

    /** @var array|null Worked out once per request. */
    private ?array $members = null;
    private ?ARMemberAddresses $addresses = null;
    /** @var array<int, int> ARMember plan id => the FluentCart variation its members go into, from the "map" input. */
    private array $map = [];

    public function key(): string
    {
        return 'armember';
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
        return ['map' => [
            'type' => 'object',
            'additionalProperties' => ['type' => 'integer'],
            'default' => (object) [],
            'description' => 'Which FluentCart variation each ARMember plan\'s members go into: ARMember plan id => FluentCart variation id, for a product you made yourself (several plans into one product\'s variations, say). The check lists both. A plan left out becomes a draft product of its own.',
        ]];
    }

    public function configure(array $input): void
    {
        $this->members = null;
        $this->addresses = null;
        $this->map = [];
        foreach ((array) ($input['map'] ?? []) as $plan => $variation) {
            if ((int) $plan > 0 && (int) $variation > 0) {
                $this->map[(int) $plan] = (int) $variation;
            }
        }
    }

    /**
     * The FluentCart variation a plan is mapped to, as ['product', 'variation', 'title'], or null when it isn't mapped
     * or the map can't be used (the check says why: see map_problem()).
     */
    private function target(int $plan): ?array
    {
        if (empty($this->map[$plan]) || $this->map_problem($plan) !== '') {
            return null;
        }
        $variation = \FluentCart\App\Models\ProductVariation::find($this->map[$plan]);

        return ['product' => (int) $variation->post_id, 'variation' => (int) $variation->id, 'title' => self::variation_title($variation)];
    }

    /** "Individual Annual › Print newsletter", or the product's title alone when the variation has no title of its own. */
    private static function variation_title($variation): string
    {
        $product = wp_strip_all_tags((string) get_the_title((int) $variation->post_id));
        $title = wp_strip_all_tags((string) $variation->variation_title);

        return $title !== '' && strcasecmp($title, $product) !== 0 ? $product . ' › ' . $title : $product;
    }

    /** Why a plan's map can't be used, or '' when it can (or the plan isn't mapped). */
    private function map_problem(int $plan): string
    {
        if (empty($this->map[$plan]) || $this->target_version() === '') {
            return '';
        }
        $row = null;
        foreach (self::plans(true) as $candidate) {
            if ((int) $candidate->arm_subscription_plan_id === $plan) {
                $row = $candidate;
            }
        }
        $variation = \FluentCart\App\Models\ProductVariation::find($this->map[$plan]);
        if (!$row) {
            /* translators: %d: an ARMember plan id. */
            return sprintf(__('ARMember has no paid plan %d. Check the map.', 'anypress-client'), $plan);
        }
        $name = wp_strip_all_tags(stripslashes((string) $row->arm_subscription_plan_name));
        if (!$variation || !get_post((int) $variation->post_id)) {
            /* translators: 1: a FluentCart variation id, 2: an ARMember plan name. */
            return sprintf(__('FluentCart has no variation %1$d, which "%2$s" is mapped to. Check the map.', 'anypress-client'), $this->map[$plan], $name);
        }
        $info = (array) $variation->other_info;
        $type = (string) ($info['payment_type'] ?? 'onetime');
        if (!self::recurring($row)) {
            return $type === 'subscription'
                /* translators: 1: an ARMember plan name, 2: a FluentCart product and variation. */
                ? sprintf(__('"%1$s" is paid once, but %2$s is a subscription. Map it to a one-time variation.', 'anypress-client'), $name, self::variation_title($variation))
                : '';
        }
        $cycles = array_values(array_filter(self::cycles($row), fn ($cycle) => $cycle['interval'] !== ''));
        if (count($cycles) !== 1) {
            /* translators: %s: an ARMember plan name. */
            return sprintf(__('"%s" has more than one payment cycle, so its members can\'t all go into one variation. Leave it out of the map.', 'anypress-client'), $name);
        }
        if ($type !== 'subscription' || (string) ($info['repeat_interval'] ?? '') !== $cycles[0]['interval']) {
            /* translators: 1: an ARMember plan name, 2: a billing period such as yearly, 3: a FluentCart product and variation. */
            return sprintf(__('"%1$s" bills %2$s, but %3$s doesn\'t. Map it to a subscription variation billed %2$s.', 'anypress-client'), $name, str_replace('_', ' ', $cycles[0]['interval']), self::variation_title($variation));
        }

        return '';
    }

    /** Where members' postal addresses are read from: ARMember's profile fields. */
    private function addresses(): ARMemberAddresses
    {
        return $this->addresses ??= new ARMemberAddresses();
    }

    /**
     * Gives a customer the switch brought across the member's address from their ARMember profile, once per run, and
     * remembers the addresses made so undo takes them out.
     */
    private function address(int $customer, int $user_id, array &$state): void
    {
        if (!$customer || isset($state['addressed'][$customer])) {
            return;
        }
        $state['addressed'][$customer] = true;
        $state['addresses'] = array_merge($state['addresses'], $this->addresses()->give($customer, $user_id, $state['located']));
    }

    protected function sources(): array
    {
        $name = defined('MEMBERSHIPLITE_VERSION') || defined('MEMBERSHIP_VERSION') ? 'ARMember' : __('ARMember (switched off, its members are still here)', 'anypress-client');
        if (!self::present()) {
            return ['armember' => ['name' => 'ARMember', 'found' => false, 'counts' => []]];
        }
        $counts = [
            'products' => count(array_filter(self::plans(true), fn ($plan) => self::movable($plan) && !$this->target((int) $plan->arm_subscription_plan_id))),
            'customers' => count($this->people()),
            'orders' => count(self::payments()),
            'subscriptions' => count(array_filter($this->subscriptions(), fn ($item) => $item['how'] !== '')),
        ];

        if (!array_filter($counts) && self::plans(true)) {
            $name = __('ARMember (its paid plans all bill on a period FluentCart doesn\'t have, such as every two months, so nothing can move)', 'anypress-client');
        }

        return ['armember' => ['name' => $name, 'found' => (bool) array_filter($counts), 'counts' => array_filter($counts) ? $counts : []]];
    }

    protected function source_stays_needed(): bool
    {
        return (bool) array_filter($this->subscriptions(), fn ($item) => $item['how'] === '');
    }

    protected function target_counts(): array
    {
        if ($this->target_version() === '') {
            return ['products' => 0, 'customers' => 0, 'orders' => 0, 'subscriptions' => 0];
        }

        return [
            'products' => (int) (wp_count_posts('fluent-products')->publish ?? 0) + (int) (wp_count_posts('fluent-products')->draft ?? 0),
            'customers' => (int) Customer::query()->count(),
            // Without the records of a subscription's first payment the switch makes when the log has none.
            'orders' => (int) Order::query()->whereIn('type', ['payment', 'subscription'])->whereNotIn('id', array_map('intval', (array) ($this->state()['records'] ?? [])) ?: [0])->count(),
            'subscriptions' => (int) Subscription::query()->count(),
        ];
    }

    protected function target_blocker(array $counts): string
    {
        foreach (array_keys($this->map) as $plan) {
            $problem = $this->map_problem($plan);
            if ($problem !== '') {
                return $problem;
            }
        }

        return '';
    }

    protected function target_warnings(): array
    {
        $warnings = [];
        $how = array_count_values(array_column($this->subscriptions(), 'how'));
        $stripe_stays = $this->stripe_stays();
        if (!empty($how['stripe'])) {
            $warnings[] = $stripe_stays
                ? __('Stripe keeps charging the Stripe subscriptions. For FluentCart to record those renewals, connect FluentCart\'s Stripe to the same Stripe account ARMember uses and add FluentCart\'s webhook in Stripe. Keep ARMember\'s Stripe on as well: some Stripe subscriptions bill on a period FluentCart doesn\'t have and stay in ARMember, which records their payments only through its Stripe. ARMember then also logs the renewals of the subscriptions that moved, in its own payment log; FluentCart records each of them once.', 'anypress-client')
                : __('Stripe keeps charging the Stripe subscriptions. For FluentCart to record those renewals, connect FluentCart\'s Stripe to the same Stripe account ARMember uses and add FluentCart\'s webhook in Stripe, then switch ARMember\'s Stripe off so a renewal isn\'t recorded twice.', 'anypress-client');
        }
        if (!empty($how['manual'])) {
            $warnings[] = empty($how[''])
                ? __('Members who pay each period themselves pay their next renewal in FluentCart, on the date ARMember had it due. Switch ARMember off after the move so it doesn\'t also ask them to pay.', 'anypress-client')
                : __('Members who pay each period themselves pay their next renewal in FluentCart, on the date ARMember had it due. Turn off ARMember\'s renewal reminders for the plans that moved, so it doesn\'t also ask them to pay.', 'anypress-client');
            if (self::test_mode()) {
                $warnings[] = __('FluentCart is in test mode. ARMember\'s payments were real, so they come across as live orders, and FluentCart only asks for the next payment of a live subscription while the store is in live mode: set FluentCart > Settings > Store to live before the first renewal date.', 'anypress-client');
            }
        }
        $warnings = array_merge($warnings, $this->map_notes());
        $fields = $this->addresses()->labels();
        $warnings[] = $fields
            /* translators: %s: a list of ARMember profile fields. */
            ? sprintf(__('Members\' billing and shipping addresses come from these ARMember profile fields: %s. A customer who already has an address in FluentCart keeps it.', 'anypress-client'), implode(', ', $fields))
            : __('No ARMember profile field for a street address or city was found, so members come across without an address.', 'anypress-client');
        if (!empty($how[''])) {
            $warnings[] = __('Some subscriptions stay in ARMember (listed after the switch): ones charged automatically by PayPal or another gateway that only reports to ARMember, and ones billed on a period FluentCart doesn\'t have. While any are left, keep ARMember on so it goes on recording them; only the reminders for plans that moved (and its Stripe, unless Stripe subscriptions stay) should go off. Those members subscribe again through FluentCart when their ARMember subscription ends.', 'anypress-client');
        }

        return $warnings;
    }

    /**
     * What the map does, or how to make one: each mapped plan and its variation; else, when FluentCart already has
     * subscription or one-time variations, the ARMember plans and those variations with their ids.
     */
    private function map_notes(): array
    {
        $notes = [];
        foreach (self::plans(true) as $plan) {
            $target = $this->target((int) $plan->arm_subscription_plan_id);
            if ($target) {
                /* translators: 1: an ARMember plan name, 2: a FluentCart product and variation. */
                $notes[] = sprintf(__('Members of "%1$s" go into %2$s, keeping their own price and dates. No product is made for that plan.', 'anypress-client'), wp_strip_all_tags(stripslashes((string) $plan->arm_subscription_plan_name)), $target['title']);
            }
        }
        if ($notes || !self::present() || $this->target_version() === '') {
            return $notes;
        }
        $made = array_map('intval', (array) ($this->state()['products'] ?? []));
        $variations = \FluentCart\App\Models\ProductVariation::query()->whereNotIn('post_id', $made ?: [0])->orderBy('post_id')->orderBy('serial_index')->limit(50)->get()->all();
        $variations = array_filter($variations, fn ($variation) => get_post((int) $variation->post_id) !== null);
        if (!$variations) {
            return [];
        }
        $plans = array_map(fn ($plan) => (int) $plan->arm_subscription_plan_id . ' ' . wp_strip_all_tags(stripslashes((string) $plan->arm_subscription_plan_name)), array_values(array_filter(self::plans(true), [self::class, 'movable'])));
        $targets = array_map(function ($variation) {
            $info = (array) $variation->other_info;
            $interval = ($info['payment_type'] ?? '') === 'subscription' ? str_replace('_', ' ', (string) ($info['repeat_interval'] ?? '')) : __('one payment', 'anypress-client');

            return (int) $variation->id . ' ' . self::variation_title($variation) . ' (' . $interval . ')';
        }, array_values($variations));

        /* translators: 1: a list of ARMember plans with their ids, 2: a list of FluentCart variations with their ids. */
        return [sprintf(__('To put a plan\'s members into a product you made instead of a new one, map plan id to variation id (such as 12:41). ARMember plans: %1$s. FluentCart variations: %2$s.', 'anypress-client'), implode(', ', $plans), implode(', ', $targets))];
    }

    protected function compare_keys(): array
    {
        return ['products' => 'products', 'customers' => 'customers', 'orders' => 'orders', 'subscriptions' => 'subscriptions'];
    }

    protected function lost(string $source): array
    {
        return [
            __('ARMember\'s content rules (which pages each plan opens), its forms, profile pages, coupons, emails and shortcodes stay in ARMember: set them up again with FluentCart and FluentCommunity or FluentCRM.', 'anypress-client'),
            __('Free plans and plans members have cancelled: they run to their end date in ARMember and aren\'t made FluentCart subscriptions.', 'anypress-client'),
            __('Plans that lapsed in ARMember (suspended after a failed payment, overdue, or past their grace period) aren\'t made FluentCart subscriptions, though ARMember still lists them on the member: their past payments come across as orders.', 'anypress-client'),
            __('Subscriptions charged automatically by PayPal or any gateway but Stripe stay in ARMember, which keeps receiving their renewals.', 'anypress-client'),
            __('Payments that weren\'t completed (pending, failed or cancelled) stay in ARMember\'s payment log.', 'anypress-client'),
        ];
    }

    protected function import(string $source, array $before): array
    {
        $state = $this->state();
        $state += ['mode' => 'live', 'products' => [], 'variations' => [], 'customers' => [], 'orders' => [], 'records' => [], 'subscriptions' => [], 'addresses' => [], 'located' => [], 'targets' => []];
        $state['addressed'] = [];
        $save = function () use (&$state) {
            update_option($this->option(), $state, false);
        };
        $skipped = 0;
        $fixed = [];

        // Subscriptions an earlier undo kept (FluentCart had recorded a renewal) keep their product and paid orders:
        // reuse those instead of making them twice.
        $kept = (array) get_option($this->kept_option(), []);
        $reuse = [];
        $paid = [];
        foreach ($kept as $key => $held) {
            $subscription = strpos((string) $key, 'live:') === 0 ? Subscription::find((int) $held) : null;
            if (!$subscription) {
                continue;
            }
            $reuse[(int) ($subscription->config['armember_plan_id'] ?? 0)] = (int) $subscription->product_id;
            foreach (Order::whereIn('id', OrderTransaction::where('subscription_id', (int) $subscription->id)->pluck('order_id')->all() ?: [0])->get() as $made) {
                $log = (int) ($made->config['armember_log_id'] ?? 0);
                if ($log) {
                    $paid[$log] = (int) $made->id;
                }
            }
        }

        $state['targets'] = [];
        foreach (array_filter(self::plans(true), [self::class, 'movable']) as $plan) {
            $id = (int) $plan->arm_subscription_plan_id;
            // A mapped plan's members go into the chosen variation, every cycle of it (it has one) and a one-time plan's
            // payments alike. Its product isn't the switch's, so it isn't remembered for undo.
            $target = $this->target($id);
            if ($target) {
                $state['targets'][$id] = $target['product'];
                foreach (array_keys(self::cycles($plan)) as $index) {
                    $state['variations'][$id . ':' . $index] = $target['variation'];
                }
                $state['variations'][$id . ':once'] = $target['variation'];
                $save();
                continue;
            }
            $made = self::product($plan, (int) ($reuse[$id] ?? 0));
            if (!$made) {
                $skipped++;
                continue;
            }
            $state['products'][$id] = $made['product'];
            $state['variations'] += $made['variations'];
            $save();
        }

        $orders = [];
        foreach (self::payments() as $log) {
            $id = (int) $log->arm_log_id;
            if (!empty($paid[$id])) {
                $orders[$id] = $paid[$id];
                continue;
            }
            $customer = self::customer((int) $log->arm_user_id, $state);
            $this->address($customer, (int) $log->arm_user_id, $state);
            $save();
            if (!$customer) {
                $skipped++;
                continue;
            }
            $orders[$id] = $this->order($log, $customer, $state, $save);
        }

        $carried = ['stripe' => 0, 'manual' => 0];
        $retained = 0;
        $stayed = ['gateway' => [], 'period' => []];
        foreach ($this->subscriptions() as $item) {
            if ($item['how'] === '') {
                $skipped++;
                $stayed[$item['why']][] = $item['label'];
                continue;
            }
            $customer = self::customer($item['user'], $state);
            $this->address($customer, (int) $item['user'], $state);
            $save();
            if (!$customer) {
                $skipped++;
                continue;
            }
            $held = (int) ($kept['live:' . $item['key']] ?? 0);
            if ($held && Subscription::find($held)) {
                $retained++;
                continue;
            }
            $bills = array_values(array_filter(array_map(fn ($log) => (int) ($orders[$log] ?? 0), $item['logs'])));
            $trials = array_values(array_filter(array_map(fn ($log) => (int) ($orders[$log] ?? 0), $item['trials'])));
            $this->carry($item, $customer, $bills, $trials, $state, $save);
            $carried[$item['how']]++;
        }
        if ($carried['stripe']) {
            /* translators: %d: a number of subscriptions. */
            $fixed[] = sprintf(__('%d Stripe subscriptions came across with their Stripe subscription id, start date and next due date: Stripe goes on charging them, and FluentCart records each renewal once its Stripe is connected to the same account.', 'anypress-client'), $carried['stripe']);
        }
        if ($carried['manual']) {
            /* translators: %d: a number of subscriptions. */
            $fixed[] = sprintf(__('%d subscriptions members paid each period themselves came across with their start date and next due date: FluentCart asks for the next payment on that date.', 'anypress-client'), $carried['manual']);
        }
        if ($stayed['gateway']) {
            /* translators: %s: a list of members and plans. */
            $fixed[] = sprintf(__('Charged automatically by PayPal or another gateway, so they stay in ARMember: %s.', 'anypress-client'), self::listed($stayed['gateway']));
        }
        if ($stayed['period']) {
            /* translators: %s: a list of members and plans. */
            $fixed[] = sprintf(__('Billed on a period FluentCart doesn\'t have (every two months, say), so they stay in ARMember: %s.', 'anypress-client'), self::listed($stayed['period']));
        }
        if ($stayed['gateway'] || $stayed['period']) {
            $fixed[] = $this->stripe_stays()
                ? __('Keep ARMember and its Stripe on while those subscriptions run, so it goes on recording their payments: switch off only its renewal reminders for the plans that moved.', 'anypress-client')
                : __('Keep ARMember on while those subscriptions run, so it goes on recording their payments: switch off only its Stripe and its renewal reminders for the plans that moved.', 'anypress-client');
        }
        $cancelled = array_column(array_filter($this->members(), fn ($item) => $item['cancelled']), 'label');
        if ($cancelled) {
            /* translators: %s: a list of members and plans. */
            $fixed[] = sprintf(__('Cancelled in ARMember, so they run to their end date there and weren\'t made subscriptions: %s.', 'anypress-client'), self::listed($cancelled));
        }
        $lapsed = array_column(array_filter($this->members(), fn ($item) => $item['lapsed'] && !$item['cancelled']), 'label');
        if ($lapsed) {
            /* translators: %s: a list of members and plans. */
            $fixed[] = sprintf(__('Lapsed in ARMember (a failed or overdue payment, or a grace period that ended), so they weren\'t made subscriptions; their past payments came across as orders: %s.', 'anypress-client'), self::listed($lapsed));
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

        if ($state['addresses']) {
            /* translators: 1: a number of addresses, 2: a list of ARMember profile fields. */
            $fixed[] = sprintf(__('%1$d billing and shipping addresses came across from the members\' ARMember profile fields (%2$s).', 'anypress-client'), count($state['addresses']), implode(', ', $this->addresses()->labels()));
        }

        return ['mode' => 'live', 'products' => $state['products'], 'variations' => $state['variations'], 'customers' => $state['customers'], 'orders' => $state['orders'], 'records' => $state['records'], 'subscriptions' => $state['subscriptions'], 'addresses' => $state['addresses'], 'located' => $state['located'], 'targets' => $state['targets'], 'skipped' => $skipped, 'fixed' => $fixed];
    }

    protected function remove(array $state, bool $dry_run): array
    {
        if ($this->target_version() === '') {
            return ['products' => 0, 'customers' => 0, 'orders' => 0, 'subscriptions' => 0, 'kept' => 0];
        }

        $addresses = array_map('intval', (array) ($state['addresses'] ?? []));
        $removed = SureCartBilling::remove($state, $dry_run, $this->kept_option(), 'armember_subscription_key');
        // The addresses the switch added go too, except those of a customer kept with a subscription undo kept.
        if ($addresses && !$dry_run) {
            $kept = array_map('intval', Subscription::whereIn('id', array_map('intval', array_values((array) get_option($this->kept_option(), []))) ?: [0])->pluck('customer_id')->all());
            \FluentCart\App\Models\CustomerAddresses::whereIn('id', $addresses)->whereNotIn('customer_id', $kept ?: [0])->delete();
            // A customer who was already in FluentCart stays: empty the location fields the switch filled on it.
            ARMemberAddresses::unlocate((array) ($state['located'] ?? []), $kept);
        }

        return $removed;
    }

    /** Up to 25 members and plans, comma-separated. */
    private static function listed(array $labels): string
    {
        return implode(', ', array_slice($labels, 0, 25)) . (count($labels) > 25 ? ', ...' : '');
    }

    /** Whether FluentCart's store is in test mode, where it doesn't renew the live subscriptions the switch makes. */
    private static function test_mode(): bool
    {
        return (((array) get_option('fluent_cart_store_settings', []))['order_mode'] ?? 'live') === 'test';
    }

    /** Where undo remembers the subscriptions it kept, by member and plan. */
    private function kept_option(): string
    {
        return $this->option() . '_kept';
    }

    /** FluentCart's interval for an ARMember billing period ('M', 1 => 'monthly'), or '' when it has none. */
    public static function interval(string $type, int $length): string
    {
        return self::INTERVALS[strtoupper($type) . ':' . max(1, $length)] ?? '';
    }

    /** An ARMember amount (a decimal such as 49.00) in cents. */
    private static function cents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /**
     * A date ARMember wrote as a Unix time of the site's local clock (it uses strtotime(current_time('mysql'))) as the
     * UTC date FluentCart keeps, or ''.
     */
    public static function local_time($time): string
    {
        return is_numeric($time) && (int) $time > 0 ? get_gmt_from_date(gmdate('Y-m-d H:i:s', (int) $time)) : '';
    }

    /** Whether this site has ARMember data to move: ARMember's plans table, with ARMember on or off. */
    public static function present(): bool
    {
        return self::arm_table('arm_subscription_plans');
    }

    /*
     * ARMember's plans and payments are read straight from its tables, and each member's plan from user meta. ARMember's
     * own classes only load while it is switched on, and this switch is meant to work after it has been switched off too
     * (often once its licence has lapsed, or with ARMember Lite gone from wordpress.org). The reads are read-only,
     * prepared, and run once in an admin's run, so there is nothing to cache.
     */

    private static function arm_table(string $table): bool
    {
        global $wpdb;

        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . $table))) !== ''; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
    }

    /** ARMember's plans that aren't deleted, oldest first; with $paid only the ones that cost something. */
    private static function plans(bool $paid = false): array
    {
        global $wpdb;
        if (!self::present()) {
            return [];
        }
        $plans = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE arm_subscription_plan_is_delete = %d ORDER BY arm_subscription_plan_id', $wpdb->prefix . 'arm_subscription_plans', 0)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.

        return $paid ? array_values(array_filter($plans, fn ($plan) => (string) $plan->arm_subscription_plan_type !== 'free')) : $plans;
    }

    /** Paid ARMember payments of more than nothing, by members who still have an account, oldest first. */
    private static function payments(): array
    {
        global $wpdb;
        if (!self::arm_table('arm_payment_log')) {
            return [];
        }

        return (array) $wpdb->get_results($wpdb->prepare('SELECT l.* FROM %i l JOIN %i u ON u.ID = l.arm_user_id WHERE l.arm_transaction_status IN (%s, %s, %s) AND l.arm_amount > 0 ORDER BY l.arm_payment_date, l.arm_log_id', $wpdb->prefix . 'arm_payment_log', $wpdb->users, self::PAID[0], self::PAID[1], self::PAID[2])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
    }

    /** The members who hold a plan in ARMember: user id => plan ids, from ARMember's own "arm_user_plan_ids" meta. */
    private static function holders(): array
    {
        global $wpdb;
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT m.user_id, m.meta_value FROM %i m JOIN %i u ON u.ID = m.user_id WHERE m.meta_key = %s ORDER BY m.user_id', $wpdb->usermeta, $wpdb->users, 'arm_user_plan_ids')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
        $holders = [];
        foreach ($rows as $row) {
            $holders[(int) $row->user_id] = array_values(array_filter(array_map('intval', (array) maybe_unserialize($row->meta_value))));
        }

        return $holders;
    }

    /** A plan's options, from ARMember's row (or the copy it keeps on a member's plan). */
    private static function options($plan): array
    {
        $plan = (array) $plan;

        return (array) maybe_unserialize($plan['arm_subscription_plan_options'] ?? []);
    }

    /** Whether an ARMember plan bills again and again (ARM_Plan_Lite::is_recurring()). */
    private static function recurring($plan): bool
    {
        $options = self::options($plan);

        return ($options['access_type'] ?? '') !== 'lifetime' && ($options['payment_type'] ?? '') === 'subscription';
    }

    /**
     * A recurring plan's payment cycles as ARMember bills them (ARM_Plan_Lite::prepare_recurring_data()): cycle index =>
     * ['label', 'amount' (cents), 'interval', 'period' ('2 M' when FluentCart has no interval), 'times' (0 = until
     * cancelled)]. A plan without cycles of its own has one, index 0, from its recurring settings.
     */
    private static function cycles($plan): array
    {
        $options = self::options($plan);
        $cycles = [];
        if (!empty($options['payment_cycles']) && is_array($options['payment_cycles'])) {
            foreach ($options['payment_cycles'] as $index => $cycle) {
                $cycle = (array) $cycle;
                $type = (string) ($cycle['billing_type'] ?? '') ?: 'M';
                $length = (int) ($cycle['billing_cycle'] ?? 1) ?: 1;
                $times = (string) ($cycle['recurring_time'] ?? '');
                $cycles[(int) $index] = ['label' => (string) ($cycle['cycle_label'] ?? ''), 'amount' => self::cents($cycle['cycle_amount'] ?? 0), 'interval' => self::interval($type, $length), 'period' => $length . ' ' . $type, 'times' => $times !== 'infinite' ? (int) $times : 0];
            }

            return $cycles;
        }
        $recurring = (array) ($options['recurring'] ?? []);
        $type = (string) ($recurring['type'] ?? '') ?: 'M';
        $field = ['D' => 'days', 'W' => 'weeks', 'M' => 'months', 'Y' => 'years'][strtoupper($type)] ?? '';
        $length = $field !== '' ? ((int) ($recurring[$field] ?? 1) ?: 1) : 1;
        $times = (string) ($recurring['time'] ?? '');
        $cycles[0] = ['label' => '', 'amount' => self::cents(((array) $plan)['arm_subscription_plan_amount'] ?? 0), 'interval' => self::interval($type, $length), 'period' => $length . ' ' . $type, 'times' => $times !== 'infinite' ? (int) $times : 0];

        return $cycles;
    }

    /** A plan's free trial in days (FluentCart counts trials in days), 0 when it has none or a paid one. */
    private static function trial_days($plan): int
    {
        $trial = (array) (self::options($plan)['trial'] ?? []);
        if (empty($trial['is_trial_period']) || (float) ($trial['amount'] ?? 0) > 0) {
            return 0;
        }
        $type = strtoupper((string) ($trial['type'] ?? 'D'));
        $field = ['D' => 'days', 'W' => 'weeks', 'M' => 'months', 'Y' => 'years'][$type] ?? 'days';
        $days = ((int) ($trial[$field] ?? 1) ?: 1) * (['D' => 1, 'W' => 7, 'M' => 30, 'Y' => 365][$type] ?? 1);

        return min(365, $days);
    }

    /** Whether a plan can become a FluentCart product: a one-time plan, or a recurring one with a period FluentCart has. */
    private static function movable($plan): bool
    {
        return !self::recurring($plan) || (bool) array_filter(self::cycles($plan), fn ($cycle) => $cycle['interval'] !== '');
    }

    /**
     * A draft FluentCart product for an ARMember plan, made by FluentCart's own bulk insert: one variation per payment
     * cycle of a recurring plan (a cycle FluentCart has no interval for is left out), or one one-time variation.
     *
     * @return array{product: int, variations: array<string, int>}|null
     */
    private static function product($plan, int $existing = 0): ?array
    {
        $id = (int) $plan->arm_subscription_plan_id;
        $variants = [];
        $ids = [];
        if (self::recurring($plan)) {
            $trial = self::trial_days($plan);
            foreach (self::cycles($plan) as $index => $cycle) {
                if ($cycle['interval'] === '') {
                    continue;
                }
                $variants[] = [
                    'variation_title' => $cycle['label'] ?: ucfirst(str_replace('_', ' ', $cycle['interval'])),
                    'item_price' => $cycle['amount'],
                    'other_info' => array_filter([
                        'payment_type' => 'subscription',
                        'repeat_interval' => $cycle['interval'],
                        'times' => $cycle['times'] > 1 ? $cycle['times'] : '',
                        'trial_days' => $trial ?: '',
                        'manage_setup_fee' => 'no',
                    ]),
                ];
                $ids[] = $id . ':' . $index;
            }
        } else {
            $variants[] = ['variation_title' => __('One payment', 'anypress-client'), 'item_price' => self::cents($plan->arm_subscription_plan_amount), 'other_info' => ['payment_type' => 'onetime']];
            $ids[] = $id . ':once';
        }
        if (!$variants) {
            return null;
        }
        if ($existing && get_post($existing)) {
            $made = array_map('intval', (array) get_post_meta($existing, '_armember_variations', true));

            return ['product' => $existing, 'variations' => $made ?: self::variations($existing, $ids)];
        }
        $result = (new \FluentCart\App\Services\BulkProductInsertService())->insertChunk([[
            '_cid' => 'armember',
            'post_title' => wp_strip_all_tags(stripslashes((string) $plan->arm_subscription_plan_name)) ?: 'ARMember plan',
            'post_content' => wp_kses_post(stripslashes((string) $plan->arm_subscription_plan_description)),
            'post_status' => 'draft',
            'detail' => ['fulfillment_type' => 'digital', 'variation_type' => count($variants) > 1 ? 'simple_variations' : 'simple'],
            'variants' => $variants,
        ]]);
        $made = (int) ($result['created'][0]['id'] ?? 0);
        if (!$made) {
            return null;
        }
        update_post_meta($made, '_armember_plan_id', $id);
        $variations = self::variations($made, $ids);
        update_post_meta($made, '_armember_variations', $variations);

        return ['product' => $made, 'variations' => $variations];
    }

    /**
     * A FluentCart product's variations by the ARMember cycles they were made from, in the order they were made.
     *
     * @param array<int, string> $ids The cycles' keys, in order.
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
     * Every member's plans that are still running, as ARMember keeps them: list of ['key' => "user:plan", 'user',
     * 'plan', 'label', 'cycle', 'detail' (the plan as the member bought it), 'meta', 'cancelled', 'logs' (their paid
     * payments' log ids, oldest first)]. Free and lifetime plans and ones that have ended aren't listed.
     */
    private function members(): array
    {
        if ($this->members !== null) {
            return $this->members;
        }
        $this->members = [];
        if (!self::present()) {
            return $this->members;
        }
        $plans = [];
        foreach (self::plans() as $plan) {
            $plans[(int) $plan->arm_subscription_plan_id] = $plan;
        }
        $logs = [];
        $trials = [];
        foreach (self::payments() as $log) {
            $key = (int) $log->arm_user_id . ':' . (int) $log->arm_plan_id;
            if (!empty($log->arm_is_trial)) {
                $trials[$key][] = (int) $log->arm_log_id;
            } else {
                $logs[$key][] = (int) $log->arm_log_id;
            }
        }
        $now = time();
        foreach (self::holders() as $user_id => $plan_ids) {
            $user = get_userdata($user_id);
            $suspended = array_map('intval', (array) get_user_meta($user_id, 'arm_user_suspended_plan_ids', true));
            foreach ($plan_ids as $plan_id) {
                $meta = (array) get_user_meta($user_id, 'arm_user_plan_' . $plan_id, true);
                $detail = !empty($meta['arm_current_plan_detail']) ? (object) (array) $meta['arm_current_plan_detail'] : ($plans[$plan_id] ?? null);
                if (!$detail || !self::recurring($detail)) {
                    continue;
                }
                $expires = self::local_time($meta['arm_expire_plan'] ?? '');
                if ($expires !== '' && strtotime($expires . ' UTC') <= $now) {
                    continue;
                }
                $name = wp_strip_all_tags(stripslashes((string) ($detail->arm_subscription_plan_name ?? '')));
                $this->members[] = [
                    'key' => $user_id . ':' . $plan_id,
                    'user' => $user_id,
                    'plan' => $plan_id,
                    'label' => ($user ? $user->user_email : '#' . $user_id) . ' (' . $name . ')',
                    'cycle' => (int) ($meta['arm_payment_cycle'] ?? 0),
                    'detail' => $detail,
                    'meta' => $meta,
                    'cancelled' => !empty($meta['arm_cencelled_plan']),
                    'lapsed' => in_array($plan_id, $suspended, true) || self::lapsed($meta, $now),
                    'logs' => $logs[$user_id . ':' . $plan_id] ?? [],
                    'trials' => $trials[$user_id . ':' . $plan_id] ?? [],
                ];
            }
        }

        return $this->members;
    }

    /**
     * The running, not cancelled recurring plans, each with 'how' it goes on being paid: 'stripe' (a Stripe Billing
     * subscription, charged by Stripe), 'manual' (the member pays each period) or '' (charged by PayPal or another
     * gateway, so it stays in ARMember); and 'stripe_id', 'interval'. A cycle FluentCart has no interval for stays too.
     */
    private function subscriptions(): array
    {
        $out = [];
        foreach ($this->members() as $item) {
            if ($item['cancelled'] || $item['lapsed']) {
                continue;
            }
            $meta = $item['meta'];
            $cycles = self::cycles($item['detail']);
            $cycle = $cycles[$item['cycle']] ?? reset($cycles);
            $stripe_id = (string) ($meta['arm_subscr_id'] ?? '');
            $gateway = (string) ($meta['arm_user_gateway'] ?? '');
            $how = '';
            if (($meta['arm_payment_mode'] ?? '') === 'manual_subscription') {
                $how = 'manual';
            } elseif ($gateway === 'stripe' && strpos($stripe_id, 'sub_') === 0) {
                $how = 'stripe';
            }
            $why = $how === '' ? 'gateway' : '';
            if (!$cycle || $cycle['interval'] === '') {
                $how = '';
                $why = 'period';
            }
            $out[] = $item + ['how' => $how, 'why' => $why, 'stripe_id' => $how === 'stripe' ? $stripe_id : '', 'gateway' => $gateway, 'cycle_data' => $cycle ?: []];
        }

        return $out;
    }

    /**
     * Whether a member's plan has lapsed though ARMember still lists it: ARMember keeps a plan on the member when a
     * payment fails (it puts it in arm_user_suspended_plan_ids, checked by the caller) and keeps a plan the member pays
     * each period after the period ends. So a grace period that has ended, or a member-paid plan whose next payment
     * is past due, lapsed too (ARMember's own daily check may not have run, with ARMember switched off).
     */
    private static function lapsed(array $meta, int $now): bool
    {
        $grace = (string) ($meta['arm_grace_period_end'] ?? '');
        if (!empty($meta['arm_is_user_in_grace']) && $grace !== '' && (is_numeric($grace) ? (int) $grace : (int) strtotime($grace)) <= $now) {
            return true;
        }
        $due = self::local_time($meta['arm_next_due_payment'] ?? '');

        return ($meta['arm_payment_mode'] ?? '') === 'manual_subscription' && empty($meta['arm_is_user_in_grace']) && $due !== '' && strtotime($due . ' UTC') <= $now;
    }

    /** Whether a Stripe subscription stays in ARMember (a period FluentCart doesn't have), so ARMember's Stripe must stay on. */
    private function stripe_stays(): bool
    {
        foreach ($this->subscriptions() as $item) {
            if ($item['how'] === '' && $item['gateway'] === 'stripe' && strpos((string) ($item['meta']['arm_subscr_id'] ?? ''), 'sub_') === 0) {
                return true;
            }
        }

        return false;
    }

    /** The members a switch would bring across: payers and subscribers, by user id. */
    private function people(): array
    {
        $people = [];
        foreach (self::payments() as $log) {
            $people[(int) $log->arm_user_id] = true;
        }
        foreach ($this->subscriptions() as $item) {
            if ($item['how'] !== '') {
                $people[$item['user']] = true;
            }
        }

        return array_keys($people);
    }

    /**
     * The FluentCart customer for an ARMember member: one with the same email if there is one, else a new one linked to
     * the member's WordPress user (remembered for undo).
     */
    private static function customer(int $user_id, array &$state): int
    {
        $user = get_userdata($user_id);
        $email = $user ? sanitize_email((string) $user->user_email) : '';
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
        $made = Customer::create([
            'user_id' => $user_id,
            'email' => $email,
            'first_name' => (string) $user->first_name,
            'last_name' => (string) $user->last_name,
            'status' => 'active',
        ]);
        $state['customers'][$key] = (int) $made->id;

        return (int) $made->id;
    }

    /**
     * The name an order item or subscription shows: the product's title, with the variation's for a product the admin
     * made (the products the switch makes are named after the plan already), or ''.
     */
    private static function item_title(int $product, int $variation): string
    {
        if (!$product) {
            return '';
        }
        $row = !get_post_meta($product, '_armember_plan_id', true) ? \FluentCart\App\Models\ProductVariation::find($variation) : null;

        return $row ? self::variation_title($row) : (string) get_the_title($product);
    }

    /** Which FluentCart payment method an ARMember gateway's payments are shown under. */
    private static function method(string $gateway): array
    {
        return $gateway === 'stripe' ? ['stripe', 'Stripe'] : ['offline_payment', 'ARMember (' . (self::GATEWAYS[$gateway] ?? ucwords(str_replace('_', ' ', $gateway))) . ')'];
    }

    /** One paid ARMember payment as a FluentCart order with its item and payment, on the date it was paid. */
    private function order(object $log, int $customer, array &$state, callable $save): int
    {
        $plan = (int) $log->arm_plan_id;
        $recurring = (string) $log->arm_payment_type === 'subscription';
        $cycle = max(0, (int) $log->arm_payment_cycle);
        $variation = (int) ($state['variations'][$plan . ':' . ($recurring ? $cycle : 'once')] ?? ($state['variations'][$plan . ':0'] ?? 0));
        $total = self::cents($log->arm_amount);
        $date = self::paid_at($log);
        [$method, $title] = self::method((string) $log->arm_payment_gateway);
        $currency = strtoupper((string) $log->arm_currency) ?: self::currency();
        $product = (int) ($state['products'][$plan] ?? ($state['targets'][$plan] ?? 0));
        $name = self::item_title($product, $variation) ?: 'ARMember plan ' . $plan;
        $made = Order::create([
            'status' => 'completed',
            'type' => $recurring ? 'subscription' : 'payment',
            'fulfillment_type' => 'digital',
            'customer_id' => $customer,
            'payment_method' => $method,
            'payment_method_title' => $title,
            'payment_status' => 'paid',
            'currency' => $currency,
            'subtotal' => $total,
            'total_amount' => $total,
            'total_paid' => $total,
            'mode' => 'live',
            'completed_at' => $date,
            'created_at' => $date,
            'note' => sprintf('ARMember payment %d', (int) $log->arm_log_id),
            'config' => ['armember_log_id' => (int) $log->arm_log_id],
        ]);
        $state['orders'][] = (int) $made->id;
        $save();
        OrderItem::create([
            'order_id' => (int) $made->id,
            'post_id' => $product,
            'object_id' => $variation,
            'post_title' => $name,
            'title' => $name,
            'fulfillment_type' => 'digital',
            'payment_type' => $recurring ? 'subscription' : 'onetime',
            'quantity' => 1,
            'unit_price' => $total,
            'subtotal' => $total,
            'line_total' => $total,
            'other_info' => ['armember_log_id' => (int) $log->arm_log_id],
        ]);
        OrderTransaction::create([
            'order_id' => (int) $made->id,
            'order_type' => $recurring ? 'subscription' : 'payment',
            'vendor_charge_id' => (string) $log->arm_transaction_id,
            'payment_method' => $method,
            'payment_mode' => 'live',
            'payment_method_type' => $method === 'stripe' ? 'card' : (string) $log->arm_payment_gateway,
            'currency' => $currency,
            'transaction_type' => 'charge',
            'status' => 'succeeded',
            'total' => $total,
            'created_at' => $date,
            'meta' => ['armember_log_id' => (int) $log->arm_log_id],
        ]);

        return (int) $made->id;
    }

    /**
     * When an ARMember payment was made, in UTC. ARMember writes arm_payment_date with the site's clock
     * (current_time('mysql')), except for PayPal's IPN, which writes PayPal's own time through PHP's date(), so in UTC;
     * arm_created_date (when ARMember logged it) is always the site's clock.
     */
    private static function paid_at(object $log): string
    {
        $date = (string) $log->arm_payment_date;
        $local = get_gmt_from_date($date) ?: gmdate('Y-m-d H:i:s');
        if ((string) $log->arm_payment_gateway !== 'paypal' || strtotime($date . ' UTC') === false) {
            return $local;
        }
        // Every paid PayPal log ARMember 4 writes comes from its IPN (arm_store_paypal_log), which stores PayPal's own
        // time in UTC; its site-clock PayPal writers only log free and cancelled ones, which don't come across. So a PayPal
        // date is UTC however late the IPN came. Only a date after the log was made can't be UTC: read that as site time.
        $created = !empty($log->arm_created_date) && strpos((string) $log->arm_created_date, '1970-') !== 0 ? get_gmt_from_date((string) $log->arm_created_date) : '';
        if ($created !== '' && strtotime($date . ' UTC') > strtotime($created . ' UTC')) {
            return $local;
        }

        return $date;
    }

    /** ARMember's shop currency (its general settings' "paymentcurrency", or a custom one), USD when unset. */
    private static function currency(): string
    {
        $settings = (array) maybe_unserialize(get_option('arm_global_settings', []));
        $general = (array) ($settings['general_settings'] ?? []);
        $custom = (array) ($general['custom_currency'] ?? []);
        $currency = !empty($custom['status']) ? (string) ($custom['shortname'] ?? '') : (string) ($general['paymentcurrency'] ?? '');

        return strtoupper($currency) ?: 'USD';
    }

    /** The first Stripe customer id ("cus_") among the Stripe details ARMember keeps on a member's plan, or ''. */
    private static function stripe_customer(array $meta): string
    {
        $found = '';
        array_walk_recursive($meta, function ($value) use (&$found) {
            if ($found === '' && is_string($value) && preg_match('/^cus_\w+$/', $value)) {
                $found = $value;
            }
        });

        return $found;
    }

    /**
     * A running ARMember plan as a FluentCart subscription, on its first paid order (or a record of it made here when
     * the log has none), started when the member joined and next due when ARMember had it due. $bills are the FluentCart
     * orders made from its paid payments: their payments are tied to it, as FluentCart counts its payments from them.
     * $trials are the orders of paid trials, tied to it too but not counted as billing periods.
     */
    private function carry(array $item, int $customer, array $bills, array $trials, array &$state, callable $save): void
    {
        $meta = $item['meta'];
        $cycle = $item['cycle_data'];
        $stripe = $item['how'] === 'stripe';
        $product = (int) ($state['products'][$item['plan']] ?? ($state['targets'][$item['plan']] ?? 0));
        $variation = (int) ($state['variations'][$item['plan'] . ':' . $item['cycle']] ?? ($state['variations'][$item['plan'] . ':0'] ?? 0));
        $title = self::item_title($product, $variation) ?: wp_strip_all_tags(stripslashes((string) ($item['detail']->arm_subscription_plan_name ?? 'ARMember plan')));
        $started = self::local_time($meta['arm_start_plan'] ?? '') ?: gmdate('Y-m-d H:i:s');
        $currency = self::currency();
        $first = $bills[0] ?? ($trials[0] ?? 0);
        [$method] = self::method($stripe ? 'stripe' : $item['gateway']);
        if (!$first) {
            $record = Order::create([
                'status' => 'completed',
                'type' => 'subscription',
                'fulfillment_type' => 'digital',
                'customer_id' => $customer,
                'payment_method' => $method,
                'payment_method_title' => self::method($stripe ? 'stripe' : $item['gateway'])[1],
                'payment_status' => 'paid',
                'currency' => $currency,
                'subtotal' => 0,
                'total_amount' => 0,
                'total_paid' => 0,
                'mode' => 'live',
                'completed_at' => $started,
                'created_at' => $started,
                'note' => sprintf('ARMember plan %d of user %d', $item['plan'], $item['user']),
                'config' => ['armember_subscription_key' => $item['key']],
            ]);
            $first = (int) $record->id;
            $state['orders'][] = $first;
            $state['records'][] = $first;
            $save();
            OrderItem::create([
                'order_id' => $first,
                'post_id' => $product,
                'object_id' => $variation,
                'post_title' => $title,
                'title' => $title,
                'fulfillment_type' => 'digital',
                'payment_type' => 'subscription',
                'quantity' => 1,
                'unit_price' => (int) $cycle['amount'],
                'subtotal' => 0,
                'line_total' => 0,
                'other_info' => ['payment_type' => 'subscription', 'repeat_interval' => $cycle['interval']],
            ]);
        }
        $trialing = !empty($meta['arm_is_trial_plan']) && self::local_time($meta['arm_trial_end'] ?? '') !== '' && strtotime(self::local_time($meta['arm_trial_end']) . ' UTC') > time();
        $next = self::local_time($meta['arm_next_due_payment'] ?? '') ?: self::local_time($meta['arm_expire_plan'] ?? '');
        $done = (int) ($meta['arm_completed_recurring'] ?? 0);
        $subscription = Subscription::create([
            'customer_id' => $customer,
            'parent_order_id' => $first,
            'product_id' => $product,
            'variation_id' => $variation,
            'item_name' => $title,
            'currency' => $currency,
            'quantity' => 1,
            'billing_interval' => $cycle['interval'],
            'signup_fee' => 0,
            'recurring_amount' => (int) $cycle['amount'],
            'recurring_tax_total' => 0,
            'recurring_total' => (int) $cycle['amount'],
            'bill_times' => $cycle['times'] > 1 ? $cycle['times'] : 0,
            'bill_count' => max($done, count($bills)),
            'collection_method' => $stripe ? 'automatic' : 'manual',
            'trial_days' => $trialing ? self::trial_days($item['detail']) : 0,
            'trial_ends_at' => $trialing ? self::local_time($meta['arm_trial_end']) : null,
            'next_billing_date' => $next !== '' ? $next : null,
            'vendor_customer_id' => $stripe ? self::stripe_customer($meta) : '',
            'vendor_plan_id' => '',
            'vendor_subscription_id' => $item['stripe_id'],
            'current_payment_method' => $method,
            'status' => $trialing ? 'trialing' : 'active',
            'config' => ['armember_subscription_key' => $item['key'], 'armember_plan_id' => $item['plan'], 'currency' => $currency, 'migrated_from' => 'armember'],
        ]);
        $state['subscriptions'][] = (int) $subscription->id;
        $save();
        // The date the member joined, which FluentCart's model doesn't take on create.
        Subscription::where('id', (int) $subscription->id)->update(['created_at' => $started]);
        if ($bills || $trials) {
            OrderTransaction::whereIn('order_id', array_merge($bills, $trials))->update(['subscription_id' => (int) $subscription->id]);
        }
        // FluentCart recounts bill_count from the paid charges tied to a subscription on each renewal: paid trials
        // aren't billing periods, and periods ARMember counted whose payment log is gone still are.
        if ($trials) {
            $subscription->updateMeta('billed_cycles_deduction', count($trials));
        }
        if ($done > count($bills)) {
            $subscription->updateMeta('billed_cycles_offset', $done - count($bills));
        }
    }
}
