// End-to-end test of AnyPress Client's ARMember switch (`wp anypress armember switch` and the check-armember and
// switch-armember abilities) on WordPress Playground as a store of the online-store site type: the AnyPress theme,
// FluentCart at the store template's pin and AnyPress Client from this checkout with ANYPRESS_TENANT_ROLES online-store.
// ARMember Lite left wordpress.org and ARMember Pro is sold elsewhere, so neither is installed: the seed writes
// ARMember's plans table, its payment log and each member's plan in user meta ("arm_user_plan_<id>"), as ARMember 4
// keeps them (armember-membership 4.0.60, autoload.php and core/classes), as a moved-in website with ARMember switched
// off has them. FluentCart's Stripe is in test mode with a stand-in for Stripe's API (the stripe-fake option), so a
// renewal webhook can be played without a Stripe account.
// Checks: the check counts the plans, members, paid payments and subscriptions, warns about Stripe, members who pay
// each period and PayPal auto-debit, and changes nothing; an editor is refused; the switch makes draft products (a
// variation per payment cycle with the free trial, a two-monthly cycle left out; a one-time plan), customers, the paid
// payments as orders on their own dates, members' addresses from the ARMember profile fields "Mailing Address" and
// "City, State, Zip" as primary billing and shipping addresses (state and country as FluentCart's codes), and the running subscriptions with their start date, next due date and
// renewals paid: two Stripe ones with their Stripe ids (one trialing, on a record of its first order) and one the member
// pays each period as a manual FluentCart subscription, while the PayPal auto-debit, cancelled, expired and two-monthly
// ones stay; nothing is sent to Stripe and no email goes out; FluentCart makes the manual one's renewal invoice; it runs
// once; a Stripe invoice.paid webhook is recorded once as a renewal; undo keeps that subscription and takes out the
// rest; the command runs it again without making the kept subscription, its product or its orders twice; then, with
// a product the admin made, plans are mapped into its variations (a bad map is refused first) and undo leaves that product.
//
//   cd scripts/playground && npm ci
//   npm run armember            # exit 1 on a failure
//   npm run armember -- --serve # leave the site running at http://127.0.0.1:9419 (admin / password)
//
// Needs packages/anypress-client/vendor (composer install in packages/anypress-client), an anypress-api checkout next
// to this repository (the store template's roles.json and FluentCart pin; or ANYPRESS_API_DIR), and network access to
// downloads.wordpress.org. Playground stores the database in SQLite, not MariaDB.

import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { WP, WP_ZIP, storePhp } from './versions.mjs';
import { wpCLI } from '@wp-playground/blueprints';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const API = process.env.ANYPRESS_API_DIR || [resolve(ROOT, '../anypress-api'), resolve(ROOT, '../waas-provisioning-api')].find((dir) => existsSync(dir)) || resolve(ROOT, '../anypress-api');
const BUILD = resolve(API, 'templates/anypress-store/build.sh');
const ROLES = resolve(API, 'templates/anypress-store/roles.json');
const THEME = resolve(HERE, 'preview-zips/anypress.zip');
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9419);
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
            path: '/wordpress/wp-content/mu-plugins/armember-test.php',
            data: `<?php
// Test only: X-Test-User: <token>:<login> signs the request in as that user; an editor checks permissions. Every
// email WordPress tries to send is counted in armember_test_mail.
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
$count_mail = function ($data) { $sent = (array) get_option('armember_test_mail', []); $sent[] = is_wp_error($data) ? (string) ($data->get_error_data()['subject'] ?? '') : (string) ($data['subject'] ?? ''); update_option('armember_test_mail', $sent, false); };
add_action('wp_mail_failed', $count_mail);
add_action('wp_mail_succeeded', $count_mail);
`,
        },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'setSiteOptions', options: { blogname: 'ARMember move test', permalink_structure: '/%postname%/' } },
        { step: 'runPHP', code: `<?php require '/wordpress/wp-load.php'; $s = get_option('fluent_cart_store_settings', []); $s['order_mode'] = 'test'; update_option('fluent_cart_store_settings', $s);` },
    ],
};

const cli = await runCLI({
    command: 'server',
    wp: WP_ZIP,
    ...storePhp(SITE_TYPE),
    php: PHP,
    port: PORT,
    blueprint,
    mount: [{ hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' }],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
console.log(`WordPress ${WP} on PHP ${PHP} at ${base}, site type ${SITE_TYPE}, FluentCart ${FLUENT_CART}, ARMember's tables without ARMember`);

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
const at = (y, m, d) => Math.floor(Date.UTC(y, m - 1, d, 12) / 1000);
// Dates still to come are counted from today, at noon UTC, so the fixtures stay trialing, running or due whenever this runs.
const ahead = (days) => {
    const d = new Date();
    return Math.floor(Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate() + days, 12) / 1000);
};
const date = (unix) => new Date(unix * 1000).toISOString().slice(0, 19).replace('T', ' ');
const ALICE_NEXT = ahead(20);
const BOB_NEXT = ahead(90);
const GINA_TRIAL_END = ahead(5);

// ---- Seed: ARMember's tables and user meta, as ARMember 4 writes them.
const seed = await php(String.raw`
global $wpdb;
$p = $wpdb->prefix;
$wpdb->query("CREATE TABLE {$p}arm_subscription_plans (arm_subscription_plan_id INT(11) NOT NULL AUTO_INCREMENT, arm_subscription_plan_name VARCHAR(255) NOT NULL, arm_subscription_plan_description TEXT, arm_subscription_plan_type VARCHAR(50) NOT NULL, arm_subscription_plan_options LONGTEXT, arm_subscription_plan_amount double NOT NULL DEFAULT '0', arm_subscription_plan_status INT(1) NOT NULL DEFAULT '1', arm_subscription_plan_role VARCHAR(100) DEFAULT NULL, arm_subscription_plan_post_id BIGINT(20) NOT NULL DEFAULT '0', arm_subscription_plan_gift_status INT(1) NOT NULL DEFAULT '0', arm_subscription_plan_is_delete INT(1) NOT NULL DEFAULT '0', arm_subscription_plan_created_date datetime NOT NULL DEFAULT '1970-01-01 00:00:00', PRIMARY KEY (arm_subscription_plan_id))");
$wpdb->query("CREATE TABLE {$p}arm_payment_log (arm_log_id INT(11) NOT NULL AUTO_INCREMENT, arm_invoice_id INT(11) NOT NULL DEFAULT '0', arm_user_id bigint(20) NOT NULL DEFAULT '0', arm_plan_id bigint(20) NOT NULL DEFAULT '0', arm_payment_gateway VARCHAR(50) NOT NULL, arm_payment_type VARCHAR(50) NOT NULL, arm_transaction_id TEXT, arm_transaction_status TEXT, arm_payment_date datetime NOT NULL DEFAULT '1970-01-01 00:00:00', arm_payment_mode VARCHAR(255), arm_payment_cycle INT(11) NOT NULL DEFAULT '0', arm_amount double NOT NULL DEFAULT '0', arm_currency VARCHAR(50) DEFAULT NULL, arm_is_trial INT(1) NOT NULL DEFAULT '0', arm_created_date datetime NOT NULL DEFAULT '1970-01-01 00:00:00', PRIMARY KEY (arm_log_id))");
$plan = function ($name, $type, $amount, array $options, $deleted = 0) use ($wpdb, $p) {
    $wpdb->insert($p . 'arm_subscription_plans', ['arm_subscription_plan_name' => $name, 'arm_subscription_plan_description' => "About $name", 'arm_subscription_plan_type' => $type, 'arm_subscription_plan_options' => maybe_serialize($options), 'arm_subscription_plan_amount' => $amount, 'arm_subscription_plan_is_delete' => $deleted]);
    return (int) $wpdb->insert_id;
};
$gold = $plan('Gold', 'recurring', 20, ['access_type' => 'finite', 'payment_type' => 'subscription', 'recurring' => ['type' => 'M', 'months' => 1, 'time' => 'infinite', 'manual_billing_start' => 'transaction_day'], 'trial' => ['is_trial_period' => 1, 'amount' => 0, 'type' => 'D', 'days' => 7], 'payment_cycles' => [
    ['cycle_label' => 'Monthly', 'cycle_amount' => 20, 'billing_type' => 'M', 'billing_cycle' => 1, 'recurring_time' => 'infinite'],
    ['cycle_label' => 'Yearly', 'cycle_amount' => 200, 'billing_type' => 'Y', 'billing_cycle' => 1, 'recurring_time' => 'infinite'],
    ['cycle_label' => 'Every two months', 'cycle_amount' => 35, 'billing_type' => 'M', 'billing_cycle' => 2, 'recurring_time' => 'infinite'],
]]);
// A plan billed only every two months: FluentCart has no such period, so it doesn't become a product.
$plan('Every Other Month', 'recurring', 35, ['access_type' => 'finite', 'payment_type' => 'subscription', 'recurring' => ['type' => 'M', 'months' => 2, 'time' => 'infinite']]);
$life = $plan('Lifetime Pass', 'paid_infinite', 99, ['access_type' => 'lifetime', 'payment_type' => 'one_time']);
$free = $plan('Free', 'free', 0, ['access_type' => 'lifetime']);
$gone = $plan('Old Plan', 'paid_infinite', 10, ['access_type' => 'lifetime', 'payment_type' => 'one_time'], 1);
$user = function ($login) { return wp_insert_user(['user_login' => $login, 'user_email' => "$login@anypress.example", 'user_pass' => wp_generate_password(), 'first_name' => ucfirst($login), 'last_name' => 'Member', 'role' => 'subscriber']); };
$member = function ($id, $plan_id, array $meta) { update_user_meta($id, 'arm_user_plan_ids', [$plan_id]); update_user_meta($id, 'arm_user_plan_' . $plan_id, $meta); };
$pay = function ($id, $plan_id, $gateway, $type, $amount, $txn, $when, $status = 'success', $cycle = 0, $trial = 0, $paid = null) use ($wpdb, $p) {
    $wpdb->insert($p . 'arm_payment_log', ['arm_user_id' => $id, 'arm_plan_id' => $plan_id, 'arm_payment_gateway' => $gateway, 'arm_payment_type' => $type, 'arm_transaction_id' => $txn, 'arm_transaction_status' => $status, 'arm_payment_date' => $paid ?? $when, 'arm_payment_cycle' => $cycle, 'arm_amount' => $amount, 'arm_currency' => 'USD', 'arm_is_trial' => $trial, 'arm_created_date' => $when]);
    return (int) $wpdb->insert_id;
};
$u = [];
foreach (['alice', 'bob', 'carol', 'dave', 'erin', 'frank', 'gina', 'hal', 'zed', 'jill', 'ken'] as $login) { $u[$login] = $user($login); }
$goldRow = (array) $wpdb->get_row("SELECT * FROM {$p}arm_subscription_plans WHERE arm_subscription_plan_id = $gold");
// Stripe auto-debit (ARMember Pro): the Stripe subscription id in arm_subscr_id, Stripe's details in arm_stripe.
$member($u['alice'], $gold, ['arm_current_plan_detail' => $goldRow, 'arm_start_plan' => ${at(2026, 6, 1)}, 'arm_expire_plan' => '', 'arm_payment_mode' => 'auto_debit_subscription', 'arm_payment_cycle' => 0, 'arm_user_gateway' => 'stripe', 'arm_subscr_id' => 'sub_test_alice', 'arm_next_due_payment' => ${ALICE_NEXT}, 'arm_completed_recurring' => 3, 'arm_stripe' => ['transaction_id' => 'sub_test_alice', 'customer_id' => 'cus_test_alice']]);
$a1 = $pay($u['alice'], $gold, 'stripe', 'subscription', 20, 'ch_alice_1', '2026-06-01 12:00:00');
$a2 = $pay($u['alice'], $gold, 'stripe', 'subscription', 20, 'ch_alice_2', '2026-07-01 12:00:00');
// Manual ("semi-automatic"): the member pays each period, here through PayPal.
$member($u['bob'], $gold, ['arm_start_plan' => ${at(2026, 3, 10)}, 'arm_expire_plan' => ${BOB_NEXT}, 'arm_payment_mode' => 'manual_subscription', 'arm_payment_cycle' => 1, 'arm_user_gateway' => 'paypal', 'arm_next_due_payment' => ${BOB_NEXT}, 'arm_completed_recurring' => 1]);
$b1 = $pay($u['bob'], $gold, 'paypal', 'subscription', 200, 'PAYPAL-BOB', '2026-03-10 12:00:00', 'completed', 1);
// A paid trial, logged by PayPal's IPN: arm_payment_date is PayPal's time, arm_created_date the site's clock.
$t1 = $pay($u['bob'], $gold, 'paypal', 'subscription', 5, 'PAYPAL-BOB-TRIAL', '2026-03-03 12:00:00', 'completed', 1, 1, '2026-03-03 11:58:00');
// PayPal auto-debit: only ARMember hears about its renewals.
$member($u['carol'], $gold, ['arm_start_plan' => ${at(2026, 9, 1)}, 'arm_payment_mode' => 'auto_debit_subscription', 'arm_payment_cycle' => 0, 'arm_user_gateway' => 'paypal', 'arm_subscr_id' => 'I-PAYPALCAROL', 'arm_next_due_payment' => ${ALICE_NEXT}]);
// Cancelled: runs to its end date.
$member($u['dave'], $gold, ['arm_start_plan' => ${at(2026, 8, 1)}, 'arm_expire_plan' => ${ALICE_NEXT}, 'arm_payment_mode' => 'auto_debit_subscription', 'arm_user_gateway' => 'stripe', 'arm_subscr_id' => 'sub_test_dave', 'arm_cencelled_plan' => 'yes']);
$d1 = $pay($u['dave'], $gold, 'stripe', 'subscription', 20, 'ch_dave', '2026-08-01 12:00:00');
// One payment for a lifetime plan.
$member($u['erin'], $life, ['arm_start_plan' => ${at(2026, 5, 5)}]);
$e1 = $pay($u['erin'], $life, 'bank_transfer', 'one_time', 99, 'BANK-ERIN', '2026-05-05 12:00:00', '1');
// A cycle FluentCart has no interval for.
$member($u['frank'], $gold, ['arm_start_plan' => ${at(2026, 10, 1)}, 'arm_payment_mode' => 'manual_subscription', 'arm_payment_cycle' => 2, 'arm_user_gateway' => 'paypal', 'arm_next_due_payment' => ${ALICE_NEXT}]);
// In its free trial, nothing paid yet.
$member($u['gina'], $gold, ['arm_start_plan' => ${at(2026, 12, 1)}, 'arm_is_trial_plan' => 1, 'arm_trial_start' => ${at(2026, 12, 1)}, 'arm_trial_end' => ${GINA_TRIAL_END}, 'arm_payment_mode' => 'auto_debit_subscription', 'arm_payment_cycle' => 0, 'arm_user_gateway' => 'stripe', 'arm_subscr_id' => 'sub_test_gina', 'arm_next_due_payment' => ${GINA_TRIAL_END}, 'arm_stripe' => ['customer' => ['id' => 'cus_test_gina']]]);
// Ran out.
$member($u['hal'], $gold, ['arm_start_plan' => ${at(2025, 1, 1)}, 'arm_expire_plan' => ${at(2025, 6, 1)}, 'arm_payment_mode' => 'manual_subscription', 'arm_user_gateway' => 'paypal']);
// Lapsed, though ARMember still lists the plan: suspended after a failed Stripe payment (ARMember moves the next due
// date on and adds the plan to arm_user_suspended_plan_ids), and a plan the member pays each period, now overdue.
$member($u['jill'], $gold, ['arm_start_plan' => ${at(2026, 2, 1)}, 'arm_payment_mode' => 'auto_debit_subscription', 'arm_payment_cycle' => 0, 'arm_user_gateway' => 'stripe', 'arm_subscr_id' => 'sub_test_jill', 'arm_next_due_payment' => ${ALICE_NEXT}]);
update_user_meta($u['jill'], 'arm_user_suspended_plan_ids', [$gold]);
$member($u['ken'], $gold, ['arm_start_plan' => ${at(2025, 9, 1)}, 'arm_payment_mode' => 'manual_subscription', 'arm_payment_cycle' => 0, 'arm_user_gateway' => 'paypal', 'arm_next_due_payment' => ${at(2026, 10, 1)}]);
// Not paid.
$pay($u['zed'], $gold, 'paypal', 'subscription', 20, 'PAYPAL-ZED', '2026-11-01 12:00:00', 'pending');
update_option('arm_global_settings', ['general_settings' => ['paymentcurrency' => 'USD']]);
// ARMember's profile fields (arm_get_db_form_fields()): its built-in ones, and two a site added for members' postal
// address, saved as user meta under the meta keys ARMember made for them.
update_option('arm_preset_form_fields', ['default' => [
    'first_name' => ['label' => 'First Name', 'meta_key' => 'first_name', 'type' => 'text'],
    'user_email' => ['label' => 'Email Address', 'meta_key' => 'user_email', 'type' => 'email'],
    'country' => ['label' => 'Country/Region', 'meta_key' => 'country', 'type' => 'select'],
], 'other' => [
    'text_3n8k2' => ['label' => 'Mailing Address', 'meta_key' => 'text_3n8k2', 'type' => 'text'],
    'text_9q1zt' => ['label' => 'City, State, Zip', 'meta_key' => 'text_9q1zt', 'type' => 'text'],
]]);
update_user_meta($u['alice'], 'text_3n8k2', '12 Oak St');
update_user_meta($u['alice'], 'text_9q1zt', 'Portland, OR 97201');
update_user_meta($u['bob'], 'text_3n8k2', 'PO Box 9');
update_user_meta($u['bob'], 'text_9q1zt', 'Salem, Oregon 97301-1234');
update_user_meta($u['bob'], 'country', 'United States');
echo json_encode(['gold' => $gold, 'life' => $life, 'free' => $free, 'gone' => $gone, 'a1' => $a1, 'a2' => $a2, 'b1' => $b1, 't1' => $t1, 'd1' => $d1, 'e1' => $e1, 'users' => $u, 'armember' => defined('MEMBERSHIPLITE_VERSION')]);`);

/** What FluentCart holds now, through its own models, and ARMember's data. */
const state = () =>
    php(`
    $products = array_map(fn ($p) => ['id' => $p->ID, 'title' => $p->post_title, 'status' => $p->post_status, 'plan' => (int) get_post_meta($p->ID, '_armember_plan_id', true), 'variations' => array_map(fn ($v) => ['title' => $v->variation_title, 'price' => (int) $v->item_price, 'type' => $v->other_info['payment_type'] ?? '', 'interval' => $v->other_info['repeat_interval'] ?? '', 'trial' => (int) ($v->other_info['trial_days'] ?? 0)], \\FluentCart\\App\\Models\\ProductVariation::where('post_id', $p->ID)->orderBy('serial_index')->orderBy('id')->get()->all())], get_posts(['post_type' => 'fluent-products', 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC']));
    $orders = array_map(fn ($o) => ['id' => $o->id, 'type' => $o->type, 'status' => $o->payment_status, 'method' => $o->payment_method, 'title' => $o->payment_method_title, 'total' => (int) $o->total_amount, 'mode' => $o->mode, 'customer' => $o->customer ? $o->customer->email : null, 'note' => $o->note, 'items' => array_map(fn ($i) => ['variation' => (int) $i->object_id, 'type' => $i->payment_type, 'total' => (int) $i->line_total], $o->order_items->all()), 'charges' => array_map(fn ($t) => $t->vendor_charge_id, $o->transactions->all()), 'date' => (string) $o->created_at, 'parent' => (int) $o->parent_id], \\FluentCart\\App\\Models\\Order::query()->with(['order_items', 'transactions', 'customer'])->orderBy('id')->get()->all());
    $subs = array_map(fn ($s) => ['id' => $s->id, 'status' => $s->status, 'collection' => $s->collection_method, 'stripe' => $s->vendor_subscription_id, 'customer' => $s->vendor_customer_id, 'next' => (string) $s->next_billing_date, 'created' => (string) $s->created_at, 'trial_end' => (string) $s->trial_ends_at, 'interval' => $s->billing_interval, 'amount' => (int) $s->recurring_total, 'trial' => (int) $s->trial_days, 'bills' => (int) $s->bill_count, 'parent' => (int) $s->parent_order_id, 'variation' => (int) $s->variation_id, 'method' => $s->current_payment_method, 'email' => $s->customer ? $s->customer->email : null], \\FluentCart\\App\\Models\\Subscription::query()->with('customer')->orderBy('id')->get()->all());
    global $wpdb;
    echo json_encode([
        'products' => $products,
        'orders' => $orders,
        'subscriptions' => $subs,
        'customers' => array_map(fn ($c) => ['email' => $c->email, 'name' => trim($c->first_name . ' ' . $c->last_name), 'user' => (int) $c->user_id, 'place' => implode('|', [$c->city, $c->state, $c->postcode, $c->country])], \\FluentCart\\App\\Models\\Customer::query()->orderBy('id')->get()->all()),
        'addresses' => array_map(fn ($a) => ['email' => (string) (\\FluentCart\\App\\Models\\Customer::find($a->customer_id)->email ?? ''), 'type' => $a->type, 'primary' => (int) $a->is_primary, 'name' => $a->name, 'address_1' => $a->address_1, 'city' => $a->city, 'state' => $a->state, 'postcode' => $a->postcode, 'country' => $a->country], \\FluentCart\\App\\Models\\CustomerAddresses::query()->orderBy('id')->get()->all()),
        'mail' => (array) get_option('armember_test_mail', []),
        'stripe' => (array) get_option('stripe-calls', []),
        'source' => md5(json_encode([$wpdb->get_results("SELECT * FROM {$wpdb->prefix}arm_subscription_plans ORDER BY 1", ARRAY_A), $wpdb->get_results("SELECT * FROM {$wpdb->prefix}arm_payment_log ORDER BY 1", ARRAY_A), $wpdb->get_results("SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE 'arm\\\\_%' ORDER BY umeta_id", ARRAY_A)])),
    ]);`);

const start = await state();

await check('the store holds ARMember\'s tables without ARMember, and an empty FluentCart', async () => {
    expect(!seed.armember && seed.gold && start.products.length === 0 && start.orders.length === 0, short({ seed, start }));
    const found = await php(`echo json_encode([\\AnyPressClient\\Moving\\ARMemberImport::present()]);`);
    expect(found[0] === true, short(found));
});

await check('the check counts plans, members, payments and subscriptions, warns about each kind of billing, and changes nothing', async () => {
    const res = await ability('check-armember', {}, { method: 'GET' });
    const p = res.data.preflight;
    expect(res.status === 200 && p.ready, short(res));
    expect(JSON.stringify(p.sources.armember.counts) === JSON.stringify({ products: 2, customers: 5, orders: 6, subscriptions: 3 }), short(p.sources));
    expect(p.warnings.some((w) => w.startsWith('Stripe keeps charging')) && p.warnings.some((w) => w.startsWith('Members who pay each period')) && p.warnings.some((w) => w.includes('PayPal') && w.includes('keep ARMember on')) && p.warnings.some((w) => w.startsWith('FluentCart is in test mode')) && !p.warnings.some((w) => w.includes('Switch ARMember off')), short(p.warnings));
    expect(p.warnings.some((w) => w.startsWith('Stripe keeps charging') && w.includes('switch ARMember\'s Stripe off')), short(p.warnings));
    // A Stripe subscription on a period FluentCart doesn't have stays in ARMember, so ARMember's Stripe must stay on:
    // for this check only, Frank's two-monthly plan is charged by Stripe.
    const key = `arm_user_plan_${seed.gold}`;
    const frank = await php(`$m = get_user_meta(${seed.users.frank}, '${key}', true); echo json_encode([$m]);`);
    await php(`update_user_meta(${seed.users.frank}, '${key}', array_merge(json_decode(${JSON.stringify(JSON.stringify(frank[0]))}, true), ['arm_payment_mode' => 'auto_debit_subscription', 'arm_user_gateway' => 'stripe', 'arm_subscr_id' => 'sub_test_frank'])); echo '[]';`);
    const stays = (await ability('check-armember', {}, { method: 'GET' })).data.preflight.warnings;
    await php(`update_user_meta(${seed.users.frank}, '${key}', json_decode(${JSON.stringify(JSON.stringify(frank[0]))}, true)); echo '[]';`);
    expect(stays.some((w) => w.startsWith('Stripe keeps charging') && w.includes('Keep ARMember\'s Stripe on as well')) && !stays.some((w) => w.includes('switch ARMember\'s Stripe off')) && stays.some((w) => w.includes('unless Stripe subscriptions stay')), short(stays));
    expect(p.warnings.some((w) => w.includes('come from these ARMember profile fields: Mailing Address, City, State, Zip, Country/Region.')), short(p.warnings));
    expect(res.data.lost.some((l) => l.startsWith('ARMember\'s content rules')) && res.data.lost.some((l) => l.startsWith('Free plans')), short(res.data.lost));
    const after = await state();
    expect(after.products.length === 0 && after.source === start.source && after.stripe.length === 0, short(after));
});

await check('an editor can\'t run it', async () => {
    const res = await ability('switch-armember', {}, { as: 'editor' });
    expect(res.status === 403, short(res));
});

let report;
await check('the switch brings ARMember\'s members across', async () => {
    // Bob was already a FluentCart customer (no address on file) before the switch.
    await php(`$u = get_user_by('email', 'bob@anypress.example'); \\FluentCart\\App\\Models\\Customer::create(['user_id' => $u->ID, 'email' => $u->user_email, 'first_name' => 'Bob', 'last_name' => 'Member', 'status' => 'active']); echo '[]';`);
    const res = await ability('switch-armember', {});
    report = res.data;
    expect(res.status === 200 && report.dry_run === false, short(res));
    expect(row(report, 'products').added === 2 && row(report, 'customers').added === 4 && row(report, 'orders').added === 6 && row(report, 'subscriptions').added === 3, short(report.compare));
    expect(report.fixed.some((f) => f.startsWith('2 Stripe subscriptions came across')) && report.fixed.some((f) => f.startsWith('1 subscriptions members paid each period')), short(report.fixed));
    expect(report.fixed.some((f) => f.startsWith('Charged automatically by PayPal') && f.includes('carol@anypress.example (Gold)') && !f.includes('frank')), short(report.fixed));
    expect(report.fixed.some((f) => f.startsWith('Billed on a period FluentCart doesn\'t have') && f.includes('frank@anypress.example (Gold)')) && report.fixed.some((f) => f.startsWith('Keep ARMember on while') && f.includes('only its Stripe')), short(report.fixed));
    expect(report.notes.some((n) => n.includes('Keep it on while')) && !report.notes.some((n) => n.includes('Turn it off')), short(report.notes));
    expect(report.fixed.some((f) => f.startsWith('Cancelled in ARMember') && f.includes('dave@anypress.example')), short(report.fixed));
    expect(report.skipped === 2, short(report));
    expect(report.fixed.some((f) => f.startsWith('4 billing and shipping addresses came across') && f.includes('(Mailing Address, City, State, Zip, Country/Region)')), short(report.fixed));
});

await check('members\' addresses come across from their ARMember profile fields as primary billing and shipping addresses', async () => {
    const now = await state();
    const of = (email) => now.addresses.filter((a) => a.email === email);
    const alice = of('alice@anypress.example');
    const bob = of('bob@anypress.example');
    expect(now.addresses.length === 4 && alice.length === 2 && bob.length === 2, short(now.addresses));
    expect(['billing', 'shipping'].every((type) => alice.some((a) => a.type === type && a.primary === 1)), short(alice));
    expect(alice.every((a) => a.address_1 === '12 Oak St' && a.city === 'Portland' && a.state === 'OR' && a.postcode === '97201' && a.country === 'US' && a.name === 'Alice Member'), short(alice));
    // "Oregon" and "United States" as FluentCart's codes, a ZIP+4 kept whole.
    expect(bob.every((a) => a.address_1 === 'PO Box 9' && a.city === 'Salem' && a.state === 'OR' && a.postcode === '97301-1234' && a.country === 'US'), short(bob));
    // Erin has no address in her profile, so she gets none.
    expect(of('erin@anypress.example').length === 0, short(now.addresses));
    // FluentCart's Customers list shows the customer's own city, state, postcode and country, so those are filled too.
    const place = Object.fromEntries(now.customers.map((c) => [c.email, c.place]));
    expect(place['alice@anypress.example'] === 'Portland|OR|97201|US' && place['bob@anypress.example'] === 'Salem|OR|97301-1234|US' && place['erin@anypress.example'] === '|||', short(place));
});

await check('plans that lapsed in ARMember, though it still lists them, aren\'t made subscriptions', async () => {
    const now = await state();
    expect(!now.subscriptions.some((s) => ['jill@anypress.example', 'ken@anypress.example'].includes(s.email)) && !now.customers.some((c) => ['jill@anypress.example', 'ken@anypress.example'].includes(c.email)), short({ subs: now.subscriptions.map((s) => s.email), customers: now.customers.map((c) => c.email) }));
    expect(report.fixed.some((f) => f.startsWith('Lapsed in ARMember') && f.includes('jill@anypress.example (Gold)') && f.includes('ken@anypress.example (Gold)')), short(report.fixed));
});

let after;
await check('plans are draft products: a variation per payment cycle with the free trial (the two-monthly one left out), and a one-time plan', async () => {
    after = await state();
    const byName = Object.fromEntries(after.products.map((p) => [p.title, p]));
    expect(after.products.length === 2 && after.products.every((p) => p.status === 'draft' && p.plan), short(after.products));
    const v = byName.Gold.variations;
    expect(v.length === 2 && v[0].title === 'Monthly' && v[0].interval === 'monthly' && v[0].price === 2000 && v[0].trial === 7 && v[1].interval === 'yearly' && v[1].price === 20000, short(v));
    const once = byName['Lifetime Pass'].variations;
    expect(once.length === 1 && once[0].type === 'onetime' && once[0].price === 9900, short(once));
});

await check('paid payments are orders on their own dates, with their gateway and transaction id', async () => {
    const note = (id) => after.orders.find((o) => o.note === `ARMember payment ${id}`);
    const a1 = note(seed.a1);
    expect(a1 && a1.total === 2000 && a1.status === 'paid' && a1.method === 'stripe' && a1.type === 'subscription' && a1.customer === 'alice@anypress.example' && a1.charges[0] === 'ch_alice_1' && a1.items[0].variation > 0 && a1.date === '2026-06-01 12:00:00', short(a1));
    const b1 = note(seed.b1);
    expect(b1 && b1.total === 20000 && b1.method === 'offline_payment' && b1.title === 'ARMember (PayPal)' && b1.charges[0] === 'PAYPAL-BOB', short(b1));
    const t1 = note(seed.t1);
    expect(t1 && t1.total === 500 && t1.date === '2026-03-03 11:58:00', short(t1));
    // On a UTC-8 site, an IPN that came 9 hours late (paid 03:00 UTC, logged 04:00 site time = 12:00 UTC) keeps PayPal's
    // UTC time, an on-time one too, and only a date after the log was made (which the IPN never writes) is read as site time.
    const late = await php(`add_filter('pre_option_timezone_string', fn () => 'America/Los_Angeles');
        $at = new ReflectionMethod(\\AnyPressClient\\Moving\\ARMemberImport::class, 'paid_at');
        $log = fn ($paid, $made) => (object) ['arm_payment_gateway' => 'paypal', 'arm_payment_date' => $paid, 'arm_created_date' => $made];
        $out = [$at->invoke(null, $log('2026-03-03 03:00:00', '2026-03-03 04:00:00')), $at->invoke(null, $log('2026-03-03 04:00:00', '2026-03-03 04:00:00')), $at->invoke(null, $log('2026-03-03 13:00:00', '2026-03-03 04:00:00'))];
        echo json_encode($out);`);
    expect(JSON.stringify(late) === JSON.stringify(['2026-03-03 03:00:00', '2026-03-03 04:00:00', '2026-03-03 21:00:00']), short(late));
    const e1 = note(seed.e1);
    expect(e1 && e1.type === 'payment' && e1.total === 9900 && e1.title === 'ARMember (Bank Transfer)' && e1.items[0].type === 'onetime', short(e1));
    expect(note(seed.d1) && !after.orders.some((o) => o.customer === 'zed@anypress.example'), 'dave\'s payment missing, or the unpaid one came across');
    expect(after.customers.length === 5 && after.customers.every((c) => c.email && c.name.endsWith('Member') && c.user > 0), short(after.customers));
});

await check('subscriptions keep their start date, next due date and renewals paid; Stripe ones keep their Stripe ids', async () => {
    const alice = after.subscriptions.find((s) => s.email === 'alice@anypress.example');
    expect(alice && alice.status === 'active' && alice.collection === 'automatic' && alice.stripe === 'sub_test_alice' && alice.customer === 'cus_test_alice' && alice.next === date(ALICE_NEXT) && alice.created === date(at(2026, 6, 1)) && alice.interval === 'monthly' && alice.amount === 2000 && alice.bills === 3, short(alice));
    expect(after.orders.find((o) => o.id === alice.parent)?.note === `ARMember payment ${seed.a1}`, short(alice));
    const bob = after.subscriptions.find((s) => s.email === 'bob@anypress.example');
    expect(bob && bob.status === 'active' && bob.collection === 'manual' && bob.stripe === '' && bob.next === date(BOB_NEXT) && bob.created === date(at(2026, 3, 10)) && bob.interval === 'yearly' && bob.amount === 20000 && bob.bills === 1 && bob.method === 'offline_payment', short(bob));
    expect(after.orders.find((o) => o.id === bob.parent)?.note === `ARMember payment ${seed.b1}`, short(bob));
    // FluentCart's own recount, as it runs on each renewal: the paid trial isn't a period, alice's third payment whose
    // log is gone still is.
    const recount = await php(`echo json_encode(array_map(fn ($id) => \\FluentCart\\App\\Models\\Subscription::find($id)->calculateBillCount(), [${alice.id}, ${bob.id}]));`);
    expect(recount[0] === 3 && recount[1] === 1, short(recount));
    const gina = after.subscriptions.find((s) => s.email === 'gina@anypress.example');
    expect(gina && gina.status === 'trialing' && gina.trial === 7 && gina.trial_end === date(GINA_TRIAL_END) && gina.stripe === 'sub_test_gina' && gina.customer === 'cus_test_gina' && gina.next === date(GINA_TRIAL_END) && gina.bills === 0, short(gina));
    expect(after.orders.find((o) => o.id === gina.parent)?.note === `ARMember plan ${seed.gold} of user ${seed.users.gina}`, short(gina));
    expect(after.subscriptions.length === 3, short(after.subscriptions));
});

await check('nothing was sent to Stripe, ARMember\'s data is untouched, no email, nothing in debug.log', async () => {
    const log = await cli.playground.readFileAsText('/wordpress/wp-content/debug.log').catch(() => '');
    const lines = log.split('\n').filter((l) => /anypress-client|ARMemberImport|SureCartBilling/.test(l));
    expect(after.stripe.length === 0 && after.source === start.source && after.mail.length === 0 && lines.length === 0, short({ stripe: after.stripe, mail: after.mail, log: lines.slice(0, 5) }));
});

await check('FluentCart asks for the manual subscription\'s next payment itself', async () => {
    const bob = after.subscriptions.find((s) => s.email === 'bob@anypress.example');
    // ARMember's payments are real ones, so they come across as live orders; this test store runs FluentCart in test
    // mode, so it is live for this one request (FluentCart reads its settings once per request).
    const mode = (m) => php(`$s = get_option('fluent_cart_store_settings', []); $s['order_mode'] = '${m}'; update_option('fluent_cart_store_settings', $s); echo json_encode([]);`);
    await mode('live');
    const res = await php(`
        $sub = \\FluentCart\\App\\Models\\Subscription::find(${bob.id});
        $made = \\FluentCart\\App\\Modules\\StoreManagedRenewal\\Services\\RenewalService::createRenewalOrders($sub);
        $o = \\FluentCart\\App\\Models\\Order::where('parent_id', $sub->parent_order_id)->where('type', 'renewal')->first();
        echo json_encode(['error' => is_wp_error($made) ? $made->get_error_message() : null, 'status' => $o ? $o->payment_status : null, 'total' => $o ? (int) $o->total_amount : null]);`);
    await mode('test');
    expect(!res.error && res.total === 20000 && res.status !== 'paid', short(res));
});

await check('it runs once', async () => {
    const res = await ability('switch-armember', {});
    expect(res.status === 409, short(res));
});

await check('a Stripe renewal webhook is recorded by FluentCart on the moved subscription, once', async () => {
    const now = Math.floor(Date.now() / 1000);
    const invoice = { id: 'in_renew', object: 'invoice', billing_reason: 'subscription_cycle', subscription: 'sub_test_alice', customer: 'cus_test_alice', amount_paid: 2000, currency: 'usd', status: 'paid', livemode: false, payment_intent: { id: 'pi_renew', object: 'payment_intent' } };
    await php(`update_option('stripe-fake', json_decode(${JSON.stringify(JSON.stringify({
        'events/evt_renew': { id: 'evt_renew', object: 'event', type: 'invoice.paid', livemode: false, data: { object: { ...invoice, payment_intent: 'pi_renew' } } },
        'invoices/in_renew': invoice,
        'payment_intents/pi_renew': { id: 'pi_renew', object: 'payment_intent', latest_charge: { id: 'ch_renew', created: now, payment_method_details: { type: 'card', card: { last4: '4242', brand: 'visa' } } } },
        'subscriptions/sub_test_alice': { id: 'sub_test_alice', object: 'subscription', status: 'active', customer: 'cus_test_alice', current_period_start: now, current_period_end: now + 30 * 86400, plan: { amount: 2000, currency: 'usd' }, latest_invoice: { id: 'in_renew', status: 'paid' } },
    }))}, true), false); echo json_encode([]);`);
    const hook = async () => {
        const res = await fetch(`${base}/?fluent-cart=fct_payment_listener_ipn&method=stripe`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ id: 'evt_renew', object: 'event', type: 'invoice.paid', livemode: false }) });
        return { status: res.status, text: (await res.text()).slice(-300) };
    };
    const first = await hook();
    const now1 = await state();
    const sub = now1.subscriptions.find((s) => s.stripe === 'sub_test_alice');
    const renewals = now1.orders.filter((o) => o.parent === sub.parent && o.type === 'renewal');
    expect(first.status === 200, short(first));
    expect(renewals.length === 1 && renewals[0].charges[0] === 'pi_renew' && renewals[0].total === 2000 && sub.bills === 4, short({ sub, renewals }));
    const again = await hook();
    const now2 = await state();
    expect(again.status === 200 && now2.orders.filter((o) => o.type === 'renewal' && o.parent === sub.parent).length === 1, `a second delivery made another renewal: ${short(again)}`);
});

await check('undo keeps the renewed subscription and takes out everything else the switch made', async () => {
    const dry = await wp('wp anypress armember switch --user=admin --undo --dry-run --format=json');
    // Kept: alice's subscription, her two paid orders and renewal, alice, and the Gold product (Lifetime Pass goes).
    expect(dry.removed.kept === 1 && dry.removed.subscriptions === 2 && dry.removed.products === 1 && dry.removed.customers === 3, short(dry));
    const res = await ability('switch-armember', { undo: true });
    expect(res.status === 200 && res.data.undo, short(res));
    const now = await state();
    expect(now.subscriptions.length === 1 && now.subscriptions[0].stripe === 'sub_test_alice' && now.customers.length === 2 && now.products.length === 1 && now.products[0].title === 'Gold', short(now));
    // Alice stays with her kept subscription, so her addresses stay; the others' go.
    expect(now.addresses.length === 2 && now.addresses.every((a) => a.email === 'alice@anypress.example'), short(now.addresses));
    // Bob was a customer before the switch, so he stays, with the location the switch filled emptied again.
    const place = Object.fromEntries(now.customers.map((c) => [c.email, c.place]));
    expect(place['alice@anypress.example'] === 'Portland|OR|97201|US' && place['bob@anypress.example'] === '|||', short(place));
});

await check('the command runs it again without making the kept subscription, its product or its orders twice', async () => {
    const res = await wp('wp anypress armember switch --user=admin --format=json');
    expect(res.fixed.some((f) => f.startsWith('1 subscriptions were already in FluentCart')) && res.fixed.some((f) => f.startsWith('1 Stripe subscriptions came across')), short(res.fixed));
    const now = await state();
    expect(now.subscriptions.filter((s) => s.stripe === 'sub_test_alice').length === 1 && now.subscriptions.length === 3, short(now.subscriptions));
    const counts = now.products.reduce((all, p) => ({ ...all, [p.plan]: (all[p.plan] || 0) + 1 }), {});
    expect(Object.values(counts).every((n) => n === 1) && now.products.length === 2, short(now.products.map((p) => [p.id, p.plan, p.title])));
    for (const id of [seed.a1, seed.a2]) {
        expect(now.orders.filter((o) => o.note === `ARMember payment ${id}`).length === 1, `payment ${id} twice`);
    }
    expect(now.stripe.every((c) => c.startsWith('GET ')) && now.source === start.source, short({ stripe: now.stripe }));
    // Alice already had her addresses, so she keeps them and gets no second pair; Bob's come back.
    expect(now.addresses.length === 4 && now.addresses.filter((a) => a.email === 'alice@anypress.example').length === 2 && res.fixed.some((f) => f.startsWith('2 billing and shipping addresses came across')), short({ addresses: now.addresses, fixed: res.fixed }));
});

// ---- Plans into a product the admin made: an undo, then FluentCart products set up by hand with their variations, and
// the switch again with a map from ARMember plans to those variations.
const made = await (async () => {
    await ability('switch-armember', { undo: true });
    return php(`
    $variant = function ($product, $title, $price, $type, $interval = '') {
        $info = ['payment_type' => $type];
        if ($type === 'subscription') { $info += ['repeat_interval' => $interval, 'times' => 0]; }
        return (int) \\FluentCart\\App\\Models\\ProductVariation::create(['post_id' => $product, 'variation_title' => $title, 'item_price' => $price * 100, 'payment_type' => $type, 'fulfillment_type' => 'digital', 'item_status' => 'active', 'stock_status' => 'in-stock', 'other_info' => $info])->id;
    };
    $product = function ($title) { return wp_insert_post(['post_type' => 'fluent-products', 'post_status' => 'publish', 'post_title' => $title]); };
    $membership = $product('Membership');
    // A yearly ARMember plan with one member who pays each year, as most small memberships run.
    global $wpdb;
    $wpdb->insert($wpdb->prefix . 'arm_subscription_plans', ['arm_subscription_plan_name' => 'Individual Annual with Paper Newsletter', 'arm_subscription_plan_description' => '', 'arm_subscription_plan_type' => 'recurring', 'arm_subscription_plan_options' => maybe_serialize(['access_type' => 'finite', 'payment_type' => 'subscription', 'recurring' => ['type' => 'Y', 'years' => 1, 'time' => 'infinite']]), 'arm_subscription_plan_amount' => 45]);
    $annual = (int) $wpdb->insert_id;
    $ivy = wp_insert_user(['user_login' => 'ivy', 'user_email' => 'ivy@anypress.example', 'user_pass' => wp_generate_password(), 'first_name' => 'Ivy', 'last_name' => 'Member', 'role' => 'subscriber']);
    update_user_meta($ivy, 'arm_user_plan_ids', [$annual]);
    update_user_meta($ivy, 'arm_user_plan_' . $annual, ['arm_start_plan' => ${at(2026, 4, 15)}, 'arm_expire_plan' => ${BOB_NEXT}, 'arm_payment_mode' => 'manual_subscription', 'arm_payment_cycle' => 0, 'arm_user_gateway' => 'paypal', 'arm_next_due_payment' => ${BOB_NEXT}, 'arm_completed_recurring' => 1]);
    $wpdb->insert($wpdb->prefix . 'arm_payment_log', ['arm_user_id' => $ivy, 'arm_plan_id' => $annual, 'arm_payment_gateway' => 'paypal', 'arm_payment_type' => 'subscription', 'arm_transaction_id' => 'PAYPAL-IVY', 'arm_transaction_status' => 'completed', 'arm_payment_date' => '2026-04-15 12:00:00', 'arm_amount' => 45, 'arm_currency' => 'USD', 'arm_created_date' => '2026-04-15 12:00:00']);
    $payment = (int) $wpdb->insert_id;
    $individual = $product('Individual Annual');
    echo json_encode(['product' => $membership, 'standard' => $variant($membership, 'Standard', 99, 'onetime'), 'print' => $variant($membership, 'With print newsletter', 120, 'onetime'), 'monthly' => $variant($membership, 'Monthly', 20, 'subscription', 'monthly'), 'annual' => $annual, 'individual' => $individual, 'paper' => $variant($individual, 'Print newsletter', 50, 'subscription', 'yearly'), 'payment' => $payment]);`);
})();

await check('the check lists the ARMember plans and the variations to put their members into, with their ids', async () => {
    const res = await ability('check-armember', {}, { method: 'GET' });
    const note = res.data.preflight.warnings.find((w) => w.startsWith('To put a plan\'s members into a product you made')) || '';
    expect(note.includes(`${seed.life} Lifetime Pass`) && note.includes(`${made.print} Membership › With print newsletter (one payment)`) && note.includes(`${made.monthly} Membership › Monthly (monthly)`), short(res.data.preflight.warnings));
});

await check('a map that can\'t be used is refused before anything changes', async () => {
    const before = await state();
    for (const [map, says] of [
        [{ [seed.life]: made.monthly }, 'is paid once, but Membership › Monthly is a subscription'],
        [{ [seed.gold]: made.monthly }, 'has more than one payment cycle'],
        [{ [seed.life]: 999999 }, 'FluentCart has no variation 999999'],
    ]) {
        const res = await ability('switch-armember', { map });
        expect(res.status >= 400 && JSON.stringify(res.data).includes(says), short(res));
    }
    const after = await state();
    expect(after.orders.length === before.orders.length && after.products.length === before.products.length && after.subscriptions.length === before.subscriptions.length, 'the refused switch changed FluentCart');
});

await check('a mapped plan\'s members go into the chosen variation, with their own price and dates, and no product is made for it', async () => {
    const res = await wp(`wp anypress armember switch --user=admin --map=${seed.life}:${made.print},${made.annual}:${made.paper} --format=json`);
    const now = await state();
    expect(!now.products.some((p) => p.plan === seed.life || p.plan === made.annual) && now.products.some((p) => p.id === made.product), short(now.products.map((p) => [p.id, p.plan, p.title])));
    // Ivy keeps her $45 a year and her dates on the $50 variation she was put into.
    const ivy = now.subscriptions.find((s) => s.email === 'ivy@anypress.example');
    expect(ivy && ivy.variation === made.paper && ivy.amount === 4500 && ivy.interval === 'yearly' && ivy.created.startsWith('2026-04-15') && ivy.next.slice(0, 10) === new Date(BOB_NEXT * 1000).toISOString().slice(0, 10) && ivy.collection === 'manual', short(ivy));
    const paid = now.orders.find((o) => o.note === `ARMember payment ${made.payment}`);
    expect(paid && paid.items[0].variation === made.paper && paid.total === 4500, short(paid));
    const erin = now.orders.find((o) => o.note === `ARMember payment ${seed.e1}`);
    expect(erin && erin.items.length === 1 && erin.items[0].variation === made.print && erin.total === 9900 && erin.date.startsWith('2026-05-05'), short(erin));
    const item = await php(`$i = \\FluentCart\\App\\Models\\OrderItem::where('object_id', ${made.print})->first(); echo json_encode(['post' => (int) $i->post_id, 'title' => $i->title]);`);
    expect(item.post === made.product && item.title === 'Membership › With print newsletter', short(item));
});

await check('undo leaves the product the admin made', async () => {
    const res = await ability('switch-armember', { undo: true });
    const now = await state();
    const mine = now.products.find((p) => p.id === made.product);
    const individual = now.products.find((p) => p.id === made.individual);
    expect(res.status === 200 && mine && mine.variations.length === 3 && individual && individual.variations.length === 1 && !now.orders.some((o) => o.note === `ARMember payment ${seed.e1}`) && !now.subscriptions.some((s) => s.email === 'ivy@anypress.example'), short({ res, products: now.products }));
});

const failed = results.filter((ok) => !ok).length;
console.log(`\n${results.length - failed} passed, ${failed} failed (site type ${SITE_TYPE})`);
if (!SERVE) {
    process.exit(failed ? 1 : 0);
}
