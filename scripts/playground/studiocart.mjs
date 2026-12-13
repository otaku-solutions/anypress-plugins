// End-to-end test of AnyPress Client's StudioCart switch (`wp anypress studiocart switch` and the check-studiocart and
// switch-studiocart abilities) on WordPress Playground as a store of the online-store site type: the AnyPress theme,
// FluentCart at the store template's pin and AnyPress Client from this checkout with ANYPRESS_TENANT_ROLES online-store.
// StudioCart left wordpress.org, so it isn't installed: the seed writes its products, orders and subscriptions as the
// posts StudioCart keeps (sc_product, sc_order, sc_subscription, their status as the post status and their details in
// "_sc_" post meta), as a moved-in website with StudioCart switched off has them. FluentCart's Stripe is in test mode
// with a stand-in for Stripe's API (the stripe-fake option), so a renewal webhook can be played without a Stripe account.
// Checks: the check counts the test orders, warns that Stripe keeps charging, and changes nothing; live mode finds the
// one live order; an editor is refused; the switch makes draft products with a variation per payment plan (one-time,
// monthly, yearly with a trial and sign-up fee, instalments; a two-weekly plan left out), customers, the paid orders
// with their payment and refunds, and the two Stripe subscriptions with their Stripe ids (one on its first order, one
// on a record of it), while the PayPal one stays; nothing is sent to Stripe and no email goes out; it runs once; a
// Stripe invoice.paid webhook is recorded once as a FluentCart renewal; undo keeps that subscription and takes out the
// rest; the command turns down an unknown mode and runs it again, without making the kept subscription, its product or
// its first order twice.
//
//   cd scripts/playground && npm ci
//   npm run studiocart            # exit 1 on a failure
//   npm run studiocart -- --serve # leave the site running at http://127.0.0.1:9417 (admin / password)
//
// Needs packages/anypress-client/vendor (composer install in packages/anypress-client), an anypress-api checkout next
// to this repository (the store template's roles.json and FluentCart pin; or ANYPRESS_API_DIR), and network access to
// downloads.wordpress.org. Playground stores the database in SQLite, not MariaDB.

import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { wpCLI } from '@wp-playground/blueprints';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const API = process.env.ANYPRESS_API_DIR || [resolve(ROOT, '../anypress-api'), resolve(ROOT, '../waas-provisioning-api')].find((dir) => existsSync(dir)) || resolve(ROOT, '../anypress-api');
const BUILD = resolve(API, 'templates/anypress-store/build.sh');
const ROLES = resolve(API, 'templates/anypress-store/roles.json');
const THEME = resolve(HERE, 'preview-zips/anypress.zip');
const WP = process.env.PLAYGROUND_WP || '7.1.4';
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9417);
const SERVE = process.argv.includes('--serve');
const SITE_TYPE = 'online-store';
const SITE_KEY = randomBytes(24).toString('hex');
const USER_TOKEN = randomBytes(24).toString('hex');

for (const [path, fix] of [[resolve(CLIENT, 'vendor/autoload.php'), 'run composer install in packages/anypress-client'], [BUILD, 'set ANYPRESS_API_DIR to an anypress-api checkout'], [ROLES, 'set ANYPRESS_API_DIR to an anypress-api checkout']]) {
    if (!existsSync(path)) {
        console.error(`${path} is missing: ${fix} first.`);
        process.exit(1);
    }
}
const FLUENT_CART = process.env.FLUENT_CART || (readFileSync(BUILD, 'utf8').match(/^fluent-cart (\S+) [0-9a-f]{64}$/m) || [])[1];
if (!FLUENT_CART) throw new Error('The FluentCart pin is not in the store template build.sh');

const blueprint = {
    landingPage: '/wp-admin/admin.php?page=fluent-cart',
    login: SERVE,
    features: { networking: true },
    steps: [
        { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: true, WP_DEBUG_DISPLAY: false, AUTOMATIC_UPDATER_DISABLED: true, DISABLE_WP_CRON: true } },
        { step: 'writeFile', path: '/tmp/wp-cli.phar', data: { resource: 'url', url: 'https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar' } },
        { step: 'writeFile', path: '/wordpress/wp-cli.yml', data: 'require:\n  - /tmp/wp-cli-no-pager.php\n' },
        // WP-CLI 3 looks for a pager with `command -v less`, which crashes Playground's PHP: help prints as it is.
        { step: 'writeFile', path: '/tmp/wp-cli-no-pager.php', data: "<?php putenv('PAGER=');\n" },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/fake-stripe.php',
            data: `<?php
// Test only: FluentCart's Stripe in test mode with made-up keys, and Stripe's API answered from the stripe-fake option
// (path => object). Every request is logged in stripe-calls. Nothing leaves the site.
define('FCT_STRIPE_TEST_PUBLIC_KEY', 'pk_test_playground');
define('FCT_STRIPE_TEST_SECRET_KEY', 'sk_test_playground');
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://api.stripe.com/v1/') !== 0) {
        return $pre;
    }
    $path = strtok(substr($url, strlen('https://api.stripe.com/v1/')), '?');
    $calls = (array) get_option('stripe-calls', []);
    $calls[] = ($args['method'] ?? 'GET') . ' ' . $path;
    update_option('stripe-calls', $calls, false);
    $known = (array) get_option('stripe-fake', []);
    $body = $known[$path] ?? ['error' => ['type' => 'invalid_request_error', 'message' => 'No such object: ' . $path]];
    return ['headers' => [], 'body' => wp_json_encode($body), 'response' => ['code' => isset($known[$path]) ? 200 : 404, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);
// SQLite has no GET_LOCK or SELECT ... FOR UPDATE, which FluentCart's renewals use; stores run MariaDB.
add_filter('query', function ($q) { if (preg_match('/^\\s*SELECT (GET|RELEASE)_LOCK\\(/i', $q)) { return "SELECT '1'"; } return preg_replace('/\\s+FOR UPDATE\\s*$/i', '', $q); });
// SQLite lacks MySQL's JSON_UNQUOTE, which FluentCart's customer stats use; SQLite's json_extract already unquotes.
if (isset($GLOBALS['wpdb']->dbh) && is_object($GLOBALS['wpdb']->dbh) && method_exists($GLOBALS['wpdb']->dbh, 'get_connection')) {
    $GLOBALS['wpdb']->dbh->get_connection()->get_pdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($v) => $v, 1);
}
`,
        },
        { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(THEME) }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-cart.${FLUENT_CART}.zip` }, options: { activate: true } },
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(ROLES, 'utf8') },
        // A store sold as an online store: its site key and site type come from the container's environment.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/studiocart-test.php',
            data: `<?php
// Test only: X-Test-User: <token>:<login> signs the request in as that user; an editor checks permissions. Every
// email WordPress tries to send is counted in studiocart_test_mail.
add_action('init', function () {
    if (!get_user_by('login', 'editor')) {
        wp_insert_user(['user_login' => 'editor', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
    }
});
add_filter('determine_current_user', function ($id) {
    [$token, $login] = array_pad(explode(':', $_SERVER['HTTP_X_TEST_USER'] ?? '', 2), 2, '');
    $user = hash_equals('${USER_TOKEN}', $token) ? get_user_by('login', $login) : false;
    return $user ? $user->ID : $id;
}, 30);
$count_mail = function ($data) { $sent = (array) get_option('studiocart_test_mail', []); $sent[] = is_wp_error($data) ? (string) ($data->get_error_data()['subject'] ?? '') : (string) ($data['subject'] ?? ''); update_option('studiocart_test_mail', $sent, false); };
add_action('wp_mail_failed', $count_mail);
add_action('wp_mail_succeeded', $count_mail);
`,
        },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'setSiteOptions', options: { blogname: 'StudioCart move test', permalink_structure: '/%postname%/' } },
        { step: 'runPHP', code: `<?php require '/wordpress/wp-load.php'; $s = get_option('fluent_cart_store_settings', []); $s['order_mode'] = 'test'; update_option('fluent_cart_store_settings', $s);` },
    ],
};

const cli = await runCLI({
    command: 'server',
    wp: `https://wordpress.org/wordpress-${WP}.zip`,
    php: PHP,
    port: PORT,
    blueprint,
    mount: [{ hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' }],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
console.log(`WordPress ${WP} on PHP ${PHP} at ${base}, site type ${SITE_TYPE}, FluentCart ${FLUENT_CART}, StudioCart's posts without StudioCart`);

async function php(code) {
    let out;
    try {
        out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; wp_set_current_user(1); ${code}` });
    } catch (error) {
        const log = await cli.playground.readFileAsText('/wordpress/wp-content/debug.log').catch(() => '');
        throw new Error(`PHP failed (${String(error.message).split('\n')[0]}); debug.log ends: ${log.slice(-1500)}`);
    }
    const text = out.text.trim();
    return JSON.parse(text.slice(text.search(/[[{]/)));
}
async function wp(command) {
    const text = (await wpCLI(cli.playground, { command })).text.trim();
    const start = text.indexOf('{\n');
    return JSON.parse(text.slice(start < 0 ? text.indexOf('{') : start));
}
async function ability(name, input, { as = 'admin', method = 'POST' } = {}) {
    let url = `${base}/wp-json/wp-abilities/v1/abilities/anypress/${name}/run`;
    const headers = { 'content-type': 'application/json', 'x-test-user': `${USER_TOKEN}:${as}` };
    let body;
    if (method === 'GET') {
        if (input) url += `?${new URLSearchParams(Object.entries(input).map(([k, v]) => [`input[${k}]`, String(v)]))}`;
    } else {
        body = JSON.stringify({ input: input || {} });
    }
    const res = await fetch(url, { method, headers, body });
    const text = await res.text();
    let data;
    try {
        data = JSON.parse(text);
    } catch {
        data = text;
    }
    return { status: res.status, data };
}

const results = [];
async function check(name, fn) {
    try {
        await fn();
        results.push(true);
        console.log(`  ok    ${name}`);
    } catch (error) {
        results.push(false);
        console.log(`  FAIL  ${name}\n        ${error.message}`);
    }
}
const expect = (condition, message) => {
    if (!condition) throw new Error(message);
};
const short = (value) => String(JSON.stringify(value)).slice(0, 900);
const row = (report, item) => report.compare.find((r) => r.item === item) || {};
const NEXT_BILL = Math.floor(Date.UTC(2027, 0, 15, 12) / 1000);
const date = (unix) => new Date(unix * 1000).toISOString().slice(0, 19).replace('T', ' ');

// ---- Seed: StudioCart's posts, as StudioCart 2.9 writes them (models/ScrtOrder.php, models/ScrtSubscription.php).
const seed = await php(String.raw`
$make = function ($type, $status, $title, array $meta, $date = '2026-10-01 10:00:00') {
    $id = wp_insert_post(['post_type' => $type, 'post_status' => $status, 'post_title' => $title, 'post_date' => $date, 'post_date_gmt' => $date], true);
    foreach ($meta as $key => $value) { update_post_meta($id, '_sc_' . $key, $value); }
    return $id;
};
$course = $make('sc_product', 'publish', 'Online Course', ['pay_options' => [
    ['option_id' => 'once', 'option_name' => 'Pay once', 'product_type' => '', 'price' => '199'],
    ['option_id' => 'monthly', 'option_name' => 'Monthly', 'product_type' => 'recurring', 'price' => '29', 'interval' => 'month', 'frequency' => 1],
    ['option_id' => 'yearly', 'option_name' => 'Yearly', 'product_type' => 'recurring', 'price' => '290', 'interval' => 'year', 'frequency' => 1, 'trial_days' => 7, 'sign_up_fee' => '10'],
    ['option_id' => 'split', 'option_name' => '3 payments', 'product_type' => 'recurring', 'price' => '70', 'interval' => 'month', 'frequency' => 1, 'installments' => 3],
]]);
$exams = $make('sc_product', 'publish', 'Practice Exams', ['pay_options' => [
    ['option_id' => 'once', 'option_name' => 'Pay once', 'product_type' => '', 'price' => '49'],
    ['option_id' => 'fortnight', 'option_name' => 'Every two weeks', 'product_type' => 'recurring', 'price' => '9', 'interval' => 'week', 'frequency' => 2],
]]);
$order = fn ($status, $who, $product, $option, $amount, array $more = []) => $make('sc_order', $status, "#0 $who", array_merge(['email' => "$who@anypress.example", 'first_name' => ucfirst($who), 'last_name' => 'Tester', 'product_id' => $product, 'option_id' => $option, 'item_name' => get_the_title($product), 'amount' => $amount, 'pay_method' => 'stripe', 'gateway_mode' => 'test', 'currency' => 'USD', 'transaction_id' => "pi_$who"], $more));
$o1 = $order('completed', 'alice', $course, 'once', '199');
$o2 = $order('refunded', 'bob', $exams, 'once', '49', ['refund_log' => [['refundID' => 're_bob', 'date' => '2026-10-02 10:00', 'amount' => '49.00']]]);
$o4 = $order('paid', 'dave', $exams, 'once', '53', ['pay_method' => 'paypal', 'tax_amount' => '4', 'transaction_id' => 'PAYPAL-DAVE', 'refund_log' => [['refundID' => 're_dave', 'date' => '2026-10-03 10:00', 'amount' => '10.00']]]);
$o5 = $order('paid', 'erin', $course, 'once', '199', ['gateway_mode' => 'live']);
$o6 = $order('pending-payment', 'zed', $course, 'once', '199');
// A subscription and its first order point at each other; the Stripe ids are in "subscription_id" and "customer_id".
$s1 = $make('sc_subscription', 'active', '#0 carol', ['email' => 'carol@anypress.example', 'first_name' => 'Carol', 'product_id' => $course, 'option_id' => 'monthly', 'item_name' => 'Online Course', 'sub_amount' => '29', 'sub_interval' => 'month', 'sub_frequency' => 1, 'sub_next_bill_date' => ${NEXT_BILL}, 'subscription_id' => 'sub_test_monthly', 'customer_id' => 'cus_test_carol', 'pay_method' => 'stripe', 'gateway_mode' => 'test', 'currency' => 'USD']);
$o3 = $order('paid', 'carol', $course, 'monthly', '29', ['subscription_id' => $s1, 'transaction_id' => 'pi_carol_first']);
update_post_meta($s1, '_sc_first_order', $o3);
// StudioCart records each renewal Stripe charges as another paid order of the subscription.
$o7 = $order('paid', 'carol', $course, 'monthly', '29', ['subscription_id' => $s1, 'transaction_id' => 'pi_carol_second']);
// Older StudioCart versions also kept the Stripe ids under "stripe_subscription_id" and "stripe_customer_id".
$s2 = $make('sc_subscription', 'trialing', '#0 frank', ['email' => 'frank@anypress.example', 'first_name' => 'Frank', 'product_id' => $course, 'option_id' => 'yearly', 'sub_amount' => '290', 'sub_interval' => 'year', 'sub_frequency' => 1, 'free_trial_days' => 7, 'sub_next_bill_date' => '2026-12-20', 'subscription_id' => 'sub_test_yearly', 'stripe_subscription_id' => 'sub_test_yearly', 'stripe_customer_id' => 'cus_test_frank', 'pay_method' => 'stripe', 'gateway_mode' => 'test']);
$s3 = $make('sc_subscription', 'active', '#0 gina', ['email' => 'gina@anypress.example', 'product_id' => $course, 'option_id' => 'monthly', 'sub_amount' => '29', 'sub_interval' => 'month', 'sub_frequency' => 1, 'subscription_id' => 'I-PAYPALGINA', 'pay_method' => 'paypal', 'gateway_mode' => 'test']);
$s4 = $make('sc_subscription', 'canceled', '#0 hal', ['email' => 'hal@anypress.example', 'product_id' => $course, 'option_id' => 'monthly', 'sub_amount' => '29', 'sub_interval' => 'month', 'sub_frequency' => 1, 'subscription_id' => 'sub_test_canceled', 'pay_method' => 'stripe', 'gateway_mode' => 'test']);
echo json_encode(['course' => $course, 'exams' => $exams, 'o1' => $o1, 'o2' => $o2, 'o3' => $o3, 'o4' => $o4, 'o7' => $o7, 's1' => $s1, 's2' => $s2, 's3' => $s3, 'studiocart' => defined('NCS_CART_VERSION')]);`);

/** What FluentCart holds now, through its own models, and StudioCart's posts. */
const state = () =>
    php(`
    $products = array_map(fn ($p) => ['id' => $p->ID, 'title' => $p->post_title, 'status' => $p->post_status, 'studiocart' => (int) get_post_meta($p->ID, '_studiocart_product_id', true), 'variations' => array_map(fn ($v) => ['title' => $v->variation_title, 'price' => (int) $v->item_price, 'type' => $v->other_info['payment_type'] ?? '', 'interval' => $v->other_info['repeat_interval'] ?? '', 'trial' => (int) ($v->other_info['trial_days'] ?? 0), 'fee' => (int) ($v->other_info['signup_fee'] ?? 0), 'times' => (int) ($v->other_info['times'] ?? 0)], \\FluentCart\\App\\Models\\ProductVariation::where('post_id', $p->ID)->orderBy('serial_index')->orderBy('id')->get()->all())], get_posts(['post_type' => 'fluent-products', 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC']));
    $orders = array_map(fn ($o) => ['id' => $o->id, 'type' => $o->type, 'status' => $o->payment_status, 'method' => $o->payment_method, 'total' => (int) $o->total_amount, 'tax' => (int) $o->tax_total, 'refund' => (int) $o->total_refund, 'mode' => $o->mode, 'customer' => $o->customer ? $o->customer->email : null, 'note' => $o->note, 'items' => array_map(fn ($i) => ['variation' => (int) $i->object_id, 'type' => $i->payment_type, 'total' => (int) $i->line_total], $o->order_items->all()), 'charges' => array_map(fn ($t) => $t->vendor_charge_id, $o->transactions->all()), 'date' => (string) $o->created_at, 'parent' => (int) $o->parent_id], \\FluentCart\\App\\Models\\Order::query()->with(['order_items', 'transactions', 'customer'])->orderBy('id')->get()->all());
    $subs = array_map(fn ($s) => ['id' => $s->id, 'status' => $s->status, 'collection' => $s->collection_method, 'stripe' => $s->vendor_subscription_id, 'customer' => $s->vendor_customer_id, 'next' => (string) $s->next_billing_date, 'interval' => $s->billing_interval, 'amount' => (int) $s->recurring_total, 'trial' => (int) $s->trial_days, 'bills' => (int) $s->bill_count, 'parent' => (int) $s->parent_order_id, 'variation' => (int) $s->variation_id, 'email' => $s->customer ? $s->customer->email : null], \\FluentCart\\App\\Models\\Subscription::query()->with('customer')->orderBy('id')->get()->all());
    global $wpdb;
    echo json_encode([
        'products' => $products,
        'orders' => $orders,
        'subscriptions' => $subs,
        'customers' => array_map(fn ($c) => ['email' => $c->email, 'name' => trim($c->first_name . ' ' . $c->last_name)], \\FluentCart\\App\\Models\\Customer::query()->orderBy('id')->get()->all()),
        'mail' => (array) get_option('studiocart_test_mail', []),
        'stripe' => (array) get_option('stripe-calls', []),
        'source' => md5(json_encode([$wpdb->get_results("SELECT ID, post_type, post_status, post_title FROM {$wpdb->posts} WHERE post_type LIKE 'sc\\\\_%' ORDER BY ID", ARRAY_A), $wpdb->get_results("SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type LIKE 'sc\\\\_%' ORDER BY m.meta_id", ARRAY_A)])),
    ]);`);

const start = await state();

await check('the store holds StudioCart\'s posts without StudioCart, and an empty FluentCart', async () => {
    expect(!seed.studiocart && seed.s1 && start.products.length === 0 && start.orders.length === 0, short({ seed, start }));
    // The Move plugin's Tools page finds the orders this way with StudioCart off (wp_count_posts() answers nothing
    // for a post type that isn't registered).
    const found = await php(`echo json_encode([\\AnyPressClient\\Moving\\StudioCartImport::present(), (array) wp_count_posts('sc_order')]);`);
    expect(found[0] === true, short(found));
});

await check('the check counts StudioCart\'s test data, warns that Stripe keeps charging, and changes nothing', async () => {
    const res = await ability('check-studiocart', { mode: 'test' }, { method: 'GET' });
    const p = res.data.preflight;
    expect(res.status === 200 && p.ready, short(res));
    expect(JSON.stringify(p.sources.studiocart.counts) === JSON.stringify({ products: 2, customers: 5, orders: 5, subscriptions: 3 }), short(p.sources));
    expect(p.warnings.some((w) => w.startsWith('Test mode')) && p.warnings.some((w) => w.startsWith('Stripe keeps charging')), short(p.warnings));
    expect(res.data.lost.some((l) => l.startsWith('Coupons')) && res.data.lost.some((l) => l.includes('PayPal')), short(res.data.lost));
    const after = await state();
    expect(after.products.length === 0 && after.source === start.source && after.stripe.length === 0, short(after));
});

await check('live mode finds the products and the one live order', async () => {
    const res = await ability('check-studiocart', {}, { method: 'GET' });
    const counts = res.data?.preflight?.sources?.studiocart?.counts || {};
    expect(res.status === 200 && counts.products === 2 && counts.customers === 1 && counts.orders === 1 && counts.subscriptions === 0, short(res.data.preflight));
});

await check('an editor can\'t run it', async () => {
    const res = await ability('switch-studiocart', { mode: 'test' }, { as: 'editor' });
    expect(res.status === 403, short(res));
});

let report;
await check('the switch brings the StudioCart shop across', async () => {
    const res = await ability('switch-studiocart', { mode: 'test' });
    report = res.data;
    expect(res.status === 200 && report.dry_run === false, short(res));
    expect(row(report, 'products').added === 2 && row(report, 'customers').added === 5 && row(report, 'subscriptions').added === 2 && row(report, 'subscriptions').missing === 1, short(report.compare));
    // The four paid orders; the record made for the trialing subscription's first order isn't counted as one.
    expect(row(report, 'orders').added === 5 && row(report, 'orders').missing === 0, short(report.compare));
    expect(report.fixed.some((f) => f.startsWith('2 Stripe subscriptions came across')) && report.fixed.some((f) => f.includes(`subscription ${seed.s3} isn't billed through Stripe`)), short(report.fixed));
    expect(report.skipped === 1, short(report));
});

let after;
await check('products are drafts with a variation per payment plan: one-time, monthly, yearly with trial and sign-up fee, instalments', async () => {
    after = await state();
    const byName = Object.fromEntries(after.products.map((p) => [p.title, p]));
    expect(after.products.length === 2 && after.products.every((p) => p.status === 'draft' && p.studiocart), short(after.products));
    const v = byName['Online Course'].variations;
    expect(v.length === 4 && v[0].type === 'onetime' && v[0].price === 19900, short(v));
    expect(v[1].interval === 'monthly' && v[1].price === 2900 && v[2].interval === 'yearly' && v[2].price === 29000 && v[2].trial === 7 && v[2].fee === 1000, short(v));
    expect(v[3].interval === 'monthly' && v[3].times === 3 && v[3].price === 7000, short(v[3]));
    // The two-weekly plan has no FluentCart interval, so only the one-time plan comes across.
    expect(byName['Practice Exams'].variations.length === 1 && byName['Practice Exams'].variations[0].price === 4900, short(byName['Practice Exams']));
});

await check('paid orders keep their customer, plan, total, tax, payment, refunds and date, as FluentCart test orders', async () => {
    const note = (id) => after.orders.find((o) => o.note === `StudioCart order ${id}`);
    const alice = note(seed.o1);
    expect(alice && alice.total === 19900 && alice.status === 'paid' && alice.method === 'stripe' && alice.mode === 'test' && alice.customer === 'alice@anypress.example' && alice.charges[0] === 'pi_alice' && alice.items[0].variation > 0 && alice.date === '2026-10-01 10:00:00', short(alice));
    const bob = note(seed.o2);
    expect(bob && bob.status === 'refunded' && bob.refund === 4900, short(bob));
    const dave = note(seed.o4);
    expect(dave && dave.status === 'partially_refunded' && dave.refund === 1000 && dave.tax === 400 && dave.total === 5300 && dave.method === 'offline_payment', short(dave));
    const carol = note(seed.o3);
    expect(carol && carol.type === 'subscription' && carol.items[0].type === 'subscription', short(carol));
    expect(!after.orders.some((o) => o.customer === 'erin@anypress.example' || o.customer === 'zed@anypress.example'), 'a live or unpaid order came across');
    expect(after.customers.length === 5 && after.customers.every((c) => c.email && c.name), short(after.customers));
});

await check('the Stripe subscriptions keep their Stripe ids, on their first order or a record of it; the PayPal one stays', async () => {
    const monthly = after.subscriptions.find((s) => s.stripe === 'sub_test_monthly');
    expect(monthly && monthly.status === 'active' && monthly.collection === 'automatic' && monthly.customer === 'cus_test_carol' && monthly.next === date(NEXT_BILL) && monthly.interval === 'monthly' && monthly.amount === 2900 && monthly.email === 'carol@anypress.example' && monthly.bills === 2, short(monthly));
    expect(after.orders.find((o) => o.id === monthly.parent)?.note === `StudioCart order ${seed.o3}`, short(monthly));
    const yearly = after.subscriptions.find((s) => s.stripe === 'sub_test_yearly');
    expect(yearly && yearly.status === 'trialing' && yearly.trial === 7 && yearly.customer === 'cus_test_frank' && yearly.interval === 'yearly' && yearly.amount === 29000 && yearly.next.startsWith('2026-12-20'), short(yearly));
    expect(after.orders.find((o) => o.id === yearly.parent)?.note === `StudioCart subscription ${seed.s2} (sub_test_yearly)`, short(yearly));
    expect(after.subscriptions.length === 2, short(after.subscriptions));
});

await check('nothing was sent to Stripe, StudioCart\'s posts are untouched, no email, nothing in debug.log', async () => {
    const log = await cli.playground.readFileAsText('/wordpress/wp-content/debug.log').catch(() => '');
    const lines = log.split('\n').filter((l) => /anypress-client|StudioCartImport|SureCartBilling/.test(l));
    expect(after.stripe.length === 0 && after.source === start.source && after.mail.length === 0 && lines.length === 0, short({ stripe: after.stripe, mail: after.mail, log: lines.slice(0, 5) }));
});

await check('it runs once', async () => {
    const res = await ability('switch-studiocart', { mode: 'test' });
    expect(res.status === 409, short(res));
});

await check('a Stripe renewal webhook is recorded by FluentCart on the moved subscription, once', async () => {
    const now = Math.floor(Date.now() / 1000);
    const invoice = { id: 'in_renew', object: 'invoice', billing_reason: 'subscription_cycle', subscription: 'sub_test_monthly', customer: 'cus_test_carol', amount_paid: 2900, currency: 'usd', status: 'paid', livemode: false, payment_intent: { id: 'pi_renew', object: 'payment_intent' } };
    await php(`update_option('stripe-fake', json_decode(${JSON.stringify(JSON.stringify({
        'events/evt_renew': { id: 'evt_renew', object: 'event', type: 'invoice.paid', livemode: false, data: { object: { ...invoice, payment_intent: 'pi_renew' } } },
        'invoices/in_renew': invoice,
        'payment_intents/pi_renew': { id: 'pi_renew', object: 'payment_intent', latest_charge: { id: 'ch_renew', created: now, payment_method_details: { type: 'card', card: { last4: '4242', brand: 'visa' } } } },
        'subscriptions/sub_test_monthly': { id: 'sub_test_monthly', object: 'subscription', status: 'active', customer: 'cus_test_carol', current_period_start: now, current_period_end: now + 30 * 86400, plan: { amount: 2900, currency: 'usd' }, latest_invoice: { id: 'in_renew', status: 'paid' } },
    }))}, true), false); echo json_encode([]);`);
    const hook = async () => {
        const res = await fetch(`${base}/?fluent-cart=fct_payment_listener_ipn&method=stripe`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ id: 'evt_renew', object: 'event', type: 'invoice.paid', livemode: false }) });
        return { status: res.status, text: (await res.text()).slice(-300) };
    };
    const first = await hook();
    const now1 = await state();
    const sub = now1.subscriptions.find((s) => s.stripe === 'sub_test_monthly');
    const renewals = now1.orders.filter((o) => o.parent === sub.parent && o.type === 'renewal');
    // The renewal is checked in FluentCart's tables, not the reply: FluentCart then updates the customer's totals with
    // a query Playground's SQLite driver can't translate (stores run MariaDB).
    expect(first.status === 200, short(first));
    expect(renewals.length === 1 && renewals[0].charges[0] === 'pi_renew' && renewals[0].total === 2900 && sub.bills === 3, short({ sub, renewals }));
    expect(new Date(sub.next.replace(' ', 'T') + 'Z').getTime() / 1000 > now + 29 * 86400, `next billing date not moved on: ${sub.next}`);
    const again = await hook();
    const now2 = await state();
    expect(again.status === 200 && now2.orders.filter((o) => o.type === 'renewal').length === 1, `a second delivery made another renewal: ${short(again)}`);
});

await check('undo keeps the renewed subscription and takes out everything else the switch made', async () => {
    const dry = await wp('wp anypress studiocart switch --user=admin --undo --dry-run --format=json');
    // Kept: carol's subscription, its paid orders and renewal, carol, and the Online Course product (alice's order is undone).
    expect(dry.removed.kept === 1 && dry.removed.subscriptions === 1 && dry.removed.products === 1 && dry.removed.orders === 4 && dry.removed.customers === 4, short(dry));
    const res = await ability('switch-studiocart', { undo: true });
    expect(res.status === 200 && res.data.undo, short(res));
    const now = await state();
    expect(now.subscriptions.length === 1 && now.subscriptions[0].stripe === 'sub_test_monthly' && now.customers.length === 1 && now.products.length === 1, short(now));
});

await check('the command turns down a mode it doesn\'t know', async () => {
    const out = await wpCLI(cli.playground, { command: 'wp anypress studiocart switch --user=admin --mode=tset' }).then((r) => r.text, (e) => String(e?.message || e) + JSON.stringify(e?.messages || ''));
    expect(/--mode must be one of: live, test/.test(out), out.slice(0, 400));
});

await check('the command runs it again with --mode=test, without making the kept subscription twice', async () => {
    const res = await wp('wp anypress studiocart switch --user=admin --mode=test --format=json');
    expect(res.fixed.some((f) => f.startsWith('1 subscriptions were already in FluentCart')) && res.fixed.some((f) => f.startsWith('1 Stripe subscriptions came across')), short(res.fixed));
    const now = await state();
    expect(now.subscriptions.filter((s) => s.stripe === 'sub_test_monthly').length === 1 && now.subscriptions.length === 2, short(now.subscriptions));
    // The kept subscription's product and first order are reused, not made again.
    const kept = now.subscriptions.find((s) => s.stripe === 'sub_test_monthly');
    const counts = now.products.reduce((all, p) => ({ ...all, [p.studiocart]: (all[p.studiocart] || 0) + 1 }), {});
    expect(Object.values(counts).every((n) => n === 1) && now.products.length === 2, short(now.products.map((p) => [p.id, p.studiocart, p.title])));
    const firsts = now.orders.filter((o) => o.note === now.orders.find((x) => x.id === kept.parent).note);
    expect(firsts.length === 1 && now.orders.filter((o) => o.note === `StudioCart order ${seed.o7}`).length === 1, short(firsts));
    expect(now.stripe.every((c) => c.startsWith('GET ')) && now.source === start.source, short({ stripe: now.stripe }));
});

const failed = results.filter((ok) => !ok).length;
console.log(`\n${results.length - failed} passed, ${failed} failed (site type ${SITE_TYPE})`);
if (!SERVE) {
    process.exit(failed ? 1 : 0);
}
