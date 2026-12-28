// Headless FluentCart against a real PayPal sandbox, run by hand: a Playground store of the online-store site type
// (AnyPress Client on, ANYPRESS_TENANT_ROLES set) with FluentCart's PayPal in test mode on a sandbox app's keys. It pays
// a one-time order through the REST routes, with the PayPal order approved by a sandbox test card at PayPal's API, and
// then in a real browser on the small outside shop in headless-shop/ with PayPal's own buttons and their card form,
// checking each step in FluentCart and at PayPal through FluentCart's own PayPal client. It also checks the billing plan
// FluentCart makes at PayPal for a subscription with a free trial and the setup token for a trial the shop bills itself.
//
//   PAYPAL_CLIENT_ID=... PAYPAL_SECRET=... npm run headless-fluentcart-paypal
//
// Sandbox keys only: every call goes to api-m.sandbox.paypal.com. Results in shots/headless-fluentcart-paypal/results.json.
// Needs what `npm run headless-fluentcart` needs, and network access to PayPal from Node and from Chromium.

import { randomBytes } from 'node:crypto';
import { createRequire } from 'node:module';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { WP, WP_ZIP, storePhp } from './versions.mjs';

const { chromium } = createRequire(import.meta.url)('playwright');

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const HEADLESS = resolve(ROOT, 'packages/headless-fluentcart');
const API = process.env.ANYPRESS_API_DIR || [resolve(ROOT, '../anypress-api'), resolve(ROOT, '../waas-provisioning-api')].find((dir) => existsSync(dir)) || resolve(ROOT, '../anypress-api');
const TEMPLATE = resolve(API, 'templates/anypress-store');
for (const [path, fix] of [
    [resolve(CLIENT, 'vendor/autoload.php'), 'run composer install in packages/anypress-client'],
    [resolve(HEADLESS, 'vendor/autoload.php'), 'run composer install in packages/headless-fluentcart'],
    [resolve(TEMPLATE, 'roles.json'), 'set ANYPRESS_API_DIR to an anypress-api checkout'],
]) {
    if (!existsSync(path)) {
        console.error(`Missing ${path}: ${fix}`);
        process.exit(1);
    }
}
const SITE_TYPE = 'online-store';
const SITE_KEY = randomBytes(24).toString('hex');
const OUT = process.env.OUT_DIR || resolve(HERE, 'shots/headless-fluentcart-paypal');
mkdirSync(OUT, { recursive: true });
const pins = Object.fromEntries([...readFileSync(resolve(TEMPLATE, 'build.sh'), 'utf8').matchAll(/^(fluent-cart) (\S+) [0-9a-f]{64}$/gm)].map((m) => [m[1], m[2]]));
const FLUENT_CART = process.env.FLUENT_CART || pins['fluent-cart'];
if (!FLUENT_CART) throw new Error('FluentCart pin not found in the store template build.sh');
const ALLOWED = 'https://shop.anypress.example';
const CLIENT_ID = process.env.PAYPAL_CLIENT_ID || '';
const SECRET = process.env.PAYPAL_SECRET || '';
if (!/^[A-Za-z0-9_-]{40,}$/.test(CLIENT_ID) || !/^[A-Za-z0-9_-]{40,}$/.test(SECRET)) {
    console.error('Set PAYPAL_CLIENT_ID and PAYPAL_SECRET to a PayPal sandbox app\'s keys.');
    process.exit(1);
}

function rolesWithHeadless() {
    const roles = JSON.parse(readFileSync(resolve(TEMPLATE, 'roles.json'), 'utf8'));
    if (!roles[SITE_TYPE]) throw new Error(`Site type ${SITE_TYPE} not found in roles.json`);
    roles[SITE_TYPE].plugins = [...new Set([...(roles[SITE_TYPE].plugins || []), 'headless-fluentcart/headless-fluentcart.php'])];
    return roles;
}

const blueprint = {
    login: false,
    features: { networking: true },
    steps: [
        { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: true, WP_DEBUG_DISPLAY: false, DISABLE_WP_CRON: true } },
        { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(resolve(HERE, 'preview-zips/anypress.zip')) }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-cart.${FLUENT_CART}.zip` }, options: { activate: true } },
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        // Headless FluentCart is not in the store template, so the test's copy of roles.json adds it to the online-store
        // site type (AnyPress Client turns off every plugin a site type doesn't list).
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: JSON.stringify(rolesWithHeadless()) },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'activatePlugin', pluginPath: 'headless-fluentcart/headless-fluentcart.php' },
        // Playground's SQLite has no MySQL GET_LOCK/RELEASE_LOCK or SELECT ... FOR UPDATE, which FluentCart's rate limiter
        // and checkout use, or MySQL's JSON_UNQUOTE, which its customer stats use (stores run MariaDB).
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-sqlite-locks.php', data: "<?php add_action('init', function () { $GLOBALS['wpdb']->hide_errors(); }); add_filter('query', function ($q) { return preg_match('/^\\s*SELECT (GET|RELEASE)_LOCK\\(/i', $q) ? \"SELECT '1'\" : preg_replace('/\\s+FOR UPDATE\\s*$/i', '', $q); }); if (isset($GLOBALS['wpdb']->dbh) && is_object($GLOBALS['wpdb']->dbh) && method_exists($GLOBALS['wpdb']->dbh, 'get_connection')) { $GLOBALS['wpdb']->dbh->get_connection()->get_pdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($v) => $v, 1); }\n" },
        // FluentCart's PayPal in test mode on the sandbox app's keys, as wp-config.php constants (FluentCart reads them).
        { step: 'defineWpConfigConsts', consts: { FCT_PAYPAL_TEST_PUBLIC_KEY: CLIENT_ID, FCT_PAYPAL_TEST_SECRET_KEY: SECRET } },
        // Behind a proxy that signs HTTPS with its own certificate (NODE_EXTRA_CA_CERTS), WordPress trusts it too.
        ...(process.env.NODE_EXTRA_CA_CERTS ? [
            { step: 'writeFile', path: '/wordpress/wp-content/extra-ca.crt', data: readFileSync(process.env.NODE_EXTRA_CA_CERTS, 'utf8') },
            { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-extra-certificates.php', data: "<?php add_filter('http_request_args', function ($args) { $b = WP_CONTENT_DIR . '/all-ca.crt'; if (!file_exists($b)) { file_put_contents($b, file_get_contents(ABSPATH . WPINC . '/certificates/ca-bundle.crt') . \"\\n\" . file_get_contents(WP_CONTENT_DIR . '/extra-ca.crt')); } $args['sslcertificates'] = $b; return $args; });\n" },
        ] : []),
        { step: 'runPHP', code: "<?php require '/wordpress/wp-load.php'; $s = get_option('fluent_cart_store_settings', []); $s['order_mode'] = 'test'; update_option('fluent_cart_store_settings', $s); fluent_cart_update_option('fluent_cart_payment_settings_paypal', ['is_active' => 'yes', 'provider' => 'api_keys', 'payment_mode' => 'test', 'checkout_mode' => 'paypal_pro', 'define_test_keys' => true, 'notify_method' => 'webhook']);" },
        // FluentCart names PayPal products and plans after the site address, and PayPal refuses the ':' of a port
        // (fluent-cart 2.3.5, Helper::getSitePrefix). Real stores have no port; this test site does.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-paypal-site-prefix.php', data: "<?php add_filter('fluent_cart/site_prefix', fn ($p) => str_replace(':', '_', $p));\n" },
        // Test only: emails are kept in the mail-calls option instead of being sent.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-keep-mail.php', data: "<?php add_filter('pre_wp_mail', function ($null, $atts) { $calls = (array) get_option('mail-calls', []); $calls[] = ['to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message']]; update_option('mail-calls', $calls, false); return true; }, 10, 2);\n" },
        { step: 'setSiteOptions', options: { blogname: 'Headless Test Shop', permalink_structure: '/%postname%/', headless_fluentcart: { allowed_origins: [ALLOWED] } } },
    ],
};

const cli = await runCLI({
    command: 'server',
    php: '8.3',
    wp: WP_ZIP,
    port: 9433,
    blueprint,
    mount: [
        { hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' },
        { hostPath: HEADLESS, vfsPath: '/wordpress/wp-content/plugins/headless-fluentcart' },
    ],
    verbosity: 'quiet',
    ...storePhp(SITE_TYPE),
});
const base = cli.serverUrl.replace(/\/$/, '');
console.log(`Playground at ${base}, site type ${SITE_TYPE}, WordPress ${WP}, PHP 8.3, FluentCart ${FLUENT_CART}`);

// The shop: a loaf in two sizes (physical) and a recipe book (digital), a 10% coupon, US standard and express rates.
const seed = await php(`
    wp_set_current_user(1);
    $make = function ($title, $excerpt, $type, $variants, $category) {
        $product = \\FluentCart\\App\\Models\\Product::query()->create(['post_title' => $title, 'post_excerpt' => $excerpt, 'post_content' => '<p>' . $excerpt . '</p>', 'post_status' => 'publish', 'post_type' => 'fluent-products', 'post_name' => sanitize_title($title)]);
        wp_set_object_terms($product->ID, [$category], 'product-categories');
        $rows = [];
        foreach ($variants as $i => [$name, $cents]) {
            $rows[] = ['variation_title' => $name, 'item_price' => $cents, 'compare_price' => 0, 'stock_status' => 'in-stock', 'payment_type' => 'onetime', 'fulfillment_type' => $type, 'manage_stock' => 0, 'total_stock' => 100, 'available' => 100, 'serial_index' => $i + 1, 'item_status' => 'active', 'other_info' => ['payment_type' => 'onetime']];
        }
        $made = $product->variants()->createMany($rows);
        $prices = array_column($variants, 1);
        $product->detail()->create(['post_id' => $product->ID, 'fulfillment_type' => $type, 'variation_type' => count($variants) > 1 ? 'simple_variations' : 'simple', 'manage_stock' => 0, 'stock_availability' => 'in-stock', 'min_price' => min($prices), 'max_price' => max($prices), 'default_variation_id' => $made->first()->id]);
        return ['id' => $product->ID, 'slug' => get_post_field('post_name', $product->ID), 'variations' => $made->pluck('id')->all()];
    };
    $loaf = $make('Sourdough Loaf', 'Baked every morning.', 'physical', [['Small', 850], ['Large', 1200]], 'Bread');
    $book = $make('Recipe Book', 'Forty recipes as a PDF.', 'digital', [['PDF', 1500]], 'Books');
    \\FluentCart\\App\\Models\\Coupon::query()->create(['title' => 'Ten off', 'code' => 'SAVE10', 'status' => 'active', 'type' => 'percentage', 'amount' => 10, 'stackable' => 'no', 'priority' => 1, 'use_count' => 0, 'notes' => '', 'show_on_checkout' => 'no', 'conditions' => ['apply_to_whole_cart' => 'yes', 'min_purchase_amount' => 0, 'max_purchase_amount' => 0, 'max_per_customer' => 0, 'max_discount_amount' => 0, 'max_uses' => 0]]);
    $zone = \\FluentCart\\App\\Models\\ShippingZone::query()->create(['name' => 'United States', 'region' => 'US', 'order' => 1]);
    $standard = \\FluentCart\\App\\Models\\ShippingMethod::query()->create(['zone_id' => $zone->id, 'title' => 'Standard', 'type' => 'flat_rate', 'amount' => 5, 'is_enabled' => 1, 'order' => 1, 'settings' => ['configure_rate' => 'per_order'], 'states' => []]);
    $express = \\FluentCart\\App\\Models\\ShippingMethod::query()->create(['zone_id' => $zone->id, 'title' => 'Express', 'type' => 'flat_rate', 'amount' => 15, 'is_enabled' => 1, 'order' => 2, 'settings' => ['configure_rate' => 'per_order'], 'states' => []]);
    echo json_encode(['loaf' => $loaf, 'book' => $book, 'standard' => $standard->id, 'express' => $express->id]);`);
console.log('Seeded', JSON.stringify(seed));

const results = [];
const asList = (value) => (Array.isArray(value) ? value : []);
function check(name, ok, detail = '') {
    results.push({ name, ok: Boolean(ok), detail });
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
}
async function php(code) {
    const out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; ${code}` });
    const text = out.text.trim();
    try {
        return JSON.parse(/^(true|false|null|-?\d)/.test(text) ? text : text.slice(text.search(/[[{"]/)));
    } catch {
        throw new Error(`PHP answered: ${text.slice(0, 1500)}`);
    }
}
async function call(path, { method = 'GET', origin, body, token } = {}) {
    const headers = { Accept: 'application/json' };
    if (origin) headers.Origin = origin;
    if (token) headers['Cart-Token'] = token;
    if (body) headers['Content-Type'] = 'application/json';
    const res = await fetch(`${base}/wp-json/headless-fluentcart/v1${path}`, { method, headers, body: body ? JSON.stringify(body) : undefined });
    const text = await res.text();
    let json = null;
    try { json = JSON.parse(text); } catch { /* not JSON */ }
    return { status: res.status, headers: res.headers, json, text };
}


// PayPal as FluentCart itself sees it, through FluentCart's own PayPal client and the keys above.
const paypal = (path, method = 'GET', args = {}) => php(`$r = \\FluentCart\\App\\Modules\\PaymentMethods\\PayPalGateway\\API\\API::makeRequest('${path}', '${path.startsWith('billing/') ? 'v1' : 'v2'}', '${method}', json_decode(base64_decode('${Buffer.from(JSON.stringify(args)).toString('base64')}'), true) ?: [], 'test'); echo json_encode(is_wp_error($r) ? ['error' => $r->get_error_message(), 'data' => $r->get_error_data()] : $r);`);
const orderState = (uuid) => php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${uuid}')->first(); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->get(); echo json_encode(['method' => $o->payment_method, 'paid' => $o->payment_status, 'mode' => $o->mode, 'total' => (int) $o->total_amount, 'charges' => $t->where('status', 'succeeded')->pluck('vendor_charge_id')->values()->all()]);`);
// PayPal's sandbox test card: approving a PayPal order with it at PayPal's API plays the buyer paying by card.
const TEST_CARD = { number: '4111111111111111', expiry: '2030-12', security_code: '123', name: 'Pat Pal', billing_address: { address_line_1: '6 Main St', admin_area_2: 'Fresno', admin_area_1: 'CA', postal_code: '93701', country_code: 'US' } };
const buyer = (email, name) => ({ billing_email: email, billing_full_name: name, billing_country: 'US', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '6 Main St', billing_postcode: '93701' });
async function placeOrder(variation, email, name) {
    const token = (await call('/cart/items', { method: 'POST', body: { id: variation } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token, body: buyer(email, name) });
    const placed = await call('/checkout', { method: 'POST', token, body: { payment_method: 'paypal' } });
    return { token, placed, order: placed.json || {} };
}

const startedSubscriptions = new Set();

try {
    const reach = await paypal('checkout/orders/0', 'GET');
    check('FluentCart reaches the PayPal sandbox with the app\'s keys', !/invalid_client|authentication/i.test(JSON.stringify(reach)), JSON.stringify(reach).slice(0, 200));

    // FluentCart's own pages (Checkout, Receipt...), as its setup makes them: PayPal is sent back to them.
    await php(`(new \\FluentCart\\App\\CPT\\Pages())->createPages(); echo json_encode(true);`);
    const club = await php(`
        wp_set_current_user(1);
        $product = \\FluentCart\\App\\Models\\Product::query()->create(['post_title' => 'Bread Club', 'post_excerpt' => 'A loaf every month.', 'post_content' => '<p>A loaf every month.</p>', 'post_status' => 'publish', 'post_type' => 'fluent-products', 'post_name' => 'bread-club']);
        wp_set_object_terms($product->ID, ['Bread'], 'product-categories');
        $info = ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'trial_days' => 7, 'times' => 0, 'manage_setup_fee' => 'no', 'signup_fee' => 0, 'signup_fee_name' => ''];
        $variant = $product->variants()->create(['variation_title' => 'Monthly', 'item_price' => 1000, 'compare_price' => 0, 'stock_status' => 'in-stock', 'payment_type' => 'subscription', 'fulfillment_type' => 'digital', 'manage_stock' => 0, 'total_stock' => 100, 'available' => 100, 'serial_index' => 1, 'item_status' => 'active', 'other_info' => $info]);
        $product->detail()->create(['post_id' => $product->ID, 'fulfillment_type' => 'digital', 'variation_type' => 'simple', 'manage_stock' => 0, 'stock_availability' => 'in-stock', 'min_price' => 1000, 'max_price' => 1000, 'default_variation_id' => $variant->id]);
        echo json_encode(['slug' => get_post_field('post_name', $product->ID), 'variation' => $variant->id]);`);

    // A one-time order through the REST routes: FluentCart makes the PayPal order, PayPal's sandbox card approves it,
    // and confirming has FluentCart take the money and record it.
    const one = await placeOrder(seed.book.variations[0], 'paypal@anypress.example', 'Pat Pal');
    const ppId = one.order.payment?.paypal_order_id || '';
    check('a PayPal checkout answers with a real sandbox PayPal order and the shop\'s client id', one.placed.status === 201 && one.order.payment?.flow === 'order' && /^[A-Z0-9]{17}$/.test(ppId) && one.order.payment.client_id === CLIENT_ID, `HTTP ${one.placed.status} ${ppId}`);
    const made = await paypal(`checkout/orders/${ppId}`);
    check('PayPal has the order, waiting for the buyer, for the order total', made.status === 'CREATED' && made.purchase_units?.[0]?.amount?.value === '15.00' && made.purchase_units[0].amount.currency_code === 'USD' && made.intent === 'CAPTURE', `${made.status} ${JSON.stringify(made.purchase_units?.[0]?.amount)}`);
    const early = await call('/checkout/confirm', { method: 'POST', body: { order: one.order.id, key: one.order.key, paypal_order_id: ppId } });
    check('confirming before the buyer approved is refused and takes nothing', early.status === 402 && (await orderState(one.order.id)).charges.length === 0, `HTTP ${early.status} ${early.json?.message || ''}`);
    const approved = await paypal(`checkout/orders/${ppId}/confirm-payment-source`, 'POST', { payment_source: { card: TEST_CARD } });
    check('PayPal\'s sandbox card approves the PayPal order', approved.status === 'APPROVED', `${approved.status || ''} ${approved.error || ''} ${JSON.stringify(approved.data || '').slice(0, 300)}`);
    const lost = await call('/checkout/order', { token: one.token });
    check('a lost checkout answer gives the same PayPal order back', lost.status === 200 && lost.json?.payment?.paypal_order_id === ppId, JSON.stringify(lost.json?.payment));
    const ok = await call('/checkout/confirm', { method: 'POST', body: { order: one.order.id, key: one.order.key, paypal_order_id: ppId } });
    const state = await orderState(one.order.id);
    const done = await paypal(`checkout/orders/${ppId}`);
    const capture = done.purchase_units?.[0]?.payments?.captures?.[0] || {};
    check('confirming pays the order in FluentCart, in test mode', ok.status === 200 && ok.json?.paid === true && state.method === 'paypal' && state.paid === 'paid' && state.mode === 'test' && state.charges.length === 1, `HTTP ${ok.status} ${ok.json?.message || ''} ${JSON.stringify(state)}`);
    check('PayPal has the money captured once, for the order total, as FluentCart recorded it', done.status === 'COMPLETED' && capture.status === 'COMPLETED' && capture.amount?.value === '15.00' && done.purchase_units[0].payments.captures.length === 1 && state.charges[0] === capture.id, `${done.status} ${capture.id} ${capture.status} ${capture.amount?.value} vs ${state.charges}`);
    const again = await call('/checkout/confirm', { method: 'POST', body: { order: one.order.id, key: one.order.key, paypal_order_id: ppId } });
    const againState = await orderState(one.order.id);
    const againPp = await paypal(`checkout/orders/${ppId}`);
    check('confirming twice records and captures it once', again.status === 200 && again.json?.paid === true && againState.charges.length === 1 && againPp.purchase_units?.[0]?.payments?.captures?.length === 1, `HTTP ${again.status} ${JSON.stringify(againState.charges)}`);
    const other = await placeOrder(seed.book.variations[0], 'other@anypress.example', 'Otto Other');
    const foreign = await call('/checkout/confirm', { method: 'POST', body: { order: other.order.id, key: other.order.key, paypal_order_id: ppId } });
    const otherState = await orderState(other.order.id);
    check('another order cannot use this PayPal payment', foreign.status === 402 && otherState.charges.length === 0 && otherState.paid !== 'paid', `HTTP ${foreign.status} ${foreign.json?.message || ''} paid ${foreign.json?.paid} ${JSON.stringify(otherState)}`);

    // A subscription on the Bread Club's 7-day trial: FluentCart makes the product and billing plan at PayPal.
    const sub = await placeOrder(club.variation, 'palmember@anypress.example', 'Pam Member');
    const planId = sub.order.payment?.plan_id || '';
    check('a PayPal subscription answers with a real sandbox plan and the order\'s custom_id', sub.placed.status === 201 && sub.order.payment?.flow === 'subscription' && /^P-[A-Z0-9]{20,}$/.test(planId) && /^[a-f0-9]{32}$/.test(sub.order.payment.custom_id || ''), `HTTP ${sub.placed.status} ${planId} ${sub.placed.json?.message || ''}`);
    const plan = planId ? await paypal(`billing/plans/${planId}`) : {};
    const cycles = asList(plan.billing_cycles);
    check('PayPal\'s plan has the 7-day free trial, then 10.00 USD every month', plan.status === 'ACTIVE' && cycles.some((c) => c.tenure_type === 'TRIAL' && c.frequency?.interval_unit === 'DAY' && c.frequency.interval_count === 7 && Number(c.pricing_scheme?.fixed_price?.value || 0) === 0) && cycles.some((c) => c.tenure_type === 'REGULAR' && Number(c.pricing_scheme?.fixed_price?.value) === 10 && c.pricing_scheme.fixed_price.currency_code === 'USD' && c.frequency?.interval_unit === 'MONTH' && c.frequency.interval_count === 1), JSON.stringify(cycles));
    const subEarly = await call('/checkout/confirm', { method: 'POST', body: { order: sub.order.id, key: sub.order.key, paypal_subscription_id: 'I-NOTSTARTED00' } });
    check('confirming a subscription PayPal never started is refused', subEarly.status === 402, `HTTP ${subEarly.status} ${subEarly.json?.message || ''}`);

    // A free trial the shop bills itself: FluentCart asks PayPal for a setup token to save the buyer's PayPal.
    await php(`$s = get_option('fluent_cart_store_settings', []); $s['subscription_management_mode'] = 'store_managed'; $s['subscription_system_charge'] = 'yes'; update_option('fluent_cart_store_settings', $s); echo json_encode(true);`);
    const save = await placeOrder(club.variation, 'palsaver@anypress.example', 'Sam Saver');
    const setupId = save.order.payment?.setup_token_id || '';
    check('a store-billed trial answers with a real sandbox setup token and a user id token', save.placed.status === 201 && save.order.payment?.flow === 'setup' && /^[A-Z0-9]{10,}$/.test(setupId) && (save.order.payment.user_id_token || '').split('.').length === 3, `HTTP ${save.placed.status} ${setupId} ${save.placed.json?.message || ''}`);
    const setup = setupId ? await php(`$r = \\FluentCart\\App\\Modules\\PaymentMethods\\PayPalGateway\\API\\API::makeRequest('vault/setup-tokens/${setupId}', 'v3', 'GET', [], 'test'); echo json_encode(is_wp_error($r) ? ['error' => $r->get_error_message()] : $r);`) : {};
    check('PayPal has the setup token, waiting for the buyer to approve saving PayPal', ['PAYER_ACTION_REQUIRED', 'CREATED'].includes(setup.status) && Boolean(setup.payment_source?.paypal), `${setup.status} ${setup.error || ''}`);
    const saveEarly = await call('/checkout/confirm', { method: 'POST', body: { order: save.order.id, key: save.order.key, paypal_setup_token: setupId } });
    check('confirming before the buyer approved saving PayPal is refused', saveEarly.status === 402, `HTTP ${saveEarly.status} ${saveEarly.json?.message || ''}`);
    await php(`$s = get_option('fluent_cart_store_settings', []); $s['subscription_management_mode'] = ''; $s['subscription_system_charge'] = 'no'; update_option('fluent_cart_store_settings', $s); echo json_encode(true);`);

    // A real browser on the outside shop: PayPal's own JavaScript SDK draws its buttons, and the shopper pays with
    // PayPal's "Debit or Credit Card" form and the sandbox test card, no PayPal login.
    const SHOP = resolve(HERE, 'headless-shop');
    const STORE = 'https://store.anypress.example';
    const shopUrl = `${ALLOWED}/?api=${encodeURIComponent(STORE)}`;
    const browser = await chromium.launch(process.env.HTTPS_PROXY ? { proxy: { server: process.env.HTTPS_PROXY, bypass: '127.0.0.1,localhost' } } : {});
    let page;
    let context;
    let step = 'the shop';
    try {
        context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
        await context.route(`${ALLOWED}/**`, (route) => {
            const path = new URL(route.request().url()).pathname.replace(/^\/$/, '/index.html');
            const file = resolve(SHOP, `.${path}`);
            if (!file.startsWith(SHOP) || !existsSync(file)) return route.fulfill({ status: 404, body: 'Not found' });
            const type = { html: 'text/html', js: 'text/javascript', css: 'text/css' }[file.split('.').pop()] || 'text/plain';
            return route.fulfill({ status: 200, contentType: type, body: readFileSync(file) });
        });
        await context.route(`${STORE}/**`, async (route) => {
            route.fulfill({ response: await route.fetch({ url: route.request().url().replace(STORE, base) }) });
        });
        page = await context.newPage();
        // Note every PayPal subscription the shop sends to be confirmed, before the store answers,
        // so it is cancelled at the end even if the confirm or the receipt page fails.
        page.on('request', (req) => {
            if (!/\/checkout\/confirm/.test(req.url())) return;
            let body = null;
            try { body = req.postDataJSON(); } catch { body = null; }
            if (/^I-/.test(body?.paypal_subscription_id || '')) startedSubscriptions.add(body.paypal_subscription_id);
        });
        const shot = (name) => page.screenshot({ path: resolve(OUT, `paypal-${name}.png`), fullPage: true });
        // PayPal's guest card form in its own window, filled as a shopper would, with no PayPal login.
        async function payAsGuest(popup, email) {
        // PayPal's sandbox test card, typed into PayPal's own form as a shopper would. PayPal's page draws its fields a
        // moment after the card number shows, so each is waited for, typed, and read back.
        await popup.getByRole('button', { name: 'Close' }).click({ timeout: 5000 }).catch(() => null); // cookie notice: no to extra cookies
        await popup.selectOption('#country', 'US').catch(() => null);
        // The card fields are on PayPal's page or, on some visits, each in a frame of its own: type into whichever has it.
        const typeInto = async (selector, value) => {
            for (let tries = 0; tries < 20; tries++) {
                for (const frame of popup.frames()) {
                    const input = frame.locator(selector).first();
                    if (await input.isVisible().catch(() => false)) {
                        await input.click();
                        await input.fill('');
                        await input.pressSequentially(value, { delay: 20 });
                        return true;
                    }
                }
                await popup.waitForTimeout(500);
            }
            return false;
        };
        // PayPal's page redraws its form once while it loads, which empties what was typed: let it settle, type, then
        // read every field back and type again what it emptied.
        await popup.waitForLoadState('networkidle', { timeout: 30000 }).catch(() => null);
        await popup.waitForTimeout(3000);
        const fields = [['#cardNumber', '4111111111111111'], ['#cardExpiry', '12/30'], ['#cardCvv', '123'], ['#firstName', 'Bea'], ['#lastName', 'Browser'], ['#billingLine1', '9 Oak Ave'], ['#billingCity', 'Fresno'], ['#billingPostalCode', '93701'], ['#phone', '5595550122'], ['#email', email]];
        for (let round = 0; round < 4; round++) {
            const empty = [];
            for (const [selector] of fields) {
                if (!(await popup.locator(selector).inputValue().catch(() => '')).trim()) empty.push(selector);
            }
            if (!empty.length) break;
            for (const [selector, value] of fields.filter(([sel]) => empty.includes(sel))) {
                await typeInto(selector, value);
                if (selector === '#billingLine1') await popup.keyboard.press('Escape');
            }
            await popup.waitForTimeout(2000);
        }
        await popup.selectOption('#billingState', 'CA').catch(() => null);
        }

        step = 'the PayPal checkout';
        await page.goto(`${shopUrl}#/product/${seed.book.slug}`);
        await page.waitForSelector(`[data-product-page="${seed.book.slug}"]`, { timeout: 30000 });
        await page.click('[data-add] button');
        await page.waitForSelector('[data-message] .ok');
        await page.goto(`${shopUrl}#/checkout`);
        await page.waitForSelector('[data-address]');
        const details = { billing_email: 'browser@anypress.example', billing_full_name: 'Bea Browser', billing_phone: '5555550122', billing_address_1: '9 Oak Ave', billing_city: 'Fresno', billing_state: 'CA', billing_postcode: '93701' };
        for (const [name, value] of Object.entries(details)) {
            if (await page.locator(`#${name}`).count()) await page.fill(`#${name}`, value);
        }
        await page.click('[data-address] button');
        await page.waitForSelector('[data-message] .ok');
        await page.check('[name="method"][value="paypal"]');
        await page.click('[data-place]');
        const buttons = page.frameLocator('[data-paypal] iframe').first();
        await buttons.locator('[data-funding-source="card"]').first().waitFor({ timeout: 60000 });
        check('PayPal\'s own buttons replace Place order, with its card button', await page.isHidden('[data-place]'));
        await shot('buttons');
        const popupWait = context.waitForEvent('page', { timeout: 30000 });
        await buttons.locator('[data-funding-source="card"]').first().click();
        const popup = await popupWait;
        await popup.waitForLoadState('domcontentloaded');
        await popup.locator('#cardNumber').waitFor({ timeout: 60000 });
        check('PayPal\'s card button opens its own guest card form, no PayPal login', await popup.locator('#cardNumber').isVisible());
        await payAsGuest(popup, 'browser@anypress.example');
        await popup.screenshot({ path: resolve(OUT, 'paypal-card-form.png'), fullPage: true });
        await popup.getByRole('button', { name: /Pay now as guest/i }).first().click();
        await popup.waitForEvent('close', { timeout: 90000 }).catch(async () => {
            await popup.screenshot({ path: resolve(OUT, 'paypal-popup-stuck.png'), fullPage: true }).catch(() => null);
        });
        await page.waitForSelector('[data-order]', { timeout: 60000 });
        const paidId = await page.getAttribute('[data-order]', 'data-order');
        const paid = await orderState(paidId);
        const browserPp = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${paidId}')->first(); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->first(); echo json_encode((string) (($t->meta ?? [])['paypal_order_id'] ?? ''));`);
        const browserOrder = browserPp ? await paypal(`checkout/orders/${browserPp}`) : {};
        const browserCapture = browserOrder.purchase_units?.[0]?.payments?.captures || [];
        check('the order paid in PayPal\'s card form is paid in FluentCart, once', paid.method === 'paypal' && paid.paid === 'paid' && paid.mode === 'test' && paid.charges.length === 1, JSON.stringify(paid));
        check('PayPal has it captured once, for the order total, as FluentCart recorded it', browserOrder.status === 'COMPLETED' && browserCapture.length === 1 && browserCapture[0].status === 'COMPLETED' && browserCapture[0].amount?.value === '15.00' && browserCapture[0].id === paid.charges[0], `${browserOrder.status} ${JSON.stringify(browserCapture.map((c) => [c.id, c.status, c.amount?.value]))}`);
        check('its thank-you page says paid', (await page.textContent('[data-payment]').catch(() => '')) === 'paid');
        await shot('paid');

        step = 'the PayPal subscription';
        await page.goto(`${shopUrl}#/product/${club.slug}`);
        await page.waitForSelector(`[data-product-page="${club.slug}"]`, { timeout: 30000 });
        await page.click('[data-add] button');
        await page.waitForSelector('[data-message] .ok');
        await page.goto(`${shopUrl}#/checkout`);
        await page.waitForSelector('[data-address]');
        for (const [name, value] of Object.entries({ ...details, billing_email: 'member@anypress.example' })) {
            if (await page.locator(`#${name}`).count()) await page.fill(`#${name}`, value);
        }
        await page.click('[data-address] button');
        await page.waitForSelector('[data-message] .ok');
        await page.check('[name="method"][value="paypal"]');
        await page.click('[data-place]');
        const subButtons = page.frameLocator('[data-paypal] iframe').first();
        await subButtons.locator('[data-funding-source]').first().waitFor({ timeout: 60000 });
        const sources = await subButtons.locator('[data-funding-source]').evaluateAll((els) => els.map((e) => e.getAttribute('data-funding-source')));
        await shot('sub-buttons');
        check('PayPal offers its card button for a subscription too', sources.includes('card'), JSON.stringify(sources));
        const subPopupWait = context.waitForEvent('page', { timeout: 30000 });
        await subButtons.locator('[data-funding-source="card"]').first().click();
        const subPopup = await subPopupWait;
        await subPopup.waitForLoadState('domcontentloaded');
        await subPopup.locator('#cardNumber').waitFor({ timeout: 60000 });
        await payAsGuest(subPopup, 'member@anypress.example');
        // As a guest: "No, I don't want an account now", so no PayPal account is made.
        // PayPal does not always ask; when it does, answer before subscribing.
        const noAccount = subPopup.getByText(/No, I don.t want an account now/i).first();
        if (await noAccount.isVisible({ timeout: 10000 }).catch(() => false)) await noAccount.click();
        await subPopup.screenshot({ path: resolve(OUT, 'paypal-sub-card-form.png'), fullPage: true });
        await subPopup.getByRole('button', { name: /Agree & Subscribe/i }).first().click();
        await subPopup.waitForEvent('close', { timeout: 90000 }).catch(async () => {
            await subPopup.screenshot({ path: resolve(OUT, 'paypal-sub-popup-stuck.png'), fullPage: true }).catch(() => null);
        });
        await page.waitForSelector('[data-order]', { timeout: 60000 });
        const memberId = await page.getAttribute('[data-order]', 'data-order');
        const member = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${memberId}')->first(); $s = \\FluentCart\\App\\Models\\Subscription::query()->where('parent_order_id', $o->id)->first(); echo json_encode(['method' => $o->payment_method, 'mode' => $o->mode, 'subscription' => $s ? $s->status : null, 'paypal' => $s ? $s->vendor_subscription_id : null, 'plan' => $s ? $s->vendor_plan_id : null, 'custom' => $s ? $s->uuid : null]);`);
        if (/^I-/.test(member.paypal || '')) startedSubscriptions.add(member.paypal);
        check('the subscription started in PayPal\'s card form is on its free trial in FluentCart', member.method === 'paypal' && member.mode === 'test' && member.subscription === 'trialing' && /^I-[A-Z0-9]+$/.test(member.paypal || ''), JSON.stringify(member));
        const ppSub = member.paypal ? await paypal(`billing/subscriptions/${member.paypal}`) : {};
        const trialEnds = Date.parse(ppSub.billing_info?.next_billing_time || '') - Date.parse(ppSub.start_time || '');
        check('PayPal has the subscription active on the shop\'s plan, tied to the order, first bill in 7 days', ppSub.status === 'ACTIVE' && ppSub.plan_id === member.plan && ppSub.custom_id === member.custom && Math.abs(trialEnds - 7 * 864e5) < 2 * 864e5, `${ppSub.status} ${ppSub.plan_id === member.plan} ${ppSub.custom_id === member.custom} ${ppSub.start_time} -> ${ppSub.billing_info?.next_billing_time}`);
        await shot('subscribed');
    } catch (error) {
        check(`the browser run reached its end (stopped at ${step})`, false, error.message.split('\n')[0]);
        if (page) await page.screenshot({ path: resolve(OUT, 'paypal-error.png'), fullPage: true }).catch(() => null);
        for (const [i, other] of (context?.pages() || []).filter((p) => p !== page).entries()) {
            await other.screenshot({ path: resolve(OUT, `paypal-error-popup-${i}.png`), fullPage: true }).catch(() => null);
        }
    } finally {
        await browser.close();
    }
} finally {
    // Never leave a subscription that could bill the sandbox.
    // A subscription PayPal does not show as cancelled fails the run and is listed for cancelling by hand.
    const leftActive = [];
    for (const id of startedSubscriptions) {
        const gone = await php(`$r = \\FluentCart\\App\\Modules\\PaymentMethods\\PayPalGateway\\API\\API::makeRequest('billing/subscriptions/${id}/cancel', 'v1', 'POST', ['reason' => 'Headless FluentCart sandbox test'], 'test'); $s = \\FluentCart\\App\\Modules\\PaymentMethods\\PayPalGateway\\API\\API::makeRequest('billing/subscriptions/${id}', 'v1', 'GET', [], 'test'); echo json_encode(is_wp_error($s) ? $s->get_error_message() : ($s['status'] ?? null));`).catch((e) => e.message);
        console.log(`Cancelled ${id} at PayPal: ${gone}`);
        if (gone !== 'CANCELLED') leftActive.push(id);
    }
    if (startedSubscriptions.size) {
        check('every subscription the run started is cancelled at PayPal', leftActive.length === 0, leftActive.length ? `still to cancel by hand: ${leftActive.join(', ')}` : [...startedSubscriptions].join(', '));
    }
    const log = await php(`echo json_encode((string) @file_get_contents(WP_CONTENT_DIR . '/debug.log'));`).catch(() => '');
    writeFileSync(resolve(OUT, 'debug.log'), log);
    writeFileSync(resolve(OUT, 'results.json'), JSON.stringify({ siteType: SITE_TYPE, fluentCart: FLUENT_CART, results }, null, 2));
    await cli[Symbol.asyncDispose]?.();
}
const failed = results.filter((r) => !r.ok);
console.log(`${results.length - failed.length}/${results.length} passed`);
process.exit(failed.length ? 1 : 0);
