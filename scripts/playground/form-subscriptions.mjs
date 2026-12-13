// End-to-end test of AnyPress Client's Fluent Forms subscriptions switch (`wp anypress form-subscriptions switch` and
// the check-form-subscriptions and switch-form-subscriptions abilities) on WordPress Playground as a store of the
// online-store site type: the AnyPress theme, Fluent Forms and FluentCart at the store template's pins and AnyPress
// Client from this checkout with ANYPRESS_TENANT_ROLES online-store. The seed turns Fluent Forms' payments on and writes
// two forms' subscriptions and payments through Fluent Forms' own models, as its Stripe processor records them.
// FluentCart's Stripe is in test mode with a stand-in for Stripe's API (the stripe-fake option), so a renewal webhook
// can be played without a Stripe account.
// Checks: the check counts the test subscriptions and payments, warns that Stripe keeps charging, and changes nothing;
// live mode finds the one live subscription; an editor is refused; the switch makes a draft product per form with a
// variation per plan (monthly, yearly with a trial, weekly with a sign-up fee and a set number of payments), customers,
// each subscription with its Stripe ids on its first payment's order (or a record of it) with later payments as
// renewals and a partial refund, and leaves the PayPal and cancelled ones; nothing is sent to Stripe, Fluent Forms'
// data is untouched and no email goes out; it runs once; a Stripe invoice.paid webhook is recorded once as a FluentCart
// renewal; undo keeps that subscription with its earlier payments and takes out the rest; the command turns down an
// unknown mode and runs it again without making the kept subscription twice.
//
//   cd scripts/playground && npm ci
//   npm run form-subscriptions            # exit 1 on a failure
//   npm run form-subscriptions -- --serve # leave the site running at http://127.0.0.1:9418 (admin / password)
//
// Needs packages/anypress-client/vendor (composer install in packages/anypress-client), an anypress-api checkout next
// to this repository (the store template's roles.json and pins; or ANYPRESS_API_DIR), and network access to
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
const PORT = Number(process.env.PLAYGROUND_PORT || 9418);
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
const FLUENT_FORMS = process.env.FLUENT_FORMS || (readFileSync(BUILD, 'utf8').match(/^fluentform (\S+) [0-9a-f]{64}$/m) || [])[1];
if (!FLUENT_CART || !FLUENT_FORMS) throw new Error('The FluentCart or Fluent Forms pin is not in the store template build.sh');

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
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluentform.${FLUENT_FORMS}.zip` }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-cart.${FLUENT_CART}.zip` }, options: { activate: true } },
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(ROLES, 'utf8') },
        // A store sold as an online store: its site key and site type come from the container's environment.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/form-subscriptions-test.php',
            data: `<?php
// Test only: X-Test-User: <token>:<login> signs the request in as that user; an editor checks permissions. Every
// email WordPress tries to send is counted in formsubs_test_mail.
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
$count_mail = function ($data) { $sent = (array) get_option('formsubs_test_mail', []); $sent[] = is_wp_error($data) ? (string) ($data->get_error_data()['subject'] ?? '') : (string) ($data['subject'] ?? ''); update_option('formsubs_test_mail', $sent, false); };
add_action('wp_mail_failed', $count_mail);
add_action('wp_mail_succeeded', $count_mail);
`,
        },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'setSiteOptions', options: { blogname: 'Form subscriptions move test', permalink_structure: '/%postname%/' } },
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
console.log(`WordPress ${WP} on PHP ${PHP} at ${base}, site type ${SITE_TYPE}, Fluent Forms ${FLUENT_FORMS}, FluentCart ${FLUENT_CART}`);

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

// ---- Seed: Fluent Forms' payments on, two forms, their submissions, subscriptions and payments, through its models.
const seed = await php(String.raw`
use FluentForm\App\Models\Form; use FluentForm\App\Models\Submission; use FluentForm\App\Models\Subscription; use FluentForm\App\Models\Transaction;
update_option('__fluentform_payment_module_settings', ['status' => 'yes', 'currency' => 'USD'], false);
\FluentForm\App\Modules\Payments\Migrations\Migration::migrate();
// Fluent Forms' Stripe in test mode, as the test payments were made.
update_option('fluentform_payment_settings_stripe', array_merge(\FluentForm\App\Modules\Payments\PaymentMethods\Stripe\StripeSettings::getSettings(), ['is_active' => 'yes', 'payment_mode' => 'test']));
$form = fn ($title) => Form::create(['title' => $title, 'status' => 'published', 'type' => 'form', 'has_payment' => 1, 'form_fields' => '{"fields":[]}', 'created_by' => 1, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00'])->id;
$members = $form('Membership Sign-up'); $coaching = $form('Weekly Coaching');
$ben = wp_insert_user(['user_login' => 'ben', 'user_email' => 'ben@anypress.example', 'first_name' => 'Ben', 'last_name' => 'Ortiz', 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$sub = function ($formId, $who, array $data, array $payments = [], $user = 0) {
    $entry = Submission::create(['form_id' => $formId, 'serial_number' => 1, 'response' => '{}', 'user_id' => $user, 'status' => 'read', 'payment_status' => 'paid', 'payment_method' => 'stripe', 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00']);
    $s = Subscription::create(array_merge(['submission_id' => $entry->id, 'form_id' => $formId, 'element_id' => 'plan', 'item_name' => 'Membership', 'quantity' => 1, 'initial_amount' => 0, 'trial_days' => 0, 'bill_times' => 0, 'recurring_tax' => 0, 'initial_tax' => 0, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00'], $data));
    foreach ($payments as $i => $p) {
        Transaction::create(array_merge(['transaction_hash' => wp_generate_password(32, false), 'payer_name' => ucfirst($who) . ' Tester', 'payer_email' => "$who@anypress.example", 'form_id' => $formId, 'submission_id' => $entry->id, 'subscription_id' => $s->id, 'transaction_type' => 'subscription', 'payment_method' => 'stripe', 'card_last_4' => 4242, 'card_brand' => 'visa', 'charge_id' => "ch_{$who}_$i", 'status' => 'paid', 'currency' => 'USD', 'payment_mode' => 'test'], $p));
    }
    return $s->id;
};
// Amy: monthly from 31 May, three payments, the last partly refunded (Fluent Forms adds a refund row and marks the
// payment). Stripe bills her on the 31st, or the month's last day: the kept invoice's first period ends 30 June.
$amy = $sub($members, 'amy', ['plan_name' => 'Monthly', 'recurring_amount' => 2000, 'billing_interval' => 'month', 'bill_count' => 3, 'status' => 'active', 'vendor_subscription_id' => 'sub_ff_monthly', 'vendor_customer_id' => 'cus_ff_amy', 'vendor_response' => maybe_serialize(['id' => 'in_amy_0', 'object' => 'invoice', 'livemode' => false, 'lines' => ['data' => [['period' => ['start' => strtotime('2026-05-31 10:00:00 UTC'), 'end' => strtotime('2026-06-30 10:00:00 UTC')]]]]])], [
    ['payment_total' => 2000, 'created_at' => '2026-05-31 10:00:00'], ['payment_total' => 2000, 'created_at' => '2026-06-30 10:00:00'], ['payment_total' => 2000, 'status' => 'partially-refunded', 'created_at' => '2026-07-31 10:00:00'],
]);
Transaction::create(['transaction_hash' => 'refund-amy', 'form_id' => $members, 'submission_id' => Subscription::find($amy)->submission_id, 'subscription_id' => $amy, 'transaction_type' => 'refund', 'payment_method' => 'stripe', 'charge_id' => 're_amy', 'payment_total' => 500, 'status' => 'refunded', 'currency' => 'USD', 'payment_mode' => 'test', 'created_at' => '2026-08-01 10:00:00']);
// Ben: yearly in a 14-day trial, no payment yet; his email comes from the WordPress user who sent the form.
$benSub = $sub($members, 'ben', ['plan_name' => 'Yearly', 'recurring_amount' => 15000, 'billing_interval' => 'year', 'trial_days' => 14, 'status' => 'trialling', 'vendor_subscription_id' => 'sub_ff_yearly', 'vendor_customer_id' => 'cus_ff_ben', 'created_at' => '2026-12-01 10:00:00'], [], $ben);
// Cy: weekly coaching, six payments, a sign-up fee in the first; billed on Wednesdays (a billing anchor of its own), so
// the Stripe invoice Fluent Forms kept says the first week ended on 9 December, not a week after the payment.
$cy = $sub($coaching, 'cy', ['item_name' => 'Coaching', 'plan_name' => 'Weekly', 'recurring_amount' => 1000, 'initial_amount' => 500, 'bill_times' => 6, 'billing_interval' => 'week', 'bill_count' => 1, 'status' => 'active', 'vendor_subscription_id' => 'sub_ff_weekly', 'vendor_customer_id' => 'cus_ff_cy', 'vendor_response' => maybe_serialize(['id' => 'in_cy_0', 'object' => 'invoice', 'livemode' => false, 'lines' => ['data' => [['period' => ['start' => strtotime('2026-12-05 10:00:00 UTC'), 'end' => strtotime('2026-12-09 10:00:00 UTC')]]]]])], [['payment_total' => 1500, 'created_at' => '2026-12-05 10:00:00']]);
// Stay behind: a PayPal subscription, a cancelled one; and Dee's is live.
$sub($members, 'gil', ['plan_name' => 'Monthly', 'recurring_amount' => 2000, 'billing_interval' => 'month', 'status' => 'active', 'vendor_subscription_id' => 'I-PAYPALGIL'], [['payment_total' => 2000, 'payment_method' => 'paypal', 'charge_id' => 'PAYPAL-GIL']]);
$sub($members, 'hal', ['plan_name' => 'Monthly', 'recurring_amount' => 2000, 'billing_interval' => 'month', 'status' => 'cancelled', 'vendor_subscription_id' => 'sub_ff_cancelled'], [['payment_total' => 2000]]);
$sub($members, 'dee', ['plan_name' => 'Monthly', 'recurring_amount' => 2000, 'billing_interval' => 'month', 'status' => 'active', 'vendor_subscription_id' => 'sub_ff_live', 'vendor_customer_id' => 'cus_ff_dee'], [['payment_total' => 2000, 'payment_mode' => 'live']]);
echo json_encode(['members' => $members, 'coaching' => $coaching, 'amy' => $amy, 'ben' => $benSub, 'cy' => $cy, 'subs' => Subscription::query()->count(), 'payments' => Transaction::query()->count()]);`);

/** What FluentCart holds now, through its own models, and a fingerprint of Fluent Forms' payment data. */
const state = () =>
    php(`
    $products = array_map(fn ($p) => ['id' => $p->ID, 'title' => $p->post_title, 'status' => $p->post_status, 'form' => (int) get_post_meta($p->ID, '_fluentform_form_id', true), 'variations' => array_map(fn ($v) => ['title' => $v->variation_title, 'price' => (int) $v->item_price, 'interval' => $v->other_info['repeat_interval'] ?? '', 'trial' => (int) ($v->other_info['trial_days'] ?? 0), 'fee' => (int) ($v->other_info['signup_fee'] ?? 0), 'times' => (int) ($v->other_info['times'] ?? 0)], \\FluentCart\\App\\Models\\ProductVariation::where('post_id', $p->ID)->orderBy('serial_index')->orderBy('id')->get()->all())], get_posts(['post_type' => 'fluent-products', 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC']));
    $orders = array_map(fn ($o) => ['id' => $o->id, 'type' => $o->type, 'status' => $o->payment_status, 'total' => (int) $o->total_amount, 'paid' => (int) $o->total_paid, 'refund' => (int) $o->total_refund, 'mode' => $o->mode, 'customer' => $o->customer ? $o->customer->email : null, 'note' => $o->note, 'variation' => (int) ($o->order_items->first()->object_id ?? 0), 'charges' => array_map(fn ($t) => $t->vendor_charge_id, $o->transactions->all()), 'date' => (string) $o->created_at, 'parent' => (int) $o->parent_id], \\FluentCart\\App\\Models\\Order::query()->with(['order_items', 'transactions', 'customer'])->orderBy('id')->get()->all());
    $subs = array_map(fn ($s) => ['id' => $s->id, 'status' => $s->status, 'collection' => $s->collection_method, 'stripe' => $s->vendor_subscription_id, 'customer' => $s->vendor_customer_id, 'next' => (string) $s->next_billing_date, 'interval' => $s->billing_interval, 'amount' => (int) $s->recurring_total, 'fee' => (int) $s->signup_fee, 'trial' => (int) $s->trial_days, 'bills' => (int) $s->bill_count, 'times' => (int) $s->bill_times, 'parent' => (int) $s->parent_order_id, 'email' => $s->customer ? $s->customer->email : null], \\FluentCart\\App\\Models\\Subscription::query()->with('customer')->orderBy('id')->get()->all());
    echo json_encode([
        'products' => $products,
        'orders' => $orders,
        'subscriptions' => $subs,
        'customers' => array_map(fn ($c) => ['email' => $c->email, 'name' => trim($c->first_name . ' ' . $c->last_name)], \\FluentCart\\App\\Models\\Customer::query()->orderBy('id')->get()->all()),
        'mail' => (array) get_option('formsubs_test_mail', []),
        'stripe' => (array) get_option('stripe-calls', []),
        'source' => md5(json_encode([\\FluentForm\\App\\Models\\Subscription::query()->orderBy('id')->get()->toArray(), \\FluentForm\\App\\Models\\Transaction::query()->orderBy('id')->get()->toArray()])),
    ]);`);

const start = await state();

await check('Fluent Forms holds the subscriptions and payments, and FluentCart is empty', async () => {
    expect(seed.subs === 6 && seed.payments === 8 && start.products.length === 0 && start.orders.length === 0, short({ seed, start }));
});

await check('the check counts the test subscriptions and payments, warns that Stripe keeps charging, and changes nothing', async () => {
    const res = await ability('check-form-subscriptions', { mode: 'test' }, { method: 'GET' });
    const p = res.data.preflight;
    expect(res.status === 200 && p.ready, short(res));
    expect(JSON.stringify(p.sources.fluentform.counts) === JSON.stringify({ products: 2, customers: 3, subscriptions: 3, payments: 4 }), short(p.sources));
    expect(p.warnings.some((w) => w.startsWith('Test mode')) && p.warnings.some((w) => w.startsWith('Stripe keeps charging')), short(p.warnings));
    expect(res.data.lost.some((l) => l.startsWith('One-time form payments')) && res.data.lost.some((l) => l.includes('PayPal')), short(res.data.lost));
    const after = await state();
    expect(after.products.length === 0 && after.source === start.source && after.stripe.length === 0, short(after));
});

await check('live mode finds the one live subscription', async () => {
    const res = await ability('check-form-subscriptions', {}, { method: 'GET' });
    const counts = res.data?.preflight?.sources?.fluentform?.counts || {};
    expect(res.status === 200 && counts.products === 1 && counts.customers === 1 && counts.subscriptions === 1 && counts.payments === 1, short(res.data.preflight));
});

await check('an editor can\'t run it', async () => {
    const res = await ability('switch-form-subscriptions', { mode: 'test' }, { as: 'editor' });
    expect(res.status === 403, short(res));
});

let report;
await check('the switch brings the subscriptions and their payments across', async () => {
    const res = await ability('switch-form-subscriptions', { mode: 'test' });
    report = res.data;
    expect(res.status === 200 && report.dry_run === false, short(res));
    expect(row(report, 'products').added === 2 && row(report, 'customers').added === 3 && row(report, 'subscriptions').added === 3, short(report.compare));
    // Four payments; the record made for Ben's trial (no payment yet) isn't counted as one.
    expect(row(report, 'payments').added === 4 && row(report, 'payments').missing === 0, short(report.compare));
    expect(report.fixed.some((f) => f.startsWith('3 Stripe subscriptions came across')) && report.skipped === 0, short(report));
});

let after;
await check('a draft product per form, a variation per plan: monthly, yearly with a trial, weekly with a sign-up fee and six payments', async () => {
    after = await state();
    const byForm = Object.fromEntries(after.products.map((p) => [p.form, p]));
    expect(after.products.length === 2 && after.products.every((p) => p.status === 'draft'), short(after.products));
    const members = byForm[seed.members];
    expect(members.title === 'Membership Sign-up' && members.variations.length === 2, short(members));
    expect(members.variations[0].interval === 'monthly' && members.variations[0].price === 2000 && members.variations[1].interval === 'yearly' && members.variations[1].price === 15000 && members.variations[1].trial === 14, short(members.variations));
    const coaching = byForm[seed.coaching].variations;
    expect(coaching.length === 1 && coaching[0].interval === 'weekly' && coaching[0].fee === 500 && coaching[0].times === 6, short(coaching));
});

await check('each subscription keeps its Stripe ids, its first payment as its order and later ones as renewals, with the refund', async () => {
    const amy = after.subscriptions.find((s) => s.stripe === 'sub_ff_monthly');
    expect(amy && amy.status === 'active' && amy.collection === 'automatic' && amy.customer === 'cus_ff_amy' && amy.bills === 3 && amy.amount === 2000 && amy.email === 'amy@anypress.example', short(amy));
    expect(amy.next.startsWith('2026-08-31'), `next payment on the 31st, as Stripe bills, not the 30th: ${amy.next}`);
    const parent = after.orders.find((o) => o.id === amy.parent);
    const renewals = after.orders.filter((o) => o.parent === amy.parent);
    expect(parent.type === 'subscription' && parent.charges[0] === 'ch_amy_0' && parent.date === '2026-05-31 10:00:00' && parent.mode === 'test', short(parent));
    expect(renewals.length === 2 && renewals.every((o) => o.type === 'renewal' && o.total === 2000 && o.variation === parent.variation) && renewals[1].status === 'partially_refunded' && renewals[1].refund === 500, short(renewals));
    const ben = after.subscriptions.find((s) => s.stripe === 'sub_ff_yearly');
    expect(ben && ben.status === 'trialing' && ben.trial === 14 && ben.customer === 'cus_ff_ben' && ben.next.startsWith('2026-12-15') && ben.email === 'ben@anypress.example', short(ben));
    expect(after.orders.find((o) => o.id === ben.parent)?.note === `Fluent Forms subscription ${seed.ben} (sub_ff_yearly)`, short(ben));
    const cy = after.subscriptions.find((s) => s.stripe === 'sub_ff_weekly');
    expect(cy && cy.interval === 'weekly' && cy.fee === 500 && cy.times === 6 && cy.bills === 1 && after.orders.find((o) => o.id === cy.parent)?.total === 1500, short(cy));
    expect(cy.next.startsWith('2026-12-09'), `next payment on Stripe's billing date from the kept invoice: ${cy.next}`);
    expect(after.subscriptions.length === 3 && after.customers.length === 3 && after.customers.find((c) => c.email === 'ben@anypress.example')?.name === 'Ben Ortiz', short(after.customers));
});

await check('nothing was sent to Stripe, Fluent Forms\' data is untouched, no email, nothing in debug.log', async () => {
    const log = await cli.playground.readFileAsText('/wordpress/wp-content/debug.log').catch(() => '');
    const lines = log.split('\n').filter((l) => /anypress-client|FormSubscriptionsImport|SureCartBilling/.test(l));
    expect(after.stripe.length === 0 && after.source === start.source && after.mail.length === 0 && lines.length === 0, short({ stripe: after.stripe, mail: after.mail, log: lines.slice(0, 5) }));
});

await check('it runs once', async () => {
    const res = await ability('switch-form-subscriptions', { mode: 'test' });
    expect(res.status === 409, short(res));
});

await check('before any new renewal, undo would keep nothing (renewals the switch brought across don\'t count)', async () => {
    const dry = await wp('wp anypress form-subscriptions switch --user=admin --undo --dry-run --format=json');
    expect(dry.removed.kept === 0 && dry.removed.subscriptions === 3, short(dry));
});

await check('a Stripe renewal webhook is recorded by FluentCart on the moved subscription, once', async () => {
    const now = Math.floor(Date.now() / 1000);
    const invoice = { id: 'in_renew', object: 'invoice', billing_reason: 'subscription_cycle', subscription: 'sub_ff_monthly', customer: 'cus_ff_amy', amount_paid: 2000, currency: 'usd', status: 'paid', livemode: false, payment_intent: { id: 'pi_renew', object: 'payment_intent' } };
    await php(`update_option('stripe-fake', json_decode(${JSON.stringify(JSON.stringify({
        'events/evt_renew': { id: 'evt_renew', object: 'event', type: 'invoice.paid', livemode: false, data: { object: { ...invoice, payment_intent: 'pi_renew' } } },
        'invoices/in_renew': invoice,
        'payment_intents/pi_renew': { id: 'pi_renew', object: 'payment_intent', latest_charge: { id: 'ch_renew', created: now, payment_method_details: { type: 'card', card: { last4: '4242', brand: 'visa' } } } },
        'subscriptions/sub_ff_monthly': { id: 'sub_ff_monthly', object: 'subscription', status: 'active', customer: 'cus_ff_amy', current_period_start: now, current_period_end: now + 30 * 86400, plan: { amount: 2000, currency: 'usd' }, latest_invoice: { id: 'in_renew', status: 'paid' } },
    }))}, true), false); echo json_encode([]);`);
    const hook = async () => {
        const res = await fetch(`${base}/?fluent-cart=fct_payment_listener_ipn&method=stripe`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ id: 'evt_renew', object: 'event', type: 'invoice.paid', livemode: false }) });
        return { status: res.status, text: (await res.text()).slice(-300) };
    };
    const first = await hook();
    const now1 = await state();
    const sub = now1.subscriptions.find((s) => s.stripe === 'sub_ff_monthly');
    const fresh = now1.orders.filter((o) => o.parent === sub.parent && o.charges.includes('pi_renew'));
    // Checked in FluentCart's tables, not the reply: FluentCart then updates the customer's totals with a query
    // Playground's SQLite driver can't translate (stores run MariaDB).
    expect(first.status === 200, short(first));
    expect(fresh.length === 1 && fresh[0].type === 'renewal' && fresh[0].total === 2000 && sub.bills === 4, short({ sub, fresh }));
    const again = await hook();
    const now2 = await state();
    expect(again.status === 200 && now2.orders.filter((o) => o.charges.includes('pi_renew')).length === 1, `a second delivery made another renewal: ${short(again)}`);
});

await check('undo keeps the renewed subscription with its earlier payments, and takes out everything else the switch made', async () => {
    const dry = await wp('wp anypress form-subscriptions switch --user=admin --undo --dry-run --format=json');
    // Kept: Amy's subscription, its order, renewals and Amy, and the Membership Sign-up product.
    expect(dry.removed.kept === 1 && dry.removed.subscriptions === 2 && dry.removed.products === 1 && dry.removed.orders === 2 && dry.removed.customers === 2, short(dry));
    const res = await ability('switch-form-subscriptions', { undo: true });
    expect(res.status === 200 && res.data.undo, short(res));
    const now = await state();
    const amy = now.subscriptions[0];
    expect(now.subscriptions.length === 1 && amy?.stripe === 'sub_ff_monthly' && now.orders.filter((o) => o.parent === amy.parent).length === 3 && now.customers.length === 1 && now.products.length === 1, short(now));
});

await check('the command turns down a mode it doesn\'t know', async () => {
    const out = await wpCLI(cli.playground, { command: 'wp anypress form-subscriptions switch --user=admin --mode=tset' }).then((r) => r.text, (e) => String(e?.message || e) + JSON.stringify(e?.messages || ''));
    expect(/--mode must be one of: live, test/.test(out), out.slice(0, 400));
});

await check('the command runs it again with --mode=test, without making the kept subscription twice', async () => {
    const res = await wp('wp anypress form-subscriptions switch --user=admin --mode=test --format=json');
    expect(res.fixed.some((f) => f.startsWith('1 subscriptions were already in FluentCart')) && res.fixed.some((f) => f.startsWith('2 Stripe subscriptions came across')), short(res.fixed));
    const now = await state();
    expect(now.subscriptions.filter((s) => s.stripe === 'sub_ff_monthly').length === 1 && now.subscriptions.length === 3, short(now.subscriptions));
    expect(now.stripe.every((c) => c.startsWith('GET ')) && now.source === start.source, short({ stripe: now.stripe }));
});

const failed = results.filter((ok) => !ok).length;
console.log(`\n${results.length - failed} passed, ${failed} failed (site type ${SITE_TYPE})`);
if (!SERVE) {
    process.exit(failed ? 1 : 0);
}
