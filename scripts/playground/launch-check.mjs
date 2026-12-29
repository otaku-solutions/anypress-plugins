// AnyPress Client's part of the launch check (Features\LaunchCheck, anypress-api docs/launch-check.md) on a Playground
// store of the website site type: Fluent Forms' own templates on published pages (a contact form linked to FluentCRM
// with double opt-in, a newsletter form without a link, a form that needs a file, a form only on a draft page), then
// the API's two signed calls. Each placed form takes a test entry; the linked one reaches FluentCRM; the test entries
// and contacts are gone afterwards; no email goes out while the forms are tested (not the admin notification, not the
// double opt-in) and the form's Slack link (Fluent Forms' free integration, as an outside service) isn't called; the owner gets one email from the website with the whole list.
//
//   npm run launch-check     # results in the console
//
// Needs packages/anypress-client/vendor (composer install in packages/anypress-client), an anypress-api checkout next
// to this repository (or ANYPRESS_API_DIR), and network access to downloads.wordpress.org. Fluent Forms and FluentCRM
// are the store template's pinned versions.

import { createHash, createHmac, randomBytes } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { captureEmails, clearEmails, listEmails } from './emails.mjs';
import { WP, WP_ZIP, storePhp } from './versions.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const API = process.env.ANYPRESS_API_DIR || resolve(ROOT, '../waas-provisioning-api');
const TEMPLATE = resolve(API, 'templates/anypress-store');
for (const [path, fix] of [[resolve(CLIENT, 'vendor/autoload.php'), 'run composer install in packages/anypress-client'], [resolve(TEMPLATE, 'roles.json'), 'set ANYPRESS_API_DIR to an anypress-api checkout']]) {
    if (!existsSync(path)) {
        console.error(`Missing ${path}: ${fix}`);
        process.exit(1);
    }
}
const SITE_TYPE = 'website';
const SITE_KEY = randomBytes(24).toString('hex');
const pins = Object.fromEntries([...readFileSync(resolve(TEMPLATE, 'build.sh'), 'utf8').matchAll(/^(fluentform|fluent-crm) (\S+) [0-9a-f]{64}$/gm)].map((m) => [m[1], m[2]]));
if (!pins.fluentform || !pins['fluent-crm']) throw new Error('Fluent Forms and FluentCRM pins not found in the store template build.sh');

// The form's Slack link stands in for every outside service: each time Fluent Forms calls it is counted, and the request
// to Slack is answered here, so nothing leaves Playground.
const slackCounter = `<?php
add_filter('fluentform/notifying_async_slack', '__return_false');
add_action('fluentform/integration_notify_slack', function () { update_option('launch_test_slack_calls', (int) get_option('launch_test_slack_calls', 0) + 1); }, 1);
add_filter('pre_http_request', fn ($pre, $args, $url) => strpos($url, 'https://hooks.slack.com/') === 0 ? ['headers' => [], 'body' => 'ok', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []] : $pre, 10, 3);
`;
const slackCalls = () => php(`echo json_encode((int) get_option('launch_test_slack_calls', 0));`);

const cli = await runCLI({
    command: 'server',
    php: '8.3',
    wp: WP_ZIP,
    ...storePhp(SITE_TYPE),
    port: 9431,
    blueprint: {
        login: false,
        features: { networking: true },
        steps: [
            { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: true, WP_DEBUG_DISPLAY: false, DISABLE_WP_CRON: true } },
            { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(resolve(HERE, 'preview-zips/anypress.zip')) }, options: { activate: true } },
            { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluentform.${pins.fluentform}.zip` }, options: { activate: true } },
            { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-crm.${pins['fluent-crm']}.zip` }, options: { activate: true } },
            { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
            { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(resolve(TEMPLATE, 'roles.json'), 'utf8') },
            { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/launch-test-slack.php', data: slackCounter },
            { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
            { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
            { step: 'setSiteOptions', options: { blogname: 'Launch Test Studio', permalink_structure: '/%postname%/', admin_email: 'owner@launch.example' } },
            captureEmails,
        ],
    },
    mount: [{ hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' }],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
console.log(`Playground at ${base}, site type ${SITE_TYPE}, WordPress ${WP}, PHP 8.3, Fluent Forms ${pins.fluentform}, FluentCRM ${pins['fluent-crm']}`);

async function php(code) {
    const out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; ${code}` });
    const text = out.text.trim();
    try {
        return JSON.parse(text.slice(text.search(/[[{"0-9tfn]/)));
    } catch {
        throw new Error(`PHP said: ${text.slice(0, 2000)}`);
    }
}
async function site(method, path, body) {
    const route = `/anypress-client/v1/site${path}`;
    const json = body === undefined ? '' : JSON.stringify(body);
    const t = String(Math.floor(Date.now() / 1000));
    const n = randomBytes(16).toString('hex');
    const payload = [t, n, method, route, createHash('sha256').update(json).digest('hex')].join('\n');
    const res = await fetch(`${base}/wp-json${route}`, {
        method,
        headers: { 'content-type': 'application/json', 'x-anypress-signature': `t=${t},n=${n},s=${createHmac('sha256', SITE_KEY).update(payload).digest('hex')}` },
        ...(json && { body: json }),
    });
    return { status: res.status, data: await res.json() };
}

const results = [];
async function check(name, fn) {
    try {
        const note = await fn();
        results.push({ name, ok: true });
        console.log(`  ok    ${name}${note ? ` (${note})` : ''}`);
    } catch (error) {
        results.push({ name, ok: false });
        console.log(`  FAIL  ${name}\n        ${error.message}`);
    }
}
const expect = (c, m) => {
    if (!c) throw new Error(m);
};
const short = (v) => JSON.stringify(v).slice(0, 1500);

// The website: Fluent Forms' own templates, as an owner makes them, on published pages.
const forms = await php(`
    wp_set_current_user(1);
    $make = fn ($template) => (int) (new \\FluentForm\\App\\Services\\Form\\FormService())->store(['type' => 'form', 'predefined' => $template])->id;
    $contact = $make('basic_contact_form');
    $newsletter = $make('newsletter_form');
    $upload = $make('basic_contact_form');
    $draft = $make('newsletter_form');
    // The contact form: linked to FluentCRM with double opt-in, its admin notification on, and a Slack link.
    \\FluentForm\\App\\Models\\FormMeta::create(['form_id' => $contact, 'meta_key' => 'fluentcrm_feeds', 'value' => wp_json_encode([
        'name' => 'FluentCRM', 'full_name' => '{inputs.names}', 'email' => '{inputs.email}', 'list_id' => '', 'tag_ids' => [], 'tag_ids_selection_type' => 'simple',
        'skip_if_exists' => false, 'double_opt_in' => true, 'force_subscribe' => false, 'other_fields' => [], 'conditionals' => ['conditions' => [], 'status' => false, 'type' => 'all'], 'enabled' => true,
    ])]);
    $n = \\FluentForm\\App\\Models\\FormMeta::where('form_id', $contact)->where('meta_key', 'notifications')->first();
    $settings = json_decode($n->value, true); $settings['enabled'] = true; $settings['sendTo']['email'] = 'owner@launch.example'; $n->value = wp_json_encode($settings); $n->save();
    update_option('fluentform_global_modules_status', array_merge((array) get_option('fluentform_global_modules_status', []), ['slack' => 'yes']));
    \\FluentForm\\App\\Models\\FormMeta::create(['form_id' => $contact, 'meta_key' => 'slack', 'value' => wp_json_encode([
        'name' => 'Slack', 'webhook' => 'https://hooks.slack.com/services/T0/B0/launch', 'textTitle' => 'New entry', 'fields' => [], 'enabled' => true,
        'conditionals' => ['conditions' => [], 'status' => false, 'type' => 'all'],
    ])]);
    // The upload form: a required file field added to the contact template.
    $f = \\FluentForm\\App\\Models\\Form::find($upload);
    $fields = json_decode($f->form_fields, true);
    $fields['fields'][] = ['element' => 'input_file', 'attributes' => ['type' => 'file', 'name' => 'cv', 'value' => ''], 'settings' => ['label' => 'Your CV', 'validation_rules' => ['required' => ['value' => true, 'message' => 'Required']]], 'editor_options' => ['template' => 'inputFile']];
    $f->form_fields = wp_json_encode($fields); $f->save();
    $page = fn ($title, $content, $status = 'publish') => wp_insert_post(['post_type' => 'page', 'post_status' => $status, 'post_title' => $title, 'post_content' => $content]);
    $page('Contact', '<!-- wp:fluentfom/guten-block {"formId":"' . $contact . '"} /-->');
    $page('Newsletter', '<!-- wp:shortcode -->[fluentform id="' . $newsletter . '"]<!-- /wp:shortcode -->');
    $page('Careers', '[fluentform id="' . $upload . '"]');
    $page('Coming Soon', '[fluentform id="' . $draft . '"]', 'draft');
    echo json_encode(compact('contact', 'newsletter', 'upload', 'draft'));`);
console.log('Forms', forms);
const counts = () => php(`echo json_encode([
    'entries' => (int) \\FluentForm\\App\\Models\\Submission::count(),
    'contacts' => (int) \\FluentCrm\\App\\Models\\Subscriber::count(),
    'scheduled' => (int) wpFluent()->table('ff_scheduled_actions')->count(),
]);`);
const before = await counts();
await clearEmails(php);

const outside = [{ id: 'https', title: 'Secure address', status: 'pass', detail: 'Your website opens securely at https://launch.example/' }];

await check('lists the home page and the published pages for the search check', async () => {
    const { status, data } = await site('GET', '/launch-check');
    expect(status === 200 && Array.isArray(data.pages), `HTTP ${status} ${short(data)}`);
    expect(data.pages[0] === '/' && ['/contact/', '/newsletter/', '/careers/'].every((p) => data.pages.includes(p)), short(data.pages));
    expect(!data.pages.includes('/coming-soon/'), `draft listed: ${short(data.pages)}`);
});

let run;
await check('tests each placed form and emails the owner the whole list from the website', async () => {
    run = await site('POST', '/launch-check', { domain: 'launch.example', to: 'owner@launch.example', items: outside });
    const { status, data } = run;
    expect(status === 200 && data.emailed === true, `HTTP ${status} ${short(data)}`);
    const byId = Object.fromEntries(data.items.map((i) => [i.id, i]));
    expect(byId.https?.status === 'pass', `API items kept: ${short(data.items)}`);
    expect(byId[`form-${forms.contact}`]?.status === 'pass' && /reached FluentCRM/.test(byId[`form-${forms.contact}`].detail), `contact: ${short(byId[`form-${forms.contact}`])}`);
    expect(byId[`form-${forms.newsletter}`]?.status === 'warn' && /does not add people to FluentCRM/.test(byId[`form-${forms.newsletter}`].detail), `newsletter: ${short(byId[`form-${forms.newsletter}`])}`);
    expect(byId[`form-${forms.upload}`]?.status === 'warn' && /a file upload/.test(byId[`form-${forms.upload}`].detail), `upload: ${short(byId[`form-${forms.upload}`])}`);
    expect(!byId[`form-${forms.draft}`], 'the form only on a draft page was tested');
    expect(byId.email?.status === 'pass', `email: ${short(byId.email)}`);
    return data.items.map((i) => `${i.id} ${i.status}`).join(', ');
});

await check('one email, to the owner, with every item; none for the test entries', async () => {
    const mail = await listEmails(php);
    expect(mail.length === 1, `${mail.length} emails: ${short(mail.map((m) => [m.to, m.subject]))}`);
    expect(mail[0].to.join() === 'owner@launch.example' && mail[0].subject === 'launch.example is live: 2 things to fix', short(mail[0]));
    expect(['Passed: Secure address.', 'Needs a look: Form:', 'Passed: Email from your website.'].every((s) => mail[0].text.includes(s)), mail[0].text);
});

await check('the test entries and contacts are gone and the Slack link wasn\'t called', async () => {
    const after = await counts();
    expect(after.entries === before.entries && after.contacts === before.contacts, `before ${short(before)} after ${short(after)}`);
    expect(after.scheduled === before.scheduled, `scheduled actions left: ${short(after)}`);
    const calls = await slackCalls();
    expect(calls === 0, `Slack link called ${calls} times by the test entries`);
});

await check('a real visitor afterwards still gets the form\'s emails (the test switched nothing off for good)', async () => {
    await clearEmails(php);
    const res = await php(`
        $r = (new \\FluentForm\\App\\Services\\Form\\SubmissionHandlerService());
        add_filter('fluentform/nonce_verify', '__return_false');
        add_filter('fluentform/token_based_spam_protection_status', '__return_false');
        $out = $r->handleSubmission(['names' => ['first_name' => 'Real', 'last_name' => 'Visitor'], 'email' => 'visitor@launch.example', 'subject' => 'Hi', 'message' => 'Hello'], ${forms.contact});
        echo json_encode(['id' => $out['insert_id'] ?? 0, 'pre_wp_mail' => has_filter('pre_wp_mail'), 'types' => apply_filters('fluentform/global_notification_active_types', ['notifications' => 'notifications', 'fluentcrm_feeds' => 'fluentcrm'], ${forms.contact})]);`);
    expect(res.id > 0, short(res));
    expect(Object.keys(res.types).includes('notifications'), `notification types still cut: ${short(res.types)}`);
    const mail = await listEmails(php);
    expect(mail.some((m) => m.to.includes('owner@launch.example')), `no admin notification for a real entry: ${short(mail.map((m) => [m.to, m.subject]))}`);
    // The Slack link works for real entries, so its silence during the test above was the launch check's doing.
    const calls = await slackCalls();
    expect(calls === 1, `Slack link called ${calls} times for a real entry`);
});

await check('run again from the card: no email', async () => {
    await clearEmails(php);
    const { status, data } = await site('POST', '/launch-check', { domain: 'launch.example', to: null, items: outside });
    expect(status === 200 && data.emailed === false && !data.items.some((i) => i.id === 'email'), short(data));
    expect(data.items.some((i) => i.id === `form-${forms.contact}` && i.status === 'pass'), short(data));
    expect((await listEmails(php)).length === 0, 'an email went out');
});

await check('unsigned calls are turned away', async () => {
    const res = await fetch(`${base}/wp-json/anypress-client/v1/site/launch-check`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: '{}' });
    expect(res.status === 401, `HTTP ${res.status}`);
});

const log = await php(`echo json_encode(file_exists(WP_CONTENT_DIR . '/debug.log') ? implode("\\n", array_slice(array_filter(explode("\\n", file_get_contents(WP_CONTENT_DIR . '/debug.log')), fn ($l) => stripos($l, 'fatal') !== false), -5)) : '');`);
if (log) console.log(`debug.log:\n${log}`);

await cli[Symbol.asyncDispose]?.();
const failed = results.filter((r) => !r.ok).length;
console.log(`\n${results.length - failed} of ${results.length} checks passed`);
process.exit(failed ? 1 : 0);
