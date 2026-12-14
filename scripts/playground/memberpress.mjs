// End-to-end test of the MemberPress switch (`wp anypress memberpress switch` and the check-memberpress /
// switch-memberpress abilities): everyone with an active MemberPress membership into the FluentCommunity space or
// course for it, with a FluentCRM tag and end date, on WordPress Playground as a store of the community site type (the
// AnyPress theme, FluentCommunity and FluentCRM at the store template's versions, AnyPress Client from this checkout
// with ANYPRESS_TENANT_ROLES community). MemberPress is a paid plugin, not on wordpress.org, so it isn't installed:
// the seed writes its memberships (memberpressproduct posts) and its transactions and subscriptions tables with
// MemberPress's own column names, as a moved-in website with MemberPress switched off has them. Checks: the check counts
// only active memberships and changes nothing; an unknown map target is refused; the switch makes a private space for
// an unmapped membership, enrols a mapped course's students, tags contacts (a new one as transactional, an existing
// one keeping its tags), holds back email and leaves MemberPress's data alone; running again is refused; undo puts
// everything back. Billing (FluentCart on, Stripe in test mode with a stand-in for Stripe's API): a Stripe
// subscription becomes a FluentCart subscription with the same Stripe id on a draft product, a two-weekly one and a
// PayPal one stay; undo takes it out; a Stripe invoice.paid webhook is recorded once as a FluentCart renewal; undo then
// keeps the renewed subscription. Sales: past payments (Stripe live, PayPal with tax, a refund) become FluentCart orders
// on draft products, a test-mode payment stays behind, no email; undo takes them out; with billing too, a moved
// subscription's first payment is left to billing's order and the membership's product is shared, then undone.
//
//   cd scripts/playground && npm ci
//   npm run memberpress                   # exit 1 on a failure
//   npm run memberpress -- --serve        # leave the site running at http://127.0.0.1:9407 (admin / password)
//
// Needs packages/anypress-client/vendor (composer install in packages/anypress-client), a waas-provisioning-api
// checkout next to this repository (its store template's roles.json; or ANYPRESS_API_DIR), and network access to
// downloads.wordpress.org.

import { randomBytes } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { wpCLI } from '@wp-playground/blueprints';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const API = process.env.ANYPRESS_API_DIR || resolve(ROOT, '../waas-provisioning-api');
const THEME = resolve(HERE, 'preview-zips/anypress.zip');
const WP = process.env.PLAYGROUND_WP || '7.1.3';
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9407);
const SERVE = process.argv.includes('--serve');
const SITE_TYPE = 'community';
// The version the store template installs (templates/anypress-store/build.sh).
const FLUENT_COMMUNITY = process.env.FLUENT_COMMUNITY || '2.17.0';
// The version the store template installs (templates/anypress-store/build.sh).
const FLUENT_CRM = process.env.FLUENT_CRM || '3.3.1';
// The version the store template installs (templates/anypress-store/build.sh).
const FLUENT_CART = process.env.FLUENT_CART || '2.3.4';
const SITE_KEY = randomBytes(24).toString('hex');
const USER_TOKEN = randomBytes(24).toString('hex');
const REPORTS = process.env.MEMBERPRESS_REPORT_DIR;
const keep = (name, text) => REPORTS && (mkdirSync(REPORTS, { recursive: true }), writeFileSync(resolve(REPORTS, name), typeof text === 'string' ? text : JSON.stringify(text, null, 2)));

for (const [path, fix] of [[resolve(CLIENT, 'vendor/autoload.php'), 'run composer install in packages/anypress-client'], [resolve(API, 'templates/anypress-store/roles.json'), 'set ANYPRESS_API_DIR to a waas-provisioning-api checkout']]) {
    if (!existsSync(path)) {
        console.error(`${path} is missing: ${fix} first.`);
        process.exit(1);
    }
}

const blueprint = {
    landingPage: '/portal/courses',
    login: SERVE,
    features: { networking: true },
    steps: [
        // Background updates and WP-Cron off: nothing changes mid-test, and cron sends no email.
        { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: true, WP_DEBUG_DISPLAY: false, AUTOMATIC_UPDATER_DISABLED: true, DISABLE_WP_CRON: true } },
        { step: 'writeFile', path: '/tmp/wp-cli.phar', data: { resource: 'url', url: 'https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar' } },
        { step: 'writeFile', path: '/wordpress/wp-cli.yml', data: 'require:\n  - /tmp/wp-cli-no-pager.php\n' },
        // WP-CLI 3 looks for a pager with `command -v less`, which crashes Playground's PHP: help prints as it is.
        { step: 'writeFile', path: '/tmp/wp-cli-no-pager.php', data: "<?php putenv('PAGER=');\n" },
        { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(THEME) }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-community.${FLUENT_COMMUNITY}.zip` }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-crm.${FLUENT_CRM}.zip` }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-cart.${FLUENT_CART}.zip` }, options: { activate: true } },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/fake-stripe.php',
            data: `<?php
// Test only: FluentCart's Stripe in test mode with made-up keys, and Stripe's API answered from the mp_fake_stripe
// option (path => object), so a renewal webhook can be played without a Stripe account. Requests are logged in
// mp_stripe_calls. Nothing leaves the site.
define('FCT_STRIPE_TEST_PUBLIC_KEY', 'pk_test_playground');
define('FCT_STRIPE_TEST_SECRET_KEY', 'sk_test_playground');
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://api.stripe.com/v1/') !== 0) {
        return $pre;
    }
    $path = strtok(substr($url, strlen('https://api.stripe.com/v1/')), '?');
    $calls = (array) get_option('mp_stripe_calls', []);
    $calls[] = ($args['method'] ?? 'GET') . ' ' . $path;
    update_option('mp_stripe_calls', $calls, false);
    $known = (array) get_option('mp_fake_stripe', []);
    $body = $known[$path] ?? ['error' => ['type' => 'invalid_request_error', 'message' => 'No such object: ' . $path]];
    return ['headers' => [], 'body' => wp_json_encode($body), 'response' => ['code' => isset($known[$path]) ? 200 : 404, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);
// Playground's SQLite lacks MySQL's JSON_UNQUOTE, which FluentCart's customer stats and reports use; SQLite's
// json_extract already returns strings unquoted, so passing the value through gives MySQL's answer.
if (isset($GLOBALS['wpdb']->dbh) && is_object($GLOBALS['wpdb']->dbh) && method_exists($GLOBALS['wpdb']->dbh, 'get_connection')) {
    $GLOBALS['wpdb']->dbh->get_connection()->get_pdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($v) => $v, 1);
}
`,
        },
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(resolve(API, 'templates/anypress-store/roles.json'), 'utf8') },
        // A store sold as a community site: its site key and site type come from the container's environment.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/memberpress-test.php',
            data: `<?php
// Test only: X-Test-User: <token>:<login> signs the request in as that user; an editor exists to check permissions.
// Every email WordPress actually tries to send (sent or failed) is counted in the mp_test_mail option.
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
$count = function () { update_option('mp_test_mail', (int) get_option('mp_test_mail', 0) + 1, false); };
add_action('wp_mail_succeeded', $count);
add_action('wp_mail_failed', $count);
// Stands in for a plugin that emails each new student, to show the switch holds such email back.
add_action('fluent_community/course/enrolled', function ($course, $user_id) { wp_mail(get_userdata($user_id)->user_email, 'Welcome to ' . $course->title, 'Hello'); }, 10, 2);
`,
        },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'setSiteOptions', options: { blogname: 'Playground Members Club', permalink_structure: '/%postname%/' } },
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
console.log(`WordPress ${WP} on PHP ${PHP} at ${base}, site type ${SITE_TYPE}, FluentCommunity ${FLUENT_COMMUNITY}, FluentCRM ${FLUENT_CRM}`);

async function php(code) {
    let out;
    try {
        out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; wp_set_current_user(1); ${code}` });
    } catch (error) {
        const log = await cli.playground.readFileAsText('/wordpress/wp-content/debug.log').catch(() => '');
        throw new Error(`PHP failed (${String(error.message).split('\n')[0]}); debug.log ends: ${log.slice(-1500)}`);
    }
    const text = out.text.trim();
    const start = text.search(/[[{]/);
    if (start < 0) return text;
    try {
        return JSON.parse(text.slice(start));
    } catch {
        return text;
    }
}
async function wp(command) {
    let text;
    try {
        text = (await wpCLI(cli.playground, { command })).text.trim();
    } catch (error) {
        text = String(error.message ?? error);
    }
    if (command.includes('--format=json')) {
        const start = text.indexOf('{\n');
        try {
            return JSON.parse(text.slice(start < 0 ? text.indexOf('{') : start));
        } catch (error) {
            keep('last-not-json.txt', text);
            throw new Error(`not JSON (${error.message}): ${text.slice(0, 300)} ... ${text.slice(-500)}`);
        }
    }
    return text;
}
async function ability(name, input, { as = 'admin', method = 'POST' } = {}) {
    const url = `${base}/wp-json/wp-abilities/v1/abilities/${name}/run`;
    const headers = { 'content-type': 'application/json' };
    if (as) headers['x-test-user'] = `${USER_TOKEN}:${as}`;
    const query = method === 'GET' && input ? '?' + new URLSearchParams(Object.entries(input).map(([k, v]) => [`input[${k}]`, String(v)])) : '';
    const res = await fetch(url + query, { method, headers, body: method === 'GET' ? undefined : JSON.stringify(input === undefined ? {} : { input }) });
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
let failed = 0;
async function check(name, fn) {
    try {
        await fn();
        results.push([true, name]);
        console.log(`  ok    ${name}`);
    } catch (error) {
        results.push([false, name]);
        failed++;
        console.log(`  FAIL  ${name}\n        ${error.message}`);
    }
}
const expect = (condition, message) => {
    if (!condition) throw new Error(message);
};
const short = (value) => String(JSON.stringify(value)).slice(0, 900);
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

const TARGET = ['fcom_spaces', 'fcom_space_user', 'fcom_xprofile', 'fc_subscribers', 'fc_tags', 'fc_subscriber_pivot', 'fc_subscriber_meta', 'fct_customers', 'fct_orders', 'fct_order_items', 'fct_subscriptions', 'fct_product_details', 'fct_product_variations'];
/** A fingerprint of FluentCommunity's and FluentCRM's tables, of MemberPress's data, and the mail counter. */
async function snapshot() {
    return php(`global $wpdb; $p = $wpdb->prefix; $out = [];
    foreach (${JSON.stringify(TARGET)} as $t) {
        $rows = $wpdb->get_results("SELECT * FROM {$p}{$t}", ARRAY_A);
        foreach ($rows as &$r) { unset($r['updated_at'], $r['last_activity']); }
        $out[$t] = ['rows' => count($rows), 'hash' => md5(json_encode($rows))];
    }
    $out['crm_fields'] = ['rows' => 0, 'hash' => md5(json_encode(get_option('_fluentcrm_contact_custom_fields') ?: fluentcrm_get_option('contact_custom_fields', [])))];
    $source = [
        $wpdb->get_results("SELECT ID, post_type, post_status, post_title FROM {$p}posts WHERE post_type = 'memberpressproduct' ORDER BY ID", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$p}mepr_transactions ORDER BY id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$p}mepr_subscriptions ORDER BY id", ARRAY_A),
    ];
    echo json_encode(['tables' => $out, 'source' => md5(json_encode($source)), 'mail' => (int) get_option('mp_test_mail', 0)]);`);
}
const rows = (snap) => Object.fromEntries(Object.entries(snap.tables).map(([t, v]) => [t, v.rows]));

// ---- Seed: MemberPress's memberships, transactions and subscriptions; a FluentCommunity course; a FluentCRM contact.
const seed = await php(String.raw`
$user = fn ($login, $first = '') => ($u = get_user_by('login', $login)) ? $u->ID : wp_insert_user(['user_login' => $login, 'user_email' => "$login@example.com", 'first_name' => $first, 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$ana = $user('ana', 'Ana'); $ben = $user('ben', 'Ben'); $cal = $user('cal'); $dee = $user('dee'); $eve = $user('eve'); $fay = $user('fay');
global $wpdb; $p = $wpdb->prefix;
// MemberPress's tables, with the columns it keeps (a subset of them is enough for the switch).
$wpdb->query("CREATE TABLE {$p}mepr_transactions (id bigint(20) NOT NULL AUTO_INCREMENT, amount decimal(16,2) NOT NULL, total decimal(16,2) DEFAULT 0, user_id bigint(20) NOT NULL, product_id bigint(20) NOT NULL, coupon_id bigint(20) DEFAULT 0, trans_num varchar(255) DEFAULT NULL, status varchar(255) DEFAULT 'pending', txn_type varchar(255) DEFAULT 'payment', gateway varchar(255) DEFAULT 'manual', subscription_id bigint(20) DEFAULT NULL, created_at datetime NOT NULL, expires_at datetime DEFAULT '0000-00-00 00:00:00', PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE {$p}mepr_subscriptions (id bigint(20) NOT NULL AUTO_INCREMENT, user_id bigint(20) NOT NULL, product_id bigint(20) NOT NULL, subscr_id varchar(255) DEFAULT '', gateway varchar(255) DEFAULT 'manual', price decimal(16,2) NOT NULL, period int(11) DEFAULT 1, period_type varchar(20) DEFAULT 'months', status varchar(20) DEFAULT 'pending', created_at datetime NOT NULL, PRIMARY KEY (id))");
$mk = fn ($title, $excerpt = '') => wp_insert_post(['post_type' => 'memberpressproduct', 'post_title' => $title, 'post_excerpt' => $excerpt, 'post_status' => 'publish'], true);
$gold = $mk('Gold', 'Everything, every week.');
$silver = $mk('Silver');
$bronze = $mk('Bronze');
$txn = function ($who, $what, $status, $expires, $sub = null) use ($wpdb, $p) {
    $wpdb->insert("{$p}mepr_transactions", ['amount' => 20, 'total' => 20, 'user_id' => $who, 'product_id' => $what, 'trans_num' => wp_generate_password(10, false), 'status' => $status, 'gateway' => 'stripe', 'subscription_id' => $sub, 'created_at' => gmdate('Y-m-d H:i:s', time() - 86400 * 40), 'expires_at' => $expires]);
};
$future = gmdate('Y-m-d H:i:s', time() + 86400 * 60);
$later = gmdate('Y-m-d H:i:s', time() + 86400 * 400);
$past = gmdate('Y-m-d H:i:s', time() - 86400 * 10);
$wpdb->insert("{$p}mepr_subscriptions", ['user_id' => $ben, 'product_id' => $gold, 'subscr_id' => 'sub_test_ben', 'gateway' => 'stripe', 'price' => 20, 'status' => 'active', 'created_at' => gmdate('Y-m-d H:i:s')]);
$txn($ana, $gold, 'complete', '0000-00-00 00:00:00');     // lifetime
$txn($ben, $gold, 'complete', $past, 1);                  // an old payment that ran out ...
$txn($ben, $gold, 'complete', $future, 1);                // ... and this month's
$txn($cal, $gold, 'complete', $past);                     // ran out: no access
$txn($fay, $gold, 'confirmed', $later);                   // a free trial still running
$txn($dee, $silver, 'complete', $future);
$txn($eve, $silver, 'refunded', $future);                 // refunded: no access
$txn($cal, $bronze, 'failed', $future);                   // failed: no access
// A FluentCommunity course Silver is mapped to, and Ben already in FluentCRM with a tag of his own.
$req = new WP_REST_Request('POST', '/fluent-community/v2/admin/courses');
$req->set_body_params(['title' => 'Members course', 'description' => 'For Silver members.', 'privacy' => 'private', 'course_type' => 'self_paced', 'status' => 'published']);
$made = rest_get_server()->response_to_data(rest_do_request($req), false);
$course = (int) ($made['course']['id'] ?? (is_object($made['course'] ?? null) ? $made['course']->id : 0));
$vip = FluentCrmApi('tags')->importBulk([['title' => 'VIP', 'slug' => 'vip']]);
FluentCrmApi('contacts')->createOrUpdate(['email' => 'ben@example.com', 'first_name' => 'Ben', 'status' => 'subscribed', 'tags' => [(int) $vip[0]->id]], false, false);
delete_option('mp_test_mail');
echo json_encode(['seed' => compact('gold', 'silver', 'bronze', 'course'), 'mepr' => defined('MEPR_VERSION'), 'crm' => function_exists('FluentCrmApi')]);
`);
keep('seed.json', seed);

await check('seed: a community store with FluentCommunity and FluentCRM on, MemberPress data and no MemberPress plugin', async () => {
    expect(seed.seed?.course > 0 && seed.mepr === false && seed.crm === true, short(seed));
});

const { gold, silver, course } = seed.seed;
const MAP = `${silver}:${course}`;
const start = await snapshot();

await check('the check counts only active memberships, warns that payments stay, and changes nothing', async () => {
    const dry = await wp(`wp anypress memberpress switch --map=${MAP} --dry-run --format=json --user=admin`);
    keep('dry-run.json', dry);
    const p = dry.preflight;
    expect(p.ready && p.source === 'memberpress' && !p.blockers.length, short(p));
    expect(same(p.sources.memberpress.counts, { memberships: 3, members: 4, access: 4, mapped: 1, subscriptions: 1 }), short(p.sources.memberpress.counts));
    expect(p.warnings.some((w) => w.includes('Payments don')), short(p.warnings));
    expect(dry.lost.some((l) => l.includes('subscriptions')), short(dry.lost));
    const viaAbility = await ability('anypress/check-memberpress', { from: 'memberpress' }, { method: 'GET' });
    expect(viaAbility.status === 200 && viaAbility.data.preflight.ready, `check-memberpress: HTTP ${viaAbility.status} ${short(viaAbility.data)}`);
    expect(same((await snapshot()).tables, start.tables), 'the dry run changed something');
});

await check('a map to a space that isn\'t there is refused', async () => {
    const dry = await wp(`wp anypress memberpress switch --map=${gold}:999999 --dry-run --format=json --user=admin`);
    expect(!dry.preflight.ready && dry.preflight.blockers.some((b) => b.includes('999999')), short(dry.preflight));
});

let added;
await check('the switch gives each active member their space or course, tags them, holds back email, leaves MemberPress alone', async () => {
    const run = await wp(`wp anypress memberpress switch --map=${MAP} --format=json --user=admin`);
    keep('switch.json', run);
    expect(!run.dry_run && run.compare.every((r) => r.missing === 0 && r.added === r.source), short(run.compare));
    const after = await snapshot();
    added = rows(after);
    expect(after.mail === start.mail, `email sent: ${start.mail} -> ${after.mail} (held back ${run.emails_blocked})`);
    expect(after.source === start.source, 'MemberPress\'s data changed');
});

await check('spaces, students, tags and end dates are right', async () => {
    const d = await php(`global $wpdb; $p = $wpdb->prefix;
        $in = fn ($space) => $wpdb->get_col($wpdb->prepare("SELECT u.user_login FROM {$p}fcom_space_user m JOIN {$p}users u ON u.ID = m.user_id WHERE m.space_id = %d AND m.status = 'active' ORDER BY u.user_login", $space));
        $spaces = $wpdb->get_results("SELECT id, title, privacy, type FROM {$p}fcom_spaces WHERE type = 'community' ORDER BY id", ARRAY_A);
        foreach ($spaces as &$s) { $s['members'] = $in($s['id']); }
        $contacts = [];
        foreach (\\FluentCrm\\App\\Models\\Subscriber::orderBy('email')->get() as $c) {
            $contacts[$c->email] = ['status' => $c->status, 'tags' => $c->tags()->pluck('title')->sort()->values()->toArray(), 'ends' => $c->custom_fields()['memberpress_expires'] ?? null];
        }
        echo json_encode(['spaces' => $spaces, 'course' => $in(${course}), 'contacts' => $contacts]);`);
    keep('detail.json', d);
    expect(d.spaces.length === 2, short(d.spaces));
    const byTitle = Object.fromEntries(d.spaces.map((s) => [s.title, s]));
    expect(byTitle.Gold?.privacy === 'private' && same(byTitle.Gold.members, ['ana', 'ben', 'fay']), short(byTitle.Gold));
    expect(byTitle.Bronze && same(byTitle.Bronze.members, []), `Bronze has no active members, so an empty space: ${short(byTitle.Bronze)}`);
    expect(same(d.course, ['dee']), `the mapped course: ${short(d.course)}`);
    const c = d.contacts;
    expect(same(Object.keys(c), ['ana@example.com', 'ben@example.com', 'dee@example.com', 'fay@example.com']), short(Object.keys(c)));
    expect(c['ana@example.com'].status === 'transactional' && same(c['ana@example.com'].tags, ['MemberPress: Gold']) && c['ana@example.com'].ends === 'never', short(c['ana@example.com']));
    expect(c['ben@example.com'].status === 'subscribed' && same(c['ben@example.com'].tags, ['MemberPress: Gold', 'VIP']) && /^\d{4}-\d{2}-\d{2}$/.test(c['ben@example.com'].ends), short(c['ben@example.com']));
    expect(same(c['dee@example.com'].tags, ['MemberPress: Silver']), short(c['dee@example.com']));
});

await check('running again is refused; undo puts everything back', async () => {
    const again = await ability('anypress/switch-memberpress', {});
    expect(again.status === 409, `switch-memberpress: HTTP ${again.status} ${short(again.data)}`);
    expect(same(rows(await snapshot()), added), 'something changed');
    const preview = await wp('wp anypress memberpress switch --undo --dry-run --format=json --user=admin');
    expect(preview.removed.access === 4 && preview.removed.spaces === 2 && preview.removed.contacts === 3, short(preview.removed));
    const undo = await ability('anypress/switch-memberpress', { undo: true });
    expect(undo.status === 200, `undo: HTTP ${undo.status} ${short(undo.data)}`);
    const undone = await snapshot();
    const diff = Object.keys(start.tables).filter((t) => start.tables[t].hash !== undone.tables[t].hash);
    expect(!diff.length, `left behind in ${diff.join(', ')}: ${short(rows(undone))} (before ${short(rows(start))})`);
    expect(undone.source === start.source, 'MemberPress\'s data changed');
});


// ---- Billing: MemberPress's Stripe subscriptions into FluentCart, renewing there.
const stripeSeed = await php(String.raw`global $wpdb; $p = $wpdb->prefix;
foreach (['total decimal(16,2) DEFAULT 0', 'tax_amount decimal(16,2) DEFAULT 0', 'limit_cycles tinyint(1) DEFAULT 0', 'limit_cycles_num int(11) DEFAULT 2'] as $col) { $wpdb->query("ALTER TABLE {$p}mepr_subscriptions ADD COLUMN $col"); }
// Two gateways as MemberPress keeps them: Stripe in test mode, and PayPal.
update_option('mepr_options', ['currency_code' => 'USD', 'integrations' => [
    'stripe' => ['id' => 'stripe', 'gateway' => 'MeprStripeGateway', 'test_mode' => true],
    'pp1' => ['id' => 'pp1', 'gateway' => 'MeprPayPalCommerceGateway'],
]]);
$ben = get_user_by('login', 'ben')->ID; $dee = get_user_by('login', 'dee')->ID; $fay = get_user_by('login', 'fay')->ID;
$gold = (int) $wpdb->get_var("SELECT ID FROM {$p}posts WHERE post_type = 'memberpressproduct' AND post_title = 'Gold'");
$silver = (int) $wpdb->get_var("SELECT ID FROM {$p}posts WHERE post_type = 'memberpressproduct' AND post_title = 'Silver'");
$wpdb->update("{$p}mepr_subscriptions", ['tax_amount' => 2, 'total' => 22], ['subscr_id' => 'sub_test_ben']);
$wpdb->update("{$p}mepr_transactions", ['total' => 22], ['subscription_id' => 1]); // Ben's payments carry the tax too
update_user_meta($ben, '_mepr_stripe_customer_id_stripe_abc123', 'cus_test_ben');
// Every two weeks: FluentCart has no such interval. And one on PayPal.
$wpdb->insert("{$p}mepr_subscriptions", ['user_id' => $dee, 'product_id' => $silver, 'subscr_id' => 'sub_test_dee', 'gateway' => 'stripe', 'price' => 9, 'total' => 9, 'period' => 2, 'period_type' => 'weeks', 'status' => 'active', 'created_at' => gmdate('Y-m-d H:i:s')]);
$wpdb->insert("{$p}mepr_subscriptions", ['user_id' => $fay, 'product_id' => $gold, 'subscr_id' => 'I-PAYPAL123', 'gateway' => 'pp1', 'price' => 20, 'total' => 20, 'status' => 'active', 'created_at' => gmdate('Y-m-d H:i:s')]);
echo json_encode(['fluentcart' => defined('FLUENTCART_VERSION') ? FLUENTCART_VERSION : null, 'gold' => $gold]);`);
const billingStart = await snapshot();

await check('billing check: one Stripe subscription moves; the two-weekly one and PayPal stay; nothing changes', async () => {
    expect(stripeSeed.fluentcart, short(stripeSeed));
    const before = await snapshot();
    const dry = await wp(`wp anypress memberpress switch --map=${MAP} --billing --dry-run --format=json --user=admin`);
    keep('billing-dry-run.json', dry);
    const p = dry.preflight;
    expect(p.ready && p.sources.memberpress.counts.stripe_subscriptions === 1, short(p.sources.memberpress.counts));
    expect(p.warnings.some((w) => w.includes('1 Stripe subscription moves to FluentCart')), short(p.warnings));
    expect(p.warnings.some((w) => w.includes('bills every 2 weeks')), short(p.warnings));
    expect(dry.lost.some((l) => l.includes('PayPal')), short(dry.lost));
    expect(same(await snapshot(), before), 'something changed');
});

/** FluentCart's side of Ben's subscription. */
const fluentcart = () => php(`global $wpdb; $p = $wpdb->prefix;
    $sub = $wpdb->get_row("SELECT * FROM {$p}fct_subscriptions WHERE vendor_subscription_id = 'sub_test_ben' ORDER BY id DESC", ARRAY_A);
    $order = $sub ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}fct_orders WHERE id = %d", $sub['parent_order_id']), ARRAY_A) : null;
    $product = $sub ? get_post((int) $sub['product_id']) : null;
    $variation = $sub ? $wpdb->get_row($wpdb->prepare("SELECT item_price, payment_type, other_info FROM {$p}fct_product_variations WHERE id = %d", $sub['variation_id']), ARRAY_A) : null;
    $customer = $sub ? $wpdb->get_row($wpdb->prepare("SELECT user_id, email FROM {$p}fct_customers WHERE id = %d", $sub['customer_id']), ARRAY_A) : null;
    $renewals = $order ? $wpdb->get_results($wpdb->prepare("SELECT o.id, o.type, o.total_amount, t.vendor_charge_id, t.total, t.card_last_4 FROM {$p}fct_orders o LEFT JOIN {$p}fct_order_transactions t ON t.order_id = o.id WHERE o.parent_id = %d", $order['id']), ARRAY_A) : [];
    echo json_encode(['subs' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}fct_subscriptions"), 'sub' => $sub, 'order' => $order, 'product' => $product ? ['title' => $product->post_title, 'status' => $product->post_status] : null, 'variation' => $variation, 'customer' => $customer, 'renewals' => $renewals]);`);

await check('billing switch: a FluentCart subscription with the same Stripe subscription, on a draft subscription product', async () => {
    const out = await wp(`wp anypress memberpress switch --map=${MAP} --billing --format=json --user=admin`);
    keep('billing-switch.json', out);
    expect(out && !out.errors && JSON.stringify(out.fixed).includes('1 Stripe subscriptions now renew in FluentCart'), short(out));
    const fc = await fluentcart();
    keep('billing-fluentcart.json', fc);
    expect(fc.subs === 1 && fc.sub.status === 'active' && fc.sub.current_payment_method === 'stripe', short(fc.sub));
    expect(fc.sub.vendor_customer_id === 'cus_test_ben' && fc.sub.billing_interval === 'monthly', short(fc.sub));
    expect(Number(fc.sub.recurring_amount) === 2000 && Number(fc.sub.recurring_total) === 2200 && fc.sub.next_billing_date, short(fc.sub));
    expect(fc.order.mode === 'test' && fc.order.type === 'subscription' && Number(fc.order.total_amount) === 2200, short(fc.order));
    // The parent order is Ben's first payment as paid (40 days ago, with its transaction number), not today.
    const first = await php(`global $wpdb; echo json_encode($wpdb->get_row("SELECT created_at, trans_num FROM {$wpdb->prefix}mepr_transactions WHERE subscription_id = 1 ORDER BY created_at, id LIMIT 1", ARRAY_A));`);
    expect(fc.order.created_at === first.created_at && JSON.parse(fc.order.config || '{}').memberpress_transaction === first.trans_num, `${short(fc.order)} vs ${short(first)}`);
    expect(fc.product.title === 'Gold' && fc.product.status === 'draft', short(fc.product));
    expect(Number(fc.variation.item_price) === 2000 && fc.variation.payment_type === 'subscription', short(fc.variation));
    expect(fc.customer.email === 'ben@example.com', short(fc.customer));
});

await check('undo before any renewal takes all of it back out; MemberPress unchanged', async () => {
    const undo = await wp('wp anypress memberpress switch --undo --format=json --user=admin');
    expect(undo.removed.fluentcart_subscriptions === 1 && undo.removed.fluentcart_products === 1 && undo.removed.fluentcart_kept === 0, short(undo.removed));
    const after = await snapshot();
    const diff = Object.keys(billingStart.tables).filter((t) => billingStart.tables[t].hash !== after.tables[t].hash);
    expect(!diff.length, `left behind in ${diff.join(', ')}: ${short(rows(after))} (before ${short(rows(billingStart))})`);
    expect(after.source === billingStart.source, 'MemberPress\'s data changed');
});

await check('a Stripe renewal webhook is recorded by FluentCart on the moved subscription, once', async () => {
    await wp(`wp anypress memberpress switch --map=${MAP} --billing --format=json --user=admin`);
    const now = Math.floor(Date.now() / 1000);
    const invoice = { id: 'in_renew', object: 'invoice', billing_reason: 'subscription_cycle', subscription: 'sub_test_ben', customer: 'cus_test_ben', amount_paid: 2200, currency: 'usd', status: 'paid', livemode: false, payment_intent: { id: 'pi_renew', object: 'payment_intent' } };
    await php(`update_option('mp_fake_stripe', json_decode(${JSON.stringify(JSON.stringify({
        'events/evt_renew': { id: 'evt_renew', object: 'event', type: 'invoice.paid', livemode: false, data: { object: { ...invoice, payment_intent: 'pi_renew' } } },
        'invoices/in_renew': invoice,
        'payment_intents/pi_renew': { id: 'pi_renew', object: 'payment_intent', latest_charge: { id: 'ch_renew', created: now, payment_method_details: { type: 'card', card: { last4: '4242', brand: 'visa' } } } },
        'subscriptions/sub_test_ben': { id: 'sub_test_ben', object: 'subscription', status: 'active', customer: 'cus_test_ben', current_period_start: now, current_period_end: now + 30 * 86400, plan: { amount: 2200, currency: 'usd' }, latest_invoice: { id: 'in_renew', status: 'paid' } },
    }))}, true), false); delete_option('mp_stripe_calls'); echo json_encode([]);`);
    const hook = async () => {
        const res = await fetch(`${base}/?fluent-cart=fct_payment_listener_ipn&method=stripe`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ id: 'evt_renew', object: 'event', type: 'invoice.paid', livemode: false }) });
        return { status: res.status, text: (await res.text()).slice(-300) };
    };
    const first = await hook();
    const fc = await fluentcart();
    keep('billing-renewal.json', { first, fc, calls: await php(`echo json_encode(get_option('mp_stripe_calls'));`) });
    // The renewal is checked in FluentCart's tables, not in the reply: after recording it, FluentCart updates the
    // customer's totals with a query Playground's SQLite driver can't translate, so here the reply is an error
    // (stores run MariaDB).
    expect(first.status === 200, short(first));
    expect(fc.renewals.length === 1 && fc.renewals[0].type === 'renewal' && fc.renewals[0].vendor_charge_id === 'pi_renew' && Number(fc.renewals[0].total) === 2200, short(fc.renewals));
    expect(fc.renewals[0].card_last_4 === '4242' && Number(fc.sub.bill_count) === 1, short({ sub: fc.sub, r: fc.renewals }));
    expect(new Date(fc.sub.next_billing_date.replace(' ', 'T') + 'Z').getTime() / 1000 > now + 29 * 86400, `next billing date not moved on: ${fc.sub.next_billing_date}`);
    const again = await hook();
    expect(again.status === 200 && (await fluentcart()).renewals.length === 1, `a second delivery made another renewal: ${short(again)}`);
});

await check('undo after a renewal keeps that subscription and its payments, and takes the rest out', async () => {
    const undo = await wp('wp anypress memberpress switch --undo --format=json --user=admin');
    expect(undo.removed.fluentcart_kept === 1 && undo.removed.fluentcart_subscriptions === 0, short(undo.removed));
    const fc = await fluentcart();
    expect(fc.subs === 1 && fc.renewals.length === 1, short(fc));
    expect((await snapshot()).source === billingStart.source, 'MemberPress\'s data changed');
});

// ---- Sales: MemberPress's past payments into FluentCart's orders and reports.
await php(String.raw`global $wpdb; $p = $wpdb->prefix;
$wpdb->query("ALTER TABLE {$p}mepr_transactions ADD COLUMN tax_amount decimal(16,2) DEFAULT 0");
// Stripe live now, PayPal, and a second Stripe account still in test mode.
update_option('mepr_options', ['currency_code' => 'USD', 'integrations' => [
    'stripe' => ['id' => 'stripe', 'gateway' => 'MeprStripeGateway', 'test_mode' => false],
    'pp1' => ['id' => 'pp1', 'gateway' => 'MeprPayPalCommerceGateway', 'label' => 'PayPal'],
    'stest' => ['id' => 'stest', 'gateway' => 'MeprStripeGateway', 'test_mode' => 'on'],
]]);
$gold = (int) $wpdb->get_var("SELECT ID FROM {$p}posts WHERE post_type = 'memberpressproduct' AND post_title = 'Gold'");
$silver = (int) $wpdb->get_var("SELECT ID FROM {$p}posts WHERE post_type = 'memberpressproduct' AND post_title = 'Silver'");
update_post_meta($gold, '_mepr_product_price', '20.00'); update_post_meta($gold, '_mepr_product_period', '1'); update_post_meta($gold, '_mepr_product_period_type', 'months');
update_post_meta($silver, '_mepr_product_price', '25.00'); update_post_meta($silver, '_mepr_product_period_type', 'lifetime');
$fay = get_user_by('login', 'fay')->ID; $eve = get_user_by('login', 'eve')->ID;
$wpdb->insert("{$p}mepr_transactions", ['amount' => 20, 'tax_amount' => 2, 'total' => 22, 'user_id' => $fay, 'product_id' => $gold, 'trans_num' => 'PAYID-FAY', 'status' => 'complete', 'gateway' => 'pp1', 'subscription_id' => 3, 'created_at' => '2026-01-05 09:30:00', 'expires_at' => '2026-02-05 09:30:00']);
$wpdb->insert("{$p}mepr_transactions", ['amount' => 25, 'total' => 25, 'user_id' => $eve, 'product_id' => $silver, 'trans_num' => 'pi_test_only', 'status' => 'complete', 'gateway' => 'stest', 'created_at' => '2026-02-01 12:00:00']);
echo json_encode([]);`);
/** FluentCart's orders that came from MemberPress, with their items, products and transactions. */
const pastOrders = () => php(`global $wpdb; $p = $wpdb->prefix;
    $orders = $wpdb->get_results("SELECT o.id, o.type, o.status, o.payment_status, o.payment_method, o.payment_method_title, o.subtotal, o.tax_total, o.total_amount, o.total_paid, o.total_refund, o.created_at, o.config, c.email FROM {$p}fct_orders o JOIN {$p}fct_customers c ON c.id = o.customer_id WHERE o.config LIKE '%moved_from%' ORDER BY o.created_at, o.id", ARRAY_A);
    foreach ($orders as &$o) {
        $o['items'] = $wpdb->get_results($wpdb->prepare("SELECT i.post_id, i.title, i.line_total, i.refund_total, p.post_status, v.payment_type FROM {$p}fct_order_items i LEFT JOIN {$p}posts p ON p.ID = i.post_id LEFT JOIN {$p}fct_product_variations v ON v.id = i.object_id WHERE i.order_id = %d", $o['id']), ARRAY_A);
        $o['txns'] = $wpdb->get_results($wpdb->prepare("SELECT transaction_type, total, vendor_charge_id FROM {$p}fct_order_transactions WHERE order_id = %d ORDER BY id", $o['id']), ARRAY_A);
    }
    $fp = [];
    foreach (['fct_orders', 'fct_order_items', 'fct_order_transactions', 'fct_order_operations', 'fct_customers', 'fct_subscriptions', 'fct_product_variations', 'fct_product_details'] as $t) {
        $rows = $wpdb->get_results("SELECT * FROM {$p}{$t}", ARRAY_A) ?: [];
        foreach ($rows as &$r) { unset($r['updated_at'], $r['purchase_value'], $r['purchase_count'], $r['ltv'], $r['aov'], $r['first_purchase_date'], $r['last_purchase_date']); }
        $fp[$t] = count($rows) . ':' . md5(json_encode($rows));
    }
    $fp['products'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}posts WHERE post_type = 'fluent-products'");
    echo json_encode(['orders' => $orders, 'fp' => $fp]);`);
const salesStart = await pastOrders();
const salesSource = (await snapshot()).source;

await check('sales check: every completed or refunded payment comes across, a test-mode one stays, nothing changes', async () => {
    const dry = await wp(`wp anypress memberpress switch --map=${MAP} --sales --dry-run --format=json --user=admin`);
    keep('sales-dry-run.json', dry);
    const c = dry.preflight.sources.memberpress.counts;
    // ana, cal, dee 20.00 each, ben 22.00 x2, eve's 20.00 refunded, fay's 22.00 on PayPal.
    expect(c.payments === 7 && c.revenue_cents === 12600, short(c));
    expect(dry.preflight.warnings.some((w) => w.includes('7 past MemberPress payments come into FluentCart')), short(dry.preflight.warnings));
    expect(dry.preflight.warnings.some((w) => w.includes('1 payment is on a gateway that is in test mode now')), short(dry.preflight.warnings));
    expect(!dry.lost.some((l) => l.includes('Past payments stay')), short(dry.lost));
    const both = await wp(`wp anypress memberpress switch --map=${MAP} --sales --billing --dry-run --format=json --user=admin`);
    const b = both.preflight.sources.memberpress.counts;
    expect(b.payments === 6 && b.revenue_cents === 10400 && b.stripe_subscriptions === 1, `with billing, Ben's first payment is billing's order: ${short(b)}`);
    expect(same(await pastOrders(), salesStart), 'something changed');
});

await check('sales switch: FluentCart orders with dates, amounts, methods and the refund, on draft products, no email', async () => {
    const mail = (await snapshot()).mail;
    const out = await wp(`wp anypress memberpress switch --map=${MAP} --sales --format=json --user=admin`);
    keep('sales-switch.json', out);
    expect(out && !out.errors && JSON.stringify(out.fixed).includes('7 past payments are in FluentCart'), short(out));
    const { orders } = await pastOrders();
    keep('sales-orders.json', orders);
    expect(orders.length === 7, short(orders));
    const fay = orders.find((o) => o.email === 'fay@example.com');
    expect(fay && fay.created_at === '2026-01-05 09:30:00' && fay.payment_method === 'paypal' && fay.payment_method_title === 'PayPal', short(fay));
    expect(Number(fay.subtotal) === 2000 && Number(fay.tax_total) === 200 && Number(fay.total_paid) === 2200 && fay.txns[0].vendor_charge_id === 'PAYID-FAY', short(fay));
    const eve = orders.find((o) => o.email === 'eve@example.com');
    expect(eve && eve.payment_status === 'refunded' && Number(eve.total_refund) === 2000 && eve.txns.map((t) => t.transaction_type).join() === 'charge,refund', short(eve));
    const gold = orders.filter((o) => o.items[0]?.title === 'Gold');
    const silver = orders.filter((o) => o.items[0]?.title === 'Silver');
    expect(gold.length === 5 && silver.length === 2, short(orders.map((o) => o.items)));
    expect(new Set(gold.map((o) => o.items[0].post_id)).size === 1 && gold[0].items[0].post_status === 'draft' && gold[0].items[0].payment_type === 'subscription', short(gold[0].items));
    expect(silver[0].items[0].post_status === 'draft' && silver[0].items[0].payment_type === 'onetime', short(silver[0].items));
    expect(orders.every((o) => o.payment_method === 'paypal' || o.payment_method === 'stripe'), short(orders.map((o) => o.payment_method)));
    const after = await snapshot();
    expect(after.mail === mail && after.source === salesSource, `email ${mail} -> ${after.mail}, or MemberPress's data changed`);
});

await check('a refused sales undo (an open order on a moved product) keeps members\' space access', async () => {
    const members = () => php(`global $wpdb; echo json_encode(['n' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}fcom_space_user")]);`);
    const before = await members();
    // A checkout made since the switch, still processing, on one of the products the switch made.
    const open = await php(`global $wpdb; $p = $wpdb->prefix;
        $product = (int) $wpdb->get_var("SELECT i.post_id FROM {$p}fct_order_items i JOIN {$p}fct_orders o ON o.id = i.order_id WHERE o.config LIKE '%moved_from%' LIMIT 1");
        $wpdb->insert("{$p}fct_orders", ['status' => 'processing', 'customer_id' => 0, 'created_at' => current_time('mysql', true), 'updated_at' => current_time('mysql', true)]);
        $order = (int) $wpdb->insert_id;
        $wpdb->insert("{$p}fct_order_items", ['order_id' => $order, 'post_id' => $product, 'quantity' => 1]);
        echo json_encode(['order' => $order, 'item' => (int) $wpdb->insert_id, 'product' => $product]);`);
    const text = await wp('wp anypress memberpress switch --undo --user=admin');
    await php(`global $wpdb; $wpdb->delete("{$wpdb->prefix}fct_order_items", ['id' => ${open.item}]); $wpdb->delete("{$wpdb->prefix}fct_orders", ['id' => ${open.order}]); echo json_encode(['ok' => true]);`);
    const after = await members();
    expect(open.product > 0 && String(text).includes('on hold or processing'), `${short(open)} ${String(text).slice(0, 300)}`);
    expect(before.n > 0 && after.n === before.n, `space members ${before.n} -> ${after.n}`);
});

await check('sales undo takes the orders, customers and products back out', async () => {
    const undo = await wp('wp anypress memberpress switch --undo --format=json --user=admin');
    expect(undo.removed.fluentcart_past_orders === 7 && undo.removed.fluentcart_past_products === 2, short(undo.removed));
    const after = await pastOrders();
    const diff = Object.keys(salesStart.fp).filter((t) => salesStart.fp[t] !== after.fp[t]);
    expect(!diff.length && !after.orders.length, `left behind in ${diff.join(', ')}: ${short(after.fp)} (before ${short(salesStart.fp)})`);
});

await check('sales with billing: the moved subscription keeps its first payment in billing\'s order, the product is shared, undo clears both', async () => {
    const out = await wp(`wp anypress memberpress switch --map=${MAP} --sales --billing --format=json --user=admin`);
    keep('sales-billing-switch.json', out);
    expect(out && !out.errors && JSON.stringify(out.fixed).includes('6 past payments are in FluentCart'), short(out));
    const fc = await fluentcart();
    const { orders } = await pastOrders();
    const gold = orders.filter((o) => o.items[0]?.title === 'Gold');
    expect(gold.length === 4 && gold.every((o) => Number(o.items[0].post_id) === Number(fc.sub.product_id)), `Gold's past orders use billing's product ${fc.sub?.product_id}: ${short(gold.map((o) => o.items))}`);
    expect(orders.filter((o) => o.email === 'ben@example.com').length === 1, short(orders.map((o) => o.email)));
    const undo = await wp('wp anypress memberpress switch --undo --format=json --user=admin');
    expect(undo.removed.fluentcart_past_orders === 6 && undo.removed.fluentcart_past_products === 1 && undo.removed.fluentcart_subscriptions === 1 && undo.removed.fluentcart_products === 1, short(undo.removed));
    const after = await pastOrders();
    const diff = Object.keys(salesStart.fp).filter((t) => salesStart.fp[t] !== after.fp[t]);
    expect(!diff.length, `left behind in ${diff.join(', ')}: ${short(after.fp)} (before ${short(salesStart.fp)})`);
});

await check('no PHP warnings or errors from AnyPress Client', async () => {
    const log = await php(`$f = WP_CONTENT_DIR . '/debug.log'; echo json_encode(['log' => file_exists($f) ? file_get_contents($f) : '']);`);
    keep('debug.log', log.log);
    const ours = log.log.split('\n').filter((line) => /anypress-client|AnyPressClient/.test(line));
    expect(!ours.length, ours.slice(0, 5).join('\n'));
});

console.log(`\n${results.length - failed} passed, ${failed} failed (site type ${SITE_TYPE})`);
if (SERVE) {
    console.log(`Left running at ${base} (Ctrl+C to stop).`);
    await new Promise(() => {});
}
await cli[Symbol.asyncDispose]();
process.exit(failed ? 1 : 0);
