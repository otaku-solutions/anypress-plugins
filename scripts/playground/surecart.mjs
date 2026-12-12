// End-to-end test of AnyPress Client's SureCart switch (`wp anypress surecart switch` and the check-surecart and
// switch-surecart abilities) on WordPress Playground: a website about to move in, with the AnyPress theme, SureCart and
// FluentCart (the store template's pin) from wordpress.org and AnyPress Client from this checkout (or Otaku Migration
// for Fluent, which carries the same code). It is not set up as a store: on a store, AnyPress Client keeps only the site
// type's plugins on, so SureCart (needed while its store is read) is switched off. The switch runs on the website
// before it moves in.
// SureCart keeps its store on its own servers. surecart/fake-surecart.php answers for SureCart's API inside WordPress
// with real SureCart responses (a test store's sample data: 11 products, 13 prices, 3 customers, 3 paid orders and a
// trialing subscription) plus an active subscription, and for the one Stripe call the switch makes (which customer a
// saved card belongs to). The SureCart plugin and FluentCart run their own code against it.
// Checks: the check counts the test store and warns about double charges, and changes nothing; live mode finds only
// the products (SureCart products have no mode); an editor is refused; the switch makes draft products with a variation per price (subscriptions with
// their interval, trial, setup fee and instalments), customers, the paid orders with their items and payment, and two
// subscriptions due on SureCart's renewal date: the one whose card SureCart saved in Stripe is store-billed on that
// card, the other is paid by invoice; FluentCart makes a scheduled renewal invoice for the first; nothing is written
// to SureCart or Stripe and the switch sends no email; it runs once; undo takes it all out; the command runs it again.
//
//   cd scripts/playground && npm ci
//   npm run surecart            # exit 1 on a failure
//   npm run surecart -- --serve # leave the site running at http://127.0.0.1:9416 (admin / password)
//
// Needs packages/anypress-client/vendor (composer install in packages/anypress-client), an anypress-api checkout next
// to this repository (the store template's FluentCart pin; or ANYPRESS_API_DIR), and network access to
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
const THEME = resolve(HERE, 'preview-zips/anypress.zip');
const WP = process.env.PLAYGROUND_WP || '7.1.4';
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9416);
const SERVE = process.argv.includes('--serve');
const SURECART = process.env.SURECART || '4.14.1';
const USER_TOKEN = randomBytes(24).toString('hex');

for (const [path, fix] of [[resolve(CLIENT, 'vendor/autoload.php'), 'run composer install in packages/anypress-client'], [BUILD, 'set ANYPRESS_API_DIR to an anypress-api checkout']]) {
    if (!existsSync(path)) {
        console.error(`${path} is missing: ${fix} first.`);
        process.exit(1);
    }
}
const FLUENT_CART = process.env.FLUENT_CART || (readFileSync(BUILD, 'utf8').match(/^fluent-cart (\S+) [0-9a-f]{64}$/m) || [])[1];
if (!FLUENT_CART) throw new Error('The FluentCart pin is not in the store template build.sh');

const blueprint = {
    landingPage: '/wp-admin/tools.php',
    login: SERVE,
    features: { networking: true },
    steps: [
        { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: true, WP_DEBUG_DISPLAY: false, AUTOMATIC_UPDATER_DISABLED: true, DISABLE_WP_CRON: true } },
        { step: 'writeFile', path: '/tmp/wp-cli.phar', data: { resource: 'url', url: 'https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar' } },
        { step: 'writeFile', path: '/wordpress/wp-cli.yml', data: 'require:\n  - /tmp/wp-cli-no-pager.php\n' },
        // WP-CLI 3 looks for a pager with `command -v less`, which crashes Playground's PHP: help prints as it is.
        { step: 'writeFile', path: '/tmp/wp-cli-no-pager.php', data: "<?php putenv('PAGER=');\n" },
        // SureCart's API and Stripe answered inside WordPress, before any plugin asks them anything.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/surecart-fixtures.json', data: readFileSync(resolve(HERE, 'surecart/fixtures.json'), 'utf8') },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/fake-surecart.php', data: readFileSync(resolve(HERE, 'surecart/fake-surecart.php'), 'utf8') },
        // SQLite has no GET_LOCK or SELECT ... FOR UPDATE, which FluentCart's renewals use; stores run MariaDB.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/sqlite-locks.php', data: "<?php add_filter('query', function ($q) { if (preg_match('/^\\s*SELECT (GET|RELEASE)_LOCK\\(/i', $q)) { return \"SELECT '1'\"; } return preg_replace('/\\s+FOR UPDATE\\s*$/i', '', $q); });\n"
            // SQLite lacks MySQL's JSON_UNQUOTE, which FluentCart's customer stats use; SQLite's json_extract already unquotes.
            + "if (isset($GLOBALS['wpdb']->dbh) && is_object($GLOBALS['wpdb']->dbh) && method_exists($GLOBALS['wpdb']->dbh, 'get_connection')) { $GLOBALS['wpdb']->dbh->get_connection()->get_pdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($v) => $v, 1); }\n" },
        { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(THEME) }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-cart.${FLUENT_CART}.zip` }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/surecart.${SURECART}.zip` }, options: { activate: true } },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/surecart-test.php',
            data: `<?php
// Test only: X-Test-User: <token>:<login> signs the request in as that user; an editor checks permissions. Every
// email WordPress tries to send is counted in surecart_test_mail.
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
// Mail that gets past every pre_wp_mail filter (the switch holds its own) reaches wp_mail_failed or wp_mail_succeeded.
$count_mail = function ($data) { $sent = (array) get_option('surecart_test_mail', []); $sent[] = is_wp_error($data) ? (string) ($data->get_error_data()['subject'] ?? '') : (string) ($data['subject'] ?? ''); update_option('surecart_test_mail', $sent, false); };
add_action('wp_mail_failed', $count_mail);
add_action('wp_mail_succeeded', $count_mail);
`,
        },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'setSiteOptions', options: { blogname: 'SureCart move test', permalink_structure: '/%postname%/' } },
        // SureCart connected to its store; FluentCart in test mode with its own Stripe connected (a test secret key).
        {
            step: 'runPHP',
            code: `<?php require '/wordpress/wp-load.php';
\\SureCart\\Models\\ApiToken::save(SURECART_TEST_TOKEN);
$s = get_option('fluent_cart_store_settings', []); $s['order_mode'] = 'test'; update_option('fluent_cart_store_settings', $s);
fluent_cart_update_option('fluent_cart_payment_settings_stripe', array_merge(\\FluentCart\\App\\Modules\\PaymentMethods\\StripeGateway\\StripeSettingsBase::getDefaults(), ['is_active' => 'yes', 'provider' => 'api_keys', 'payment_mode' => 'test', 'test_publishable_key' => 'pk_test_surecart_switch', 'test_secret_key' => \\FluentCart\\App\\Helpers\\Helper::encryptKey('sk_test_surecart_switch')]));`,
        },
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
console.log(`WordPress ${WP} on PHP ${PHP} at ${base}, a website before it moves in (not a store), SureCart ${SURECART}, FluentCart ${FLUENT_CART}`);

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
const fixtures = JSON.parse(readFileSync(resolve(HERE, 'surecart/fixtures.json'), 'utf8'));
const date = (unix) => new Date(unix * 1000).toISOString().slice(0, 19).replace('T', ' ');

/** What FluentCart holds now, through its own models. */
const state = () =>
    php(`
    $products = array_map(fn ($p) => ['id' => $p->ID, 'title' => $p->post_title, 'status' => $p->post_status, 'surecart' => get_post_meta($p->ID, '_surecart_product_id', true), 'fulfillment' => (string) (\\FluentCart\\App\\Models\\ProductDetail::where('post_id', $p->ID)->value('fulfillment_type')), 'variations' => array_map(fn ($v) => ['title' => $v->variation_title, 'price' => (int) $v->item_price, 'type' => $v->other_info['payment_type'] ?? '', 'interval' => $v->other_info['repeat_interval'] ?? '', 'trial' => (int) ($v->other_info['trial_days'] ?? 0), 'fee' => (int) ($v->other_info['signup_fee'] ?? 0), 'times' => (int) ($v->other_info['times'] ?? 0)], \\FluentCart\\App\\Models\\ProductVariation::where('post_id', $p->ID)->orderBy('serial_index')->orderBy('id')->get()->all())], get_posts(['post_type' => 'fluent-products', 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC']));
    $orders = array_map(fn ($o) => ['id' => $o->id, 'type' => $o->type, 'status' => $o->payment_status, 'total' => (int) $o->total_amount, 'paid' => (int) $o->total_paid, 'mode' => $o->mode, 'customer' => $o->customer ? $o->customer->email : null, 'note' => $o->note, 'items' => array_map(fn ($i) => ['title' => $i->post_title, 'variation' => (int) $i->object_id, 'type' => $i->payment_type, 'total' => (int) $i->line_total], $o->order_items->all()), 'transactions' => $o->transactions->count(), 'date' => (string) $o->created_at, 'parent' => (int) $o->parent_id], \\FluentCart\\App\\Models\\Order::query()->with(['order_items', 'transactions', 'customer'])->orderBy('id')->get()->all());
    $subs = array_map(fn ($s) => ['id' => $s->id, 'status' => $s->status, 'collection' => $s->collection_method, 'customer' => $s->vendor_customer_id, 'card' => $s->getMeta('active_payment_method', []), 'next' => (string) $s->next_billing_date, 'interval' => $s->billing_interval, 'amount' => (int) $s->recurring_total, 'parent' => (int) $s->parent_order_id, 'variation' => (int) $s->variation_id, 'email' => $s->customer ? $s->customer->email : null, 'surecart' => $s->config['surecart_subscription_id'] ?? ''], \\FluentCart\\App\\Models\\Subscription::query()->with('customer')->orderBy('id')->get()->all());
    echo json_encode([
        'products' => $products,
        'orders' => $orders,
        'subscriptions' => $subs,
        'customers' => array_map(fn ($c) => ['email' => $c->email, 'user' => (int) $c->user_id, 'name' => trim($c->first_name . ' ' . $c->last_name)], \\FluentCart\\App\\Models\\Customer::query()->orderBy('id')->get()->all()),
        'mail' => count((array) get_option('surecart_test_mail', [])), 'subjects' => (array) get_option('surecart_test_mail', []), 'calls' => (int) get_option('surecart_test_calls', 0), 'writes' => (int) get_option('surecart_test_writes', 0),
        'active' => ['surecart' => is_plugin_active('surecart/surecart.php'), 'fluentcart' => is_plugin_active('fluent-cart/fluent-cart.php')],
    ]);`);

await check('the website has SureCart connected and an empty FluentCart', async () => {
    const now = await state();
    expect(now.active.surecart && now.active.fluentcart && now.products.length === 0 && now.orders.length === 0, short(now));
});

await check('the check counts SureCart\'s test data, warns about double charges and changes nothing', async () => {
    const before = await state();
    const res = await ability('check-surecart', { mode: 'test' }, { method: 'GET' });
    const p = res.data.preflight;
    expect(res.status === 200 && p.ready, short(res));
    expect(JSON.stringify(p.sources.surecart.counts) === JSON.stringify({ products: 11, customers: 3, orders: 3, subscriptions: 3 }), short(p.sources));
    expect(p.warnings.some((w) => w.includes('charged twice')) && p.warnings.some((w) => w.startsWith('Test mode')), short(p.warnings));
    expect(res.data.lost.some((l) => l.startsWith('Coupons')), short(res.data.lost));
    const after = await state();
    expect(after.products.length === 0 && after.writes === before.writes, short(after));
});

await check('live mode finds the products but none of the test store\'s customers, orders or subscriptions', async () => {
    const res = await ability('check-surecart', {}, { method: 'GET' });
    const counts = res.data?.preflight?.sources?.surecart?.counts || {};
    expect(res.status === 200 && counts.products === 11 && counts.customers === 0 && counts.orders === 0 && counts.subscriptions === 0, short(res.data.preflight));
});

await check('an editor can\'t run it', async () => {
    const res = await ability('switch-surecart', { mode: 'test' }, { as: 'editor' });
    expect(res.status === 403, short(res));
});

let report;
await check('the switch brings the SureCart store across', async () => {
    const res = await ability('switch-surecart', { mode: 'test' });
    report = res.data;
    expect(res.status === 200 && report.dry_run === false, short(res));
    expect(row(report, 'products').added === 11 && row(report, 'customers').added === 3 && row(report, 'subscriptions').added === 2, short(report.compare));
    // The three paid orders; the record made for the active subscription's first order isn't counted as one.
    expect(row(report, 'orders').added === 3 && row(report, 'orders').missing === 0, short(report.compare));
    expect(report.fixed.some((f) => f.startsWith('1 subscriptions keep charging') && f.includes('1 are paid by invoice')), short(report.fixed));
    // The third is set to end with its period in SureCart, so it isn't made to renew in FluentCart.
    const ending = fixtures.subscriptions[2];
    expect(report.skipped === 1 && report.fixed.some((f) => f.includes(ending.id) && f.includes('set to end')) && row(report, 'subscriptions').missing === 1, short({ skipped: report.skipped, fixed: report.fixed }));
});

let after;
await check('products are drafts with one variation per price: one-time, subscription, trial, setup fee and instalments', async () => {
    after = await state();
    const byName = Object.fromEntries(after.products.map((p) => [p.title, p]));
    expect(after.products.length === 11 && after.products.every((p) => p.status === 'draft' && p.surecart), short(after.products));
    const options = byName['Product Multiple Subscription Options'];
    expect(options.variations.length === 2 && options.variations.some((v) => v.interval === 'yearly' && v.price === 9900) && options.variations.some((v) => v.interval === 'monthly' && v.price === 1000), short(options));
    const save = byName['Subscribe & Save Product'];
    expect(save.variations.length === 2 && save.variations.some((v) => v.type === 'onetime' && v.price === 3900) && save.variations.some((v) => v.type === 'subscription' && v.price === 2900), short(save));
    expect(byName['Subscription Product With Free Trial'].variations[0].trial === 7, short(byName['Subscription Product With Free Trial']));
    expect(byName['Simple Installment Product'].variations[0].times === 10, short(byName['Simple Installment Product']));
    expect(byName['Simple Physical Product'].fulfillment === 'physical' && byName['Simple Digital Product'].fulfillment === 'digital', short([byName['Simple Physical Product'], byName['Simple Digital Product']]));
});

await check('paid orders keep their customer, items, totals, payment and date, as FluentCart test orders', async () => {
    const big = fixtures.orders.find((o) => o.number === 'TEST-0003');
    const order = after.orders.find((o) => o.note === 'SureCart order TEST-0003');
    expect(order && order.total === 10075 && order.paid === 10075 && order.status === 'paid' && order.mode === 'test' && order.customer === big.checkout.email, short(order));
    expect(order.items.length === 2 && order.items.every((i) => i.variation > 0) && order.transactions === 1 && order.date === date(big.checkout.paid_at), short(order));
    const free = after.orders.find((o) => o.note === 'SureCart order TEST-0002');
    expect(free && free.type === 'subscription' && free.total === 0 && free.transactions === 0, short(free));
    expect(after.customers.length === 3 && after.customers.every((c) => c.email && c.name), short(after.customers));
});

await check('the subscription with a card saved in Stripe is store-billed on that card, due when SureCart\'s trial ends', async () => {
    const trial = fixtures.subscriptions[0];
    const sub = after.subscriptions.find((s) => s.surecart === trial.id);
    expect(sub && sub.status === 'trialing' && sub.collection === 'system' && sub.customer === 'cus_test_saved', short(sub));
    expect(sub.card.vendor_method_id === 'pm_test_saved_visa' && sub.card.details.last4 === '4242', short(sub.card));
    expect(sub.next === date(trial.trial_end_at) && sub.interval === 'monthly' && sub.amount === 9900 && sub.email === trial.customer.email, short(sub));
    const parent = after.orders.find((o) => o.id === sub.parent);
    expect(parent && parent.note === 'SureCart order TEST-0002', short(parent));
});

await check('the subscription on SureCart\'s own card is paid by invoice, on a record of its first order', async () => {
    const active = fixtures.subscriptions[1];
    const sub = after.subscriptions.find((s) => s.surecart === active.id);
    expect(sub && sub.status === 'active' && sub.collection === 'manual' && !sub.customer && sub.next === date(active.current_period_end_at) && sub.amount === 1000, short(sub));
    const parent = after.orders.find((o) => o.id === sub.parent);
    expect(parent && parent.note === `SureCart subscription ${active.id}` && parent.items.length === 1 && parent.items[0].type === 'subscription', short(parent));
});

await check('FluentCart makes the store-billed renewal as a scheduled charge on its own', async () => {
    const trial = fixtures.subscriptions[0];
    const res = await php(`
        $sub = \\FluentCart\\App\\Models\\Subscription::query()->get()->first(fn ($s) => ($s->config['surecart_subscription_id'] ?? '') === '${trial.id}');
        $made = \\FluentCart\\App\\Modules\\StoreManagedRenewal\\Services\\RenewalService::createRenewalOrders($sub);
        $o = \\FluentCart\\App\\Models\\Order::where('parent_id', $sub->parent_order_id)->where('type', 'renewal')->first();
        echo json_encode(['error' => is_wp_error($made) ? $made->get_error_message() : null, 'status' => $o ? $o->payment_status : null, 'total' => $o ? (int) $o->total_amount : null, 'method' => $o ? $o->payment_method : null]);`);
    expect(!res.error && res.status === 'payment_scheduled' && res.total === 9900 && res.method === 'stripe', short(res));
});

await check('nothing was written to SureCart or Stripe, the switch sent no email, nothing in debug.log', async () => {
    const now = await state();
    const log = await cli.playground.readFileAsText('/wordpress/wp-content/debug.log').catch(() => '');
    const lines = log.split('\n').filter((l) => /anypress-client|SureCart(Import|Billing)/.test(l));
    // Mail is read straight after the switch: the renewal FluentCart made since then rightly emails its own reminder.
    expect(now.writes === 0 && after.mail === 0 && lines.length === 0, short({ writes: now.writes, mail: after.subjects, log: lines.slice(0, 5) }));
});

await check('it runs once', async () => {
    const res = await ability('switch-surecart', { mode: 'test' });
    expect(res.status === 409, short(res));
});

await check('undo takes out everything the switch made, with the renewal invoice', async () => {
    const dry = await wp('wp anypress surecart switch --user=admin --undo --dry-run --format=json');
    expect(dry.removed.products === 11 && dry.removed.subscriptions === 2 && dry.removed.orders === 5 && dry.removed.customers === 3 && dry.removed.kept === 0, short(dry));
    const res = await ability('switch-surecart', { undo: true });
    expect(res.status === 200 && res.data.undo, short(res));
    const now = await state();
    expect(now.products.length === 0 && now.orders.length === 0 && now.subscriptions.length === 0 && now.customers.length === 0, short(now));
});

await check('the command turns down a mode it doesn\'t know', async () => {
    const out = await wpCLI(cli.playground, { command: 'wp anypress surecart switch --user=admin --mode=tset' }).then((r) => r.text, (e) => String(e?.message || e) + JSON.stringify(e?.messages || ''));
    expect(/--mode must be one of: live, test/.test(out), out.slice(0, 400));
});

await check('the command runs it again with --mode=test', async () => {
    const before = await state();
    const res = await wp('wp anypress surecart switch --user=admin --mode=test --format=json');
    expect(row(res, 'orders').added === 3 && row(res, 'subscriptions').added === 2, short(res.compare));
    const now = await state();
    expect(now.subscriptions.filter((s) => s.collection === 'system').length === 1, short(now.subscriptions));
    expect(now.mail === before.mail && now.writes === 0, short({ mail: now.subjects.slice(before.mail), writes: now.writes }));
});

const failed = results.filter((ok) => !ok).length;
console.log(`\n${results.length - failed} passed, ${failed} failed (a website before it moves in, not a store)`);
if (!SERVE) {
    process.exit(failed ? 1 : 0);
}
