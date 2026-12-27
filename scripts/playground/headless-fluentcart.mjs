// Headless FluentCart on a Playground store of the online-store site type (AnyPress Client on, ANYPRESS_TENANT_ROLES
// set): its routes under /wp-json/headless-fluentcart/v1 answer, an allowed outside site gets in, any other site's
// browser is turned away, and server calls (no Origin header) pass. Then, on products, a coupon and two shipping
// rates made with FluentCart's own models: the product and category routes, and a whole cart through the Cart-Token
// header (add, change and take out items, a coupon, the shopper's address, a shipping rate), its totals checked
// against FluentCart's own sums. Then checkout: a Cash on Delivery order and its thank-you page, and Stripe orders
// through a stand-in for Stripe's API (FluentCart's own Stripe code makes the PaymentIntent, the browser's
// confirmation is played by the stand-in, and FluentCart's confirmation marks the order paid), plus an order paid by
// a PaymentIntent made outside FluentCart, and the signed webhooks those orders send. Last, a real browser shops on
// the small outside shop in headless-shop/ (served at the allowed address): products, a cart with a coupon and a
// shipping rate, a Cash on Delivery order, a Stripe card order through a stand-in for Stripe.js (a declined card
// first), the thank-you pages, and the account page signed in with an emailed code. Nothing leaves the site.
//
//   npm run headless-fluentcart     # results in shots/headless-fluentcart/results.json
//
// Needs packages/anypress-client/vendor and packages/headless-fluentcart/vendor (composer install in each), an
// anypress-api checkout next to this repository (or ANYPRESS_API_DIR), network access to downloads.wordpress.org, and
// Playwright with Chromium on the machine, as for the other browser tests (`npm install --no-save playwright` and
// `npx playwright install chromium` in scripts/playground; CI does the same).
// FluentCart is the store template's pinned version unless FLUENT_CART is set.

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
const OUT = process.env.OUT_DIR || resolve(HERE, 'shots/headless-fluentcart');
mkdirSync(OUT, { recursive: true });
const pins = Object.fromEntries([...readFileSync(resolve(TEMPLATE, 'build.sh'), 'utf8').matchAll(/^(fluent-cart) (\S+) [0-9a-f]{64}$/gm)].map((m) => [m[1], m[2]]));
const FLUENT_CART = process.env.FLUENT_CART || pins['fluent-cart'];
if (!FLUENT_CART) throw new Error('FluentCart pin not found in the store template build.sh');
const ALLOWED = 'https://shop.anypress.example';
// FluentCart's free Stripe Managed Payments add-on (Stripe as the seller of record), its newest release from FluentCart.
const SMP_URL = 'https://api.fluentcart.com/addons/download/stripe-managed-payments-for-fluent-cart/latest.zip';
const SMP_ZIP = Buffer.from(await (await fetch(SMP_URL)).arrayBuffer());
const SMP_PLUGIN = 'stripe-managed-payments-for-fluent-cart/stripe-managed-payments-for-fluent-cart.php';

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
        { step: 'installPlugin', pluginData: { resource: 'literal', name: 'stripe-managed-payments-for-fluent-cart.zip', contents: SMP_ZIP }, options: { activate: true } },
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        // Headless FluentCart and the Stripe Managed Payments add-on are not in the store template, so the test's copy of
        // roles.json adds them to the online-store site type (AnyPress Client turns off every plugin a site type doesn't list).
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: JSON.stringify(rolesWithHeadless()) },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'activatePlugin', pluginPath: 'headless-fluentcart/headless-fluentcart.php' },
        // Playground's SQLite has no MySQL GET_LOCK/RELEASE_LOCK or SELECT ... FOR UPDATE, which FluentCart's rate limiter
        // and checkout use, or MySQL's JSON_UNQUOTE, which its customer stats use (stores run MariaDB).
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-sqlite-locks.php', data: "<?php add_action('init', function () { $GLOBALS['wpdb']->hide_errors(); }); add_filter('query', function ($q) { return preg_match('/^\\s*SELECT (GET|RELEASE)_LOCK\\(/i', $q) ? \"SELECT '1'\" : preg_replace('/\\s+FOR UPDATE\\s*$/i', '', $q); }); if (isset($GLOBALS['wpdb']->dbh) && is_object($GLOBALS['wpdb']->dbh) && method_exists($GLOBALS['wpdb']->dbh, 'get_connection')) { $GLOBALS['wpdb']->dbh->get_connection()->get_pdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($v) => $v, 1); }\n" },
        // Test only: FluentCart's Stripe in test mode with made-up keys, Stripe's API answered by a stand-in that
        // keeps its objects in the stripe-fake option. Every call is logged in stripe-calls. Nothing leaves the site.
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/0-fake-stripe.php',
            data: `<?php
define('FCT_STRIPE_TEST_PUBLIC_KEY', 'pk_test_playground');
define('FCT_STRIPE_TEST_SECRET_KEY', 'sk_test_playground');
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://api.stripe.com/v1/') !== 0) {
        return $pre;
    }
    $method = strtoupper($args['method'] ?? 'GET');
    $path = strtok(substr($url, strlen('https://api.stripe.com/v1/')), '?');
    $body = $args['body'] ?? [];
    if (is_string($body)) { parse_str($body, $body); }
    $calls = (array) get_option('stripe-calls', []);
    $calls[] = $method . ' ' . $path;
    update_option('stripe-calls', $calls, false);
    $objects = (array) get_option('stripe-fake', []);
    $answer = null;
    if ($method === 'POST' && $path === 'customers') {
        $answer = ['id' => 'cus_test1', 'object' => 'customer', 'email' => $body['email'] ?? '', 'currency' => null, 'deleted' => false];
        $objects['customers/cus_test1'] = $answer;
    } elseif ($method === 'POST' && $path === 'payment_intents') {
        $id = 'pi_test' . (count(array_filter(array_keys($objects), fn ($k) => strpos($k, 'payment_intents/') === 0)) + 1);
        $answer = ['id' => $id, 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'amount' => (int) ($body['amount'] ?? 0), 'amount_received' => 0, 'currency' => $body['currency'] ?? 'usd', 'customer' => $body['customer'] ?? null, 'client_secret' => $id . '_secret_test', 'metadata' => $body['metadata'] ?? [], 'latest_charge' => null, 'livemode' => false];
        $objects['payment_intents/' . $id] = $answer;
    } elseif ($method === 'POST' && preg_match('#^payment_intents/(pi_[A-Za-z0-9]+)/cancel$#', $path, $m) && isset($objects['payment_intents/' . $m[1]])) {
        $objects['payment_intents/' . $m[1]]['status'] = 'canceled';
        $answer = $objects['payment_intents/' . $m[1]];
    } elseif ($method === 'POST' && $path === 'checkout/sessions') {
        $id = 'cs_test' . (count(array_filter(array_keys($objects), fn ($k) => strpos($k, 'checkout/sessions/') === 0)) + 1);
        $total = 0;
        foreach ((array) ($body['line_items'] ?? []) as $line) { $total += (int) ($line['price_data']['unit_amount'] ?? 0) * (int) ($line['quantity'] ?? 1); }
        $answer = ['id' => $id, 'object' => 'checkout.session', 'status' => 'open', 'payment_status' => 'unpaid', 'mode' => $body['mode'] ?? 'payment', 'url' => 'https://checkout.stripe.com/c/pay/' . $id, 'currency' => $body['currency'] ?? 'usd', 'amount_subtotal' => $total, 'amount_total' => $total, 'total_details' => ['amount_tax' => 0, 'amount_discount' => 0, 'amount_shipping' => 0], 'customer' => $body['customer'] ?? null, 'client_reference_id' => $body['client_reference_id'] ?? null, 'metadata' => $body['metadata'] ?? [], 'payment_intent' => null, 'expires_at' => time() + DAY_IN_SECONDS, 'livemode' => false];
        $objects['checkout/sessions/' . $id] = $answer;
    } elseif ($method === 'POST' && preg_match('#^checkout/sessions/(cs_[A-Za-z0-9]+)/expire$#', $path, $m) && isset($objects['checkout/sessions/' . $m[1]])) {
        $objects['checkout/sessions/' . $m[1]]['status'] = 'expired';
        $answer = $objects['checkout/sessions/' . $m[1]];
    } elseif ($method === 'GET' && $path === 'prices/search') {
        $answer = ['object' => 'search_result', 'data' => [], 'has_more' => false];
    } elseif ($method === 'POST' && in_array($path, ['products', 'prices', 'plans'], true)) {
        $kind = substr($path, 0, -1);
        $id = $body['id'] ?? ($kind . '_test' . (count($objects) + 1));
        $answer = array_merge($body, ['id' => $id, 'object' => $kind, 'active' => true, 'livemode' => false]);
        if ($kind !== 'product') {
            $answer['unit_amount'] = (int) ($body['unit_amount'] ?? $body['amount'] ?? 0);
            $answer['amount'] = $answer['unit_amount'];
        }
        $objects[$path . '/' . $id] = $answer;
    } elseif ($method === 'POST' && $path === 'subscriptions') {
        $n = count(array_filter(array_keys($objects), fn ($k) => strpos($k, 'subscriptions/') === 0)) + 1;
        $setup = ['id' => 'seti_test' . $n, 'object' => 'setup_intent', 'status' => 'requires_payment_method', 'client_secret' => 'seti_test' . $n . '_secret_test', 'customer' => $body['customer'] ?? null, 'payment_method' => null, 'usage' => 'off_session', 'metadata' => [], 'livemode' => false];
        $objects['setup_intents/' . $setup['id']] = $setup;
        $end = (int) ($body['trial_end'] ?? time() + WEEK_IN_SECONDS);
        $answer = ['id' => 'sub_test' . $n, 'object' => 'subscription', 'status' => 'trialing', 'customer' => $body['customer'] ?? null, 'pending_setup_intent' => $setup, 'latest_invoice' => ['id' => 'in_test' . $n, 'object' => 'invoice', 'amount_due' => 0, 'amount_paid' => 0, 'status' => 'paid', 'payment_intent' => null, 'lines' => ['data' => []]], 'metadata' => $body['metadata'] ?? [], 'trial_start' => time(), 'trial_end' => $end, 'current_period_start' => time(), 'current_period_end' => $end, 'items' => ['data' => []], 'cancel_at_period_end' => false, 'livemode' => false];
        $objects['subscriptions/' . $answer['id']] = array_merge($answer, ['pending_setup_intent' => $setup['id']]);
    } elseif ($method === 'POST' && preg_match('#^payment_methods/(pm_[A-Za-z0-9]+)/attach$#', $path, $m) && isset($objects['payment_methods/' . $m[1]])) {
        $objects['payment_methods/' . $m[1]]['customer'] = $body['customer'] ?? null;
        $answer = $objects['payment_methods/' . $m[1]];
    } elseif ($method === 'POST' && preg_match('#^subscriptions/(sub_[A-Za-z0-9]+)$#', $path, $m) && isset($objects['subscriptions/' . $m[1]])) {
        $objects['subscriptions/' . $m[1]] = array_merge($objects['subscriptions/' . $m[1]], array_intersect_key($body, array_flip(['default_payment_method', 'metadata'])));
        $answer = $objects['subscriptions/' . $m[1]];
    } elseif ($method === 'DELETE' && preg_match('#^subscriptions/(sub_[A-Za-z0-9]+)$#', $path, $m) && isset($objects['subscriptions/' . $m[1]])) {
        $objects['subscriptions/' . $m[1]]['status'] = 'canceled';
        $answer = $objects['subscriptions/' . $m[1]];
    } elseif ($method === 'POST' && $path === 'setup_intents') {
        $id = 'seti_verify' . count($calls);
        $answer = ['id' => $id, 'object' => 'setup_intent', 'status' => ($body['payment_method'] ?? '') === 'pm_ask' ? 'requires_action' : 'succeeded', 'client_secret' => $id . '_secret_test', 'customer' => $body['customer'] ?? null, 'payment_method' => $body['payment_method'] ?? null, 'livemode' => false];
        $objects['setup_intents/' . $id] = $answer;
    } elseif ($method === 'GET' && $path === 'setup_intents') {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $found = array_values(array_filter($objects, fn ($o) => is_array($o) && ($o['object'] ?? '') === 'setup_intent' && ($o['payment_method'] ?? null) === ($query['payment_method'] ?? '') && ($o['customer'] ?? null) === ($query['customer'] ?? '')));
        $answer = ['object' => 'list', 'data' => $found, 'has_more' => false];
    } elseif (isset($objects[$path])) {
        $answer = $objects[$path];
    }
    update_option('stripe-fake', $objects, false);
    $code = $answer === null ? 404 : 200;
    if ($answer === null) { $answer = ['error' => ['type' => 'invalid_request_error', 'message' => 'No such object: ' . $path]]; }
    return ['headers' => [], 'body' => wp_json_encode($answer), 'response' => ['code' => $code, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);
`,
        },
        // Test only: FluentCart's PayPal in test mode with made-up keys, PayPal's REST API answered by a stand-in that
        // keeps its objects in the paypal-fake option. Every call is logged in paypal-calls. Nothing leaves the site.
        // A buyer's approval in PayPal's window is played by the test, which marks the object approved.
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/0-fake-paypal.php',
            data: `<?php
define('FCT_PAYPAL_TEST_PUBLIC_KEY', 'pp_client_playground');
define('FCT_PAYPAL_TEST_SECRET_KEY', 'pp_secret_playground');
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://api-m.sandbox.paypal.com/') !== 0) {
        return $pre;
    }
    $method = strtoupper($args['method'] ?? 'GET');
    $path = strtok(substr($url, strlen('https://api-m.sandbox.paypal.com/')), '?');
    $body = $args['body'] ?? [];
    if (is_string($body)) { $body = json_decode($body, true) ?: []; }
    $calls = (array) get_option('paypal-calls', []);
    $calls[] = $method . ' ' . $path;
    update_option('paypal-calls', $calls, false);
    $objects = (array) get_option('paypal-fake', []);
    $count = fn ($prefix) => count(array_filter(array_keys($objects), fn ($k) => strpos($k, $prefix) === 0)) + 1;
    $answer = null;
    $code = 200;
    if ($path === 'v1/oauth2/token') {
        $answer = ['access_token' => 'A21_playground', 'token_type' => 'Bearer', 'expires_in' => 32400, 'id_token' => 'id_token_playground'];
    } elseif ($method === 'POST' && $path === 'v2/checkout/orders') {
        $id = 'PPORDER' . $count('v2/checkout/orders/');
        $answer = ['id' => $id, 'status' => 'CREATED', 'intent' => $body['intent'] ?? 'CAPTURE', 'purchase_units' => $body['purchase_units'] ?? [], 'links' => []];
        $objects['v2/checkout/orders/' . $id] = $answer;
        $code = 201;
    } elseif ($method === 'POST' && preg_match('#^v2/checkout/orders/([A-Z0-9]+)/capture$#', $path, $m) && isset($objects['v2/checkout/orders/' . $m[1]])) {
        $order = $objects['v2/checkout/orders/' . $m[1]];
        if ($order['status'] === 'COMPLETED') {
            $code = 422;
            $answer = ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']], 'message' => 'Order already captured.'];
        } elseif ($order['status'] !== 'APPROVED') {
            $code = 422;
            $answer = ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'ORDER_NOT_APPROVED']], 'message' => 'Payer has not yet approved the Order for payment.'];
        } else {
            $amount = $order['purchase_units'][0]['amount'];
            $order['status'] = 'COMPLETED';
            $order['payer'] = ['payer_id' => 'PAYERPLAYGROUND', 'email_address' => 'buyer@paypal.example'];
            $order['purchase_units'][0]['payments'] = ['captures' => [['id' => 'CAPTURE' . $m[1], 'status' => 'COMPLETED', 'amount' => ['currency_code' => $amount['currency_code'], 'value' => $amount['value']]]]];
            $objects['v2/checkout/orders/' . $m[1]] = $order;
            $answer = $order;
            $code = 201;
        }
    } elseif ($method === 'POST' && $path === 'v1/catalogs/products') {
        $answer = array_merge($body, ['id' => $body['id'] ?? ('PROD' . $count('v1/catalogs/products/'))]);
        $objects['v1/catalogs/products/' . $answer['id']] = $answer;
        $code = 201;
    } elseif ($method === 'POST' && $path === 'v1/billing/plans') {
        $answer = array_merge($body, ['id' => 'P-PLAN' . $count('v1/billing/plans/'), 'status' => 'ACTIVE']);
        $objects['v1/billing/plans/' . $answer['id']] = $answer;
        $code = 201;
    } elseif ($method === 'POST' && preg_match('#^v1/billing/subscriptions/([A-Z0-9-]+)/cancel$#', $path, $m) && isset($objects['v1/billing/subscriptions/' . $m[1]])) {
        $objects['v1/billing/subscriptions/' . $m[1]]['status'] = 'CANCELLED';
        $answer = [];
        $code = 204;
    } elseif ($method === 'POST' && $path === 'v3/vault/setup-tokens') {
        $id = 'SETUPTOKEN' . $count('v3/vault/setup-tokens/');
        $answer = ['id' => $id, 'status' => 'PAYER_ACTION_REQUIRED', 'payment_source' => $body['payment_source'] ?? []];
        $objects['v3/vault/setup-tokens/' . $id] = $answer;
    } elseif ($method === 'POST' && $path === 'v3/vault/payment-tokens') {
        $setup = $objects['v3/vault/setup-tokens/' . ($body['payment_source']['token']['id'] ?? '')] ?? null;
        if (!$setup || $setup['status'] !== 'APPROVED') {
            $code = 422;
            $answer = ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'TOKEN_NOT_APPROVED']], 'message' => 'The setup token has not been approved.'];
        } else {
            $answer = ['id' => 'PAYMENTTOKEN' . $setup['id'], 'customer' => ['id' => 'CUSTPLAYGROUND'], 'payment_source' => ['paypal' => ['email_address' => 'saver@paypal.example', 'account_id' => 'PAYERPLAYGROUND', 'name' => ['given_name' => 'Sam', 'surname' => 'Saver']]]];
            $objects['v3/vault/payment-tokens/' . $answer['id']] = $answer;
        }
    } elseif ($method === 'GET' && isset($objects[$path])) {
        $answer = $objects[$path];
    }
    update_option('paypal-fake', $objects, false);
    if ($answer === null) {
        $code = 404;
        $answer = ['name' => 'RESOURCE_NOT_FOUND', 'message' => 'The specified resource does not exist: ' . $path, 'details' => [['issue' => 'INVALID_RESOURCE_ID']]];
    }
    return ['headers' => [], 'body' => $code === 204 ? '' : wp_json_encode($answer), 'response' => ['code' => $code, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);
`,
        },
        { step: 'runPHP', code: "<?php require '/wordpress/wp-load.php'; $s = get_option('fluent_cart_store_settings', []); $s['order_mode'] = 'test'; update_option('fluent_cart_store_settings', $s); fluent_cart_update_option('fluent_cart_payment_settings_offline_payment', ['is_active' => 'yes', 'payment_mode' => 'test']); fluent_cart_update_option('fluent_cart_payment_settings_stripe', ['is_active' => 'yes', 'payment_mode' => 'test', 'checkout_mode' => 'onsite', 'test_publishable_key' => 'pk_test_playground']); fluent_cart_update_option('fluent_cart_payment_settings_paypal', ['is_active' => 'yes', 'provider' => 'api_keys', 'payment_mode' => 'test', 'checkout_mode' => 'paypal_pro', 'define_test_keys' => true, 'notify_method' => 'webhook']); fluent_cart_update_option('fluent_cart_payment_settings_stripe_managed_payments', ['is_active' => 'no', 'payment_mode' => 'test', 'test_secret_key' => \\FluentCart\\App\\Helpers\\Helper::encryptKey('sk_test_playground'), 'test_webhook_secret' => '', 'live_secret_key' => '', 'live_webhook_secret' => '', 'tax_code' => 'txcd_10103001', 'tax_source' => 'stripe']);" },
        // Test only: emails are kept in the mail-calls option instead of being sent.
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
    ...storePhp(SITE_TYPE),
    port: 9431,
    blueprint,
    mount: [
        { hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' },
        { hostPath: HEADLESS, vfsPath: '/wordpress/wp-content/plugins/headless-fluentcart' },
    ],
    verbosity: 'quiet',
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

try {
    const plain = await call('/about');
    check('about answers a server call', plain.status === 200 && plain.json?.name === 'Headless FluentCart', `HTTP ${plain.status}`);
    check('about names FluentCart\'s version', plain.json?.fluentcart_version === FLUENT_CART, String(plain.json?.fluentcart_version));
    check('about names the cart token header', plain.json?.cart_token_header === 'Cart-Token');

    const allowed = await call('/about', { origin: ALLOWED });
    check('an allowed site gets in', allowed.status === 200 && allowed.headers.get('access-control-allow-origin') === ALLOWED, `HTTP ${allowed.status}, allow-origin ${allowed.headers.get('access-control-allow-origin')}`);
    check('an allowed site may read Cart-Token', (allowed.headers.get('access-control-expose-headers') || '').includes('Cart-Token'), allowed.headers.get('access-control-expose-headers') || 'no header');

    const preflight = await fetch(`${base}/wp-json/headless-fluentcart/v1/about`, { method: 'OPTIONS', headers: { Origin: ALLOWED, 'Access-Control-Request-Method': 'POST', 'Access-Control-Request-Headers': 'cart-token,content-type' } });
    check('an allowed site may send Cart-Token', preflight.ok && preflight.headers.get('access-control-allow-origin') === ALLOWED && (preflight.headers.get('access-control-allow-headers') || '').includes('Cart-Token'), preflight.headers.get('access-control-allow-headers') || 'no header');

    const other = await call('/about', { origin: 'https://someone-else.example' });
    check('any other site is turned away', other.status === 403 && other.json?.code === 'headless_fluentcart_origin_not_allowed', `HTTP ${other.status} ${other.json?.code || ''}`);

    const otherRoute = await fetch(`${base}/wp-json/wp/v2/types`, { headers: { Origin: ALLOWED } });
    check('other routes don\'t offer Cart-Token', !(otherRoute.headers.get('access-control-expose-headers') || '').includes('Cart-Token'), otherRoute.headers.get('access-control-expose-headers') || 'no header');
    const mixedCase = await fetch(`${base}/wp-json/Headless-FluentCart/V1/about`, { headers: { Origin: 'https://someone-else.example' } });
    check('the route in other letter case is turned away too', mixedCase.status === 403 || mixedCase.status === 404, `HTTP ${mixedCase.status}`);

    const fluentOwn = await fetch(`${base}/wp-json/fluent-cart/v2/public/products`, { headers: { Origin: 'https://someone-else.example' } });
    check('FluentCart\'s own routes are left alone', fluentOwn.status !== 403 || !(await fluentOwn.text()).includes('headless_fluentcart'), `HTTP ${fluentOwn.status}`);

    // Products
    const list = await call('/products?per_page=10');
    check('products list both products', list.status === 200 && list.json?.length === 2, `HTTP ${list.status}, ${list.json?.length ?? list.text.slice(0, 300)} products`);
    check('products send the total count', list.headers.get('x-wp-total') === '2', list.headers.get('x-wp-total') || 'no header');
    const listed = asList(list.json).find((p) => p.id === seed.loaf.id);
    check('a product lists its variations with prices in cents', listed?.variations?.length === 2 && listed.variations[0].price === 850 && listed.variations[1].price === 1200, JSON.stringify(listed?.variations?.map((v) => v.price)));
    check('a product shows its price range', listed?.price_range?.min === 850 && listed?.price_range?.max === 1200, JSON.stringify(listed?.price_range));
    const bySlug = await call(`/products/${seed.loaf.slug}`);
    check('one product by slug', bySlug.status === 200 && bySlug.json?.id === seed.loaf.id && Array.isArray(bySlug.json?.categories), `HTTP ${bySlug.status}`);
    const byId = await call(`/products/${seed.book.id}`);
    check('one product by id', byId.status === 200 && byId.json?.slug === seed.book.slug, `HTTP ${byId.status}`);
    const missing = await call('/products/no-such-product');
    check('an unknown product is 404', missing.status === 404, `HTTP ${missing.status}`);
    const inBread = await call('/products?category=bread');
    check('products filter by category', inBread.json?.length === 1 && inBread.json[0].id === seed.loaf.id, JSON.stringify(asList(inBread.json).map((p) => p.id)));
    const search = await call('/products?search=recipe');
    check('products search by name', search.json?.length === 1 && search.json[0].id === seed.book.id, JSON.stringify(asList(search.json).map((p) => p.id)));
    const cats = await call('/categories');
    check('categories list', cats.status === 200 && ['bread', 'books'].every((slug) => cats.json?.some((c) => c.slug === slug)), JSON.stringify(asList(cats.json).map((c) => c.slug)));

    // Cart
    const noToken = await call('/cart');
    check('no token gives an empty cart', noToken.status === 200 && noToken.json?.items_count === 0, `HTTP ${noToken.status}`);
    const badToken = await call(`/cart/items/${seed.loaf.variations[0]}`, { method: 'PATCH', token: 'f'.repeat(64), body: { quantity: 2 } });
    check('an unknown token is 404', badToken.status === 404 && badToken.json?.code === 'headless_fluentcart_cart_not_found', `HTTP ${badToken.status} ${badToken.json?.code || ''}`);

    const added = await call('/cart/items', { method: 'POST', origin: ALLOWED, body: { id: seed.loaf.variations[0], quantity: 2 } });
    const token = added.headers.get('cart-token');
    check('POST /cart/items starts a cart and sends its token', added.status === 200 && /^[a-f0-9]{64}$/.test(token || ''), `HTTP ${added.status} ${added.json?.code || ''}`);
    check('the cart holds 2 small loaves', added.json?.items?.length === 1 && added.json.items[0].quantity === 2 && added.json.totals?.subtotal === 1700, JSON.stringify(added.json?.totals));
    check('the cart is never cached', (added.headers.get('cache-control') || '').includes('no-store'), added.headers.get('cache-control') || 'no header');

    const more = await call('/cart/items', { method: 'POST', token, body: { id: seed.book.variations[0] } });
    check('a second item goes in the same cart', more.json?.items?.length === 2 && more.json.totals?.subtotal === 3200 && more.headers.get('cart-token') === token, JSON.stringify(more.json?.totals));
    check('a cart with a loaf needs shipping', more.json?.needs_shipping === true);

    const set = await call(`/cart/items/${seed.loaf.variations[0]}`, { method: 'PATCH', token, body: { quantity: 1 } });
    check('PATCH /cart/items/{id} sets the quantity', set.json?.items?.find((i) => i.id === seed.loaf.variations[0])?.quantity === 1 && set.json.totals?.subtotal === 2350, JSON.stringify(set.json?.totals));

    const large = await call('/cart/items', { method: 'POST', token, body: { id: seed.loaf.variations[1] } });
    const gone = await call(`/cart/items/${seed.loaf.variations[1]}`, { method: 'DELETE', token });
    check('DELETE /cart/items/{id} takes one out', large.json?.items?.length === 3 && gone.json?.items?.length === 2 && gone.json.totals?.subtotal === 2350, `${large.json?.items?.length} then ${gone.json?.items?.length}`);

    const wrongCoupon = await call('/cart/coupons', { method: 'POST', token, body: { code: 'NOPE' } });
    check('an unknown coupon is refused', wrongCoupon.status === 400, `HTTP ${wrongCoupon.status} ${wrongCoupon.json?.message || ''}`);
    const coupon = await call('/cart/coupons', { method: 'POST', token, body: { code: 'SAVE10' } });
    check('a coupon takes 10% off', coupon.status === 200 && coupon.json?.coupons?.includes('SAVE10') && coupon.json.totals?.discount === 235, `HTTP ${coupon.status} ${JSON.stringify(coupon.json?.totals || coupon.json)}`);

    const customer = await call('/cart/customer', { method: 'PATCH', token, body: { billing_email: 'shopper@anypress.example', billing_full_name: 'Sam Shopper', billing_country: 'us', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '1 Main St', billing_postcode: '93701' } });
    check('PATCH /cart/customer keeps the shopper\'s details', customer.status === 200 && customer.json?.customer?.billing_email === 'shopper@anypress.example' && customer.json.customer.billing_country === 'US', `HTTP ${customer.status} ${customer.json?.code || ''}`);
    const rates = customer.json?.shipping?.rates || [];
    check('the address brings the shipping rates', rates.length === 2 && rates.some((r) => r.price === 500) && rates.some((r) => r.price === 1500), JSON.stringify(rates.map((r) => [r.id, r.price])));
    const badEmail = await call('/cart/customer', { method: 'PATCH', token, body: { billing_email: 'not-an-email' } });
    check('a bad email is refused', badEmail.status === 400, `HTTP ${badEmail.status}`);

    const express = await call('/cart/shipping-rate', { method: 'PUT', token, body: { rate_id: String(seed.express) } });
    check('PUT /cart/shipping-rate picks express', express.status === 200 && String(express.json?.shipping?.selected_rate) === String(seed.express) && express.json.totals?.shipping === 1500, `HTTP ${express.status} ${JSON.stringify(express.json?.totals || express.json)}`);

    const shown = await call('/cart', { token });
    const t = shown.json?.totals || {};
    check('the total adds up', t.total === t.subtotal - t.discount + t.shipping + t.fees + t.tax, JSON.stringify(t));
    const fc = await php(`
        $cart = \\FluentCart\\App\\Models\\Cart::query()->where('cart_hash', '${token}')->first();
        echo json_encode(['group' => $cart->cart_group, 'subtotal' => (int) $cart->getItemsSubtotal(), 'shipping' => (int) $cart->getShippingTotal(), 'total' => (int) $cart->getEstimatedTotal()]);`);
    check('totals match FluentCart\'s own', fc.subtotal === t.subtotal && fc.shipping === t.shipping && fc.total === t.total, JSON.stringify(fc));
    check('the cart is in the headless group', fc.group === 'headless', fc.group);

    const dropped = await call('/cart/coupons/SAVE10', { method: 'DELETE', token });
    check('DELETE /cart/coupons/{code} takes the discount off', dropped.status === 200 && !dropped.json?.coupons?.length && dropped.json.totals?.discount === 0, JSON.stringify(dropped.json?.totals));

    // Checkout
    const noCart = await call('/checkout');
    check('checkout needs a cart', noCart.status === 404, `HTTP ${noCart.status}`);
    const offered = await call('/checkout', { token });
    const methodIds = asList(offered.json?.payment_methods).map((m) => m.id);
    check('checkout offers Cash on Delivery and Stripe', offered.status === 200 && methodIds.includes('offline_payment') && methodIds.includes('stripe'), `HTTP ${offered.status} ${JSON.stringify(methodIds)}`);
    const noMethod = await call('/checkout', { method: 'POST', token, body: { payment_method: 'square' } });
    check('a payment method not offered is refused', noMethod.status === 400 && noMethod.json?.code === 'headless_fluentcart_payment_method', `HTTP ${noMethod.status} ${noMethod.json?.code || ''}`);

    const placed = await call('/checkout', { method: 'POST', token, origin: ALLOWED, body: { payment_method: 'offline_payment', billing_phone: '5555550100' } });
    const order = placed.json || {};
    check('Cash on Delivery places the order', placed.status === 201 && /^[a-zA-Z0-9-]{8,}$/.test(order.id || '') && order.key, `HTTP ${placed.status} id ${order.id} key ${order.key} ${placed.json?.code || ''} ${placed.json?.message || ''} ${JSON.stringify(placed.json?.data?.errors || '')}`);
    check('the order total is the cart total', order.totals?.total === dropped.json?.totals?.total, `${order.totals?.total} vs ${dropped.json?.totals?.total}`);
    check('the order has the two items', order.items?.length === 2, JSON.stringify(asList(order.items).map((i) => [i.name, i.quantity])));
    check('a Cash on Delivery order waits for payment', order.paid === false && order.payment?.type === 'none', JSON.stringify([order.payment_status, order.payment]));
    const fcOrder = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${order.id}')->first(); echo json_encode(['method' => $o->payment_method, 'total' => (int) $o->total_amount, 'shipping' => (int) $o->shipping_total, 'email' => $o->customer->email]);`);
    check('FluentCart has the order as placed', fcOrder.method === 'offline_payment' && fcOrder.total === order.totals?.total && fcOrder.shipping === 1500 && fcOrder.email === 'shopper@anypress.example', JSON.stringify(fcOrder));
    const thanks = await call(`/order?order=${order.id}&key=${order.key}`);
    check('the thank-you page reads the order with its key', thanks.status === 200 && thanks.json?.id === order.id && thanks.json?.email === 'shopper@anypress.example' && (thanks.headers.get('cache-control') || '').includes('no-store'), `HTTP ${thanks.status}`);
    const wrongKey = await call(`/order?order=${order.id}&key=${'0'.repeat(36)}`);
    check('a wrong key is 404', wrongKey.status === 404, `HTTP ${wrongKey.status}`);
    const after = await call('/cart', { token });
    check('the cart token no longer opens a cart', after.json?.items_count === 0, `${after.json?.items_count} items`);
    const lost = await call('/checkout/order', { token });
    check('a lost checkout answer is read back with the cart token', lost.status === 200 && lost.json?.id === order.id && lost.json?.key === order.key && (lost.headers.get('cache-control') || '').includes('no-store'), `HTTP ${lost.status} ${lost.json?.id}`);
    const noOrder = await call('/checkout/order', { token: 'f'.repeat(64) });
    check('a cart token with no order is 404', noOrder.status === 404, `HTTP ${noOrder.status}`);

    // Stripe, a one-time order: FluentCart makes the PaymentIntent, the browser confirms it, FluentCart records it.
    const cart2 = (await call('/cart/items', { method: 'POST', body: { id: seed.book.variations[0] } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token: cart2, body: { billing_email: 'buyer@anypress.example', billing_full_name: 'Bo Buyer', billing_country: 'US', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '2 Main St', billing_postcode: '93701' } });
    const striped = await call('/checkout', { method: 'POST', token: cart2, body: { payment_method: 'stripe' } });
    const sOrder = striped.json || {};
    check('a Stripe order answers with the PaymentIntent to confirm', striped.status === 201 && sOrder.payment?.type === 'stripe' && /^pi_test\d+_secret_/.test(sOrder.payment?.client_secret || '') && sOrder.payment?.publishable_key === 'pk_test_playground', `HTTP ${striped.status} ${JSON.stringify(sOrder.payment || sOrder)}`);
    const intentId = sOrder.payment?.intent_id;
    const lostStripe = await call('/checkout/order', { token: cart2 });
    check('a lost Stripe checkout answer gives the same payment step back', lostStripe.status === 200 && lostStripe.json?.id === sOrder.id && lostStripe.json?.payment?.type === 'stripe' && lostStripe.json.payment.client_secret === sOrder.payment?.client_secret, `HTTP ${lostStripe.status} ${JSON.stringify(lostStripe.json?.payment)}`);
    const intent = await php(`echo json_encode(get_option('stripe-fake', [])['payment_intents/${intentId}'] ?? null);`);
    check('the PaymentIntent is for the order total', intent?.amount === 1500 && String(intent?.currency).toLowerCase() === 'usd', JSON.stringify(intent && [intent.amount, intent.currency]));
    const early = await call('/checkout/confirm', { method: 'POST', body: { order: sOrder.id, key: sOrder.key, intent_id: intentId } });
    check('confirming before Stripe took the money is refused', early.status === 402, `HTTP ${early.status} ${early.json?.message || ''}`);
    await php(`$o = get_option('stripe-fake', []); $o['payment_intents/${intentId}'] = array_merge($o['payment_intents/${intentId}'], ['status' => 'succeeded', 'amount_received' => 1500, 'payment_method' => 'pm_test', 'latest_charge' => ['id' => 'ch_test1', 'object' => 'charge', 'status' => 'succeeded', 'paid' => true, 'amount' => 1500, 'amount_captured' => 1500, 'currency' => 'usd', 'payment_intent' => '${intentId}', 'payment_method' => 'pm_test', 'payment_method_details' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]]]]); update_option('stripe-fake', $o, false); echo json_encode(true);`);
    const otherOrder = await call('/checkout/confirm', { method: 'POST', body: { order: order.id, key: order.key, intent_id: intentId } });
    check('another order\'s key cannot confirm this payment', otherOrder.status === 404, `HTTP ${otherOrder.status}`);
    const confirmed = await call('/checkout/confirm', { method: 'POST', body: { order: sOrder.id, key: sOrder.key, intent_id: intentId } });
    check('confirming after Stripe took the money marks the order paid', confirmed.status === 200 && confirmed.json?.paid === true && confirmed.json?.payment_status === 'paid', `HTTP ${confirmed.status} ${JSON.stringify([confirmed.json?.payment_status, confirmed.json?.message])}`);
    const again = await call('/checkout/confirm', { method: 'POST', body: { order: sOrder.id, key: sOrder.key, intent_id: intentId } });
    const paidCount = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${sOrder.id}')->first(); echo json_encode(\\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->where('status', 'succeeded')->count());`);
    check('confirming twice records the payment once', again.status === 200 && paidCount === 1, `HTTP ${again.status}, ${paidCount} payments`);
    const strangeSetup = await call('/checkout/confirm', { method: 'POST', body: { order: sOrder.id, key: sOrder.key, intent_id: 'seti_notThisOrders' } });
    check('a setup intent this order was never given is 404', strangeSetup.status === 404, `HTTP ${strangeSetup.status}`);
    await php(`\\FluentCart\\App\\Models\\Order::query()->where('uuid', '${sOrder.id}')->first()->updateMeta('_headless_fluentcart_setup_intent', 'seti_givenToThisOrder'); echo json_encode(true);`);
    const setupReplay = await call('/checkout/confirm', { method: 'POST', body: { order: sOrder.id, key: sOrder.key, intent_id: 'seti_givenToThisOrder' } });
    check('confirming its own setup intent again reads the order back', setupReplay.status === 200 && setupReplay.json?.id === sOrder.id, `HTTP ${setupReplay.status}`);

    // A PaymentIntent made outside FluentCart's checkout (as an AI assistant's checkout would) pays the order.
    const cart3 = (await call('/cart/items', { method: 'POST', body: { id: seed.book.variations[0] } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token: cart3, body: { billing_email: 'agent@anypress.example', billing_full_name: 'Al Agent', billing_country: 'US', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '3 Main St', billing_postcode: '93701' } });
    const aOrder = (await call('/checkout', { method: 'POST', token: cart3, body: { payment_method: 'stripe' } })).json || {};
    const outside = (amount, id) => `$o = get_option('stripe-fake', []); $o['payment_intents/${id}'] = ['id' => '${id}', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => ${amount}, 'amount_received' => ${amount}, 'currency' => 'usd', 'payment_method' => 'pm_test', 'latest_charge' => ['id' => 'ch_${id}', 'object' => 'charge', 'status' => 'succeeded', 'paid' => true, 'amount' => ${amount}, 'amount_captured' => ${amount}, 'currency' => 'usd', 'payment_intent' => '${id}', 'payment_method_details' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]]]; update_option('stripe-fake', $o, false);`;
    const markPaid = (id) => php(`$order = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${aOrder.id}')->first(); $r = apply_filters('headless_fluentcart_mark_paid_by_stripe_intent', null, $order, '${id}'); echo json_encode(is_wp_error($r) ? ['error' => $r->get_error_code()] : ['status' => $r->payment_status]);`);
    const short = await php(`${outside(1000, 'pi_outsideShort')} echo json_encode(true);`).then(() => markPaid('pi_outsideShort'));
    check('an outside payment for less than the order is refused', short.error === 'headless_fluentcart_intent_mismatch', JSON.stringify(short));
    const used = await markPaid(intentId);
    check('a payment that already paid another order is refused', used.error === 'headless_fluentcart_intent_used', JSON.stringify(used));
    const good = await php(`${outside(1500, 'pi_outsideOk')} echo json_encode(true);`).then(() => markPaid('pi_outsideOk'));
    check('an outside payment for the order total marks it paid', good.status === 'paid', JSON.stringify(good));
    const fakeAfter = await php(`echo json_encode(get_option('stripe-fake', [])['payment_intents/${aOrder.payment?.intent_id}']['status'] ?? null);`);
    check('FluentCart\'s own PaymentIntent for that order is cancelled', fakeAfter === 'canceled', String(fakeAfter));
    // The buyer already paid FluentCart's own intent (its confirmation never arrived): an outside payment is refused.
    const cart4 = (await call('/cart/items', { method: 'POST', body: { id: seed.book.variations[0] } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token: cart4, body: { billing_email: 'twice@anypress.example', billing_full_name: 'Tw Ice', billing_country: 'US', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '4 Main St', billing_postcode: '93701' } });
    const tOrder = (await call('/checkout', { method: 'POST', token: cart4, body: { payment_method: 'stripe' } })).json || {};
    const twice = await php(`$o = get_option('stripe-fake', []); $o['payment_intents/${tOrder.payment?.intent_id}']['status'] = 'succeeded'; update_option('stripe-fake', $o, false); ${outside(1500, 'pi_outsideTwice')} $order = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${tOrder.id}')->first(); $r = apply_filters('headless_fluentcart_mark_paid_by_stripe_intent', null, $order, 'pi_outsideTwice'); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $order->id)->first(); echo json_encode(['error' => is_wp_error($r) ? $r->get_error_code() : null, 'kept' => $t->vendor_charge_id]);`);
    check('an outside payment is refused when FluentCart\'s own one already went through', twice.error === 'headless_fluentcart_paid_twice' && twice.kept === tOrder.payment?.intent_id, JSON.stringify(twice));

    // Webhooks: run the waiting ones (Action Scheduler would, in the background), the first is refused and tried again.
    const runWebhooks = () => php(`$ran = 0; foreach (as_get_scheduled_actions(['hook' => 'headless_fluentcart_send_webhook', 'status' => 'pending', 'per_page' => 50], 'ids') as $id) { \\ActionScheduler::runner()->process_action($id); $ran++; } echo json_encode($ran);`);
    const firstRun = await runWebhooks();
    const secondRun = await runWebhooks();
    const sent = await php(`echo json_encode(get_option('webhook-calls', []));`);
    check('webhooks were sent in the background', firstRun > 0 && asList(sent).length > 0, `${firstRun} then ${secondRun} run, ${asList(sent).length} sent`);
    check('a refused webhook is tried again with the same delivery id', asList(sent)[0]?.answered === 500 && asList(sent).slice(1).some((c) => c.headers['Headless-FluentCart-Delivery'] === asList(sent)[0].headers['Headless-FluentCart-Delivery']), JSON.stringify(asList(sent).map((c) => [c.headers['Headless-FluentCart-Event'], c.answered])));
    const { createHmac } = await import('node:crypto');
    const signed = asList(sent).every((c) => {
        const [, time, mac] = /^t=(\d+),v1=([a-f0-9]{64})$/.exec(c.headers['Headless-FluentCart-Signature'] || '') || [];
        return mac && createHmac('sha256', 'test-secret').update(`${time}.${c.body}`).digest('hex') === mac;
    });
    check('every webhook is signed with the secret', signed);
    const events = asList(sent).filter((c) => c.answered === 200).map((c) => JSON.parse(c.body));
    const typesFor = (id) => events.filter((e) => e.data?.order?.id === id).map((e) => e.type);
    check('the Cash on Delivery order sent order.created', typesFor(order.id).includes('order.created') && !typesFor(order.id).includes('order.paid'), JSON.stringify(typesFor(order.id)));
    check('the Stripe order sent order.created and order.paid', ['order.created', 'order.paid'].every((t) => typesFor(sOrder.id).includes(t)), JSON.stringify(typesFor(sOrder.id)));
    const paidEvent = events.find((e) => e.type === 'order.paid' && e.data?.order?.id === sOrder.id);
    check('order.paid carries the paid order', paidEvent?.data?.order?.paid === true && paidEvent.data.order.totals?.total === 1500, JSON.stringify(paidEvent?.data?.order?.totals));
    check('the outside-paid order sent order.paid', typesFor(aOrder.id).includes('order.paid'), JSON.stringify(typesFor(aOrder.id)));

    // A subscription with a 7-day free trial: FluentCart makes the Stripe subscription, the browser confirms its setup
    // intent, and a second confirm of the same setup intent reads the order back as FluentCart recorded it.
    const club = await php(`
        wp_set_current_user(1);
        $product = \\FluentCart\\App\\Models\\Product::query()->create(['post_title' => 'Bread Club', 'post_excerpt' => 'A loaf every month.', 'post_content' => '<p>A loaf every month.</p>', 'post_status' => 'publish', 'post_type' => 'fluent-products', 'post_name' => 'bread-club']);
        $info = ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'trial_days' => 7, 'times' => 0, 'manage_setup_fee' => 'no', 'signup_fee' => 0, 'signup_fee_name' => ''];
        $variant = $product->variants()->create(['variation_title' => 'Monthly', 'item_price' => 1000, 'compare_price' => 0, 'stock_status' => 'in-stock', 'payment_type' => 'subscription', 'fulfillment_type' => 'digital', 'manage_stock' => 0, 'total_stock' => 100, 'available' => 100, 'serial_index' => 1, 'item_status' => 'active', 'other_info' => $info]);
        $product->detail()->create(['post_id' => $product->ID, 'fulfillment_type' => 'digital', 'variation_type' => 'simple', 'manage_stock' => 0, 'stock_availability' => 'in-stock', 'min_price' => 1000, 'max_price' => 1000, 'default_variation_id' => $variant->id]);
        $o = get_option('stripe-fake', []); $o['payment_methods/pm_trial'] = ['id' => 'pm_trial', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030], 'customer' => null, 'livemode' => false]; update_option('stripe-fake', $o, false);
        echo json_encode(['variation' => $variant->id]);`);
    const cart5 = (await call('/cart/items', { method: 'POST', body: { id: club.variation } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token: cart5, body: { billing_email: 'member@anypress.example', billing_full_name: 'Mo Member', billing_country: 'US', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '5 Main St', billing_postcode: '93701' } });
    const trialPlaced = await call('/checkout', { method: 'POST', token: cart5, body: { payment_method: 'stripe' } });
    const trial = trialPlaced.json || {};
    const setupId = trial.payment?.intent_id || '';
    check('a free trial answers with a setup intent to confirm', trialPlaced.status === 201 && trial.payment?.type === 'stripe' && trial.payment?.intent_type === 'setup' && /^seti_/.test(setupId), `HTTP ${trialPlaced.status} ${JSON.stringify(trial.payment || trial)}`);
    const trialEarly = await call('/checkout/confirm', { method: 'POST', body: { order: trial.id, key: trial.key, intent_id: setupId } });
    check('confirming before the card is saved is refused', trialEarly.status === 402, `HTTP ${trialEarly.status} ${trialEarly.json?.message || ''}`);
    await php(`$o = get_option('stripe-fake', []); $o['setup_intents/${setupId}'] = array_merge($o['setup_intents/${setupId}'] ?? [], ['status' => 'succeeded', 'payment_method' => 'pm_trial']); update_option('stripe-fake', $o, false); echo json_encode(true);`);
    const trialOk = await call('/checkout/confirm', { method: 'POST', body: { order: trial.id, key: trial.key, intent_id: setupId } });
    const trialState = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${trial.id}')->first(); $s = \\FluentCart\\App\\Models\\Subscription::query()->where('parent_order_id', $o->id)->first(); echo json_encode(['payment' => $o->payment_status, 'subscription' => $s ? $s->status : null, 'stripe' => $s ? $s->vendor_subscription_id : null, 'trx' => \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->count()]);`);
    check('confirming the saved card starts the trial', trialOk.status === 200 && trialState.subscription === 'trialing' && /^sub_test/.test(trialState.stripe || ''), `HTTP ${trialOk.status} ${trialOk.json?.message || ''} ${JSON.stringify(trialState)}`);
    const trialAgain = await call('/checkout/confirm', { method: 'POST', body: { order: trial.id, key: trial.key, intent_id: setupId } });
    const trialAfter = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${trial.id}')->first(); echo json_encode(['payment' => $o->payment_status, 'trx' => \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->count()]);`);
    check('confirming the setup intent again reads the order back as FluentCart has it', trialAgain.status === 200 && trialAgain.json?.id === trial.id && trialAgain.json?.paid === trialOk.json?.paid && trialAfter.trx === trialState.trx && trialAfter.payment === trialState.payment, `HTTP ${trialAgain.status} paid ${trialAgain.json?.paid} vs ${trialOk.json?.paid}, ${JSON.stringify(trialAfter)}`);
    const otherSetup = await call('/checkout/confirm', { method: 'POST', body: { order: trial.id, key: trial.key, intent_id: 'seti_someoneElse' } });
    check('another setup intent on the trial order is 404', otherSetup.status === 404, `HTTP ${otherSetup.status}`);

    // PayPal, a one-time order: FluentCart makes the PayPal order, the buyer approves it in PayPal's buttons, and the
    // confirm call has FluentCart take the money and record it.
    const ppFake = (key) => php(`echo json_encode(get_option('paypal-fake', [])['${key}'] ?? null);`);
    const ppSet = (key, fields) => php(`$o = get_option('paypal-fake', []); $o['${key}'] = array_merge($o['${key}'] ?? [], json_decode('${JSON.stringify(fields)}', true)); update_option('paypal-fake', $o, false); echo json_encode(true);`);
    const ppOffer = asList(offered.json?.payment_methods).find((m) => m.id === 'paypal');
    check('checkout offers PayPal with the shop\'s client id', ppOffer?.client_id === 'pp_client_playground', JSON.stringify(ppOffer));
    const ppCart = (await call('/cart/items', { method: 'POST', body: { id: seed.book.variations[0] } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token: ppCart, body: { billing_email: 'paypal@anypress.example', billing_full_name: 'Pat Pal', billing_country: 'US', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '6 Main St', billing_postcode: '93701' } });
    const ppPlaced = await call('/checkout', { method: 'POST', token: ppCart, body: { payment_method: 'paypal' } });
    const pOrder = ppPlaced.json || {};
    const ppId = pOrder.payment?.paypal_order_id || '';
    check('a PayPal order answers with the PayPal order for the buttons', ppPlaced.status === 201 && pOrder.payment?.type === 'paypal' && pOrder.payment.flow === 'order' && /^PPORDER\d+$/.test(ppId) && pOrder.payment.client_id === 'pp_client_playground' && /[?&]currency=USD/.test(pOrder.payment.sdk_url || '') && /[?&]intent=capture/.test(pOrder.payment.sdk_url || ''), `HTTP ${ppPlaced.status} ${JSON.stringify(pOrder.payment || pOrder)}`);
    const ppMade = await ppFake(`v2/checkout/orders/${ppId}`);
    check('the PayPal order is for the order total and names its payment', ppMade?.purchase_units?.[0]?.amount?.value === '15.00' && ppMade.purchase_units[0].amount.currency_code === 'USD' && Boolean(ppMade.purchase_units[0].reference_id), JSON.stringify(ppMade?.purchase_units?.[0]?.amount));
    const ppLost = await call('/checkout/order', { token: ppCart });
    check('a lost PayPal checkout answer gives the same PayPal order back', ppLost.status === 200 && ppLost.json?.payment?.type === 'paypal' && ppLost.json.payment.paypal_order_id === ppId, JSON.stringify(ppLost.json?.payment));
    const ppEarly = await call('/checkout/confirm', { method: 'POST', body: { order: pOrder.id, key: pOrder.key, paypal_order_id: ppId } });
    check('confirming before the buyer approved in PayPal is refused', ppEarly.status === 402 && pOrder.paid === false, `HTTP ${ppEarly.status} ${ppEarly.json?.message || ''}`);
    const ppNoId = await call('/checkout/confirm', { method: 'POST', body: { order: pOrder.id, key: pOrder.key } });
    check('confirming a PayPal order without a PayPal id is refused', ppNoId.status === 400, `HTTP ${ppNoId.status}`);
    await ppSet(`v2/checkout/orders/${ppId}`, { status: 'APPROVED' });
    const ppForeign = await call('/checkout/confirm', { method: 'POST', body: { order: order.id, key: order.key, paypal_order_id: ppId } });
    check('another order cannot use this PayPal approval', ppForeign.status !== 200 && ppForeign.json?.paid !== true, `HTTP ${ppForeign.status}`);
    const ppOk = await call('/checkout/confirm', { method: 'POST', body: { order: pOrder.id, key: pOrder.key, paypal_order_id: ppId } });
    const ppState = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${pOrder.id}')->first(); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->where('status', 'succeeded')->get(); echo json_encode(['paid' => $o->payment_status, 'charges' => $t->pluck('vendor_charge_id')->all(), 'total' => (int) $o->total_paid]);`);
    check('after the buyer approves, confirming takes the money and marks the order paid', ppOk.status === 200 && ppOk.json?.paid === true && ppState.paid === 'paid' && ppState.charges.length === 1 && ppState.charges[0] === `CAPTURE${ppId}` && ppState.total === 1500, `HTTP ${ppOk.status} ${ppOk.json?.message || ''} ${JSON.stringify(ppState)}`);
    const ppCaptures = asList(await php(`echo json_encode(get_option('paypal-calls', []));`)).filter((c) => c === `POST v2/checkout/orders/${ppId}/capture`);
    const ppAgain = await call('/checkout/confirm', { method: 'POST', body: { order: pOrder.id, key: pOrder.key, paypal_order_id: ppId } });
    const ppCount = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${pOrder.id}')->first(); echo json_encode(\\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->where('status', 'succeeded')->count());`);
    check('confirming twice records the PayPal payment once', ppAgain.status === 200 && ppAgain.json?.paid === true && ppCount === 1 && ppCaptures.length === 1, `HTTP ${ppAgain.status}, ${ppCount} payments, ${ppCaptures.length} captures`);
    const ppBad = await call('/checkout/confirm', { method: 'POST', body: { order: pOrder.id, key: pOrder.key, paypal_order_id: '<script>' } });
    check('a PayPal id that is not one is refused', ppBad.status === 400, `HTTP ${ppBad.status}`);

    // A PayPal subscription on the Bread Club's 7-day trial: FluentCart makes the PayPal plan, the buyer starts the
    // subscription in PayPal's buttons with the order's custom_id, and confirming ties it to the order.
    const ppSubCart = (await call('/cart/items', { method: 'POST', body: { id: club.variation } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token: ppSubCart, body: { billing_email: 'palmember@anypress.example', billing_full_name: 'Pam Member', billing_country: 'US', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '7 Main St', billing_postcode: '93701' } });
    const ppSubPlaced = await call('/checkout', { method: 'POST', token: ppSubCart, body: { payment_method: 'paypal' } });
    const psOrder = ppSubPlaced.json || {};
    const plan = psOrder.payment?.plan_id || '';
    check('a PayPal subscription answers with the plan and the custom_id for the buttons', ppSubPlaced.status === 201 && psOrder.payment?.flow === 'subscription' && /^P-PLAN\d+$/.test(plan) && /^[a-f0-9]{32}$/.test(psOrder.payment.custom_id || '') && /[?&]intent=subscription/.test(psOrder.payment.sdk_url || '') && /[?&]vault=true/.test(psOrder.payment.sdk_url || ''), `HTTP ${ppSubPlaced.status} ${JSON.stringify(psOrder.payment || psOrder)}`);
    const ppPlan = await ppFake(`v1/billing/plans/${plan}`);
    check('the PayPal plan has the 7-day trial and 10.00 a month', asList(ppPlan?.billing_cycles).some((c) => c.tenure_type === 'TRIAL') && asList(ppPlan?.billing_cycles).some((c) => c.tenure_type === 'REGULAR' && c.pricing_scheme?.fixed_price?.value === '10.00' && c.frequency?.interval_unit === 'MONTH'), JSON.stringify(ppPlan?.billing_cycles));
    const ppSubLost = await call('/checkout/order', { token: ppSubCart });
    check('a lost PayPal subscription answer gives the same plan back', ppSubLost.json?.payment?.plan_id === plan && ppSubLost.json.payment.custom_id === psOrder.payment?.custom_id, JSON.stringify(ppSubLost.json?.payment));
    const subFields = (customId) => ({ id: 'I-PLAYGROUND1', status: 'ACTIVE', plan_id: plan, custom_id: customId, subscriber: { payer_id: 'PAYERPLAYGROUND', email_address: 'palmember@paypal.example' }, start_time: new Date().toISOString(), billing_info: { next_billing_time: new Date(Date.now() + 7 * 864e5).toISOString(), cycle_executions: [{ tenure_type: 'TRIAL', sequence: 1, cycles_completed: 0 }] } });
    await ppSet('v1/billing/subscriptions/I-PLAYGROUND1', subFields('someone-elses-subscription'));
    const ppSubWrong = await call('/checkout/confirm', { method: 'POST', body: { order: psOrder.id, key: psOrder.key, paypal_subscription_id: 'I-PLAYGROUND1' } });
    check('a PayPal subscription made for another order is refused', ppSubWrong.status === 402, `HTTP ${ppSubWrong.status} ${ppSubWrong.json?.message || ''}`);
    await ppSet('v1/billing/subscriptions/I-PLAYGROUND1', subFields(psOrder.payment?.custom_id));
    const ppSubOk = await call('/checkout/confirm', { method: 'POST', body: { order: psOrder.id, key: psOrder.key, paypal_subscription_id: 'I-PLAYGROUND1' } });
    const ppSubState = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${psOrder.id}')->first(); $s = \\FluentCart\\App\\Models\\Subscription::query()->where('parent_order_id', $o->id)->first(); echo json_encode(['subscription' => $s ? $s->status : null, 'paypal' => $s ? $s->vendor_subscription_id : null, 'method' => $s ? $s->current_payment_method : null]);`);
    check('confirming the approved PayPal subscription starts the trial', ppSubOk.status === 200 && ['trialing', 'active'].includes(ppSubState.subscription) && ppSubState.paypal === 'I-PLAYGROUND1', `HTTP ${ppSubOk.status} ${ppSubOk.json?.message || ''} ${JSON.stringify(ppSubState)}`);

    // A free trial where the shop bills renewals itself (FluentCart's store-managed mode with automatic charges): the
    // buyer's PayPal is saved through a setup token, and only the token this order was given confirms it.
    await php(`$s = get_option('fluent_cart_store_settings', []); $s['subscription_management_mode'] = 'store_managed'; $s['subscription_system_charge'] = 'yes'; update_option('fluent_cart_store_settings', $s); echo json_encode(true);`);
    const ppSaveCart = (await call('/cart/items', { method: 'POST', body: { id: club.variation } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token: ppSaveCart, body: { billing_email: 'palsaver@anypress.example', billing_full_name: 'Sam Saver', billing_country: 'US', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '8 Main St', billing_postcode: '93701' } });
    const ppSavePlaced = await call('/checkout', { method: 'POST', token: ppSaveCart, body: { payment_method: 'paypal' } });
    const pvOrder = ppSavePlaced.json || {};
    const setupToken = pvOrder.payment?.setup_token_id || '';
    check('a store-billed free trial answers with a PayPal setup token and a user id token', ppSavePlaced.status === 201 && pvOrder.payment?.flow === 'setup' && /^SETUPTOKEN\d+$/.test(setupToken) && pvOrder.payment.user_id_token === 'id_token_playground', `HTTP ${ppSavePlaced.status} ${JSON.stringify(pvOrder.payment || pvOrder)}`);
    const ppSaveEarly = await call('/checkout/confirm', { method: 'POST', body: { order: pvOrder.id, key: pvOrder.key, paypal_setup_token: setupToken } });
    check('confirming before the buyer approved saving PayPal is refused', ppSaveEarly.status === 402, `HTTP ${ppSaveEarly.status} ${ppSaveEarly.json?.message || ''}`);
    await ppSet(`v3/vault/setup-tokens/${setupToken}`, { status: 'APPROVED' });
    const ppSaveOther = await call('/checkout/confirm', { method: 'POST', body: { order: pvOrder.id, key: pvOrder.key, paypal_setup_token: 'SETUPTOKEN999' } });
    check('a setup token this order was not given is refused', ppSaveOther.status === 402, `HTTP ${ppSaveOther.status}`);
    const ppSaveOk = await call('/checkout/confirm', { method: 'POST', body: { order: pvOrder.id, key: pvOrder.key, paypal_setup_token: setupToken } });
    const ppSaveState = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${pvOrder.id}')->first(); $s = \\FluentCart\\App\\Models\\Subscription::query()->where('parent_order_id', $o->id)->first(); echo json_encode(['subscription' => $s ? $s->status : null, 'collection' => $s ? $s->collection_method : null, 'saved' => $s ? ($s->getMeta('active_payment_method', [])['vendor_method_id'] ?? null) : null]);`);
    check('confirming saves the buyer\'s PayPal and starts the trial the shop bills', ppSaveOk.status === 200 && ppSaveState.collection === 'system' && ppSaveState.saved === `PAYMENTTOKEN${setupToken}` && ['trialing', 'active'].includes(ppSaveState.subscription), `HTTP ${ppSaveOk.status} ${ppSaveOk.json?.message || ''} ${JSON.stringify(ppSaveState)}`);
    await php(`$s = get_option('fluent_cart_store_settings', []); unset($s['subscription_management_mode'], $s['subscription_system_charge']); update_option('fluent_cart_store_settings', $s); echo json_encode(true);`);

    // Stripe Managed Payments (FluentCart's free add-on, Stripe as the seller of record): offered for a digital cart
    // only, the order answers with Stripe's own checkout page, and the add-on's own code confirms what Stripe took.
    // It is turned on only here: where it is offered, the add-on takes plain Stripe's place, as on FluentCart's own checkout.
    const smActive = (on) => php(`$s = fluent_cart_get_option('fluent_cart_payment_settings_stripe_managed_payments', []); $s['is_active'] = '${on ? 'yes' : 'no'}'; fluent_cart_update_option('fluent_cart_payment_settings_stripe_managed_payments', $s); echo json_encode(true);`);
    await smActive(true);
    const smCart = (await call('/cart/items', { method: 'POST', body: { id: seed.book.variations[0] } })).headers.get('cart-token');
    await call('/cart/customer', { method: 'PATCH', token: smCart, body: { billing_email: 'managed@anypress.example', billing_full_name: 'Morgan Record', billing_country: 'US', billing_state: 'WA', billing_city: 'Seattle', billing_address_1: '7 Pike St', billing_postcode: '98101' } });
    const smOffered = asList((await call('/checkout', { token: smCart })).json?.payment_methods).map((m) => m.id);
    const shipCart = (await call('/cart/items', { method: 'POST', body: { id: seed.loaf.variations[0] } })).headers.get('cart-token');
    const smPhysical = asList((await call('/checkout', { token: shipCart })).json?.payment_methods).map((m) => m.id);
    check('Stripe Managed Payments is offered for a digital cart in plain Stripe\'s place, and not for one that ships', smOffered.includes('stripe_managed_payments') && !smOffered.includes('stripe') && !smPhysical.includes('stripe_managed_payments') && smPhysical.includes('stripe'), `digital ${smOffered.join(',')}; shipped ${smPhysical.join(',')}`);
    const smPlaced = await call('/checkout', { method: 'POST', token: smCart, body: { payment_method: 'stripe_managed_payments' } });
    const smOrder = smPlaced.json || {};
    const smUrl = smOrder.payment?.url || '';
    const smSession = smUrl.split('/').pop();
    check('a Stripe Managed Payments order answers with Stripe\'s own checkout page', smPlaced.status === 201 && smOrder.payment?.type === 'redirect' && /^https:\/\/checkout\.stripe\.com\/c\/pay\/cs_test\d+$/.test(smUrl), `HTTP ${smPlaced.status} ${JSON.stringify(smOrder.payment || smOrder)}`);
    const smMade = await php(`echo json_encode(get_option('stripe-fake', [])['checkout/sessions/${smSession}'] ?? null);`);
    check('the checkout session is for the order and its total, as a one-time payment', smMade?.metadata?.fct_ref_id === smOrder.id && smMade.amount_total === 1500 && smMade.mode === 'payment', JSON.stringify({ ref: smMade?.metadata?.fct_ref_id, total: smMade?.amount_total, mode: smMade?.mode }));
    const smLost = await call('/checkout/order', { token: smCart });
    check('a lost answer gives the same Stripe checkout page back while it is open', smLost.status === 200 && smLost.json?.payment?.type === 'redirect' && smLost.json.payment.url === smUrl, JSON.stringify(smLost.json?.payment));
    const smEarly = await call('/checkout/confirm', { method: 'POST', body: { order: smOrder.id, key: smOrder.key } });
    check('confirming before the shopper paid on Stripe\'s page is refused', smEarly.status === 402 && smEarly.json?.code === 'headless_fluentcart_payment_not_confirmed', `HTTP ${smEarly.status} ${smEarly.json?.code || ''}`);
    // The shopper pays on Stripe's page: played by the stand-in, which marks the session paid.
    await php(`$o = get_option('stripe-fake', []); $k = 'checkout/sessions/${smSession}'; $o[$k] = array_merge($o[$k], ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => ['id' => 'pi_managed1', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 1500, 'currency' => 'usd', 'latest_charge' => ['id' => 'ch_managed1', 'object' => 'charge', 'status' => 'succeeded', 'paid' => true, 'amount' => 1500, 'currency' => 'usd', 'created' => time(), 'livemode' => false, 'payment_method_details' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']]]]]); update_option('stripe-fake', $o, false); echo json_encode(true);`);
    const smOk = await call('/checkout/confirm', { method: 'POST', body: { order: smOrder.id, key: smOrder.key } });
    const smAgain = await call('/checkout/confirm', { method: 'POST', body: { order: smOrder.id, key: smOrder.key } });
    const smState = await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${smOrder.id}')->first(); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->where('status', 'succeeded')->get(); echo json_encode(['paid' => $o->payment_status, 'method' => $o->payment_method, 'charges' => $t->pluck('vendor_charge_id')->all()]);`);
    check('after the shopper pays, confirming records the payment once', smOk.status === 200 && smOk.json?.paid === true && smAgain.status === 200 && smState.paid === 'paid' && smState.method === 'stripe_managed_payments' && smState.charges.length === 1 && smState.charges[0] === 'pi_managed1', `HTTP ${smOk.status}/${smAgain.status} ${smOk.json?.message || ''} ${JSON.stringify(smState)}`);
    const smPaidStep = await call('/checkout/order', { token: smCart });
    check('a paid order sends no one to Stripe again', smPaidStep.json?.payment?.type === 'none' || smPaidStep.status === 404, `HTTP ${smPaidStep.status} ${JSON.stringify(smPaidStep.json?.payment)}`);
    await smActive(false);

    // Customer accounts: a customer token from a password or an emailed code, then FluentCart's own portal answers.
    const mails = () => php(`echo json_encode(get_option('mail-calls', []));`);
    const codeFor = async (email) => [...(await mails())].reverse().find((m) => m.to === email)?.message?.match(/\b(\d{6})\b/)?.[1] || '';
    const asCustomer = (path, token) => fetch(`${base}/wp-json/headless-fluentcart/v1${path}`, { headers: { Accept: 'application/json', ...(token ? { 'Customer-Token': token } : {}) } }).then(async (r) => ({ status: r.status, headers: r.headers, json: await r.json().catch(() => null) }));
    const signIn = (body) => call('/customer/sign-in', { method: 'POST', body });
    const nobody = await asCustomer('/customer/orders');
    check('account routes need a customer token', nobody.status === 401 && nobody.json?.code === 'headless_fluentcart_not_signed_in', `HTTP ${nobody.status}`);
    await php(`$u = get_user_by('email', 'buyer@anypress.example'); $id = $u ? $u->ID : wp_insert_user(['user_login' => 'buyer', 'user_email' => 'buyer@anypress.example', 'user_pass' => wp_generate_password(), 'role' => 'subscriber']); wp_set_password('Bread-and-butter-42', $id); echo json_encode(['id' => $id, 'had' => (bool) $u]);`);
    const wrongSignIn = await signIn({ email: 'buyer@anypress.example', password: 'wrong' });
    check('a wrong password is refused', wrongSignIn.status === 401 && wrongSignIn.json?.code === 'headless_fluentcart_sign_in_failed', `HTTP ${wrongSignIn.status}`);
    const firstSignIn = await signIn({ email: 'buyer@anypress.example', password: 'Bread-and-butter-42' });
    const buyerToken = firstSignIn.json?.token || '';
    check('the right password answers a customer token', firstSignIn.status === 200 && /^\d+\.[0-9a-f]{64}$/.test(buyerToken) && firstSignIn.json?.expires_in > 0 && (firstSignIn.headers.get('cache-control') || '').includes('no-store'), `HTTP ${firstSignIn.status}`);
    const buyerOrders = await asCustomer('/customer/orders', buyerToken);
    const buyerUuids = asList(buyerOrders.json?.orders?.data).map((o) => o.uuid);
    check('the customer sees their own orders', buyerOrders.status === 200 && buyerUuids.includes(sOrder.id) && !buyerUuids.includes(order.id), `HTTP ${buyerOrders.status} ${JSON.stringify(buyerUuids)}`);
    const buyerOrder = await asCustomer(`/customer/orders/${sOrder.id}`, buyerToken);
    check('one order reads with its items', buyerOrder.status === 200 && buyerOrder.json?.order?.uuid === sOrder.id && asList(buyerOrder.json?.order?.order_items).length === 1, `HTTP ${buyerOrder.status} ${JSON.stringify(Object.keys(buyerOrder.json?.order || buyerOrder.json || {}))}`);
    const notTheirs = await asCustomer(`/customer/orders/${order.id}`, buyerToken);
    check('another customer\'s order is not shown', notTheirs.status !== 200 && !notTheirs.json?.order, `HTTP ${notTheirs.status}`);
    const profile = await asCustomer('/customer', buyerToken);
    check('the profile is the signed-in customer', profile.status === 200 && JSON.stringify(profile.json).includes('buyer@anypress.example'), `HTTP ${profile.status}`);

    // The rest of FluentCart's portal: downloads, the profile, saved addresses and product reviews.
    const asWrite = (path, token, body = {}, method = 'POST') => fetch(`${base}/wp-json/headless-fluentcart/v1${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { 'Customer-Token': token } : {}) }, body: JSON.stringify(body) }).then(async (r) => ({ status: r.status, headers: r.headers, json: await r.json().catch(() => null) }));
    await php(`\\FluentCart\\App\\Models\\ProductDownload::query()->create(['post_id' => ${seed.book.id}, 'product_variation_id' => [], 'download_identifier' => wp_generate_uuid4(), 'title' => 'Recipe Book PDF', 'type' => 'pdf', 'driver' => 'local', 'file_name' => 'recipe-book.pdf', 'file_path' => 'recipe-book.pdf', 'file_url' => '', 'file_size' => 2048, 'settings' => [], 'serial' => 1]); echo json_encode(true);`);
    const downloads = await asCustomer('/customer/downloads', buyerToken);
    const downloadsText = JSON.stringify(downloads.json || {});
    check('the customer\'s downloads list the file they bought, with a signed link', downloads.status === 200 && downloadsText.includes('Recipe Book PDF') && /fluent-cart=download/.test(downloadsText.replace(/\\\//g, '/')), `HTTP ${downloads.status} ${downloadsText.slice(0, 300)}`);
    const noDownloads = await asCustomer('/customer/downloads');
    check('downloads need a customer token', noDownloads.status === 401, `HTTP ${noDownloads.status}`);

    const renamed = await asWrite('/customer', buyerToken, { first_name: 'Bonnie', last_name: 'Buyer', email: 'someone-else@anypress.example' }, 'PATCH');
    const renamedRow = await php(`$c = \\FluentCart\\App\\Models\\Customer::query()->where('email', 'buyer@anypress.example')->first(); echo json_encode(['first' => $c ? $c->first_name : null, 'last' => $c ? $c->last_name : null, 'moved' => (bool) \\FluentCart\\App\\Models\\Customer::query()->where('email', 'someone-else@anypress.example')->first()]);`);
    check('the profile takes a new name but keeps the account\'s email', renamed.status === 200 && renamedRow.first === 'Bonnie' && renamedRow.last === 'Buyer' && renamedRow.moved === false, `HTTP ${renamed.status} ${JSON.stringify(renamed.json)} ${JSON.stringify(renamedRow)}`);
    const address = { type: 'shipping', label: 'Home', name: 'Bonnie Buyer', address_1: '9 Oak Ave', city: 'Fresno', state: 'CA', postcode: '93702', country: 'US' };
    const addedAddress = await asWrite('/customer/addresses', buyerToken, address);
    const addressIds = async () => php(`$c = \\FluentCart\\App\\Models\\Customer::query()->where('email', 'buyer@anypress.example')->first(); echo json_encode(\\FluentCart\\App\\Models\\CustomerAddresses::query()->where('customer_id', $c->id)->where('type', 'shipping')->get(['id', 'address_1', 'is_primary', 'label'])->toArray());`);
    const saved = (await addressIds()).find((a) => a.address_1 === '9 Oak Ave');
    check('a new shipping address is saved to the customer', addedAddress.status === 200 && !!saved, `HTTP ${addedAddress.status} ${JSON.stringify(addedAddress.json)}`);
    const edited = await asWrite(`/customer/addresses/${saved?.id}`, buyerToken, { ...address, address_1: '10 Oak Ave' }, 'PUT');
    check('an address can be changed', edited.status === 200 && (await addressIds()).some((a) => a.id === saved?.id && a.address_1 === '10 Oak Ave'), `HTTP ${edited.status} ${JSON.stringify(edited.json)}`);
    const second = await asWrite('/customer/addresses', buyerToken, { ...address, label: 'Work', address_1: '1 Work Rd' });
    const work = (await addressIds()).find((a) => a.address_1 === '1 Work Rd');
    const primary = await asWrite(`/customer/addresses/${work?.id}/primary`, buyerToken, { type: 'shipping' });
    check('another address can be made the primary one', second.status === 200 && primary.status === 200 && (await addressIds()).some((a) => a.id === work?.id && Number(a.is_primary) === 1), `HTTP ${second.status}/${primary.status} ${JSON.stringify(primary.json)}`);
    const strangerEdit = await asWrite(`/customer/addresses/${saved?.id}`, '', { ...address, address_1: 'Hijacked' }, 'PUT');
    check('changing an address needs a customer token', strangerEdit.status === 401 && !(await addressIds()).some((a) => a.address_1 === 'Hijacked'), `HTTP ${strangerEdit.status}`);
    const removed = await asWrite(`/customer/addresses/${saved?.id}`, buyerToken, {}, 'DELETE');
    check('an address can be deleted', removed.status === 200 && !(await addressIds()).some((a) => a.id === saved?.id), `HTTP ${removed.status} ${JSON.stringify(removed.json)}`);

    const guestReview = await asWrite(`/products/${seed.book.slug}/reviews`, '', { rating: 5, content: 'Never bought it.', reviewer_name: 'Guest', reviewer_email: 'guest@anypress.example' });
    check('with FluentCart\'s default "verified buyers" setting, a guest may not review', guestReview.status === 403, `HTTP ${guestReview.status} ${JSON.stringify(guestReview.json)}`);
    const review = await asWrite(`/products/${seed.book.slug}/reviews`, buyerToken, { rating: 4, title: 'Good bread', content: 'The sourdough starter page is the best part.' });
    const reviewRow = await php(`$r = \\FluentCart\\App\\Models\\ProductReview::query()->where('post_id', ${seed.book.id})->latest('id')->first(); if ($r) { $r->status = 'approved'; $r->save(); } echo json_encode($r ? ['rating' => (int) $r->rating, 'verified' => (int) $r->is_verified, 'email' => $r->reviewer_email, 'user' => (int) $r->user_id] : null);`);
    check('a customer who bought it reviews it as a verified buyer', review.status === 200 && reviewRow?.rating === 4 && reviewRow?.verified === 1, `HTTP ${review.status} ${JSON.stringify(review.json)} ${JSON.stringify(reviewRow)}`);
    const reviews = await call(`/products/${seed.book.id}/reviews`);
    // FluentCart keeps each product's rating summary in its product details and fills it in with MySQL's
    // JSON_MERGE_PATCH, which Playground's SQLite does not have. Show that answer, then write the summary as
    // FluentCart would on MySQL and read it through the route.
    const unseeded = await call(`/products/${seed.book.slug}/reviews/summary`);
    console.log(`  (on SQLite, FluentCart's own summary update answers HTTP ${unseeded.status}: ${String(unseeded.json?.message || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300)})`);
    await php(`$d = \\FluentCart\\App\\Models\\ProductDetail::query()->where('post_id', ${seed.book.id})->first(); $info = (array) ($d->other_info ?: []); $info['rating_breakdown'] = [5 => 0, 4 => 1, 3 => 0, 2 => 0, 1 => 0]; $info['review_count'] = 1; $info['average_rating'] = 4; $d->other_info = $info; $d->save(); echo json_encode(true);`);
    const summary = await call(`/products/${seed.book.slug}/reviews/summary`);
    check('reviews read back as data, without FluentCart\'s page HTML', reviews.status === 200 && JSON.stringify(reviews.json).includes('sourdough starter') && !('reviews_html' in (reviews.json || {})), `HTTP ${reviews.status} ${JSON.stringify(Object.keys(reviews.json || {}))}`);
    check('the rating summary counts the review', summary.status === 200 && summary.json?.summary?.total === 1 && Number(summary.json?.summary?.average) === 4 && !('stars_html' in (summary.json || {})), `HTTP ${summary.status} ${JSON.stringify(summary.json).slice(0, 300)}`);
    const noProduct = await call('/products/no-such-product/reviews');
    check('reviews of a product that is not there are 404', noProduct.status === 404 && noProduct.json?.code === 'headless_fluentcart_product_not_found', `HTTP ${noProduct.status}`);

    const codeSent = await signIn({ email: 'shopper@anypress.example' });
    const shopperCode = await codeFor('shopper@anypress.example');
    check('email alone sends a 6-digit code to a guest buyer', codeSent.status === 202 && codeSent.json?.sent === true && /^\d{6}$/.test(shopperCode), `HTTP ${codeSent.status} code ${shopperCode ? 'sent' : 'missing'}`);
    const before = (await mails()).length;
    const unknown = await signIn({ email: 'nobody@anypress.example' });
    check('an unknown email gets the same answer and no email', unknown.status === 202 && unknown.json?.sent === true && (await mails()).length === before, `HTTP ${unknown.status}`);
    const wrongCode = await signIn({ email: 'shopper@anypress.example', code: shopperCode === '000000' ? '111111' : '000000' });
    check('a wrong code is refused', wrongCode.status === 401, `HTTP ${wrongCode.status}`);
    const byCode = await signIn({ email: 'shopper@anypress.example', code: shopperCode });
    const shopperToken = byCode.json?.token || '';
    const shopperOrders = await asCustomer('/customer/orders', shopperToken);
    check('the code signs the guest in, and their guest order is theirs', byCode.status === 200 && shopperOrders.status === 200 && asList(shopperOrders.json?.orders?.data).some((o) => o.uuid === order.id), `HTTP ${byCode.status}/${shopperOrders.status} ${byCode.json?.message || ''}`);
    const reused = await signIn({ email: 'shopper@anypress.example', code: shopperCode });
    check('a code works once', reused.status === 401, `HTTP ${reused.status}`);
    const usedUp = await php(`\\HeadlessFluentCart\\Customer\\SignIn::sendCode('buyer@anypress.example'); $m = (array) get_option('mail-calls', []); $last = end($m); preg_match('/\\b(\\d{6})\\b/', $last['message'], $c); $wrong = $c[1] === '000000' ? '111111' : '000000'; for ($i = 0; $i < 5; $i++) { \\HeadlessFluentCart\\Customer\\SignIn::withCode('buyer@anypress.example', $wrong); } echo json_encode(is_wp_error(\\HeadlessFluentCart\\Customer\\SignIn::withCode('buyer@anypress.example', $c[1])));`);
    check('five wrong codes use the code up', usedUp === true, JSON.stringify(usedUp));
    const replaced = await php(`$s = '\\\\HeadlessFluentCart\\\\Customer\\\\SignIn'; $last = function () { $m = (array) get_option('mail-calls', []); preg_match('/\\b(\\d{6})\\b/', end($m)['message'], $c); return $c[1]; }; $s::sendCode('buyer@anypress.example'); $old = $last(); do { $s::sendCode('buyer@anypress.example'); $new = $last(); } while ($new === $old); $oldWorks = !is_wp_error($s::withCode('buyer@anypress.example', $old)); $newWorks = !is_wp_error($s::withCode('buyer@anypress.example', $new)); echo json_encode(['old' => $oldWorks, 'new' => $newWorks]);`);
    check('a new code ends the old one, and the new one still works', replaced?.old === false && replaced?.new === true, JSON.stringify(replaced));
    const midway = await php(`$s = '\\\\HeadlessFluentCart\\\\Customer\\\\SignIn'; $last = function () { $m = (array) get_option('mail-calls', []); preg_match('/\\b(\\d{6})\\b/', end($m)['message'], $c); return $c[1]; }; $s::sendCode('buyer@anypress.example'); $old = $last(); $new = null; add_action('headless_fluentcart_sign_in_code_matched', function () use ($s, $last, &$new) { if ($new === null) { $s::sendCode('buyer@anypress.example'); $new = $last(); } }); $oldWorks = !is_wp_error($s::withCode('buyer@anypress.example', $old)); $newWorks = $new !== null && !is_wp_error($s::withCode('buyer@anypress.example', $new)); echo json_encode(['old' => $oldWorks, 'new' => $newWorks]);`);
    check('a new code sent while a sign-in is checking the old one: the old sign-in fails and the new code still works', midway?.old === false && midway?.new === true, JSON.stringify(midway));

    await signIn({ email: 'member@anypress.example' });
    const memberToken = (await signIn({ email: 'member@anypress.example', code: await codeFor('member@anypress.example') })).json?.token || '';
    const crossEdit = await asWrite(`/customer/addresses/${work?.id}`, memberToken, { ...address, address_1: 'Hijacked' }, 'PUT');
    const crossDelete = await asWrite(`/customer/addresses/${work?.id}`, memberToken, {}, 'DELETE');
    check('another customer cannot change or delete a customer\'s address', !!memberToken && crossEdit.status !== 200 && crossDelete.status !== 200 && (await addressIds()).some((a) => a.id === work?.id && a.address_1 === '1 Work Rd'), `HTTP ${crossEdit.status}/${crossDelete.status}`);
    const subs = await asCustomer('/customer/subscriptions', memberToken);
    const sub = asList(subs.json?.subscriptions?.data)[0] || {};
    check('the member sees their trial subscription', subs.status === 200 && asList(subs.json?.subscriptions?.data).length === 1 && sub.status === 'trialing', `HTTP ${subs.status} ${JSON.stringify(asList(subs.json?.subscriptions?.data).map((s) => s.status))}`);
    const oneSub = await asCustomer(`/customer/subscriptions/${sub.uuid}`, memberToken);
    check('one subscription reads by its id', oneSub.status === 200 && JSON.stringify(oneSub.json).includes(sub.uuid || 'none'), `HTTP ${oneSub.status}`);
    const otherSub = await asCustomer(`/customer/subscriptions/${sub.uuid}`, buyerToken);
    check('another customer cannot read it', otherSub.status !== 200 || !JSON.stringify(otherSub.json).includes(sub.uuid || 'none'), `HTTP ${otherSub.status}`);

    // Pause and resume, through FluentCart's own rules: Stripe bills this one, and FluentCart's Stripe can't pause,
    // so it says so; a subscription the shop bills itself pauses and resumes.
    const stripePause = await asWrite(`/customer/subscriptions/${sub.uuid}/pause`, memberToken);
    check('a Stripe-billed subscription is not paused, and FluentCart says why', stripePause.status >= 400 && stripePause.status < 500 && (await php(`echo json_encode(\\FluentCart\\App\\Models\\Subscription::query()->where('uuid', '${sub.uuid}')->value('status'));`)) === 'trialing', `HTTP ${stripePause.status} ${JSON.stringify(stripePause.json)}`);
    const storeBilled = await php(`$s = \\FluentCart\\App\\Models\\Subscription::query()->where('uuid', '${sub.uuid}')->first(); $copy = $s->replicate(); $copy->uuid = md5(wp_generate_uuid4()); $copy->collection_method = 'manual'; $copy->status = 'active'; $copy->vendor_subscription_id = ''; $copy->next_billing_date = gmdate('Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS); $copy->save(); echo json_encode($copy->uuid);`);
    const strangerPause = await asWrite(`/customer/subscriptions/${storeBilled}/pause`, shopperToken);
    const paused = await asWrite(`/customer/subscriptions/${storeBilled}/pause`, memberToken);
    const statusOf = (uuid) => php(`echo json_encode(\\FluentCart\\App\\Models\\Subscription::query()->where('uuid', '${uuid}')->value('status'));`);
    check('another customer cannot pause it', strangerPause.status >= 400 && strangerPause.status !== 429, `HTTP ${strangerPause.status}`);
    check('the member pauses a subscription the shop bills itself', paused.status === 200 && (await statusOf(storeBilled)) === 'paused', `HTTP ${paused.status} ${JSON.stringify(paused.json)}`);
    const resumed = await asWrite(`/customer/subscriptions/${storeBilled}/resume`, memberToken);
    check('and resumes it', resumed.status === 200 && (await statusOf(storeBilled)) === 'active', `HTTP ${resumed.status} ${JSON.stringify(resumed.json)}`);
    await php(`\\FluentCart\\App\\Models\\Subscription::query()->where('uuid', '${storeBilled}')->delete(); echo json_encode(true);`);

    // Subscription changes: a new card (checked with Stripe first, or confirmed by the shopper when the bank asks),
    // then turning off auto-renew, through FluentCart's own subscription code.
    await php(`$o = get_option('stripe-fake', []); foreach (['pm_new' => '4444', 'pm_ask' => '3155'] as $id => $last4) { $o['payment_methods/' . $id] = ['id' => $id, 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'mastercard', 'last4' => $last4, 'exp_month' => 1, 'exp_year' => 2031, 'fingerprint' => 'fp' . $last4], 'customer' => null, 'livemode' => false]; } update_option('stripe-fake', $o, false); echo json_encode(true);`);
    const changeCard = (uuid, token, body) => fetch(`${base}/wp-json/headless-fluentcart/v1/customer/subscriptions/${uuid}/payment-method`, { method: 'POST', headers: { 'Customer-Token': token, 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(async (r) => ({ status: r.status, json: await r.json().catch(() => null) }));
    const strangerCard = await changeCard(sub.uuid, shopperToken, { payment_method_id: 'pm_new' });
    check('another customer cannot change the card', strangerCard.status === 404 || strangerCard.status === 401, `HTTP ${strangerCard.status}`);
    const newCard = await changeCard(sub.uuid, memberToken, { payment_method_id: 'pm_new' });
    const cardState = await php(`$s = \\FluentCart\\App\\Models\\Subscription::query()->where('uuid', '${sub.uuid}')->first(); $f = get_option('stripe-fake', []); echo json_encode(['active' => $s->getMeta('active_payment_method', [])['details']['last_4'] ?? null, 'stripe' => $f['subscriptions/' . $s->vendor_subscription_id]['default_payment_method'] ?? null, 'attached' => $f['payment_methods/pm_new']['customer'] ?? null]);`);
    check('a new card is checked, attached and put on the subscription', newCard.status === 200 && newCard.json?.status === 'updated' && newCard.json?.card?.last_4 === '4444' && cardState.active === '4444' && cardState.stripe === 'pm_new' && !!cardState.attached, `HTTP ${newCard.status} ${JSON.stringify(newCard.json)} ${JSON.stringify(cardState)}`);
    const ask = await changeCard(sub.uuid, memberToken, { payment_method_id: 'pm_ask' });
    check('when the bank asks, the answer is a client secret to confirm', ask.status === 200 && ask.json?.status === 'requires_action' && /_secret_/.test(ask.json?.client_secret || ''), `HTTP ${ask.status} ${JSON.stringify(ask.json)}`);
    const notYet = await changeCard(sub.uuid, memberToken, { payment_method_id: 'pm_ask', verified: true });
    check('saying "verified" before the bank has confirmed does not save the card', notYet.status === 422 && notYet.json?.code === 'headless_fluentcart_card_not_confirmed', `HTTP ${notYet.status} ${JSON.stringify(notYet.json)}`);
    const askedIntent = (ask.json?.client_secret || '').split('_secret_')[0];
    await php(`$o = get_option('stripe-fake', []); $o['setup_intents/${askedIntent}']['status'] = 'succeeded'; update_option('stripe-fake', $o, false); echo json_encode(true);`);
    const asked = await changeCard(sub.uuid, memberToken, { payment_method_id: 'pm_ask', verified: true });
    check('after the shopper confirms, the card is saved', asked.status === 200 && asked.json?.card?.last_4 === '3155', `HTTP ${asked.status} ${JSON.stringify(asked.json)}`);
    const madeUp = await changeCard(sub.uuid, memberToken, { payment_method_id: 'pm_madeUp' });
    check('a card Stripe does not know is refused', madeUp.status === 422, `HTTP ${madeUp.status}`);
    const cancelled = await fetch(`${base}/wp-json/headless-fluentcart/v1/customer/subscriptions/${sub.uuid}/cancel`, { method: 'POST', headers: { 'Customer-Token': memberToken } }).then(async (r) => ({ status: r.status, json: await r.json().catch(() => null) }));
    const afterCancel = await php(`$s = \\FluentCart\\App\\Models\\Subscription::query()->where('uuid', '${sub.uuid}')->first(); echo json_encode(['status' => $s->status, 'stripe' => get_option('stripe-fake', [])['subscriptions/' . $s->vendor_subscription_id]['status'] ?? null]);`);
    check('cancelling turns off auto-renew in FluentCart and Stripe', cancelled.status === 200 && afterCancel.stripe === 'canceled' && afterCancel.status !== 'trialing', `HTTP ${cancelled.status} ${JSON.stringify(cancelled.json)} ${JSON.stringify(afterCancel)}`);
    const twiceCancelled = await fetch(`${base}/wp-json/headless-fluentcart/v1/customer/subscriptions/${sub.uuid}/cancel`, { method: 'POST', headers: { 'Customer-Token': memberToken } });
    check('cancelling again is refused, not repeated', twiceCancelled.status >= 400, `HTTP ${twiceCancelled.status}`);

    const out = await fetch(`${base}/wp-json/headless-fluentcart/v1/customer/sign-out`, { method: 'POST', headers: { 'Customer-Token': buyerToken } });
    const afterOut = await asCustomer('/customer/orders', buyerToken);
    check('signing out ends the token', out.status === 200 && afterOut.status === 401, `HTTP ${out.status}/${afterOut.status}`);
    await php(`wp_set_password('A-new-password-7', get_user_by('email', 'shopper@anypress.example')->ID); echo json_encode(true);`);
    check('a new password ends the old tokens', (await asCustomer('/customer/orders', shopperToken)).status === 401);
    const customerPreflight = await fetch(`${base}/wp-json/headless-fluentcart/v1/customer/orders`, { method: 'OPTIONS', headers: { Origin: ALLOWED, 'Access-Control-Request-Method': 'GET', 'Access-Control-Request-Headers': 'customer-token' } });
    check('an allowed site may send Customer-Token', (customerPreflight.headers.get('access-control-allow-headers') || '').includes('Customer-Token'), customerPreflight.headers.get('access-control-allow-headers') || 'no header');

    // A real browser on the outside shop. The shop's files are served at the allowed address; Stripe.js is a
    // stand-in whose card field takes a number, and the bank's answer is played here: 4242 4242 4242 4242 pays,
    // 4000 0000 0000 0002 is declined. The rate limits are cleared first, since the checks above used them up.
    await php(`global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%fct_rate_limit_%'"); wp_cache_flush(); echo json_encode(true);`);
    const SHOP = resolve(HERE, 'headless-shop');
    const browser = await chromium.launch();
    // The store gets a public address too, as a real one would have (a page on a public address may not call
    // 127.0.0.1): requests to it go on to the Playground as they are, with the browser's own Origin and preflights.
    const STORE = 'https://store.anypress.example';
    const shopUrl = `${ALLOWED}/?api=${encodeURIComponent(STORE)}`;
    const stripeAsked = [];
    let page;
    let step = 'the product list';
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
            const url = route.request().url().replace(STORE, base);
            route.fulfill({ response: await route.fetch({ url }) });
        });
        await context.route('https://js.stripe.com/v3/**', (route) => route.fulfill({ status: 200, contentType: 'text/javascript', body: `
            window.Stripe = function (key) {
                const confirm = async (kind, secret, data) => {
                    const answer = await window.fakeStripeConfirm({ kind, key, secret, number: data.payment_method.card.number() });
                    return answer.error ? { error: answer.error } : { [kind === 'payment' ? 'paymentIntent' : 'setupIntent']: { id: answer.id, status: 'succeeded' } };
                };
                return {
                    elements: () => ({ create: () => { let input; return { mount(selector) { input = document.createElement('input'); input.setAttribute('aria-label', 'Card number'); input.autocomplete = 'cc-number'; document.querySelector(selector).append(input); }, number: () => (input ? input.value.replace(/\\s/g, '') : '') }; } }),
                    confirmCardPayment: (secret, data) => confirm('payment', secret, data),
                    confirmCardSetup: (secret, data) => confirm('setup', secret, data),
                };
            };` }));
        // PayPal's JavaScript SDK is a stand-in too: its button plays the buyer approving in PayPal's window.
        const paypalAsked = [];
        await context.route('https://www.paypal.com/sdk/js**', (route) => route.fulfill({ status: 200, contentType: 'text/javascript', body: `
            window.paypal = { Buttons: (options) => ({ render: async (box) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.paypalButton = '';
                button.textContent = 'Pay with PayPal';
                button.addEventListener('click', async () => {
                    const id = await options.createOrder();
                    await window.fakePayPalApprove({ id, sdk: document.querySelector('script[src*="paypal.com/sdk"]').src });
                    await options.onApprove({ orderID: id });
                });
                box.append(button);
            } }) };` }));
        await context.exposeFunction('fakePayPalApprove', async ({ id, sdk }) => {
            paypalAsked.push({ id, sdk });
            await php(`$o = get_option('paypal-fake', []); $o['v2/checkout/orders/${String(id).replace(/[^A-Z0-9]/g, '')}']['status'] = 'APPROVED'; update_option('paypal-fake', $o, false); echo json_encode(true);`);
        });
        await context.exposeFunction('fakeStripeConfirm', async ({ kind, key, secret, number }) => {
            const id = String(secret).split('_secret')[0];
            stripeAsked.push({ kind, key, id, number });
            if (number !== '4242424242424242') return { error: { type: 'card_error', code: 'card_declined', message: 'Your card was declined.' } };
            await php(`$o = get_option('stripe-fake', []); $o['payment_intents/${id}'] = array_merge($o['payment_intents/${id}'] ?? [], ['status' => 'succeeded', 'amount_received' => $o['payment_intents/${id}']['amount'] ?? 0, 'payment_method' => 'pm_browser', 'latest_charge' => ['id' => 'ch_browser', 'object' => 'charge', 'status' => 'succeeded', 'paid' => true, 'amount' => $o['payment_intents/${id}']['amount'] ?? 0, 'amount_captured' => $o['payment_intents/${id}']['amount'] ?? 0, 'currency' => 'usd', 'payment_intent' => '${id}', 'payment_method' => 'pm_browser', 'payment_method_details' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]]]]); update_option('stripe-fake', $o, false); echo json_encode(true);`);
            return { id };
        });
        page = await context.newPage();
        const pageErrors = [];
        page.on('pageerror', (error) => pageErrors.push(error.message));
        const blocked = [];
        page.on('requestfailed', (request) => blocked.push(`${request.url()} ${request.failure()?.errorText}`));
        const shot = (name) => page.screenshot({ path: resolve(OUT, `shop-${name}.png`), fullPage: true });

        await page.goto(shopUrl);
        await page.waitForSelector('[data-product]', { timeout: 30000 }).catch(() => null);
        const slugs = await page.locator('[data-product]').evaluateAll((items) => items.map((item) => item.dataset.product));
        check('the outside shop lists the products in a real browser', [seed.loaf.slug, seed.book.slug].every((slug) => slugs.includes(slug)), `${JSON.stringify(slugs)} ${blocked.join('; ')}`);
        await shot('products');

        step = 'the loaf';
        await page.click(`[data-product="${seed.loaf.slug}"] a.button`);
        await page.waitForSelector(`[data-product-page="${seed.loaf.slug}"]`);
        await page.selectOption('#variation', String(seed.loaf.variations[1]));
        await page.fill('#quantity', '2');
        await page.click('[data-add] button');
        await page.waitForSelector('[data-message] .ok');
        step = 'the book';
        await page.goto(`${shopUrl}#/product/${seed.book.slug}`);
        await page.waitForSelector(`[data-product-page="${seed.book.slug}"]`);
        await page.click('[data-add] button');
        await page.waitForSelector('[data-message] .ok');
        check('items go into the cart and the count follows', (await page.textContent('[data-cart-count]')) === '3', await page.textContent('[data-cart-count]'));

        step = 'the cart';
        await page.click('[data-cart-link]');
        await page.waitForSelector('[data-item]');
        await page.fill('#coupon', 'SAVE10');
        await page.click('[data-coupon] button');
        await page.waitForSelector('[data-total="discount"]');
        check('the coupon takes 10% off in the cart', (await page.textContent('[data-total="discount"]')).includes('3.90'), await page.textContent('[data-totals]'));
        await shot('cart');

        step = 'the cash checkout';
        await page.click('a[href="#/checkout"]');
        await page.waitForSelector('[data-address]');
        const details = { billing_email: 'browser@anypress.example', billing_full_name: 'Bree Browser', billing_phone: '5555550111', billing_address_1: '9 Oak Ave', billing_city: 'Fresno', billing_state: 'CA', billing_postcode: '93701' };
        for (const [name, value] of Object.entries(details)) await page.fill(`#${name}`, value);
        await page.click('[data-address] button');
        await page.waitForSelector('[name="rate"]');
        await page.check(`[name="rate"][value="${seed.express}"]`);
        await page.waitForFunction(() => document.querySelector('[data-total="shipping"]')?.textContent.includes('15.00'));
        check('the shopper picks the express rate and the totals follow', (await page.textContent('[data-sum] [data-total="total"]')).includes('50.10'), await page.textContent('[data-sum]'));
        await shot('checkout');
        await page.check('[name="method"][value="offline_payment"]');
        await page.click('[data-place]');
        await page.waitForSelector('[data-order]', { timeout: 30000 }).catch(() => null);
        const codId = await page.getAttribute('[data-order]', 'data-order').catch(() => null);
        const codState = codId && await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${codId}')->first(); echo json_encode(['method' => $o->payment_method, 'total' => (int) $o->total_amount, 'shipping' => (int) $o->shipping_total, 'email' => $o->customer->email]);`);
        check('a Cash on Delivery order placed in the browser lands in FluentCart', codState?.method === 'offline_payment' && codState.total === 5010 && codState.shipping === 1500 && codState.email === details.billing_email, JSON.stringify(codState));
        check('its thank-you page says it waits for payment', (await page.textContent('[data-payment]').catch(() => '')) === 'waiting for payment');
        await shot('thanks-cash');
        check('the cart is empty after the order', (await page.textContent('[data-cart-count]')) === '0');

        step = 'the second book';
        await page.goto(`${shopUrl}#/product/${seed.book.slug}`);
        await page.waitForSelector(`[data-product-page="${seed.book.slug}"]`);
        await page.click('[data-add] button');
        await page.waitForSelector('[data-message] .ok');
        step = 'the card details';
        await page.goto(`${shopUrl}#/checkout`);
        await page.waitForSelector('[data-address]');
        for (const [name, value] of Object.entries(details)) await page.fill(`#${name}`, value);
        await page.click('[data-address] button');
        await page.waitForSelector('[data-message] .ok');
        step = 'the card checkout';
        await page.check('[name="method"][value="stripe"]');
        await page.waitForSelector('#card input');
        await page.fill('#card input', '4000 0000 0000 0002');
        await page.click('[data-place]');
        await page.waitForSelector('[data-pay] [data-message] [role="alert"]');
        check('a declined card shows the bank\'s answer and the order stays unpaid', (await page.textContent('[data-pay] [data-message]')).includes('declined') && await page.isEnabled('[data-place]'));
        await shot('declined');
        await page.fill('#card input', '4242 4242 4242 4242');
        await page.click('[data-place]');
        await page.waitForSelector('[data-order]', { timeout: 30000 }).catch(() => null);
        const cardId = await page.getAttribute('[data-order]', 'data-order').catch(() => null);
        const cardState = cardId && await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${cardId}')->first(); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->get(); echo json_encode(['method' => $o->payment_method, 'paid' => $o->payment_status, 'total' => (int) $o->total_amount, 'charges' => $t->pluck('vendor_charge_id')->all()]);`);
        check('the card order is paid in FluentCart, with one charge', cardState?.method === 'stripe' && cardState.paid === 'paid' && cardState.total === 1500 && cardState.charges.length === 1 && cardState.charges[0] === stripeAsked[1]?.id, JSON.stringify(cardState));
        check('Stripe.js got the shop\'s publishable key, and only one order was made for the two tries', stripeAsked.length === 2 && stripeAsked.every((a) => a.key === 'pk_test_playground') && stripeAsked[0].id === stripeAsked[1].id, JSON.stringify(stripeAsked.map((a) => [a.key, a.id])));
        check('its thank-you page says paid', (await page.textContent('[data-payment]').catch(() => '')) === 'paid');
        await shot('thanks-card');

        step = 'the PayPal checkout';
        await page.goto(`${shopUrl}#/product/${seed.book.slug}`);
        await page.waitForSelector(`[data-product-page="${seed.book.slug}"]`);
        await page.click('[data-add] button');
        await page.waitForSelector('[data-message] .ok');
        await page.goto(`${shopUrl}#/checkout`);
        await page.waitForSelector('[data-address]');
        for (const [name, value] of Object.entries(details)) await page.fill(`#${name}`, value);
        await page.click('[data-address] button');
        await page.waitForSelector('[data-message] .ok');
        await page.check('[name="method"][value="paypal"]');
        await page.click('[data-place]');
        await page.waitForSelector('[data-paypal-button]', { timeout: 30000 });
        check('placing a PayPal order shows PayPal\'s buttons instead of Place order', await page.isHidden('[data-place]'));
        await shot('paypal');
        await page.click('[data-paypal-button]');
        await page.waitForSelector('[data-order]', { timeout: 30000 }).catch(() => null);
        const paypalId = await page.getAttribute('[data-order]', 'data-order').catch(() => null);
        const paypalState = paypalId && await php(`$o = \\FluentCart\\App\\Models\\Order::query()->where('uuid', '${paypalId}')->first(); $t = \\FluentCart\\App\\Models\\OrderTransaction::query()->where('order_id', $o->id)->where('status', 'succeeded')->get(); echo json_encode(['method' => $o->payment_method, 'paid' => $o->payment_status, 'charges' => $t->pluck('vendor_charge_id')->all()]);`);
        check('the PayPal order approved in the browser is paid in FluentCart, once', paypalState?.method === 'paypal' && paypalState.paid === 'paid' && paypalState.charges.length === 1 && paypalState.charges[0] === `CAPTURE${paypalAsked[0]?.id}`, JSON.stringify(paypalState));
        check('PayPal\'s SDK was loaded with the shop\'s client id, in dollars, to capture', paypalAsked.length === 1 && /client-id=pp_client_playground/.test(paypalAsked[0].sdk) && /currency=USD/.test(paypalAsked[0].sdk) && /intent=capture/.test(paypalAsked[0].sdk), JSON.stringify(paypalAsked));
        check('the PayPal thank-you page says paid', (await page.textContent('[data-payment]').catch(() => '')) === 'paid');
        await shot('thanks-paypal');

        step = 'the account';
        await page.click('[data-account]');
        await page.waitForSelector('[data-sign-in]');
        await page.fill('#email', details.billing_email);
        await page.click('[data-sign-in-button]');
        await page.waitForSelector('#code:visible');
        const code = await php(`$m = array_values(array_filter((array) get_option('mail-calls', []), fn ($x) => $x['to'] === '${details.billing_email}')); preg_match('/\\b(\\d{6})\\b/', (string) (end($m)['message'] ?? ''), $c); echo json_encode($c[1] ?? null);`);
        await page.fill('#code', code || '');
        await page.click('[data-sign-in-button]');
        await page.waitForSelector('[data-orders]', { timeout: 30000 }).catch(() => null);
        const listed = await page.locator('[data-orders] [data-order]').evaluateAll((rows) => rows.map((row) => row.dataset.order));
        check('signed in with the emailed code, the account page lists the orders', Boolean(code) && [codId, cardId, paypalId].every((id) => listed.includes(id)), JSON.stringify({ code: Boolean(code), listed }));
        await shot('account');
        await page.click('[data-sign-out]');
        await page.waitForSelector('[data-sign-in]');
        check('signing out in the shop ends the account view', (await page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith('hfc-customer')).length)) === 0);

        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto(shopUrl);
        await page.waitForSelector('[data-product]');
        await shot('phone');
        check('the browser saw no script errors', pageErrors.length === 0, pageErrors.join('; '));
    } catch (error) {
        const shown = page ? await page.textContent('#view').catch(() => '') : '';
        check('the browser run finished', false, `at ${step}: ${error.message.split('\n')[0]}; the page showed: ${String(shown).replace(/\s+/g, ' ').trim().slice(0, 300)}`);
    } finally {
        await browser.close();
    }

    // Rate limits, last so they don't get in the way: placing orders over and over is turned away for a minute.
    const burst = [];
    for (let i = 0; i < 12; i++) burst.push(await call('/checkout', { method: 'POST', token: 'e'.repeat(64), body: { payment_method: 'stripe' } }));
    const limited = burst.find((r) => r.status === 429);
    check('placing orders over and over is turned away', limited?.json?.code === 'headless_fluentcart_too_many_requests' && limited.headers.get('retry-after') === '60', JSON.stringify(burst.map((r) => r.status)));
    const stillReads = await call('/products');
    check('reading products is never limited', stillReads.status === 200, `HTTP ${stillReads.status}`);
} finally {
    // WordPress's debug log, for any PHP error behind a failed check.
    const log = await php(`echo json_encode((string) @file_get_contents(WP_CONTENT_DIR . '/debug.log'));`).catch(() => '');
    writeFileSync(resolve(OUT, 'debug.log'), log);
    writeFileSync(resolve(OUT, 'results.json'), JSON.stringify({ siteType: SITE_TYPE, fluentCart: FLUENT_CART, results }, null, 2));
    await cli[Symbol.asyncDispose]?.();
}
const failed = results.filter((r) => !r.ok);
console.log(`${results.length - failed.length}/${results.length} passed`);
process.exit(failed.length ? 1 : 0);
