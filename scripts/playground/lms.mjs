// End-to-end test of the course switch from Tutor LMS and LifterLMS (`wp anypress course switch --from=tutor|lifterlms`
// and the check-course / switch-course abilities): their courses into FluentCommunity courses, on WordPress Playground
// as a store of the community site type (the AnyPress theme, FluentCommunity at the store template's version, AnyPress
// Client from this checkout with ANYPRESS_TENANT_ROLES community). Tutor LMS and LifterLMS come from wordpress.org and
// make their own courses, enrolments and progress through their own functions; then both are switched off (they
// register the same post type, so they never run together), as a moved-in community store would have them. Checks:
// with both found, the switch asks which; the check and dry run count right and change nothing; the switch makes the
// courses, sections, lessons, students and progress, holds back email and leaves Tutor LMS's and LifterLMS's data
// alone; Tutor LMS's paid orders (with a partial and a full refund) come into FluentCart with their dates, a published
// course product linked to its course by FluentCommunity's paywall, in FluentCart's sales report; running again is
// refused; undo removes only what it added; the other source then switches cleanly.
//
//   cd scripts/playground && npm ci
//   npm run lms                           # exit 1 on a failure
//   npm run lms -- --serve                # leave the site running at http://127.0.0.1:9406 (admin / password)
//   TUTOR=4.2.1 LIFTERLMS=11.0.1 FLUENT_COMMUNITY=2.13.0 npm run lms   # other releases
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
const WP = process.env.PLAYGROUND_WP || '7.1.5';
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9406);
const SERVE = process.argv.includes('--serve');
const SITE_TYPE = 'community';
// The version the store template installs (templates/anypress-store/build.sh).
const FLUENT_COMMUNITY = process.env.FLUENT_COMMUNITY || '2.17.0';
const FLUENT_CART = process.env.FLUENT_CART || '2.3.4';
const FLUENT_CRM = process.env.FLUENT_CRM || 'latest-stable';
// Newest releases on wordpress.org unless set (checked 2026-11-11: Tutor LMS 4.2.1, LifterLMS 11.0.1).
const TUTOR = process.env.TUTOR || 'latest-stable';
const LIFTERLMS = process.env.LIFTERLMS || 'latest-stable';
const SITE_KEY = randomBytes(24).toString('hex');
const USER_TOKEN = randomBytes(24).toString('hex');
const REPORTS = process.env.LMS_REPORT_DIR;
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
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-cart.${FLUENT_CART}.zip` }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-crm.${FLUENT_CRM}.zip` }, options: { activate: true } },
        // Installed, not active: each is switched on in turn to make its courses.
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/tutor.${TUTOR}.zip` }, options: { activate: false } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/lifterlms.${LIFTERLMS}.zip` }, options: { activate: false } },
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(resolve(API, 'templates/anypress-store/roles.json'), 'utf8') },
        // A store sold as a community site: its site key and site type come from the container's environment.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/lms-test.php',
            data: `<?php
// Test only: X-Test-User: <token>:<login> signs the request in as that user; an editor exists to check permissions.
// Every email WordPress actually tries to send (sent or failed) is counted in the lms_test_mail option.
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
// Playground's SQLite lacks MySQL's JSON_UNQUOTE, which FluentCart's customer stats and reports use; SQLite's
// json_extract already returns strings unquoted, so passing the value through gives MySQL's answer.
if (isset($GLOBALS['wpdb']->dbh) && is_object($GLOBALS['wpdb']->dbh) && method_exists($GLOBALS['wpdb']->dbh, 'get_connection')) {
    $GLOBALS['wpdb']->dbh->get_connection()->get_pdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($v) => $v, 1);
}
$count = function () { update_option('lms_test_mail', (int) get_option('lms_test_mail', 0) + 1, false); };
add_action('wp_mail_succeeded', $count);
add_action('wp_mail_failed', $count);
// Every FluentCRM "tags added" event (what its Tag Applied automations start on) is counted in lms_test_tag_events.
$tagged = function () { update_option('lms_test_tag_events', (int) get_option('lms_test_tag_events', 0) + 1, false); };
add_action('fluentcrm_contact_added_to_tags', $tagged);
add_action('fluent_crm/contact_added_to_tags', $tagged);
// Stands in for a plugin that emails each new student, to show the switch holds such email back.
add_action('fluent_community/course/enrolled', function ($course, $user_id) { wp_mail(get_userdata($user_id)->user_email, 'Welcome to ' . $course->title, 'Hello'); }, 10, 2);
`,
        },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'setSiteOptions', options: { blogname: 'Playground Art School', permalink_structure: '/%postname%/' } },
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
console.log(`WordPress ${WP} on PHP ${PHP} at ${base}, site type ${SITE_TYPE}, FluentCommunity ${FLUENT_COMMUNITY}, FluentCart ${FLUENT_CART}, Tutor LMS ${TUTOR}, LifterLMS ${LIFTERLMS}`);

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
    // Playground's WP-CLI runner prints wp-cli.phar's shebang line first.
    return text.replace(/^#!\/usr\/bin\/env php\r?\n/, '');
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

const TARGET = ['fcom_spaces', 'fcom_posts', 'fcom_space_user', 'fcom_post_reactions', 'fcom_user_activities', 'fcom_xprofile',
    'fct_orders', 'fct_order_items', 'fct_order_transactions', 'fct_order_operations', 'fct_customers', 'fct_product_meta', 'fct_product_details', 'fct_product_variations',
    'fc_subscribers', 'fc_tags', 'fc_subscriber_pivot'];
/** A fingerprint of FluentCommunity's tables, of Tutor LMS's and LifterLMS's data, and the mail counter. */
async function snapshot() {
    return php(`global $wpdb; $p = $wpdb->prefix; $out = [];
    foreach (${JSON.stringify(TARGET)} as $t) {
        $rows = $wpdb->get_results("SELECT * FROM {$p}{$t}", ARRAY_A);
        $out[$t] = ['rows' => count($rows), 'hash' => md5(json_encode($rows))];
    }
    $products = $wpdb->get_results("SELECT ID, post_title, post_status FROM {$p}posts WHERE post_type = 'fluent-products' ORDER BY ID", ARRAY_A);
    $out['products'] = ['rows' => count($products), 'hash' => md5(json_encode($products))];
    $types = "('courses', 'topics', 'lesson', 'tutor_quiz', 'tutor_assignments', 'tutor_enrolled', 'course', 'section', 'llms_quiz', 'llms_access_plan', 'llms_order', 'llms_transaction')";
    $source = [
        $wpdb->get_results("SELECT ID, post_type, post_status, post_title, post_content, post_parent, menu_order, post_author FROM {$p}posts WHERE post_type IN $types ORDER BY ID", ARRAY_A),
        $wpdb->get_results("SELECT m.post_id, m.meta_key, m.meta_value FROM {$p}postmeta m JOIN {$p}posts p ON p.ID = m.post_id WHERE p.post_type IN $types ORDER BY m.meta_id", ARRAY_A),
        $wpdb->get_results("SELECT user_id, meta_key, meta_value FROM {$p}usermeta WHERE meta_key LIKE '\\\\_tutor%' ORDER BY umeta_id", ARRAY_A),
        $wpdb->get_results("SELECT comment_post_ID, user_id, comment_type FROM {$p}comments WHERE comment_type = 'course_completed' ORDER BY comment_ID", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$p}lifterlms_user_postmeta ORDER BY meta_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$p}tutor_orders ORDER BY id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$p}tutor_order_items ORDER BY id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$p}tutor_ordermeta ORDER BY id", ARRAY_A),
    ];
    echo json_encode(['tables' => $out, 'source' => md5(json_encode($source)), 'mail' => (int) get_option('lms_test_mail', 0)]);`);
}
const rows = (snap) => Object.fromEntries(Object.entries(snap.tables).map(([t, v]) => [t, v.rows]));
const users = `$user = fn ($login) => ($u = get_user_by('login', $login)) ? $u->ID : wp_insert_user(['user_login' => $login, 'user_email' => "$login@example.com", 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$ana = $user('ana'); $ben = $user('ben'); $cal = $user('cal'); $dee = $user('dee'); $eve = $user('eve');
$para = fn ($text) => "<!-- wp:paragraph -->\\n<p>$text</p>\\n<!-- /wp:paragraph -->";`;

// ---- Tutor LMS makes its courses, enrolments and progress with its own functions.
await php(`activate_plugin('tutor/tutor.php'); echo json_encode(['ok' => is_plugin_active('tutor/tutor.php')]);`);
const tutor = await php(String.raw`${users}
$mk = fn ($type, $title, $parent = 0, $content = '', $status = 'publish', $order = 0) => wp_insert_post(['post_type' => $type, 'post_title' => $title, 'post_parent' => $parent, 'post_content' => $content, 'post_status' => $status, 'menu_order' => $order, 'post_author' => 1], true);
// A paid course: two topics with lessons (one with a YouTube video), a quiz, a topic holding only a quiz, a lesson in the bin.
$a = $mk('courses', 'Sourdough Basics', 0, $para('Everything about a sourdough starter and a first loaf.'));
update_post_meta($a, '_tutor_course_price_type', 'paid');
$t1 = $mk('topics', 'Your starter', $a, '', 'publish', 1);
$feed = $mk('lesson', 'Feeding the starter', $t1, $para('Feed it twice a day.'), 'publish', 1);
update_post_meta($feed, '_video', ['source' => 'youtube', 'source_youtube' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']);
$ready = $mk('lesson', 'When it is ready', $t1, $para('It doubles in four hours.'), 'publish', 2);
$quiz = $mk('tutor_quiz', 'Starter quiz', $t1, '', 'publish', 3);
$mk('lesson', 'Old lesson', $t1, $para('Gone.'), 'trash', 4);
$t2 = $mk('topics', 'Your first loaf', $a, '', 'publish', 2);
$mix = $mk('lesson', 'Mix and bake', $t2, $para('Mix, rest, fold, shape, bake.'), 'publish', 1);
// An assignment after it, in the same topic.
$log = $mk('tutor_assignments', 'Bake log', $t2, $para('Photograph your loaf and describe the crumb.'), 'publish', 2);
$t3 = $mk('topics', 'Final test', $a, '', 'publish', 3);
$mk('tutor_quiz', 'Final quiz', $t3, '', 'publish', 1);
// A free course, and a draft with nothing in it.
$b = $mk('courses', 'Bread Club', 0, '', 'publish', 1);
wp_update_post(['ID' => $b, 'post_excerpt' => 'A free weekly bake-along.']);
update_post_meta($b, '_tutor_course_price_type', 'free');
$bt = $mk('topics', 'Week one', $b, '', 'publish', 1);
$flour = $mk('lesson', 'Flour', $bt, $para('Strong white flour.'), 'publish', 1);
$c = $mk('courses', 'Pastry', 0, '', 'draft', 2);
// Ana and Ben paid (their enrolments made active, as a paid order does), Cal's was cancelled; Dee took the free course.
$enrol = function ($course, $user, $status) {
    $id = \Tutor\Models\EnrollmentModel::do_enroll($course, 0, $user);
    wp_update_post(['ID' => $id, 'post_status' => $status]);
    return $id;
};
$enrolments = [$enrol($a, $ana, 'completed'), $enrol($a, $ben, 'completed'), $enrol($a, $cal, 'cancel'), $enrol($b, $dee, 'completed')];
foreach ([[$feed, $ana], [$mix, $ana], [$feed, $ben], [$ready, $ben], [$mix, $ben], [$feed, $cal], [$flour, $dee]] as [$lesson, $who]) {
    \Tutor\Models\LessonModel::mark_lesson_complete($lesson, $who);
}
\Tutor\Models\CourseModel::mark_course_as_completed($a, $ben);
// Sales through Tutor LMS's own checkout, made with its order model: Ana paid $49 by Stripe; Ben paid the $39 sale
// price by PayPal and got $10 back; Cal paid $49 and got it all back; Eve's order was never paid; a subscription order
// (Tutor LMS Pro's plans) stays in Tutor LMS.
$tutor_opts = (array) get_option('tutor_option', []);
update_option('tutor_option', array_merge($tutor_opts, ['monetize_by' => 'tutor', 'currency_code' => 'USD']));
update_post_meta($a, 'tutor_course_price', 49);
update_post_meta($a, 'tutor_course_sale_price', 39);
// Tutor LMS adds its order item meta table in its upgrader, which a fresh install skips; run that step as an update would.
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
(new \TUTOR\Upgrader())->upgrade_to_3_8_0();
$orders = new \Tutor\Models\OrderModel();
$sell = function ($who, $type, $status, $total, $date, $method, $sale = null) use ($orders, $a) {
    return $orders->create_order([
        'user_id' => $who, 'order_type' => $type, 'order_status' => $status === 'unpaid' ? 'incomplete' : 'completed', 'payment_status' => $status,
        'subtotal_price' => $total, 'pre_tax_price' => $total, 'total_price' => $total, 'net_payment' => $total,
        'payment_method' => $method, 'transaction_id' => 'txn_' . $who . '_' . $type, 'created_at_gmt' => $date, 'created_by' => 1, 'updated_by' => 1,
        'items' => [['item_id' => $a, 'regular_price' => 49, 'sale_price' => $sale]],
    ]);
};
$refund = function ($order, $amount, $date, $reason) use ($orders) {
    $key = $amount < (float) $orders->get_order_by_id($order)->net_payment ? 'partially-refund' : 'refund';
    (new \Tutor\Models\OrderActivitiesModel())->add_order_meta((object) ['order_id' => $order, 'meta_key' => $key, 'meta_value' => wp_json_encode(['amount' => $amount, 'reason' => $reason, 'message' => 'Refunded'])]);
    global $wpdb;
    // The refund's date as if it was made then (add_order_meta stamps now).
    $wpdb->update($wpdb->prefix . 'tutor_ordermeta', ['created_at_gmt' => $date], ['order_id' => $order, 'meta_key' => $key]);
    $paid = $orders->get_refund_amount($order);
    $orders->update_order($order, ['refund_amount' => $paid, 'net_payment' => (float) $orders->get_order_by_id($order)->total_price - $paid, 'payment_status' => $key === 'refund' ? 'refunded' : 'partially-refunded']);
};
// When things happened, as Tutor LMS records them: enrolments by post date, a finished lesson by its user meta (a
// tutor_time() timestamp), a finished course by its comment date.
foreach ([[$enrolments[0], '2026-03-01 10:05:00'], [$enrolments[1], '2026-04-10 12:05:00'], [$enrolments[3], '2026-05-04 08:05:00']] as [$id, $on]) {
    wp_update_post(['ID' => $id, 'post_date' => $on, 'post_date_gmt' => $on]);
}
update_user_meta($ana, '_tutor_completed_lesson_id_' . $feed, strtotime('2026-03-02 09:00:00 UTC'));
update_user_meta($ben, '_tutor_completed_lesson_id_' . $mix, strtotime('2026-04-15 17:30:00 UTC'));
global $wpdb;
// Ana handed in the assignment (a submission is a comment of Tutor LMS's type; her answer starts like a spreadsheet
// formula); Ben finished the starter quiz with 8 of 10 (one attempt left unfinished, which doesn't count).
wp_insert_comment(['comment_post_ID' => $log, 'user_id' => $ana, 'comment_type' => 'tutor_assignment', 'comment_approved' => 'submitted', 'comment_agent' => 'TutorLMSPlugin', 'comment_content' => '=My loaf rose well', 'comment_date' => '2026-03-05 11:00:00', 'comment_date_gmt' => '2026-03-05 11:00:00']);
foreach ([['attempt_ended', 8, '2026-04-11 10:00:00', 'pass'], ['attempt_started', 0, null, null]] as [$state, $earned, $ended, $result]) {
    $wpdb->insert($wpdb->prefix . 'tutor_quiz_attempts', ['course_id' => $a, 'quiz_id' => $quiz, 'user_id' => $ben, 'total_questions' => 5, 'total_answered_questions' => 5, 'total_marks' => 10, 'earned_marks' => $earned, 'attempt_status' => $state, 'attempt_started_at' => '2026-04-11 09:50:00', 'attempt_ended_at' => $ended, 'result' => $result]);
}
$wpdb->update($wpdb->comments, ['comment_date' => '2026-04-20 18:00:00', 'comment_date_gmt' => '2026-04-20 18:00:00'], ['comment_post_ID' => $a, 'user_id' => $ben, 'comment_type' => 'course_completed']);
$o1 = $sell($ana, 'single_order', 'paid', 49, '2026-03-01 10:00:00', 'stripe');
$o2 = $sell($ben, 'single_order', 'paid', 39, '2026-04-10 12:00:00', 'paypal', '39');
$refund($o2, 10, '2026-04-12 09:00:00', 'Late start');
$o3 = $sell($cal, 'single_order', 'paid', 49, '2026-05-01 08:00:00', 'stripe');
$refund($o3, 49, '2026-05-02 08:00:00', 'Changed mind');
$o4 = $sell($eve, 'single_order', 'unpaid', 49, '2026-05-03 08:00:00', 'stripe');
$o5 = $sell($dee, 'subscription', 'paid', 19, '2026-05-04 08:00:00', 'stripe');
echo json_encode(['seed' => compact('a', 'b', 'c', 'enrolments'), 'orders' => array_map(fn ($o) => (array) $orders->get_order_by_id($o), [$o1, $o2, $o3]), 'version' => TUTOR_VERSION, 'statuses' => array_map('get_post_status', $enrolments)]);
`);
await php(`deactivate_plugins('tutor/tutor.php'); activate_plugin('lifterlms/lifterlms.php'); echo json_encode(['ok' => is_plugin_active('lifterlms/lifterlms.php')]);`);

// ---- LifterLMS makes its courses, enrolments and progress with its own functions.
const lifter = await php(String.raw`${users}
$course = function ($title, $status = 'publish') { $c = new LLMS_Course('new', $title); wp_update_post(['ID' => $c->get('id'), 'post_status' => $status]); return $c->get('id'); };
$section = function ($course, $title, $order) { $s = new LLMS_Section('new', $title); $s->set('parent_course', $course); $s->set('order', $order); return $s->get('id'); };
$lesson = function ($course, $section, $title, $text, $order, $video = '') use ($para) {
    $l = new LLMS_Lesson('new', ['post_title' => $title, 'post_content' => $para($text)]);
    $l->set('parent_course', $course); $l->set('parent_section', $section); $l->set('order', $order);
    if ($video) { $l->set('video_embed', $video); }
    return $l->get('id');
};
$plan = function ($course, $title, $free) { $p = new LLMS_Access_Plan('new', $title); $p->set('product_id', $course); $p->set('is_free', $free ? 'yes' : 'no'); $p->set('price', $free ? 0 : 49); return $p->get('id'); };
// A paid course with two sections, given in reverse order to check LifterLMS's own order wins.
$a = $course('Watercolour Basics');
$plan($a, 'One payment', false);
$w2 = $section($a, 'Week two', 2);
$w1 = $section($a, 'Week one', 1);
$l2 = $lesson($a, $w1, 'Mixing colours', 'Two primaries at a time.', 2);
$l1 = $lesson($a, $w1, 'Your brushes', 'Round and flat.', 1, 'https://vimeo.com/76979871');
$l3 = $lesson($a, $w2, 'Washes', 'Wet on wet.', 1);
// A free course and an empty draft.
$b = $course('Sketch Club');
$plan($b, 'Free', true);
$s = $section($b, 'Start here', 1);
$l4 = $lesson($b, $s, 'Lines', 'Loose lines first.', 1);
$c = $course('Oils', 'draft');
$quizzes = [];
foreach ([[$l3, 'Wash quiz'], [$l4, 'Line quiz']] as [$on, $title]) { $q = new LLMS_Quiz('new', $title); $q->set('lesson_id', $on); $quizzes[] = $q->get('id'); }
// Sales through LifterLMS's own orders, before the enrolments below (a completed order enrols its buyer): Ana paid $49
// by Stripe; Ben paid $39 with a coupon by PayPal and got $9 back; Cal paid $49 and got it all back; Dee's payment plan
// (a recurring order) stays in LifterLMS. Refund dates come through LifterLMS's own refund data filter.
update_option('lifterlms_currency', 'USD');
$refund_on = '';
add_filter('llms_transaction_refund_data', function ($data) use (&$refund_on) { $data['date'] = $refund_on; return $data; });
$sell = function ($who, $course, $type, $total, $original, $date, $gateway, $refunds = []) use (&$refund_on) {
    $o = new LLMS_Order('new');
    foreach (['user_id' => $who, 'product_id' => $course, 'product_type' => 'course', 'order_type' => $type, 'total' => $total, 'original_total' => $original, 'payment_gateway' => $gateway, 'currency' => 'USD'] as $k => $v) { $o->set($k, $v); }
    wp_update_post(['ID' => $o->get('id'), 'post_date' => $date, 'post_date_gmt' => $date, 'post_status' => $type === 'single' ? 'llms-completed' : 'llms-active']);
    $t = $o->record_transaction(['amount' => $total, 'completed_date' => $date, 'transaction_id' => 'txn_' . $o->get('id'), 'payment_gateway' => $gateway, 'payment_type' => $type === 'single' ? 'single' : 'recurring']);
    wp_update_post(['ID' => $t->get('id'), 'post_date' => $date, 'post_date_gmt' => $date]);
    foreach ($refunds as [$amount, $on]) { $refund_on = $on; $t->process_refund($amount, 'Refund', 'manual'); }
    return $o->get('id');
};
$sales = [
    $sell($ana, $a, 'single', 49, 49, '2026-02-01 09:00:00', 'stripe'),
    $sell($ben, $a, 'single', 39, 49, '2026-02-10 10:00:00', 'paypal', [[9, '2026-02-11 10:00:00']]),
    $sell($cal, $a, 'single', 49, 49, '2026-02-20 11:00:00', 'manual', [[49, '2026-02-21 11:00:00']]),
    $sell($dee, $b, 'recurring', 10, 10, '2026-02-25 12:00:00', 'stripe'),
];
// Ana and Ben enrolled; Cal enrolled, finished a lesson, then left; Dee took the free course and finished it.
foreach ([[$ana, $a], [$ben, $a], [$cal, $a], [$dee, $b]] as [$who, $what]) { llms_enroll_student($who, $what); }
foreach ([[$ana, $l1], [$ben, $l1], [$ben, $l2], [$ben, $l3], [$cal, $l1], [$dee, $l4]] as [$who, $what]) { llms_mark_complete($who, $what, 'lesson'); }
llms_unenroll_student($cal, $a);
// When things happened, as LifterLMS records them: each row of its own table is dated.
global $wpdb;
$dated = fn ($who, $post, $key, $on) => $wpdb->update($wpdb->prefix . 'lifterlms_user_postmeta', ['updated_date' => $on], ['user_id' => $who, 'post_id' => $post, 'meta_key' => $key]);
$dated($ana, $a, '_start_date', '2026-02-01 09:05:00');
$dated($ben, $l2, '_is_complete', '2026-02-12 10:00:00');
$dated($ben, $a, '_is_complete', '2026-02-15 10:00:00');
// Ben passed the wash quiz with 85%; an attempt still open doesn't count.
foreach ([['pass', 85, '2026-02-13 10:00:00'], ['incomplete', null, null]] as [$state, $grade, $end]) {
    $wpdb->insert($wpdb->prefix . 'lifterlms_quiz_attempts', ['student_id' => $ben, 'quiz_id' => $quizzes[0], 'lesson_id' => $l3, 'start_date' => '2026-02-13 09:50:00', 'end_date' => $end, 'status' => $state, 'attempt' => 1, 'grade' => $grade]);
}
$s1 = new LLMS_Student($ben);
$s2 = new LLMS_Student($dee);
echo json_encode(['seed' => compact('a', 'b', 'c'), 'sales' => array_map(fn ($id) => [get_post_status($id), count((array) get_posts(['post_type' => 'llms_transaction', 'post_status' => 'any', 'meta_key' => '_llms_order_id', 'meta_value' => $id, 'fields' => 'ids']))], $sales), 'version' => LLMS_VERSION, 'ben_done' => $s1->is_complete($a, 'course'), 'dee_done' => $s2->is_complete($b, 'course'), 'cal' => (new LLMS_Student($cal))->get_enrollment_status($a)]);
`);
// Both off, as a moved-in community store has them; the existing FluentCommunity course is made last.
const seed = await php(String.raw`${users}
deactivate_plugins('lifterlms/lifterlms.php');
$req = new WP_REST_Request('POST', '/fluent-community/v2/admin/courses');
$req->set_body_params(['title' => 'Existing course', 'description' => 'Made before the switch.', 'privacy' => 'public', 'course_type' => 'self_paced', 'status' => 'published']);
$made = rest_get_server()->response_to_data(rest_do_request($req), false);
$existing = (int) ($made['course']['id'] ?? (is_object($made['course'] ?? null) ? $made['course']->id : 0));
$enrol = new WP_REST_Request('POST', "/fluent-community/v2/admin/courses/{$existing}/students");
$enrol->set_body_params(['user_id' => $eve]);
rest_do_request($enrol);
delete_option('lms_test_mail');
// Ana is already a FluentCRM contact; the others aren't.
FluentCrmApi('contacts')->createOrUpdate(['email' => 'ana@example.com', 'first_name' => 'Ana', 'status' => 'subscribed']);
delete_option('lms_test_tag_events');
echo json_encode(['existing' => $existing, 'active' => array_values(array_filter(['tutor/tutor.php', 'lifterlms/lifterlms.php'], 'is_plugin_active')), 'roles' => get_option('anypress_tenant_roles')]);
`);
keep('seed.json', { tutor, lifter, seed });

await check('seed: Tutor LMS and LifterLMS made their courses, then were switched off, on a community store', async () => {
    expect(tutor.seed?.a > 0 && same(tutor.statuses, ['completed', 'completed', 'cancel', 'completed']), short(tutor));
    expect(same(tutor.orders.map((o) => [o.payment_status, Number(o.net_payment)]), [['paid', 49], ['partially-refunded', 29], ['refunded', 0]]), short(tutor.orders));
    expect(lifter.seed?.a > 0 && lifter.ben_done && lifter.dee_done && lifter.cal !== 'enrolled' && same(lifter.sales?.map((s) => s[1]), [1, 1, 1, 1]), short(lifter));
    expect(seed.existing > 0 && same(seed.active, []), short(seed));
});

const start = await snapshot();
const EXPECT = {
    tutor: { courses: 3, sections: 3, lessons: 5, students: 3, completed_lessons: 7, completed_courses: 1, orders: 3, revenue_cents: 7800 },
    lifterlms: { courses: 3, sections: 3, lessons: 4, students: 3, completed_lessons: 5, completed_courses: 2, orders: 3, revenue_cents: 7900 },
};

await check('with both found, the check asks which one, and LearnDash isn\'t found', async () => {
    const dry = await wp('wp anypress course switch --dry-run --format=json --user=admin');
    const p = dry.preflight;
    expect(!p.ready && p.blockers.some((b) => b.includes('More than one source')), short(p));
    expect(p.sources.tutor.found && p.sources.lifterlms.found && !p.sources.learndash.found, short(p.sources));
    expect(p.sources.tutor.name.includes('switched off') && p.sources.lifterlms.name.includes('switched off'), short(p.sources));
});

async function detail() {
    return php(String.raw`global $wpdb; $p = $wpdb->prefix;
        $courses = $wpdb->get_results("SELECT id, title, privacy, status FROM {$p}fcom_spaces WHERE type = 'course' ORDER BY id", ARRAY_A);
        $out = [];
        foreach ($courses as $c) {
            $sections = [];
            foreach ($wpdb->get_results($wpdb->prepare("SELECT id, title FROM {$p}fcom_posts WHERE space_id = %d AND type = 'course_section' ORDER BY priority, id", $c['id'])) as $s) {
                $sections[$s->title] = $wpdb->get_col($wpdb->prepare("SELECT CONCAT(title, ' ', status) FROM {$p}fcom_posts WHERE parent_id = %d AND type = 'course_lesson' ORDER BY priority, id", $s->id));
            }
            $students = $wpdb->get_col($wpdb->prepare("SELECT u.user_login FROM {$p}fcom_space_user m JOIN {$p}users u ON u.ID = m.user_id WHERE m.space_id = %d AND m.role = 'student' AND m.status = 'active' ORDER BY u.user_login", $c['id']));
            $done = $wpdb->get_col($wpdb->prepare("SELECT CONCAT(u.user_login, ': ', l.title) FROM {$p}fcom_post_reactions r JOIN {$p}users u ON u.ID = r.user_id JOIN {$p}fcom_posts l ON l.id = r.object_id WHERE r.parent_id = %d AND r.object_type = 'lesson_completed' AND r.type = 'completed' ORDER BY u.user_login, l.title", $c['id']));
            $finished = $wpdb->get_col($wpdb->prepare("SELECT u.user_login FROM {$p}fcom_user_activities a JOIN {$p}users u ON u.ID = a.user_id WHERE a.feed_id = %d AND a.action_name = 'course_completed' ORDER BY u.user_login", $c['id']));
            $when = fn ($sql) => array_column($wpdb->get_results($wpdb->prepare($sql, $c['id']), ARRAY_A), 'at', 'who');
            $dates = [
                'enrolled' => $when("SELECT u.user_login who, m.created_at at FROM {$p}fcom_space_user m JOIN {$p}users u ON u.ID = m.user_id WHERE m.space_id = %d AND m.role = 'student' ORDER BY u.user_login"),
                'done' => $when("SELECT CONCAT(u.user_login, ': ', l.title) who, r.created_at at FROM {$p}fcom_post_reactions r JOIN {$p}users u ON u.ID = r.user_id JOIN {$p}fcom_posts l ON l.id = r.object_id WHERE r.parent_id = %d AND r.object_type = 'lesson_completed' ORDER BY who"),
                'finished' => $when("SELECT u.user_login who, a.created_at at FROM {$p}fcom_user_activities a JOIN {$p}users u ON u.ID = a.user_id WHERE a.feed_id = %d AND a.action_name = 'course_completed' ORDER BY u.user_login"),
            ];
            $out[$c['title']] = $c + compact('sections', 'students', 'done', 'finished', 'dates');
        }
        $video = fn ($title) => (string) $wpdb->get_var($wpdb->prepare("SELECT message FROM {$p}fcom_posts WHERE type = 'course_lesson' AND title = %s", $title));
        echo json_encode(['courses' => $out, 'feeding' => $video('Feeding the starter'), 'brushes' => $video('Your brushes')]);`);
}

const HEAD = '"Course","Student","Email","Type","Item","Date","Score","Result","Submission"';
const GRADES = {
    tutor: [HEAD,
        '"Sourdough Basics","ana","ana@example.com","assignment","Bake log","2026-03-05 11:00:00","","submitted","\'=My loaf rose well"',
        '"Sourdough Basics","ben","ben@example.com","quiz","Starter quiz","2026-04-11 10:00:00","8 / 10","pass",""'],
    lifterlms: [HEAD,
        '"Watercolour Basics","ben","ben@example.com","quiz","Wash quiz","2026-02-13 10:00:00","85%","pass",""'],
};
const BOUGHT = { tutor: 'Sourdough Basics', lifterlms: 'Watercolour Basics' };
async function switchFrom(from, expected, verify, more = async () => {}) {
    await check(`${from}: the check counts what will come across and changes nothing`, async () => {
        const dry = await wp(`wp anypress course switch --from=${from} --dry-run --format=json --user=admin`);
        keep(`${from}-dry-run.json`, dry);
        const p = dry.preflight;
        expect(p.ready && p.source === from && !p.blockers.length, short(p));
        expect(p.sources[from].counts.quizzes === 2, short(p.sources[from].counts));
        const counts = Object.fromEntries(dry.compare.map((r) => [r.item, r.source]));
        expect(same(counts, expected), `counts ${short(counts)}`);
        expect(dry.lost.length >= 3 && dry.lost.some((l) => l.includes('Quizzes')), short(dry.lost));
        const viaAbility = await ability('anypress/check-course', { from }, { method: 'GET' });
        expect(viaAbility.status === 200 && viaAbility.data.preflight.ready, `check-course: HTTP ${viaAbility.status} ${short(viaAbility.data)}`);
        expect(same((await snapshot()).tables, start.tables), 'the dry run changed FluentCommunity');
    });

    let added;
    await check(`${from}: the switch brings every course across, holds back email and leaves the source's data alone`, async () => {
        const run = await wp(`wp anypress course switch --from=${from} --format=json --user=admin`);
        keep(`${from}-switch.json`, run);
        expect(!run.dry_run && run.compare.every((r) => r.missing === 0 && r.added === r.source), short(run.compare));
        const after = await snapshot();
        added = rows(after);
        expect(after.mail === start.mail, `email sent: ${start.mail} -> ${after.mail} (held back ${run.emails_blocked})`);
        expect(run.emails_blocked === 3, `held back ${run.emails_blocked}`);
        expect(after.source === start.source, 'the source\'s data changed');
    });

    await check(`${from}: the courses, outline, students and progress are right`, async () => {
        const d = await detail();
        keep(`${from}-detail.json`, d);
        verify(d);
        expect(same(d.courses['Existing course'].students, ['eve']), short(d.courses['Existing course']));
    });

    await check(`${from}: buyers who kept the course are tagged in FluentCRM, without tag events`, async () => {
        const t = await php(String.raw`$out = [];
            foreach (\FluentCrm\App\Models\Subscriber::orderBy('email')->get() as $c) {
                $out[$c->email] = ['status' => $c->status, 'tags' => $c->tags->pluck('title')->toArray()];
            }
            echo json_encode(['contacts' => $out, 'events' => (int) get_option('lms_test_tag_events', 0)]);`);
        keep(`${from}-crm.json`, t);
        const tag = `Bought: ${BOUGHT[from]}`;
        expect(same(t.contacts, {
            'ana@example.com': { status: 'subscribed', tags: [tag] },
            'ben@example.com': { status: 'transactional', tags: [tag] },
        }), `Cal's order was refunded in full: ${short(t.contacts)}`);
        expect(t.events === 0, `tag events fired: ${t.events}`);
    });

    await check(`${from}: the grades CSV lists quiz scores and assignment submissions`, async () => {
        const cli = await wp(`wp anypress course grades --from=${from} --user=admin`);
        const viaAbility = await ability('anypress/course-grades', { from }, { method: 'GET' });
        keep(`${from}-grades.csv`, cli);
        expect(viaAbility.status === 200 && viaAbility.data.csv.trim() === cli.trim(), `course-grades: HTTP ${viaAbility.status} ${short(viaAbility.data)}`);
        const lines = cli.trim().split(/\r?\n/);
        expect(same(lines, GRADES[from]), `grades ${short(lines)}`);
        const editor = await ability('anypress/course-grades', { from }, { as: 'editor', method: 'GET' });
        expect(editor.status === 403, `an editor got HTTP ${editor.status}`);
    });

    await more();

    await check(`${from}: running again is refused; undo removes only what it added`, async () => {
        const again = await ability('anypress/switch-course', { from });
        expect(again.status === 409, `switch-course: HTTP ${again.status} ${short(again.data)}`);
        expect(same(rows(await snapshot()), added), 'FluentCommunity changed');
        const undo = await ability('anypress/switch-course', { undo: true });
        expect(undo.status === 200 && undo.data.removed.courses === 3, `undo: HTTP ${undo.status} ${short(undo.data)}`);
        const undone = await snapshot();
        expect(same(undone.tables, start.tables), `left behind: ${short(rows(undone))} (before ${short(rows(start))})`);
        expect(undone.source === start.source, 'the source\'s data changed');
    });
}

/** FluentCart's orders, the course's product and paywall, and FluentCart's own sales report after a switch. */
async function sales(title) {
    return php(String.raw`global $wpdb; $p = $wpdb->prefix;
        $orders = $wpdb->get_results("SELECT o.id, o.status, o.payment_status, o.payment_method, o.total_amount, o.total_paid, o.total_refund, o.created_at, o.refunded_at, c.email FROM {$p}fct_orders o JOIN {$p}fct_customers c ON c.id = o.customer_id ORDER BY o.created_at", ARRAY_A);
        $items = $wpdb->get_results("SELECT order_id, post_id, title, unit_price, line_total, refund_total FROM {$p}fct_order_items ORDER BY id", ARRAY_A);
        $txns = $wpdb->get_results("SELECT order_id, transaction_type, status, total, created_at FROM {$p}fct_order_transactions ORDER BY id", ARRAY_A);
        $ops = $wpdb->get_results("SELECT order_id, emails_sent, sales_recorded FROM {$p}fct_order_operations ORDER BY id", ARRAY_A);
        $product = $wpdb->get_row("SELECT p.ID, p.post_title, p.post_status, v.item_price FROM {$p}posts p JOIN {$p}fct_product_variations v ON v.post_id = p.ID WHERE p.post_type = 'fluent-products' AND p.post_title = '${title}'", ARRAY_A);
        $course = \FluentCommunity\Modules\Course\Model\Course::where('title', '${title}')->first();
        $feed = $product ? \FluentCart\App\Models\ProductMeta::where('object_id', $product['ID'])->where('meta_key', 'fluent_community')->first() : null;
        $req = new WP_REST_Request('GET', '/fluent-cart/v2/reports/fetch-top-sold-products');
        $req->set_query_params(['params' => ['startDate' => '2026-01-01', 'endDate' => '2026-12-31']]);
        $report = rest_get_server()->response_to_data(rest_do_request($req), false);
        echo json_encode(compact('orders', 'items', 'txns', 'ops', 'product') + [
            'paywall' => $course ? array_map('intval', (array) ($course->settings['cart_product_ids'] ?? [])) : null,
            'show_paywalls' => $course->settings['show_paywalls'] ?? null,
            'course_id' => $course ? (int) $course->id : 0,
            'feed' => $feed ? $feed->meta_value : null,
            'report' => $report,
        ]);`);
}

await switchFrom('tutor', EXPECT.tutor, (d) => {
    const c = d.courses;
    expect(same(Object.keys(c), ['Existing course', 'Sourdough Basics', 'Bread Club', 'Pastry']), short(Object.keys(c)));
    const sd = c['Sourdough Basics'];
    // Topics as sections, in order; the quiz-only topic and the binned lesson stay out.
    expect(sd.privacy === 'private' && sd.status === 'published', short(sd));
    expect(same(sd.sections, { 'Your starter': ['Feeding the starter published', 'When it is ready published'], 'Your first loaf': ['Mix and bake published', 'Bake log published'] }), `the assignment is a lesson in its place: ${short(sd.sections)}`);
    expect(same(sd.students, ['ana', 'ben']), `Cal's enrolment was cancelled: ${short(sd.students)}`);
    expect(same(sd.done, ['ana: Bake log', 'ana: Feeding the starter', 'ana: Mix and bake', 'ben: Feeding the starter', 'ben: Mix and bake', 'ben: When it is ready']), short(sd.done));
    expect(same(sd.finished, ['ben']), short(sd.finished));
    // Tutor LMS's dates; a lesson it kept no date for (none here) would be dated by the move.
    expect(same(sd.dates.enrolled, { ana: '2026-03-01 10:05:00', ben: '2026-04-10 12:05:00' }), `enrolled ${short(sd.dates.enrolled)}`);
    expect(sd.dates.done['ana: Bake log'] === '2026-03-05 11:00:00', `submitted assignment ${short(sd.dates.done)}`);
    expect(sd.dates.done['ana: Feeding the starter'] === '2026-03-02 09:00:00' && sd.dates.done['ben: Mix and bake'] === '2026-04-15 17:30:00', `lessons ${short(sd.dates.done)}`);
    expect(same(sd.dates.finished, { ben: '2026-04-20 18:00:00' }), `finished ${short(sd.dates.finished)}`);
    const bc = c['Bread Club'];
    expect(same(bc.dates.enrolled, { dee: '2026-05-04 08:05:00' }), `enrolled ${short(bc.dates.enrolled)}`);
    expect(bc.privacy === 'public' && same(bc.sections, { 'Week one': ['Flour published'] }) && same(bc.students, ['dee']) && same(bc.done, ['dee: Flour']), short(bc));
    expect(c.Pastry.status === 'draft' && same(c.Pastry.sections, []), short(c.Pastry));
    expect(d.feeding.includes('<!-- wp:embed') && d.feeding.includes('youtube.com/watch?v=dQw4w9WgXcQ') && d.feeding.includes('twice a day'), short(d.feeding));
}, () => check('tutor: paid orders are in FluentCart with their dates and refunds, the course sells through its paywall', async () => {
    const s = await sales('Sourdough Basics');
    keep('tutor-sales.json', s);
    const o = s.orders.map((r) => [r.email, r.status, r.payment_status, r.payment_method, +r.total_paid, +r.total_refund, r.created_at]);
    expect(same(o, [
        ['ana@example.com', 'completed', 'paid', 'stripe', 4900, 0, '2026-03-01 10:00:00'],
        ['ben@example.com', 'completed', 'partially_refunded', 'paypal', 3900, 1000, '2026-04-10 12:00:00'],
        ['cal@example.com', 'canceled', 'refunded', 'stripe', 4900, 4900, '2026-05-01 08:00:00'],
    ]), `orders ${short(o)}`);
    expect(s.orders[2].refunded_at === '2026-05-02 08:00:00', short(s.orders[2]));
    expect(s.items.length === 3 && s.items.every((i) => +i.post_id === +s.product.ID && i.title === 'Sourdough Basics' && +i.unit_price === 4900), short(s.items));
    expect(same(s.items.map((i) => [+i.line_total, +i.refund_total]), [[4900, 0], [3900, 1000], [4900, 4900]]), `item totals ${short(s.items)}`);
    const t = s.txns.map((r) => [r.transaction_type, r.status, +r.total, r.created_at]);
    expect(same(t, [
        ['charge', 'succeeded', 4900, '2026-03-01 10:00:00'],
        ['charge', 'succeeded', 3900, '2026-04-10 12:00:00'], ['refund', 'refunded', 1000, '2026-04-12 09:00:00'],
        ['charge', 'succeeded', 4900, '2026-05-01 08:00:00'], ['refund', 'refunded', 4900, '2026-05-02 08:00:00'],
    ]), `transactions ${short(t)}`);
    expect(s.ops.length === 3 && s.ops.every((r) => +r.emails_sent === 1 && +r.sales_recorded === 1), `no purchase event left to fire: ${short(s.ops)}`);
    expect(s.product.post_title === 'Sourdough Basics' && s.product.post_status === 'publish' && +s.product.item_price === 3900, short(s.product));
    expect(same(s.paywall, [+s.product.ID]) && s.show_paywalls === 'yes', `paywall ${short(s.paywall)} ${s.show_paywalls}`);
    expect(s.feed?.enabled === 'yes' && (s.feed.course_ids || []).map(Number).includes(s.course_id) && s.feed.event_trigger.includes('order_paid_done'), `feed ${short(s.feed)}`);
    expect(JSON.stringify(s.report).includes('Sourdough Basics'), `FluentCart's top sold products report: ${short(s.report)}`);
}));

await switchFrom('lifterlms', EXPECT.lifterlms, (d) => {
    const c = d.courses;
    expect(same(Object.keys(c), ['Existing course', 'Watercolour Basics', 'Sketch Club', 'Oils']), short(Object.keys(c)));
    const wc = c['Watercolour Basics'];
    expect(wc.privacy === 'private' && wc.status === 'published', short(wc));
    expect(same(wc.sections, { 'Week one': ['Your brushes published', 'Mixing colours published'], 'Week two': ['Washes published'] }), `LifterLMS's own order: ${short(wc.sections)}`);
    expect(same(wc.students, ['ana', 'ben']), `Cal left the course: ${short(wc.students)}`);
    expect(same(wc.done, ['ana: Your brushes', 'ben: Mixing colours', 'ben: Washes', 'ben: Your brushes']), short(wc.done));
    expect(same(wc.finished, ['ben']), short(wc.finished));
    expect(wc.dates.enrolled.ana === '2026-02-01 09:05:00', `enrolled ${short(wc.dates.enrolled)}`);
    expect(wc.dates.done['ben: Mixing colours'] === '2026-02-12 10:00:00', `lessons ${short(wc.dates.done)}`);
    expect(same(wc.dates.finished, { ben: '2026-02-15 10:00:00' }), `finished ${short(wc.dates.finished)}`);
    const sc = c['Sketch Club'];
    expect(sc.privacy === 'public' && same(sc.students, ['dee']) && same(sc.done, ['dee: Lines']) && same(sc.finished, ['dee']), short(sc));
    expect(c.Oils.status === 'draft' && same(c.Oils.sections, []), short(c.Oils));
    expect(d.brushes.includes('<!-- wp:embed') && d.brushes.includes('vimeo.com/76979871'), short(d.brushes));
}, () => check('lifterlms: one-time orders are in FluentCart with their dates and refunds, the payment plan stays behind', async () => {
    const s = await sales('Watercolour Basics');
    keep('lifterlms-sales.json', s);
    const o = s.orders.map((r) => [r.email, r.status, r.payment_status, r.payment_method, +r.total_paid, +r.total_refund, r.created_at]);
    expect(same(o, [
        ['ana@example.com', 'completed', 'paid', 'stripe', 4900, 0, '2026-02-01 09:00:00'],
        ['ben@example.com', 'completed', 'partially_refunded', 'paypal', 3900, 900, '2026-02-10 10:00:00'],
        ['cal@example.com', 'canceled', 'refunded', 'offline_payment', 4900, 4900, '2026-02-20 11:00:00'],
    ]), `orders ${short(o)}`);
    expect(s.orders[2].refunded_at === '2026-02-21 11:00:00', short(s.orders[2]));
    expect(s.items.length === 3 && s.items.every((i) => +i.post_id === +s.product.ID && i.title === 'Watercolour Basics' && +i.unit_price === 4900), short(s.items));
    expect(same(s.items.map((i) => [+i.line_total, +i.refund_total]), [[4900, 0], [3900, 900], [4900, 4900]]), `item totals ${short(s.items)}`);
}));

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
