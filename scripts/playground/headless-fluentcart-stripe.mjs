// Headless FluentCart against a real Stripe sandbox, run by hand: a Playground store of the online-store site type
// (AnyPress Client on, ANYPRESS_TENANT_ROLES set) with FluentCart's Stripe in test mode on the sandbox's test keys,
// and a real browser on the small outside shop in headless-shop/ using the real Stripe.js card form. It pays a
// one-time order with 4242 4242 4242 4242, is declined with 4000 0000 0000 0002 and then pays the same order, passes
// and fails a 3D Secure check with 4000 0027 6000 3184, starts a subscription with a free trial, puts a new card on
// it and turns off auto-renew, checking each step in FluentCart and at Stripe through FluentCart's own Stripe client.
// Then FluentCart's free Stripe Managed Payments add-on (Stripe as the seller of record) on the same sandbox: a
// digital order and a free-trial subscription paid on Stripe's own checkout page, with the sales tax Stripe adds.
// Any subscription it starts is cancelled at Stripe at the end, so the sandbox never bills.
//
//   STRIPE_SK=sk_test_... STRIPE_PK=pk_test_... npm run headless-fluentcart-stripe
//
// Test keys only (it refuses live ones). Results in shots/headless-fluentcart-stripe/results.json. Needs what
// `npm run headless-fluentcart` needs, and network access to Stripe from Node and from Chromium.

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
const OUT = process.env.OUT_DIR || resolve(HERE, 'shots/headless-fluentcart-stripe');
mkdirSync(OUT, { recursive: true });
const pins = Object.fromEntries([...readFileSync(resolve(TEMPLATE, 'build.sh'), 'utf8').matchAll(/^(fluent-cart) (\S+) [0-9a-f]{64}$/gm)].map((m) => [m[1], m[2]]));
const FLUENT_CART = process.env.FLUENT_CART || pins['fluent-cart'];
if (!FLUENT_CART) throw new Error('FluentCart pin not found in the store template build.sh');
const ALLOWED = 'https://shop.anypress.example';
// FluentCart's free Stripe Managed Payments add-on, its newest release from FluentCart.
const SMP_URL = 'https://api.fluentcart.com/addons/download/stripe-managed-payments-for-fluent-cart/latest.zip';
const SMP_ZIP = Buffer.from(await (await fetch(SMP_URL)).arrayBuffer());
const SMP_PLUGIN = 'stripe-managed-payments-for-fluent-cart/stripe-managed-payments-for-fluent-cart.php';
const SK = process.env.STRIPE_SK || '';
const PK = process.env.STRIPE_PK || '';
if (!/^sk_test_/.test(SK) || !/^pk_test_/.test(PK)) {
    console.error('Set STRIPE_SK and STRIPE_PK to a Stripe sandbox\'s test keys (sk_test_..., pk_test_...).');
    process.exit(1);
}

function rolesWithHeadless() {
    const roles = JSON.parse(readFileSync(resolve(TEMPLATE, 'roles.json'), 'utf8'));
    if (!roles[SITE_TYPE]) throw new Error(`Site type ${SITE_TYPE} not found in roles.json`);
    roles[SITE_TYPE].plugins = [...new Set([...(roles[SITE_TYPE].plugins || []), 'headless-fluentcart/headless-fluentcart.php', SMP_PLUGIN])];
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
        // Headless FluentCart and the Stripe Managed Payments add-on are not in the store template, so the test's copy
        // of roles.json adds them to the online-store site type (AnyPress Client turns off every plugin a site type doesn't list).
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: JSON.stringify(rolesWithHeadless()) },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'activatePlugin', pluginPath: 'headless-fluentcart/headless-fluentcart.php' },
        { step: 'installPlugin', pluginData: { resource: 'literal', name: 'stripe-managed-payments-for-fluent-cart.zip', contents: SMP_ZIP }, options: { activate: true } },
        // Playground's SQLite has no MySQL GET_LOCK/RELEASE_LOCK or SELECT ... FOR UPDATE, which FluentCart's rate limiter
        // and checkout use, or MySQL's JSON_UNQUOTE, which its customer stats use (stores run MariaDB).
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-sqlite-locks.php', data: "<?php add_action('init', function () { $GLOBALS['wpdb']->hide_errors(); }); add_filter('query', function ($q) { return preg_match('/^\\s*SELECT (GET|RELEASE)_LOCK\\(/i', $q) ? \"SELECT '1'\" : preg_replace('/\\s+FOR UPDATE\\s*$/i', '', $q); }); if (isset($GLOBALS['wpdb']->dbh) && is_object($GLOBALS['wpdb']->dbh) && method_exists($GLOBALS['wpdb']->dbh, 'get_connection')) { $GLOBALS['wpdb']->dbh->get_connection()->get_pdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($v) => $v, 1); }\n" },
        // FluentCart's Stripe in test mode on the sandbox's test keys, as wp-config.php constants (FluentCart reads them).
        { step: 'defineWpConfigConsts', consts: { FCT_STRIPE_TEST_SECRET_KEY: SK, FCT_STRIPE_TEST_PUBLIC_KEY: PK } },
        // Behind a proxy that signs HTTPS with its own certificate (NODE_EXTRA_CA_CERTS), WordPress trusts it too.
        ...(process.env.NODE_EXTRA_CA_CERTS ? [
            { step: 'writeFile', path: '/wordpress/wp-content/extra-ca.crt', data: readFileSync(process.env.NODE_EXTRA_CA_CERTS, 'utf8') },
            { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-extra-certificates.php', data: "<?php add_filter('http_request_args', function ($args) { $b = WP_CONTENT_DIR . '/all-ca.crt'; if (!file_exists($b)) { file_put_contents($b, file_get_contents(ABSPATH . WPINC . '/certificates/ca-bundle.crt') . \"\\n\" . file_get_contents(WP_CONTENT_DIR . '/extra-ca.crt')); } $args['sslcertificates'] = $b; return $args; });\n" },
        ] : []),
        { step: 'runPHP', code: "<?php require '/wordpress/wp-load.php'; $s = get_option('fluent_cart_store_settings', []); $s['order_mode'] = 'test'; update_option('fluent_cart_store_settings', $s); fluent_cart_update_option('fluent_cart_payment_settings_offline_payment', ['is_active' => 'yes', 'payment_mode' => 'test']); fluent_cart_update_option('fluent_cart_payment_settings_stripe', ['is_active' => 'yes', 'payment_mode' => 'test', 'checkout_mode' => 'onsite', 'test_publishable_key' => '']);" },
        // Test only: emails are kept in the mail-calls option instead of being sent.
        // FluentCart names Stripe products and prices after the site address, and Stripe refuses the ':' of a port
        // (fluent-cart 2.3.5, Helper::getSitePrefix). Real stores have no port; this test site does.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-stripe-site-prefix.php', data: "<?php add_filter('fluent_cart/site_prefix', fn ($p) => str_replace(':', '_', $p));\n" },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-keep-mail.php', data: "<?php add_filter('pre_wp_mail', function ($null, $atts) { $calls = (array) get_option('mail-calls', []); $calls[] = ['to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message']]; update_option('mail-calls', $calls, false); return true; }, 10, 2);\n" },
        // Test only: the outside site's webhook address, answered here. The first webhook gets a 500, so it is tried
        // again; every one is kept in webhook-calls with its headers and body.
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/0-fake-webhook-site.php',
            data: `<?php
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://hooks.anypress.example/') !== 0) {
        return $pre;
    }
    $calls = (array) get_option('webhook-calls', []);
    $code = $calls ? 200 : 500;
    $calls[] = ['headers' => $args['headers'] ?? [], 'body' => $args['body'] ?? '', 'answered' => $code];
    update_option('webhook-calls', $calls, false);
    return ['headers' => [], 'body' => '', 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
}, 10, 3);
`,
        },
        { step: 'setSiteOptions', options: { blogname: 'Headless Test Shop', permalink_structure: '/%postname%/', headless_fluentcart: { allowed_origins: [ALLOWED], webhook_url: 'https://hooks.anypress.example/fluentcart', webhook_secret: 'test-secret' } } },
    ],
};

const cli = await runCLI({
    command: 'server',
    php: '8.3',
    wp: WP_ZIP,
    port: 9432,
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


// Stripe as FluentCart itself sees it, through FluentCart's own Stripe client and the keys above.
const stripeGet = (path) => php(`$r = (new \\FluentCart\\App\\Modules\\PaymentMethods\\StripeGateway\\API\\API())->getStripeObject('${path}'); echo json_encode(is_wp_error($r) ? ['error' => $r->get_error_message()] : $r);`);
const orderState = (uuid) => php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${uuid}')->first(); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->get(); echo json_encode(['method' => $o->payment_method, 'paid' => $o->payment_status, 'mode' => $o->mode, 'total' => (int) $o->total_amount, 'charges' => $t->where('status', 'succeeded')->pluck('vendor_charge_id')->values()->all()]);`);
const startedSubscriptions = new Set();

try {
    const account = await stripeGet('balance');
    check('FluentCart reaches the sandbox with the test keys', account.livemode === false && !account.error, account.error || `livemode ${account.livemode}`);

    const club = await php(`
        wp_set_current_user(1);
        $product = \\FluentCart\\App\\Models\\Product::query()->create(['post_title' => 'Bread Club', 'post_excerpt' => 'A loaf every month.', 'post_content' => '<p>A loaf every month.</p>', 'post_status' => 'publish', 'post_type' => 'fluent-products', 'post_name' => 'bread-club']);
        wp_set_object_terms($product->ID, ['Bread'], 'product-categories');
        $info = ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'trial_days' => 7, 'times' => 0, 'manage_setup_fee' => 'no', 'signup_fee' => 0, 'signup_fee_name' => ''];
        $variant = $product->variants()->create(['variation_title' => 'Monthly', 'item_price' => 1000, 'compare_price' => 0, 'stock_status' => 'in-stock', 'payment_type' => 'subscription', 'fulfillment_type' => 'digital', 'manage_stock' => 0, 'total_stock' => 100, 'available' => 100, 'serial_index' => 1, 'item_status' => 'active', 'other_info' => $info]);
        $product->detail()->create(['post_id' => $product->ID, 'fulfillment_type' => 'digital', 'variation_type' => 'simple', 'manage_stock' => 0, 'stock_availability' => 'in-stock', 'min_price' => 1000, 'max_price' => 1000, 'default_variation_id' => $variant->id]);
        echo json_encode(['slug' => get_post_field('post_name', $product->ID), 'variation' => $variant->id]);`);

    const SHOP = resolve(HERE, 'headless-shop');
    const STORE = 'https://store.anypress.example';
    const shopUrl = `${ALLOWED}/?api=${encodeURIComponent(STORE)}`;
    const browser = await chromium.launch(process.env.HTTPS_PROXY ? { proxy: { server: process.env.HTTPS_PROXY, bypass: '127.0.0.1,localhost' } } : {});
    let page;
    let step = 'the shop';
    const intents = [];
    try {
        const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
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
        // The intents Stripe.js confirms in the browser, as Stripe's API sees them asked.
        page.on('request', (request) => {
            const m = /api\.stripe\.com\/v1\/(payment_intents|setup_intents)\/((?:pi|seti)_[A-Za-z0-9]+)\/confirm/.exec(request.url());
            if (m) intents.push(m[2]);
        });
        const pageErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        const shot = (name) => page.screenshot({ path: resolve(OUT, `stripe-${name}.png`), fullPage: true });
        const details = { billing_email: 'card@anypress.example', billing_full_name: 'Casey Card', billing_phone: '5555550122', billing_address_1: '9 Oak Ave', billing_city: 'Fresno', billing_state: 'CA', billing_postcode: '93701' };
        const card = page.frameLocator('#card iframe').first();

        async function toCheckout(slug, email) {
            await page.goto(`${shopUrl}#/product/${slug}`);
            await page.waitForSelector(`[data-product-page="${slug}"]`);
            await page.click('[data-add] button');
            await page.waitForSelector('[data-message] .ok');
            await page.goto(`${shopUrl}#/checkout`);
            await page.waitForSelector('[data-address]');
            for (const [name, value] of Object.entries({ ...details, billing_email: email })) {
                if (await page.locator(`#${name}`).count()) await page.fill(`#${name}`, value);
            }
            await page.click('[data-address] button');
            await page.waitForSelector('[data-message] .ok');
            await page.check('[name="method"][value="stripe"]');
            await card.locator('[name="cardnumber"]').waitFor({ timeout: 30000 });
        }
        async function typeCard(number) {
            await card.locator('[name="cardnumber"]').fill(number);
            await card.locator('[name="exp-date"]').fill('12 / 34');
            await card.locator('[name="cvc"]').fill('123');
            const postal = card.locator('[name="postal"]');
            if (await postal.count()) await postal.fill('93701');
        }
        // Stripe's test 3D Secure page: press Complete or Fail in its frame.
        async function answer3ds(pass) {
            const label = pass ? 'Complete' : 'Fail';
            for (let i = 0; i < 60; i++) {
                for (const frame of page.frames()) {
                    const button = frame.getByRole('button', { name: label, exact: true });
                    if (await button.first().isVisible().catch(() => false)) {
                        // Stripe's page shows its buttons a moment before it listens to them: press until it goes.
                        for (let tries = 0; tries < 5 && await button.first().isVisible().catch(() => false); tries++) {
                            await page.waitForTimeout(1500);
                            await button.first().click({ timeout: 5000 }).catch(() => null);
                        }
                        return true;
                    }
                }
                await page.waitForTimeout(500);
            }
            return false;
        }
        async function placed() {
            await page.waitForSelector('[data-order]', { timeout: 60000 }).catch(() => null);
            return page.getAttribute('[data-order]', 'data-order').catch(() => null);
        }

        step = 'the card order';
        await page.goto(shopUrl);
        await page.waitForSelector('[data-product]', { timeout: 30000 });
        await toCheckout(seed.book.slug, 'card@anypress.example');
        check('the checkout shows Stripe\'s own card form', await card.locator('[name="cardnumber"]').isVisible());
        await typeCard('4242 4242 4242 4242');
        await shot('card-form');
        await page.click('[data-place]');
        const paidId = await placed();
        const paid = paidId && await orderState(paidId);
        const pi = intents.at(-1) ? await stripeGet(`payment_intents/${intents.at(-1)}`) : {};
        check('a 4242 card pays the order in FluentCart, in test mode', paid?.method === 'stripe' && paid.paid === 'paid' && paid.mode === 'test' && paid.charges.length === 1, JSON.stringify(paid));
        check('Stripe has the payment, succeeded, for the order total', pi.status === 'succeeded' && pi.amount === paid?.total && pi.livemode === false, `${pi.id} ${pi.status} ${pi.amount}`);
        check('its thank-you page says paid', (await page.textContent('[data-payment]').catch(() => '')) === 'paid');
        await shot('paid');

        step = 'the declined card';
        await toCheckout(seed.book.slug, 'declined@anypress.example');
        await typeCard('4000 0000 0000 0002');
        await page.click('[data-place]');
        await page.waitForSelector('[data-pay] [data-message] [role="alert"]', { timeout: 60000 });
        const declinedText = await page.textContent('[data-pay] [data-message]');
        check('a declined card shows Stripe\'s answer and the button comes back', /declined/i.test(declinedText) && await page.isEnabled('[data-place]'), declinedText.trim());
        await shot('declined');
        const declinedIntent = intents.at(-1);
        await typeCard('4242 4242 4242 4242');
        await page.click('[data-place]');
        const retryId = await placed();
        const retry = retryId && await orderState(retryId);
        check('the same order is then paid with a good card, once', retry?.paid === 'paid' && retry.charges.length === 1 && intents.at(-1) === declinedIntent, JSON.stringify({ retry, intents: intents.slice(-2) }));

        step = 'the 3D Secure card';
        await toCheckout(seed.book.slug, 'secure@anypress.example');
        await typeCard('4000 0027 6000 3184');
        await page.click('[data-place]');
        const sawChallenge = await answer3ds(true);
        const secureId = await placed();
        const secure = secureId && await orderState(secureId);
        check('a card that asks for 3D Secure is paid once the shopper completes it', sawChallenge && secure?.paid === 'paid' && secure.charges.length === 1, JSON.stringify({ sawChallenge, secure }));
        await shot('3ds-paid');

        step = 'the failed 3D Secure check';
        await toCheckout(seed.book.slug, 'failed3ds@anypress.example');
        await typeCard('4000 0027 6000 3184');
        await page.click('[data-place]');
        const sawFail = await answer3ds(false);
        await page.waitForSelector('[data-pay] [data-message] [role="alert"]', { timeout: 60000 }).catch(() => null);
        const failedText = (await page.textContent('[data-pay] [data-message]').catch(() => '')) || '';
        const failedIntent = intents.at(-1) ? await stripeGet(`payment_intents/${intents.at(-1)}`) : {};
        check('a failed 3D Secure check leaves the order unpaid, with a message', sawFail && failedText.trim() !== '' && failedIntent.status !== 'succeeded' && await page.isEnabled('[data-place]'), `${failedText.trim()} ${failedIntent.status}`);
        await shot('3ds-failed');
        // Leave this cart: the next order starts a new one.
        await page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith('hfc-cart')).forEach((key) => localStorage.removeItem(key)));

        step = 'the trial subscription';
        await toCheckout(club.slug, 'member@anypress.example');
        await typeCard('4242 4242 4242 4242');
        await page.click('[data-place]');
        const trialId = await placed();
        const trial = trialId && await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${trialId}')->first(); $s = \\FluentCart\\App\\Models\\Subscription::query()->where('parent_order_id', $o->id)->first(); echo json_encode(['uuid' => $s ? $s->uuid : null, 'status' => $s ? $s->status : null, 'stripe' => $s ? $s->vendor_subscription_id : null]);`);
        if (trial?.stripe) startedSubscriptions.add(trial.stripe);
        const stripeSub = trial?.stripe ? await stripeGet(`subscriptions/${trial.stripe}`) : {};
        check('a free trial saves the card and starts the subscription', trial?.status === 'trialing' && /^sub_/.test(trial.stripe || '') && /^seti_/.test(intents.at(-1) || ''), JSON.stringify(trial));
        check('Stripe has the subscription on its trial, 7 days, 10.00 a month', stripeSub.status === 'trialing' && stripeSub.items?.data?.[0]?.price?.unit_amount === 1000 && Math.round((stripeSub.trial_end - stripeSub.trial_start) / 86400) === 7, `${stripeSub.status} ${stripeSub.items?.data?.[0]?.price?.unit_amount} ${stripeSub.trial_end - stripeSub.trial_start}`);
        await shot('trial');
        check('the browser saw no script errors', pageErrors.length === 0, pageErrors.join('; '));

        step = 'the new card';
        await php(`delete_option('mail-calls'); echo json_encode(true);`);
        await call('/customer/sign-in', { method: 'POST', body: { email: 'member@anypress.example' } });
        const code = await php(`$m = array_values((array) get_option('mail-calls', [])); preg_match('/\\b(\\d{6})\\b/', (string) (end($m)['message'] ?? ''), $c); echo json_encode($c[1] ?? null);`);
        const signIn = await call('/customer/sign-in', { method: 'POST', body: { email: 'member@anypress.example', code } });
        const customerToken = signIn.json?.token;
        const newCard = await php(`$r = (new \\FluentCart\\App\\Modules\\PaymentMethods\\StripeGateway\\API\\API())->createStripeObject('payment_methods', ['type' => 'card', 'card' => ['token' => 'tok_mastercard']]); echo json_encode(is_wp_error($r) ? ['error' => $r->get_error_message()] : ['id' => $r['id'] ?? ($r->id ?? null)]);`);
        const asMember = (path, body) => fetch(`${base}/wp-json/headless-fluentcart/v1${path}`, { method: 'POST', headers: { 'Customer-Token': customerToken, 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(async (r) => ({ status: r.status, json: await r.json().catch(() => null) }));
        const changed = await asMember(`/customer/subscriptions/${trial?.uuid}/payment-method`, { payment_method_id: newCard.id });
        const afterChange = trial?.stripe ? await stripeGet(`subscriptions/${trial.stripe}`) : {};
        check('a signed-in customer puts a new card on the subscription, at Stripe too', signIn.status === 200 && changed.status === 200 && afterChange.default_payment_method === newCard.id, `sign-in ${signIn.status}, HTTP ${changed.status} ${changed.json?.code || ''} ${changed.json?.message || ''}, Stripe ${afterChange.default_payment_method} vs ${newCard.id}`);

        step = 'auto-renew off';
        const cancelled = await asMember(`/customer/subscriptions/${trial?.uuid}/cancel`, {});
        const afterCancel = trial?.stripe ? await stripeGet(`subscriptions/${trial.stripe}`) : {};
        check('turning off auto-renew cancels it at Stripe', cancelled.status === 200 && (afterCancel.status === 'canceled' || afterCancel.cancel_at_period_end === true), `HTTP ${cancelled.status} ${cancelled.json?.message || ''}, Stripe ${afterCancel.status} ${afterCancel.cancel_at_period_end}`);
        if (afterCancel.status === 'canceled') startedSubscriptions.delete(trial.stripe);
    } catch (error) {
        const shown = page ? await page.textContent('#view').catch(() => '') : '';
        check('the browser run finished', false, `at ${step}: ${error.message.split('\n')[0]}; the page showed: ${String(shown).replace(/\s+/g, ' ').trim().slice(0, 300)}`);
    } finally {
        await browser.close();
    }

    // Stripe Managed Payments (FluentCart's free add-on, Stripe as the seller of record) on the same sandbox. It is
    // turned on only now: where it is offered, it takes plain Stripe's place for a digital cart. It needs FluentCart's
    // pages, which FluentCart makes when it is set up: a shopper who leaves Stripe's page is sent to its checkout page.
    await php(`(new \\FluentCart\\App\\CPT\\Pages())->createPages(); fluent_cart_update_option('fluent_cart_payment_settings_stripe_managed_payments', ['is_active' => 'yes', 'payment_mode' => 'test', 'test_secret_key' => \\FluentCart\\App\\Helpers\\Helper::encryptKey(${JSON.stringify(SK)}), 'test_webhook_secret' => '', 'live_secret_key' => '', 'live_webhook_secret' => '', 'tax_code' => 'txcd_10103001', 'tax_source' => 'stripe']); echo json_encode(true);`);
    const managedState = (uuid) => php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${uuid}')->first(); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->where('transaction_type', 'charge')->orderBy('id', 'DESC')->first(); $s = \\FluentCart\\App\\Models\\Subscription::query()->where('parent_order_id', $o->id)->first(); echo json_encode(['method' => $o->payment_method, 'paid' => $o->payment_status, 'mode' => $o->mode, 'charges' => \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->where('status', 'succeeded')->pluck('vendor_charge_id')->values()->all(), 'session' => $t ? ($t->meta['session_id'] ?? null) : null, 'subscription' => $s ? ['uuid' => $s->uuid, 'status' => $s->status, 'stripe' => $s->vendor_subscription_id] : null]);`);
    const managedBrowser = await chromium.launch(process.env.HTTPS_PROXY ? { proxy: { server: process.env.HTTPS_PROXY, bypass: '127.0.0.1,localhost' } } : {});
    let managedPage;
    let managedStep = 'the shop';
    const managedSessions = new Set();
    try {
        const SHOP = resolve(HERE, 'headless-shop');
        const STORE = 'https://store.anypress.example';
        const shopUrl = `${ALLOWED}/?api=${encodeURIComponent(STORE)}`;
        const context = await managedBrowser.newContext({ viewport: { width: 1280, height: 1000 } });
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
        managedPage = await context.newPage();
        const page = managedPage;
        const shot = (name) => page.screenshot({ path: resolve(OUT, `managed-${name}.png`) });

        // The outside shop: the product, the cart, the shopper's details, then Stripe Managed Payments and Place order,
        // which sends the shopper to Stripe's own checkout page.
        async function toStripe(slug, email) {
            await page.goto(`${shopUrl}#/product/${slug}`);
            await page.waitForSelector(`[data-product-page="${slug}"]`);
            await page.click('[data-add] button');
            await page.waitForSelector('[data-message] .ok');
            await page.goto(`${shopUrl}#/checkout`);
            await page.waitForSelector('[data-address]');
            for (const [name, value] of Object.entries({ billing_email: email, billing_full_name: 'Morgan Record', billing_phone: '5555550144', billing_address_1: '7 Pike St', billing_city: 'Seattle', billing_state: 'WA', billing_postcode: '98101' })) {
                if (await page.locator(`#${name}`).count()) await page.fill(`#${name}`, value);
            }
            await page.click('[data-address] button');
            await page.waitForSelector('[data-message] .ok');
            const offered = await page.locator('[name="method"]').evaluateAll((inputs) => inputs.map((input) => input.value));
            await page.check('[name="method"][value="stripe_managed_payments"]');
            await page.click('[data-place]');
            await page.waitForURL(/^https:\/\/checkout\.stripe\.com\//, { timeout: 60000 });
            // Kept so any subscription the page starts is cancelled at the end, even if FluentCart never records it.
            const sessionId = /\/(cs_test_[A-Za-z0-9]+)/.exec(page.url())?.[1];
            if (sessionId) managedSessions.add(sessionId);
            return offered;
        }
        // Stripe's checkout page: the card, the billing address Stripe works the tax out from, then Pay (or Start trial).
        async function payOnStripe() {
            await page.waitForFunction(() => document.querySelectorAll('iframe').length > 0);
            let form;
            for (let i = 0; i < 60 && !form; i++) {
                for (const frame of page.frames()) {
                    if (await frame.locator('#payment-numberInput').count().catch(() => 0)) form = frame;
                }
                if (!form) {
                    for (const frame of page.frames()) {
                        const card = frame.getByText('Card', { exact: true }).first();
                        if (await card.isVisible().catch(() => false)) await card.click().catch(() => null);
                    }
                    await page.waitForTimeout(500);
                }
            }
            if (!form) throw new Error('Stripe\'s card form did not appear');
            await form.fill('#payment-numberInput', '4242 4242 4242 4242');
            await form.fill('#payment-expiryInput', '12 / 34');
            await form.fill('#payment-cvcInput', '123');
            await form.fill('#payment-nameInput', 'Morgan Record');
            await form.selectOption('#payment-countryInput', 'US');
            await form.fill('#payment-addressLine1Input', '7 Pike St');
            await page.waitForTimeout(1500);
            await form.press('#payment-addressLine1Input', 'Escape'); // Stripe's address suggestions
            await form.fill('#payment-localityInput', 'Seattle');
            await form.selectOption('#payment-administrativeAreaInput', 'WA');
            await form.fill('#payment-postalCodeInput', '98101');
            // Not Link's "Save my information for faster checkout", which asks for a phone number.
            const saveInfo = form.locator('#payment-linkOptInInput');
            if (await saveInfo.isChecked().catch(() => false)) await form.getByText('Save my information', { exact: false }).first().click();
            await page.waitForTimeout(2000);
            await shot(`stripe-page-${Date.now()}`);
            await form.getByRole('button', { name: /^(Pay|Subscribe|Start trial)/ }).first().click();
            await page.waitForURL((url) => !url.href.startsWith('https://checkout.stripe.com/'), { timeout: 90000 });
        }
        const orderOf = (email) => php(`$c = \\FluentCart\\App\\Models\\Customer::query()->where('email', '${email}')->first(); $o = $c ? \\FluentCart\\App\\Models\\Order::query()->where('customer_id', $c->id)->orderBy('id', 'DESC')->first() : null; echo json_encode($o ? ['id' => $o->uuid, 'key' => \\HeadlessFluentCart\\Checkout\\OrderKeys::keyOf($o)] : null);`);

        managedStep = 'the Stripe Managed Payments order';
        const offered = await toStripe(seed.book.slug, 'managed@anypress.example');
        check('the outside shop offers Stripe Managed Payments for a digital cart, in plain Stripe\'s place', offered.includes('stripe_managed_payments') && !offered.includes('stripe'), offered.join(','));
        check('Place order sends the shopper to Stripe\'s own checkout page', /^https:\/\/checkout\.stripe\.com\//.test(page.url()), page.url().slice(0, 60));
        await payOnStripe();
        const landed = page.url();
        const receiptShown = await page.locator('[class*="fct-thank-you"]').first().isVisible({ timeout: 15000 }).catch(() => false);
        await shot('returned');
        const one = await orderOf('managed@anypress.example');
        const oneState = one && await managedState(one.id);
        const session = oneState?.session ? await php(`$r = (new \\StripeManagedPaymentsFluentCart\\MOR\\API())->getObject('checkout/sessions/${oneState.session}', 'test', ['expand' => ['payment_intent']]); echo json_encode(is_wp_error($r) ? ['error' => $r->get_error_message()] : $r);`) : {};
        check('Stripe sends the shopper back to the shop\'s receipt page, and the order is paid in FluentCart once', landed.startsWith(`${base}/receipt/`) && receiptShown && oneState?.paid === 'paid' && oneState.method === 'stripe_managed_payments' && oneState.mode === 'test' && oneState.charges.length === 1, `${landed.slice(0, 80)} ${JSON.stringify(oneState)}`);
        check('Stripe took the payment as the seller of record, with the sales tax it worked out', session.status === 'complete' && session.payment_status === 'paid' && session.amount_subtotal === 1500 && session.total_details?.amount_tax > 0 && session.payment_intent?.status === 'succeeded' && session.livemode === false, `${session.error || ''} ${session.status} ${session.payment_status} ${session.amount_subtotal}+${session.total_details?.amount_tax} ${session.payment_intent?.status}`);
        check('a shopper who leaves Stripe\'s page is sent back to the shop\'s checkout page', String(session.cancel_url || '').startsWith(`${base}/checkout`), String(session.cancel_url));
        const confirmed = await call('/checkout/confirm', { method: 'POST', body: { order: one?.id, key: one?.key } });
        const afterConfirm = one && await managedState(one.id);
        check('confirming from the outside site afterwards answers paid and records nothing twice', confirmed.status === 200 && confirmed.json?.paid === true && afterConfirm?.charges.length === 1, `HTTP ${confirmed.status} ${confirmed.json?.message || ''} ${JSON.stringify(afterConfirm?.charges)}`);

        managedStep = 'the Stripe Managed Payments trial subscription';
        await page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith('hfc-cart')).forEach((key) => localStorage.removeItem(key))).catch(() => null);
        await toStripe(club.slug, 'managed-member@anypress.example');
        await payOnStripe();
        const member = await orderOf('managed-member@anypress.example');
        const memberState = member && await managedState(member.id);
        if (memberState?.subscription?.stripe) startedSubscriptions.add(memberState.subscription.stripe);
        const memberSub = memberState?.subscription?.stripe ? await stripeGet(`subscriptions/${memberState.subscription.stripe}`) : {};
        check('a free trial through Stripe Managed Payments starts the subscription in FluentCart', /^sub_/.test(memberState?.subscription?.stripe || '') && ['trialing', 'active'].includes(memberState?.subscription?.status), JSON.stringify(memberState));
        const memberPrice = memberSub.items?.data?.[0]?.price || {};
        check('Stripe has that subscription on its 7-day trial, 10.00 a month', memberSub.status === 'trialing' && memberPrice.unit_amount === 1000 && memberPrice.recurring?.interval === 'month' && memberPrice.recurring?.interval_count === 1 && Math.abs(memberSub.trial_end - memberSub.trial_start - 7 * 86400) <= 60, `${memberSub.status} ${memberPrice.unit_amount} every ${memberPrice.recurring?.interval_count} ${memberPrice.recurring?.interval} ${memberSub.trial_end - memberSub.trial_start}s`);
        await shot('trial-returned');
    } catch (error) {
        const shown = managedPage ? await managedPage.evaluate(() => document.body.innerText).catch(() => '') : '';
        check('the Stripe Managed Payments browser run finished', false, `at ${managedStep}: ${error.message.split('\n')[0]}; the page (${managedPage?.url().slice(0, 60)}) showed: ${String(shown).replace(/\s+/g, ' ').trim().slice(0, 300)}`);
        await managedPage?.screenshot({ path: resolve(OUT, 'managed-failed.png') }).catch(() => null);
    } finally {
        await managedBrowser.close();
        for (const id of managedSessions) {
            const sub = await php(`$r = (new \\StripeManagedPaymentsFluentCart\\MOR\\API())->getObject('checkout/sessions/${id}', 'test'); echo json_encode(is_wp_error($r) ? null : ($r['subscription'] ?? null));`).catch(() => null);
            if (typeof sub === 'string' && sub.startsWith('sub_')) startedSubscriptions.add(sub);
        }
    }

    // The signed webhooks the paid orders sent: run the waiting ones (Action Scheduler would, in the background) twice,
    // since the outside site refuses the first one.
    for (let i = 0; i < 2; i++) await php(`foreach (as_get_scheduled_actions(['hook' => 'headless_fluentcart_send_webhook', 'status' => 'pending', 'per_page' => 50], 'ids') as $id) { \\ActionScheduler::runner()->process_action($id); } echo json_encode(true);`);
    const sent = await php(`echo json_encode(get_option('webhook-calls', []));`);
    const types = asList(sent).filter((c) => c.answered === 200).map((c) => JSON.parse(c.body).type);
    check('the paid orders sent order.paid webhooks', types.filter((t) => t === 'order.paid').length >= 3, JSON.stringify(types));
} finally {
    // Never leave a subscription that could bill the sandbox.
    for (const id of startedSubscriptions) {
        const gone = await php(`$r = (new \\FluentCart\\App\\Modules\\PaymentMethods\\StripeGateway\\API\\API())->deleteStripeObject('subscriptions/${id}'); echo json_encode(is_wp_error($r) ? $r->get_error_message() : ($r['status'] ?? null));`).catch((e) => e.message);
        console.log(`Cancelled ${id} at Stripe: ${gone}`);
    }
    const log = await php(`echo json_encode((string) @file_get_contents(WP_CONTENT_DIR . '/debug.log'));`).catch(() => '');
    writeFileSync(resolve(OUT, 'debug.log'), log);
    writeFileSync(resolve(OUT, 'results.json'), JSON.stringify({ siteType: SITE_TYPE, fluentCart: FLUENT_CART, results }, null, 2));
    await cli[Symbol.asyncDispose]?.();
}
const failed = results.filter((r) => !r.ok);
console.log(`${results.length - failed.length}/${results.length} passed`);
process.exit(failed.length ? 1 : 0);
