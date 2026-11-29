// Black Friday on the shop (the AnyPress shop plugin, anypress-shop.php) on WordPress Playground: a website plan paid
// yearly inside the deal window gets one Care code and one email with a link; the code takes 100% off Care Monthly's
// first payment only, once, for a guest, and the link opens Care's checkout with it applied. Monthly plans, Care's own
// orders and orders outside the window get nothing, and running the order-paid step twice makes one code.
//
//   npm run care-deal

import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';

const HERE = dirname(fileURLToPath(import.meta.url));
const HOST = resolve(HERE, '../../packages/anypress-host');

const cli = await runCLI({
    command: 'server',
    wp: `https://wordpress.org/wordpress-${process.env.PLAYGROUND_WP || '7.1.4'}.zip`,
    php: '8.3',
    port: Number(process.env.PLAYGROUND_PORT || 9437),
    blueprint: {
        steps: [
            { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: '/tmp/debug.log', WP_DEBUG_DISPLAY: false, AUTOMATIC_UPDATER_DISABLED: true, DISABLE_WP_CRON: true } },
            { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(resolve(HERE, 'preview-zips/anypress.zip')) }, options: { activate: true } },
            { step: 'installPlugin', pluginData: { resource: 'wordpress.org/plugins', slug: 'fluent-cart' }, options: { activate: true } },
            { step: 'mkdir', path: '/wordpress/wp-content/mu-plugins' },
            { step: 'cp', fromPath: '/wordpress/wp-content/anypress-shop/sqlite-json.php', toPath: '/wordpress/wp-content/mu-plugins/0-sqlite-json.php' },
            { step: 'cp', fromPath: '/wordpress/wp-content/anypress-design/anypress-shop.php', toPath: '/wordpress/wp-content/mu-plugins/anypress-shop.php' },
            { step: 'activatePlugin', pluginPath: 'anypress-host/anypress-host.php' },
            // Playground's SQLite has no MySQL GET_LOCK/RELEASE_LOCK, which FluentCart's checkout rate limiter uses (stores
            // run MariaDB, which has them); without this every order attempt here is answered 429.
            { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-sqlite-locks.php', data: "<?php add_action('init', function () { $GLOBALS['wpdb']->hide_errors(); }); add_filter('query', function ($q) { return preg_match('/^\\s*SELECT (GET|RELEASE)_LOCK\\(/i', $q) ? \"SELECT '1'\" : $q; });\n" },
        ],
    },
    mount: [
        { hostPath: HOST, vfsPath: '/wordpress/wp-content/plugins/anypress-host' },
        { hostPath: resolve(HERE, 'care-deal'), vfsPath: '/wordpress/wp-content/anypress-preview' },
        { hostPath: resolve(HERE, 'shop-preview'), vfsPath: '/wordpress/wp-content/anypress-shop' },
        { hostPath: resolve(HERE, '../test-storefront/remote/design'), vfsPath: '/wordpress/wp-content/anypress-design' },
    ],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
const php = async (code) => {
    try {
        return (await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; ${code}` })).text;
    } catch (error) {
        const log = (await cli.playground.run({ code: "<?php echo @file_get_contents('/tmp/debug.log');" })).text;
        console.error('PHP failed:', log.slice(-1500));
        process.exit(1);
    }
};
console.log(await php("require '/wordpress/wp-content/anypress-preview/seed.php';"));
const ids = JSON.parse(await php("echo wp_json_encode(get_option('care_deal_ids'));"));

let failed = false;
const check = (ok, label, detail = '') => { console.log(`${ok ? 'ok  ' : 'FAIL'} ${label}${!ok && detail ? `: ${detail}` : ''}`); if (!ok) failed = true; };

// The live deal's window (UTC), turned on here because Playground isn't shop.anypress.io.
const DEAL = "add_filter('anypress_shop_care_deal', fn () => ['start' => '2026-11-27 08:00:00', 'end' => '2026-12-01 07:59:59', 'expires' => '2027-02-01 07:59:59']);";

// A paid order for one variation, placed at $placed (UTC), with the subscription checkout makes; then the shop plugin's
// order-paid step, once or twice. Returns the codes it made, the emails it sent and the website.
const pay = async (variation, placed, { deal = true, times = 1 } = {}) => JSON.parse(await php(`
    ${deal ? DEAL : ''}
    $mails = [];
    add_filter('pre_wp_mail', function ($short, $atts) use (&$mails) { $mails[] = ['to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message']]; return true; }, 10, 2);
    $variation = \\FluentCart\\App\\Models\\ProductVariation::query()->find(${variation});
    $order = \\FluentCart\\App\\Models\\Order::query()->create(['customer_id' => ${ids.customer}, 'status' => 'completed', 'payment_status' => 'paid', 'type' => 'subscription', 'total_amount' => $variation->item_price, 'currency' => 'USD']);
    \\FluentCart\\App\\Models\\Order::query()->where('id', $order->id)->update(['created_at' => '${placed}']);
    \\FluentCart\\App\\Models\\OrderItem::query()->create(['order_id' => $order->id, 'post_id' => $variation->post_id, 'object_id' => $variation->id, 'quantity' => 1, 'unit_price' => $variation->item_price, 'line_total' => $variation->item_price, 'payment_type' => 'subscription', 'post_title' => get_the_title($variation->post_id), 'title' => $variation->variation_title]);
    $sub = \\FluentCart\\App\\Models\\Subscription::query()->create(['customer_id' => ${ids.customer}, 'parent_order_id' => $order->id, 'product_id' => $variation->post_id, 'variation_id' => $variation->id, 'item_name' => get_the_title($variation->post_id), 'status' => 'active', 'billing_interval' => $variation->other_info['repeat_interval'], 'recurring_amount' => $variation->item_price, 'recurring_total' => $variation->item_price, 'bill_times' => 0]);
    $order = \\FluentCart\\App\\Models\\Order::query()->find($order->id);
    $codes = [];
    for ($i = 0; $i < ${times}; $i++) { $codes[] = anypress_shop_care_deal_order_paid(['order' => $order]); }
    echo wp_json_encode(['codes' => $codes, 'mails' => $mails, 'website' => (int) $sub->id, 'order' => (int) $order->id]);
`));
const coupons = async () => JSON.parse(await php("echo wp_json_encode(\\FluentCart\\App\\Models\\Coupon::query()->where('code', 'like', 'BFCARE-%')->get()->toArray());"));

check((await php("echo has_action('fluent_cart/order_paid_done', 'anypress_shop_care_deal_order_paid');")).trim() === '30', 'the shop plugin runs on FluentCart\'s order-paid step');

// 1. A yearly website plan in the window: one code, one email, run twice.
const yearly = await pay(ids.plan_yearly, '2026-11-28 18:00:00', { times: 2 });
const code = yearly.codes[0];
check(/^BFCARE-[A-Z0-9]{8}$/.test(code), 'a yearly plan paid in the window gets a code', JSON.stringify(yearly.codes));
check(yearly.codes[1] === '', 'running the order-paid step again makes no second code', JSON.stringify(yearly.codes));
check(yearly.mails.length === 1, 'one email', JSON.stringify(yearly.mails.map((m) => m.subject)));
const mail = yearly.mails[0] ?? { message: '' };
check(mail.to === 'yearly@example.com' && mail.subject === 'Your first month of Care is free', 'it goes to the buyer: "Your first month of Care is free"', `${mail.to} / ${mail.subject}`);
const link = ((mail.message.match(/href="([^"]*instant_checkout[^"]*)"/) || [])[1] || '').replace(/&(amp|#038);/g, '&');
const url = link ? new URL(link) : null;
check(url && url.searchParams.get('coupons') === code && url.searchParams.get('item_id') === String(ids.care_monthly) && url.searchParams.get('anypress_website') === String(yearly.website),
    'the link is Care Monthly\'s checkout with the code and the new website', link);
check(mail.message.includes(code) && mail.message.includes('January 31, 2027') && mail.message.includes('$0, then $79 a month'), 'the email names the code, the last day and the price after');

let list = await coupons();
check(list.length === 1, 'one coupon exists', String(list.length));
const coupon = list[0] ?? {};
const cond = typeof coupon.conditions === 'string' ? JSON.parse(coupon.conditions) : (coupon.conditions ?? {});
check(coupon.code === code && Number(coupon.amount) === 100 && coupon.type === 'percentage' && coupon.show_on_checkout === 'no' && coupon.stackable === 'no', 'the coupon is 100% off, hidden, not stackable', JSON.stringify(coupon));
check(cond.is_recurring === 'no', 'it takes off the first payment only', JSON.stringify(cond));
check(Number(cond.max_uses) === 1 && Number(cond.max_per_customer) === 0, 'it works once, for a guest too', JSON.stringify(cond));
check(JSON.stringify(cond.included_products) === JSON.stringify([ids.care_monthly]), 'it works on Care Monthly only', JSON.stringify(cond.included_products));
check(coupon.end_date === '2027-02-01 07:59:59', 'it stops at the end of January 31, 2027 (PT)', coupon.end_date);

// 2. The link at checkout: Care Monthly at $0 with the code; the same code on Care Yearly does nothing.
const page = async (href) => (await fetch(href, { redirect: 'follow' })).text();
const html = await page(link.replace(/^https?:\/\/[^/]+/, base));
check(html.includes(`${code} (100%)`), 'the link opens checkout with the code applied', html.includes('Care') ? 'Care shown, no code' : html.slice(0, 200));
const yearlyHtml = await page(`${base}/?fluent-cart=instant_checkout&item_id=${ids.care_yearly}&quantity=1&coupons=${code}`);
check(yearlyHtml.includes('Care') && !yearlyHtml.includes(`${code} (100%)`), 'the code does nothing on Care Yearly', yearlyHtml.slice(0, 200));

// 3. Orders that get nothing.
for (const [label, variation, placed, opts] of [
    ['a monthly plan in the window', ids.plan_monthly, '2026-11-28 18:00:00', {}],
    ['Care yearly in the window', ids.care_yearly, '2026-11-28 18:00:00', {}],
    ['a yearly plan just before the deal (Nov 26, 11:59:59 PM PT)', ids.plan_yearly, '2026-11-27 07:59:59', {}],
    ['a yearly plan just after the deal (Dec 1, 12:00 AM PT)', ids.plan_yearly, '2026-12-01 08:00:00', {}],
    ['a yearly plan on a shop that is not AnyPress\'s', ids.plan_yearly, '2026-11-28 18:00:00', { deal: false }],
]) {
    const result = await pay(variation, placed, opts);
    check(result.codes[0] === '' && result.mails.length === 0, `${label}: no code, no email`, JSON.stringify(result));
}
list = await coupons();
check(list.length === 1, 'still one coupon', String(list.length));

const log = await php("echo @file_get_contents('/tmp/debug.log');");
check(!/Fatal|anypress-shop[^\n]*(Warning|Notice)/.test(log), 'no PHP errors from the shop plugin', log.slice(0, 400));
await cli[Symbol.asyncDispose]?.();
process.exit(failed ? 1 : 0);
