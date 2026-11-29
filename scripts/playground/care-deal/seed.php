<?php
// The shop for the Black Friday Care check: a website plan paid monthly or yearly (its feed has no product_type, as on the
// live shop), Care (slug "care") monthly and yearly, and a customer. The ids go in the option care_deal_ids.
if (!(new \FluentCart\Api\StoreSettings())->get('customer_profile_page_id')) { (new \FluentCart\App\CPT\Pages())->createPages(); }

$product = static function (string $title, string $slug, array $prices, int $trial) {
    $id = wp_insert_post(['post_type' => 'fluent-products', 'post_status' => 'publish', 'post_title' => $title, 'post_name' => $slug]);
    \FluentCart\App\Models\ProductDetail::query()->create(['post_id' => $id, 'fulfillment_type' => 'digital', 'min_price' => min($prices), 'max_price' => max($prices), 'variation_type' => 'simple_variations', 'stock_availability' => 'in-stock']);
    $variations = [];
    $i = 1;
    foreach ($prices as $interval => $price) {
        $variations[$interval] = (int) \FluentCart\App\Models\ProductVariation::query()->create([
            'post_id' => $id, 'variation_title' => ucfirst($interval), 'item_price' => $price, 'serial_index' => $i++, 'item_status' => 'active',
            'payment_type' => 'subscription', 'stock_status' => 'in-stock', 'fulfillment_type' => 'digital',
            'other_info' => ['payment_type' => 'subscription', 'repeat_interval' => $interval, 'times' => '', 'trial_days' => (string) $trial, 'manage_setup_fee' => 'no'],
        ])->id;
    }
    return [$id, $variations];
};

[$plan_id, $plan] = $product('Website (Small)', 'website-small', ['monthly' => 1200, 'yearly' => 12000], 7);
\FluentCart\App\Models\ProductMeta::query()->create([
    'object_id' => $plan_id, 'object_type' => 'product_integration', 'meta_key' => 'anypress_provisioning',
    'meta_value' => ['enabled' => 'yes', 'name' => 'Website (Small)', 'role' => 'website', 'size' => 'small', 'event_trigger' => ['subscription_activated']],
]);
[$care_id, $care] = $product('Care', 'care', ['monthly' => 7900, 'yearly' => 79000], 0);
\FluentCart\App\Models\ProductMeta::query()->create([
    'object_id' => $care_id, 'object_type' => 'product_integration', 'meta_key' => 'anypress_provisioning',
    'meta_value' => ['enabled' => 'yes', 'name' => 'Care', 'product_type' => 'care'],
]);

$customer = \FluentCart\App\Models\Customer::query()->create(['email' => 'yearly@example.com', 'first_name' => 'Ada', 'last_name' => 'Baker']);

update_option('care_deal_ids', [
    'plan' => $plan_id, 'plan_monthly' => $plan['monthly'], 'plan_yearly' => $plan['yearly'],
    'care' => $care_id, 'care_monthly' => $care['monthly'], 'care_yearly' => $care['yearly'],
    'customer' => (int) $customer->id,
], false);
flush_rewrite_rules();
echo "seeded plan {$plan_id} (monthly {$plan['monthly']}, yearly {$plan['yearly']}), care {$care_id} (monthly {$care['monthly']})\n";
