// Smoke test of AnyPress Client on WordPress Playground (WordPress and PHP running inside Node: no Docker, no
// database server). Boots WordPress with AnyPress Client from this checkout, the AnyPress theme and the store
// template's starter pages, then calls the site-editing routes the AnyPress connector uses (signed with a
// throwaway site key), the same actions as WordPress abilities, and the "AnyPress website" MCP server once the
// owner switch turns on the MCP Adapter, and the dashboard's "Log in to WordPress" link (Api\AdminLogin), and checks the answers.
//
//   cd scripts/playground && npm ci
//   npm run smoke             # run the checks, exit 1 on a failure
//   npm run serve             # same site, left running at http://127.0.0.1:9400 to look around (admin / password)
//
// Needs Node 24.18+ and packages/anypress-client/vendor (composer install in packages/anypress-client).
// Environment:
//   PLAYGROUND_WP, PLAYGROUND_PHP   WordPress and PHP versions (default the WordPress in versions.mjs and PHP 8.3, what stores run)
//   STARTER_PAGES                   local copy of anypress-patterns.php; default: the API repo's main branch
//   PLAYGROUND_PORT                 default 9400
//
// Playground stores the database in SQLite, not MariaDB, so this checks our PHP and WordPress behaviour,
// not database-specific SQL. Final checks still belong on a real store.

import { createHash, createHmac, randomBytes } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { captureEmails, listEmails } from './emails.mjs';
import { WP, WP_ZIP, storePhp } from './versions.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9400);
const SERVE = process.argv.includes('--serve');
// The AnyPress theme, as new stores get it (the preview zip, kept at the latest release).
const THEME = resolve(ROOT, 'scripts/playground/preview-zips/anypress.zip');
// AnyPress Blocks, which every store has (carousel, popup, counter...): the preview zip too.
const BLOCKS = resolve(ROOT, 'scripts/playground/preview-zips/anypress-blocks.zip');
// WordPress's MCP Adapter, as the store template ships it: installed, off until the owner turns it on.
const MCP_ADAPTER = 'https://downloads.wordpress.org/plugin/mcp-adapter.0.7.4.zip';
// AutomatorWP, on every site type: its abilities (create an automation, run actions) are tools of the site's MCP server too.
const AUTOMATORWP = 'https://downloads.wordpress.org/plugin/automatorwp.6.1.9.zip';
// Rank Math, on every site type: its Redirections keep a rebuilt site's old addresses working (Api\SiteRedirectRoutes).
const RANK_MATH = 'https://downloads.wordpress.org/plugin/seo-by-rank-math.1.0.285.zip';
const STARTER_PAGES_URL =
    'https://raw.githubusercontent.com/otaku-solutions/anypress-api/main/templates/anypress-store/mu-plugins/anypress-patterns.php';
// A throwaway key for this test site only; real stores get theirs from the API as ANYPRESS_SITE_KEY.
const SITE_KEY = randomBytes(24).toString('hex');
// Stands in for a signed-in user on the abilities checks: requests carrying it act as that user.
const USER_TOKEN = randomBytes(24).toString('hex');

if (!existsSync(resolve(CLIENT, 'vendor/autoload.php'))) {
    console.error('packages/anypress-client/vendor is missing: run composer install in packages/anypress-client first.');
    process.exit(1);
}

const starterPages = process.env.STARTER_PAGES
    ? { resource: 'literal', name: 'anypress-patterns.php', contents: readFileSync(process.env.STARTER_PAGES, 'utf8') }
    : { resource: 'url', url: STARTER_PAGES_URL };

const blueprint = {
    landingPage: '/wp-admin/',
    // Only when serving: Playground's auto-login redirects cookie-less requests, and the checks must show the
    // signature alone is enough.
    login: SERVE,
    steps: [
        { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(THEME) }, options: { activate: true } },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'installPlugin', pluginData: { resource: 'literal', name: 'anypress-blocks.zip', contents: readFileSync(BLOCKS) }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: MCP_ADAPTER }, options: { activate: false } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: AUTOMATORWP }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: RANK_MATH }, options: { activate: true } },
        // As the store template's presets.php: account step skipped and wizard marked done, or Rank Math loads no modules.
        { step: 'setSiteOptions', options: { rank_math_registration_skip: 1, rank_math_is_configured: 1 } },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/anypress-patterns.php', data: starterPages },
        // The business details a purchase leaves on a store, with the checkout's optional "what does your business do".
        {
            step: 'setSiteOptions',
            options: {
                anypress_store_owner: JSON.stringify({ name: 'Rosa Diaz', phone: '555-0100', city: 'Austin', state: 'TX', country: 'US', about: 'A small bakery: sourdough and cakes to order.' }),
                anypress_tenant_roles: ['website'],
            },
        },
        {
            // Stores get the site key as an environment variable on their container; here a must-use plugin sets it.
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/anypress-test-site-key.php',
            data: `<?php putenv('ANYPRESS_SITE_KEY=${SITE_KEY}');\n`,
        },
        {
            // Test only: X-Test-User: <token>:<login> signs the request in as that user, and a contributor exists
            // (can't edit pages or styles) to check the abilities' permissions.
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/anypress-test-users.php',
            data: `<?php
add_action('init', function () {
    if (!get_user_by('login', 'contributor')) {
        wp_insert_user(['user_login' => 'contributor', 'user_pass' => wp_generate_password(), 'role' => 'contributor']);
    }
});
add_filter('determine_current_user', function ($id) {
    [$token, $login] = array_pad(explode(':', $_SERVER['HTTP_X_TEST_USER'] ?? '', 2), 2, '');
    $user = hash_equals('${USER_TOKEN}', $token) ? get_user_by('login', $login) : false;
    return $user ? $user->ID : $id;
}, 30);
`,
        },
        { step: 'setSiteOptions', options: { blogname: 'Playground Store', permalink_structure: '/%postname%/' } },
        captureEmails,
    ],
};

const cli = await runCLI({
    command: 'server',
    // The release zip from wordpress.org, as the store template's build uses (Playground's default mirror isn't
    // reachable from every network).
    wp: WP_ZIP,
    ...storePhp(),
    php: PHP,
    port: PORT,
    blueprint,
    mount: [{ hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' }],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
console.log(`WordPress ${WP} on PHP ${PHP} at ${base}`);

/** Calls a site route as the AnyPress API does: X-AnyPress-Signature over time, nonce, method, route and body hash. */
async function site(method, path, body, { sign = true } = {}) {
    const route = `/anypress-client/v1/site${path}`;
    const json = body === undefined ? '' : JSON.stringify(body);
    const headers = { 'content-type': 'application/json' };
    if (sign) {
        const t = String(Math.floor(Date.now() / 1000));
        const n = randomBytes(16).toString('hex');
        const [pathname, query = ''] = route.split('?');
        const sorted = [...new URLSearchParams(query)]
            .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))
            .map(([k, v]) => `${rawurlencode(k)}=${rawurlencode(v)}`)
            .join('&');
        const signed = sorted ? `${pathname}?${sorted}` : pathname;
        const payload = [t, n, method, signed, createHash('sha256').update(json).digest('hex')].join('\n');
        headers['x-anypress-signature'] = `t=${t},n=${n},s=${createHmac('sha256', SITE_KEY).update(payload).digest('hex')}`;
    }
    // Pretty /wp-json/ links as stores use: with ?rest_route= WordPress counts rest_route as a query parameter,
    // which the signature then covers.
    const res = await fetch(`${base}/wp-json${route}`, { method, headers, body: json || undefined });
    const text = await res.text();
    let data;
    try {
        data = JSON.parse(text);
    } catch {
        data = text;
    }
    return { status: res.status, data };
}

/** PHP's rawurlencode: like encodeURIComponent, but also encodes ! ' ( ) *. */
function rawurlencode(value) {
    return encodeURIComponent(value).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`);
}

/** Runs an ability through WordPress's abilities REST API, as the given user (or nobody). */
async function ability(name, input, { as = 'admin', method } = {}) {
    const info = abilities.get(name);
    const verb = method ?? (info?.meta?.annotations?.readonly ? 'GET' : 'POST');
    let url = `${base}/wp-json/wp-abilities/v1/abilities/${name}/run`;
    const headers = { 'content-type': 'application/json' };
    if (as) headers['x-test-user'] = `${USER_TOKEN}:${as}`;
    let body;
    if (verb === 'GET') {
        if (input) url += `?${new URLSearchParams(Object.entries(input).map(([k, v]) => [`input[${k}]`, String(v)]))}`;
    } else {
        body = JSON.stringify({ input });
    }
    const res = await fetch(url, { method: verb, headers, body });
    const text = await res.text();
    let data;
    try {
        data = JSON.parse(text);
    } catch {
        data = text;
    }
    return { status: res.status, data };
}
const abilities = new Map();
// AutomatorWP's abilities, which the site's MCP server lists beside AnyPress's.
const automatorwpAbilities = new Map();

const results = [];
async function check(name, fn) {
    try {
        await fn();
        results.push([true, name]);
        console.log(`  ok    ${name}`);
    } catch (error) {
        results.push([false, name]);
        console.log(`  FAIL  ${name}\n        ${error.message}${error.cause ? ` (${error.cause.message ?? error.cause})` : ''}`);
    }
}
function expect(condition, message) {
    if (!condition) throw new Error(message);
}
function expectStatus(res, status) {
    expect(res.status === status, `HTTP ${res.status} (wanted ${status}): ${JSON.stringify(res.data).slice(0, 300)}`);
}

let pageId;
let firstRevision;

await check("PHP runs with a store's limits (versions.mjs storePhp)", async () => {
    const out = await cli.playground.run({
        code: `<?php echo json_encode(array_map('ini_get', ['memory_limit' => 'memory_limit', 'upload_max_filesize' => 'upload_max_filesize', 'post_max_size' => 'post_max_size', 'max_execution_time' => 'max_execution_time']));`,
    });
    const ini = JSON.parse(out.text);
    // A store's values (anypress-api src/provisioner/coolify/compose.ts), not Playground's 2000M and no time limit.
    const store = { memory_limit: '256M', upload_max_filesize: '64M', post_max_size: '64M', max_execution_time: '120' };
    expect(JSON.stringify(ini) === JSON.stringify(store), `php.ini: ${out.text}`);
});

await check('unsigned requests are refused', async () => {
    const res = await site('GET', '', undefined, { sign: false });
    expectStatus(res, 401);
});

await check('a reused signature is refused', async () => {
    const t = String(Math.floor(Date.now() / 1000));
    const n = randomBytes(16).toString('hex');
    const payload = [t, n, 'GET', '/anypress-client/v1/site', createHash('sha256').update('').digest('hex')].join('\n');
    const header = `t=${t},n=${n},s=${createHmac('sha256', SITE_KEY).update(payload).digest('hex')}`;
    const url = `${base}/wp-json/anypress-client/v1/site`;
    const first = await fetch(url, { headers: { 'x-anypress-signature': header } });
    const second = await fetch(url, { headers: { 'x-anypress-signature': header } });
    expect(first.status === 200 && second.status === 401, `first ${first.status}, second ${second.status}`);
});

/** A "Log in to WordPress" link as the AnyPress API makes it (src/wplogin.ts): t, n, s over LOGIN and the route. */
function loginLink(key = SITE_KEY, t = String(Math.floor(Date.now() / 1000))) {
    const route = '/anypress-client/v1/admin-login';
    const n = randomBytes(16).toString('hex');
    const payload = [t, n, 'LOGIN', route, createHash('sha256').update('').digest('hex')].join('\n');
    return `${base}/wp-json${route}?${new URLSearchParams({ t, n, s: createHmac('sha256', key).update(payload).digest('hex') })}`;
}

await check('log in to WordPress: a signed link signs in once and opens wp-admin', async () => {
    const link = loginLink();
    const first = await fetch(link, { redirect: 'manual' });
    // As a browser keeps them: WordPress first clears every auth cookie, then sets the new ones, so the last one wins.
    const jar = new Map(first.headers.getSetCookie().map((c) => c.split(';')[0].split('=')).map(([k, ...v]) => [k, v.join('=')]));
    const cookies = [...jar].filter(([, v]) => v !== '%20').map(([k, v]) => `${k}=${v}`);
    expect(first.status === 302, `first: HTTP ${first.status}`);
    expect(new URL(first.headers.get('location'), base).pathname === '/wp-admin/', `went to ${first.headers.get('location')}`);
    expect(cookies.some((c) => c.startsWith('wordpress_logged_in_')), `cookies: ${cookies.join('; ')}`);
    // The cookie it set really is a signed-in admin session.
    const admin = await fetch(`${base}/wp-admin/`, { headers: { cookie: cookies.join('; ') }, redirect: 'manual' });
    expect(admin.status === 200, `wp-admin with the cookie: HTTP ${admin.status} to ${admin.headers.get('location')}`);
    const again = await fetch(link, { redirect: 'manual' });
    expect(again.status === 403 && !again.headers.getSetCookie().some((c) => c.startsWith('wordpress_logged_in_') && !c.includes('=%20')), `used twice: HTTP ${again.status}`);
});

await check('log in to WordPress: unsigned, wrong-key and old links are refused', async () => {
    for (const [what, link] of [
        ['unsigned', `${base}/wp-json/anypress-client/v1/admin-login`],
        ['another key', loginLink(randomBytes(24).toString('hex'))],
        ['10 minutes old', loginLink(SITE_KEY, String(Math.floor(Date.now() / 1000) - 600))],
    ]) {
        const res = await fetch(link, { redirect: 'manual' });
        expect(res.status === 403, `${what}: HTTP ${res.status}`);
        expect(!res.headers.getSetCookie().some((c) => c.startsWith('wordpress_logged_in_') && !c.includes('=%20')), `${what}: signed in`);
    }
});

await check('site: name and theme', async () => {
    const res = await site('GET', '');
    expectStatus(res, 200);
    expect(res.data.name === 'Playground Store', `name ${res.data.name}`);
    expect(res.data.theme === 'AnyPress', `theme ${res.data.theme}`);
});

await check('patterns: starter pages are listed', async () => {
    const res = await site('GET', '/patterns?category=anypress/pages');
    expectStatus(res, 200);
    const names = res.data.map((p) => p.name);
    expect(names.length >= 4, `only ${names.length} starter pages: ${names.join(', ')}`);
    expect(names.every((n) => n.startsWith('anypress/')), `unexpected: ${names.join(', ')}`);
});

await check('pages: create a draft from a starter page', async () => {
    const list = await site('GET', '/patterns?category=anypress/pages');
    const about = list.data.find((p) => p.name.includes('about')) ?? list.data[0];
    const pattern = await site('GET', `/patterns/${about.name}`);
    expectStatus(pattern, 200);
    const res = await site('POST', '/pages', { title: 'About us', content: pattern.data.content });
    expectStatus(res, 200);
    expect(res.data.status === 'draft', `status ${res.data.status}`);
    pageId = res.data.id;
});

await check('pages: read the outline', async () => {
    const res = await site('GET', `/pages/${pageId}`);
    expectStatus(res, 200);
    expect(res.data.outline.length >= 2, `outline has ${res.data.outline.length} sections`);
    expect(res.data.modified, 'no modified time');
});

await check('sections: replace section 0, scripts are stripped', async () => {
    const content =
        '<!-- wp:heading --><h2 class="wp-block-heading">Hello from Playground</h2><!-- /wp:heading -->' +
        '<!-- wp:html --><script>alert(1)</script><!-- /wp:html -->';
    const res = await site('PUT', `/pages/${pageId}/sections/0`, { content });
    expect(res.status === 200 || res.status === 201, `HTTP ${res.status}: ${JSON.stringify(res.data).slice(0, 300)}`);
    const page = await site('GET', `/pages/${pageId}`);
    expect(page.data.content.includes('Hello from Playground'), 'new heading missing');
    expect(!page.data.content.includes('<script'), 'script survived');
});

await check('revisions: the first edit can be undone', async () => {
    const res = await site('GET', `/pages/${pageId}/revisions`);
    expectStatus(res, 200);
    // The page as create_page made it, then the edit: the first change must be undoable.
    expect(res.data.length >= 2, `${res.data.length} revision(s); the page as it was before the edit is missing`);
    firstRevision = res.data[res.data.length - 1].id;
    const restore = await site('POST', `/pages/${pageId}/revisions/${firstRevision}/restore`);
    expectStatus(restore, 200);
    const page = await site('GET', `/pages/${pageId}`);
    expect(!page.data.content.includes('Hello from Playground'), 'restore did not put the old content back');
});

await check('styles: read the theme palette, change the background', async () => {
    const before = await site('GET', '/styles');
    expectStatus(before, 200);
    expect(Object.keys(before.data.palette).length > 0, 'no palette');
    const res = await site('PATCH', '/styles', { styles: { color: { background: '#fafafa' } } });
    expectStatus(res, 200);
    const after = await site('GET', '/styles');
    expect(after.data.siteChanges.styles?.color?.background === '#fafafa', 'background not saved');
});

await check('header and footer: readable', async () => {
    for (const area of ['header', 'footer']) {
        const res = await site('GET', `/parts/${area}`);
        expectStatus(res, 200);
    }
});

await check('menus: listed', async () => {
    const res = await site('GET', '/menus');
    expectStatus(res, 200);
    expect(Array.isArray(res.data), 'not a list');
});

await check('business: what the site says, and the checkout answer as what the business does', async () => {
    const res = await site('GET', '/business');
    expectStatus(res, 200);
    const { site: facts, about } = res.data;
    expect(facts.name === 'Playground Store', `name ${facts.name}`);
    expect(facts.siteType === 'website', `siteType ${facts.siteType}`);
    expect(facts.owner?.name === 'Rosa Diaz' && facts.owner?.city === 'Austin' && facts.owner?.country === 'United States', `owner ${JSON.stringify(facts.owner)}`);
    expect(typeof facts.language === 'string' && typeof facts.timezone === 'string', 'language and time zone');
    expect(about.what === 'A small bakery: sourdough and cakes to order.', `what ${about.what}`);
});

await check('business: the owner’s facts are saved, cleaned, cleared and undone', async () => {
    const saved = await site('PATCH', '/business', { about: { who: 'Families in north Austin<script>x</script>', hours: 'Tue–Sat 7–3', voice: 'warm' } });
    expectStatus(saved, 200);
    expect(saved.data.about.who === 'Families in north Austin', `who ${saved.data.about.who}`);
    expect(saved.data.about.hours === 'Tue–Sat 7–3', `hours ${saved.data.about.hours}`);
    expect(saved.data.updated, 'no updated time');
    const cleared = await site('PATCH', '/business', { about: { voice: '' } });
    expect(cleared.data.about.voice === undefined, 'voice not cleared');
    const undone = await site('POST', '/business/undo');
    expect(undone.data.about.voice === 'warm', `undo gave ${JSON.stringify(undone.data.about)}`);
    expectStatus(await site('PATCH', '/business', { about: { nothing: 'x' } }), 400);
    expectStatus(await site('GET', '/business', undefined, { sign: false }), 401);
});

await check('abilities: listed with all three safety hints', async () => {
    const res = await fetch(`${base}/wp-json/wp-abilities/v1/abilities?category=anypress&per_page=100`, {
        headers: { 'x-test-user': `${USER_TOKEN}:admin` },
    });
    const list = await res.json();
    expect(res.status === 200 && Array.isArray(list), `HTTP ${res.status}: ${JSON.stringify(list).slice(0, 300)}`);
    for (const a of list) abilities.set(a.name, a);
    // 23 site-editing abilities and 1 guide (an MCP resource), plus check-forms and switch-forms (the forms switch, tested by forms.mjs),
    // check-shop and switch-shop (shop-switch.mjs), check-crm and switch-crm (crm-switch.mjs), and check- and switch-
    // support, affiliate and community (moving.mjs), check-course and switch-course (courses.mjs), and check-circle and
    // switch-circle (circle.mjs), check-skool and switch-skool (skool.mjs), check-calendly and switch-calendly (calendly.mjs), check-memberpress and
    // switch-memberpress (memberpress.mjs), check-surecart and switch-surecart (surecart.mjs), check-armember and switch-armember (armember.mjs), check-bbpress and switch-bbpress (bbpress.mjs), course-grades (lms.mjs), and get-languages and translate-page (languages.mjs).
    expect(list.length === 59, `${list.length} abilities: ${list.map((a) => a.name).join(', ')}`);
    const unsure = list.filter((a) => ['readonly', 'destructive', 'idempotent'].some((k) => typeof a.meta?.annotations?.[k] !== 'boolean'));
    expect(!unsure.length, `missing hints: ${unsure.map((a) => a.name).join(', ')}`);
});

await check('abilities: AutomatorWP registers its four automation abilities', async () => {
    const res = await fetch(`${base}/wp-json/wp-abilities/v1/abilities?category=automatorwp&per_page=100`, {
        headers: { 'x-test-user': `${USER_TOKEN}:admin` },
    });
    const list = await res.json();
    expect(res.status === 200 && Array.isArray(list), `HTTP ${res.status}: ${JSON.stringify(list).slice(0, 300)}`);
    for (const a of list) automatorwpAbilities.set(a.name, a);
    const names = list.map((a) => a.name).sort().join(', ');
    expect(names === 'automatorwp/add-actions, automatorwp/add-triggers, automatorwp/create-automation, automatorwp/run-actions', names);
});

await check('abilities: refused when signed out, or without the capability', async () => {
    const nobody = await ability('anypress/get-site', undefined, { as: null });
    expect(nobody.status === 401, `signed out: HTTP ${nobody.status}`);
    const contributor = await ability('anypress/update-styles', { styles: { color: { background: '#000000' } } }, { as: 'contributor' });
    expect(contributor.status === 403, `contributor: HTTP ${contributor.status}`);
});

await check('abilities: add-image turns away a document link', async () => {
    const doc = await ability('anypress/add-image', { url: 'https://example.com/menu.pdf' });
    expect(doc.status >= 400 && JSON.stringify(doc.data).includes('not an image'), `document: HTTP ${doc.status} ${JSON.stringify(doc.data).slice(0, 200)}`);
});

await check('abilities: overview, then a page built and undone', async () => {
    const site = await ability('anypress/get-site');
    expectStatus(site, 200);
    expect(site.data.name === 'Playground Store' && Array.isArray(site.data.pages), JSON.stringify(site.data).slice(0, 300));
    const page = await ability('anypress/create-page', { title: 'Abilities page', content: '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->' });
    expectStatus(page, 200);
    const id = page.data.id;
    const added = await ability('anypress/add-page-section', { id, content: '<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->' });
    expectStatus(added, 200);
    expect(added.data.outline.length === 2, `outline has ${added.data.outline.length} sections`);
    const read = await ability('anypress/get-page', { id });
    expect(read.status === 200 && read.data.content.includes('Two'), `get-page: HTTP ${read.status}`);
    const removed = await ability('anypress/remove-page-section', { id, section: 0 });
    expect(removed.status === 200 && !removed.data.content.includes('One'), `remove: HTTP ${removed.status}`);
    const revisions = await ability('anypress/list-page-revisions', { id });
    expect(revisions.status === 200 && revisions.data.length >= 2, `revisions: HTTP ${revisions.status}, ${revisions.data.length}`);
    const restored = await ability('anypress/restore-page-revision', { id, revision: revisions.data[revisions.data.length - 1].id });
    expectStatus(restored, 200);
    const after = await ability('anypress/get-page', { id });
    expect(after.data.content.includes('One') && !after.data.content.includes('Two'), 'restore did not put the first version back');
});

await check('abilities: styles, patterns and header', async () => {
    const styles = await ability('anypress/update-styles', { styles: { color: { text: '#111111' } } });
    expect(styles.status === 200 && styles.data.siteChanges.styles?.color?.text === '#111111', `update-styles: HTTP ${styles.status}`);
    const patterns = await ability('anypress/find-patterns', { category: 'anypress/pages' });
    expect(patterns.status === 200 && patterns.data.length >= 4, `find-patterns: HTTP ${patterns.status}`);
    const header = await ability('anypress/get-site-part', { area: 'header' });
    expectStatus(header, 200);
});

await check('library: pattern categories name the kits and shared sections', async () => {
    const res = await site('GET', '/patterns/categories');
    expectStatus(res, 200);
    const names = res.data.map((c) => c.name);
    expect(names.includes('anypress/pages'), `no starter pages in ${names.join(', ')}`);
    expect(names.filter((n) => n.startsWith('anypress/kit-')).length >= 16, `kit categories: ${names.filter((n) => n.startsWith('anypress/kit-')).join(', ')}`);
    expect(names.some((n) => n.startsWith('anypress/blocks-')), 'no anypress/blocks-* categories');
    const ridge = res.data.find((c) => c.name === 'anypress/kit-home-services');
    expect(ridge?.patterns > 0 && /Ridge/.test(ridge.label), `home services kit: ${JSON.stringify(ridge)}`);
});

await check('library: AnyPress Blocks are listed with their settings and an example pattern', async () => {
    const res = await site('GET', '/blocks');
    expectStatus(res, 200);
    const carousel = res.data.find((b) => b.name === 'anypress/carousel');
    expect(carousel && carousel.settings?.perView?.type === 'number', `carousel: ${JSON.stringify(carousel)}`);
    expect(carousel.usedIn?.length > 0, 'carousel has no example pattern');
    const popup = res.data.find((b) => b.name === 'anypress/popup');
    expect(popup, `blocks: ${res.data.map((b) => b.name).join(', ')}`);
    expect(!res.data.some((b) => !b.name.startsWith('anypress/')), 'lists blocks that are not AnyPress Blocks');
});

await check('library: style variations list kits, palettes, fonts and section styles', async () => {
    const res = await site('GET', '/styles/variations');
    expectStatus(res, 200);
    const kinds = (kind) => res.data.variations.filter((v) => v.kind === kind);
    expect(kinds('kit').length >= 16, `kits: ${kinds('kit').map((v) => v.slug).join(', ')}`);
    expect(kinds('colors').length >= 6 && kinds('fonts').length >= 4, `colors ${kinds('colors').length}, fonts ${kinds('fonts').length}`);
    expect(kinds('kit').every((v) => v.colors?.primary), 'a kit without its colours');
    const noHome = kinds('kit').filter((v) => !v.homePage || !v.patternCategory).map((v) => v.slug);
    expect(noHome.length === 0, `kits without their home page or category: ${noHome.join(', ')}`);
    const classes = res.data.blockStyles.map((s) => s.className);
    expect(classes.includes('is-style-section-dark'), `block styles: ${classes.join(', ')}`);
});

await check('library: switching on a kit, then a palette, keeps a revision', async () => {
    const kit = await site('POST', '/styles/variations/kit-ridge');
    expectStatus(kit, 200);
    expect(kit.data.applied?.kind === 'kit', `applied ${JSON.stringify(kit.data.applied)}`);
    const list = await site('GET', '/styles/variations');
    const ridge = list.data.variations.find((v) => v.slug === 'kit-ridge');
    expect(ridge?.active === true, `Ridge not on: ${JSON.stringify(ridge)}`);
    const palette = Object.values(kit.data.palette).flat();
    expect(palette.find((c) => c.slug === 'primary')?.color?.toLowerCase() === ridge.colors.primary.toLowerCase(), `palette is not the kit's: ${JSON.stringify(kit.data.palette).slice(0, 200)}`);
    const fontsBefore = JSON.stringify(kit.data.siteChanges.styles.typography ?? null);
    const forest = await site('POST', '/styles/variations/forest');
    expectStatus(forest, 200);
    const after = await site('GET', '/styles/variations');
    expect(after.data.variations.find((v) => v.slug === 'forest')?.active === true, 'forest palette not on');
    expect(JSON.stringify(forest.data.siteChanges.styles.typography ?? null) === fontsBefore, 'a palette changed the fonts');
    const fonts = await site('POST', '/styles/variations/editorial');
    expect(fonts.status === 200 && fonts.data.applied?.kind === 'fonts', `editorial: ${JSON.stringify(fonts.data).slice(0, 200)}`);
    const both = await site('GET', '/styles/variations');
    const on = both.data.variations.filter((v) => v.active).map((v) => v.slug);
    expect(on.includes('forest') && on.includes('editorial'), `on after a palette and a font set: ${on.join(', ')}`);
    const missing = await site('POST', '/styles/variations/no-such-look');
    expectStatus(missing, 404);
    const revisions = await cli.playground.run({
        code: `<?php require '/wordpress/wp-load.php'; echo count(wp_get_post_revisions(WP_Theme_JSON_Resolver::get_user_global_styles_post_id()));`,
    });
    expect(Number(revisions.text.trim()) >= 2, `global styles revisions: ${revisions.text}`);
});

await check('abilities: library tools, and a contributor may not switch the look', async () => {
    const categories = await ability('anypress/list-pattern-categories');
    expect(categories.status === 200 && categories.data.length > 16, `list-pattern-categories: HTTP ${categories.status}`);
    const blocks = await ability('anypress/list-blocks');
    expect(blocks.status === 200 && blocks.data.some((b) => b.name === 'anypress/popup'), `list-blocks: HTTP ${blocks.status}`);
    const looks = await ability('anypress/list-style-variations');
    expect(looks.status === 200 && looks.data.variations.length > 16, `list-style-variations: HTTP ${looks.status}`);
    const apply = await ability('anypress/apply-style-variation', { slug: 'kit-hearth' });
    expect(apply.status === 200 && apply.data.applied?.slug === 'kit-hearth', `apply-style-variation: HTTP ${apply.status} ${JSON.stringify(apply.data).slice(0, 200)}`);
    const contributor = await ability('anypress/apply-style-variation', { slug: 'kit-ridge' }, { as: 'contributor' });
    expect(contributor.status === 403, `contributor: HTTP ${contributor.status}`);
});

/**
 * One MCP request (JSON-RPC over the adapter's HTTP transport) to the "AnyPress website" server. 2025-11-25 is the
 * session handshake (initialize, then Mcp-Session-Id); 2026-07-28 is stateless and mirrors the method and tool name
 * in headers.
 */
let mcpSession;
async function mcp(method, params = {}, { as = 'admin', version = '2025-11-25' } = {}) {
    const headers = { 'content-type': 'application/json', accept: 'application/json, text/event-stream' };
    if (as) headers['x-test-user'] = `${USER_TOKEN}:${as}`;
    if (version === '2026-07-28') {
        headers['mcp-protocol-version'] = version;
        headers['mcp-method'] = method;
        if (params.name) headers['mcp-name'] = params.name;
        params = {
            ...params,
            _meta: {
                'io.modelcontextprotocol/protocolVersion': version,
                'io.modelcontextprotocol/clientCapabilities': {},
                'io.modelcontextprotocol/clientInfo': { name: 'smoke', version: '1' },
            },
        };
    } else if (method !== 'initialize' && mcpSession) {
        headers['mcp-session-id'] = mcpSession;
        headers['mcp-protocol-version'] = version;
    }
    const res = await fetch(`${base}/wp-json/mcp/anypress`, {
        method: 'POST',
        headers,
        body: JSON.stringify({ jsonrpc: '2.0', id: Math.floor(Math.random() * 1e6), method, params }),
    });
    const session = res.headers.get('mcp-session-id');
    const text = await res.text();
    let data;
    try {
        data = JSON.parse(text);
    } catch {
        data = text;
    }
    return { status: res.status, data, session };
}
const INIT = { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'smoke', version: '1' } };

/** The tools listed, the get-site tool among them, and get-site's answer. */
async function mcpTools(version) {
    const list = await mcp('tools/list', {}, { version });
    expectStatus(list, 200);
    const tools = list.data.result?.tools ?? [];
    const toolAbilities = [...abilities.values()].filter((a) => a.meta?.mcp?.type !== 'resource').length + automatorwpAbilities.size;
    expect(tools.length === toolAbilities && automatorwpAbilities.size > 0, `${tools.length} tools for ${toolAbilities} abilities`);
    for (const name of automatorwpAbilities.keys()) {
        expect(tools.some((tool) => tool.name.endsWith(name.split('/')[1]) && tool.name.startsWith('automatorwp')), `no tool for ${name} in ${tools.map((tool) => tool.name).join(', ')}`);
    }
    const getSite = tools.find((tool) => /get-site$/.test(tool.name));
    expect(getSite, `no get-site tool in ${tools.map((tool) => tool.name).join(', ')}`);
    expect(getSite.annotations?.readOnlyHint === true, `get-site annotations ${JSON.stringify(getSite.annotations)}`);
    const call = await mcp('tools/call', { name: getSite.name, arguments: {} }, { version });
    expectStatus(call, 200);
    expect(!call.data.result?.isError && JSON.stringify(call.data.result).includes('Playground Store'), `get-site: ${JSON.stringify(call.data).slice(0, 300)}`);
}

await check('MCP: the plan turns the adapter on by itself, with no switch', async () => {
    // What a store's page load does (RolesManager on init): a store with a plan, here the website site type, whose
    // plugins include AutomatorWP.
    const out = await cli.playground.run({
        code: `<?php
require '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
putenv('ANYPRESS_IS_TENANT=true');
wp_mkdir_p(AnyPressClient\\Features\\AdminRolesSettings::ROLES_FILE_DIR_PATH);
file_put_contents(AnyPressClient\\Features\\AdminRolesSettings::ROLES_FILE_PATH, json_encode(['website' => ['title' => 'Website', 'plugins' => ['anypress-client/anypress-client.php', 'automatorwp/automatorwp.php']]]));
(new AnyPressClient\\Features\\RolesManager())->activate_enabled_plugins();
echo json_encode(['active' => is_plugin_active('mcp-adapter/mcp-adapter.php')]);
`,
    });
    const state = JSON.parse(out.text.slice(out.text.indexOf('{')));
    expect(state.active === true, `MCP Adapter after a store page load: ${out.text.slice(0, 200)}`);
});

await check('MCP: refused when signed out, or without edit_pages', async () => {
    const out = await mcp('initialize', INIT, { as: null });
    expect(out.status === 401 || out.status === 403, `signed out: HTTP ${out.status}`);
    const contributor = await mcp('initialize', INIT, { as: 'contributor' });
    expect(contributor.status === 401 || contributor.status === 403, `contributor: HTTP ${contributor.status}`);
});

await check('MCP 2025-11-25: initialize, every site ability is a tool, get-site runs', async () => {
    const init = await mcp('initialize', INIT);
    expectStatus(init, 200);
    expect(init.data.result?.serverInfo?.name === 'AnyPress website', `serverInfo ${JSON.stringify(init.data).slice(0, 300)}`);
    mcpSession = init.session;
    await mcpTools('2025-11-25');
});

await check('MCP 2026-07-28: discover, every site ability is a tool, get-site runs', async () => {
    const discover = await mcp('server/discover', {}, { version: '2026-07-28' });
    expectStatus(discover, 200);
    expect(JSON.stringify(discover.data.result ?? {}).includes('AnyPress website'), `discover ${JSON.stringify(discover.data).slice(0, 300)}`);
    await mcpTools('2026-07-28');
});

await check('MCP: an AI app sets up an AutomatorWP automation, and it starts switched off', async () => {
    const init = await mcp('initialize', INIT);
    mcpSession = init.session;
    const list = await mcp('tools/list');
    const create = (list.data.result?.tools ?? []).find((tool) => tool.name.startsWith('automatorwp') && tool.name.endsWith('create-automation'));
    expect(create, 'no create-automation tool');
    const call = await mcp('tools/call', { name: create.name, arguments: { title: 'Tag new members', type: 'user' } });
    expectStatus(call, 200);
    const text = JSON.stringify(call.data.result ?? {});
    expect(!call.data.result?.isError && text.includes('Tag new members'), `create-automation: ${text.slice(0, 300)}`);
    const out = await cli.playground.run({
        code: `<?php
require '/wordpress/wp-load.php';
// AutomatorWP's own table API: the newest automation.
ct_setup_table('automatorwp_automations');
$found = (new CT_Query(['orderby' => 'id', 'order' => 'DESC', 'items_per_page' => 1]))->get_results();
ct_reset_setup_table();
$automation = $found ? automatorwp_get_automation_object($found[0]->id) : null;
echo json_encode($automation ? ['title' => $automation->title, 'status' => $automation->status] : ['none' => true]);
`,
    });
    const row = JSON.parse(out.text.slice(out.text.indexOf('{')));
    expect(row?.title === 'Tag new members' && row?.status === 'inactive', `automation saved as ${out.text.slice(0, 200)}`);
});

await check('MCP: the build guide is a resource the app can read', async () => {
    const init = await mcp('initialize', INIT);
    mcpSession = init.session;
    const list = await mcp('resources/list');
    expectStatus(list, 200);
    const guide = (list.data.result?.resources ?? []).find((r) => r.uri === 'skill://anypress-website/SKILL.md');
    expect(guide, `resources: ${JSON.stringify(list.data).slice(0, 300)}`);
    const read = await mcp('resources/read', { uri: guide.uri });
    const text = JSON.stringify(read.data.result ?? {});
    expect(text.includes('apply-style-variation') && text.includes('preview-pattern'), `read: ${text.slice(0, 300)}`);
});

await check('preview: a signed link shows a kit home page in the kit\'s look, and runs out', async () => {
    const kits = await site('GET', '/styles/variations');
    const home = { name: kits.data.variations.find((v) => v.slug === 'kit-hearth').homePage };
    const res = await site('GET', `/preview?name=${encodeURIComponent(home.name)}&variation=kit-hearth`);
    expectStatus(res, 200);
    const url = new URL(res.data.url);
    const page = await fetch(`${base}${url.pathname}${url.search}`);
    const html = await page.text();
    expect(page.status === 200 && html.includes('wp-site-blocks') && html.includes('anypress-preview'), `preview page: HTTP ${page.status} ${html.slice(0, 200)}`);
    expect(!/X-Frame-Options/i.test([...page.headers.keys()].join(' ')) && page.headers.get('content-security-policy') === 'frame-ancestors *', 'preview cannot be framed');
    const looks = await site('GET', '/styles/variations');
    const hearth = looks.data.variations.find((v) => v.slug === 'kit-hearth');
    expect(html.toLowerCase().includes(hearth.colors.primary.toLowerCase()), 'the preview is not in the Hearth colours');
    if (process.env.SHOTS) {
        // Pictures of the preview page, for a person to look at (SHOTS=<folder>).
        const { chromium } = createRequire(import.meta.url)('playwright');
        const browser = await chromium.launch();
        for (const [name, viewport] of [['desktop', { width: 1280, height: 900 }], ['phone', { width: 390, height: 844 }]]) {
            const tab = await browser.newPage({ viewport, deviceScaleFactor: 2 });
            await tab.goto(`${base}${url.pathname}${url.search}`, { waitUntil: 'networkidle' });
            await tab.screenshot({ path: `${process.env.SHOTS}/preview-${home.name.replace('/', '-')}-${name}.png`, fullPage: name === 'desktop' });
        }
        await browser.close();
    }
    const forged = await fetch(`${base}/?anypress_preview=${url.searchParams.get('anypress_preview').replace(/.$/, 'x')}`);
    expect(forged.status === 403, `forged token: HTTP ${forged.status}`);
    const missing = await site('GET', '/preview?name=anypress/no-such-pattern');
    expectStatus(missing, 404);
    const viaAbility = await ability('anypress/preview-pattern', { name: home.name });
    expect(viaAbility.status === 200 && viaAbility.data.url.includes('anypress_preview='), `preview-pattern: HTTP ${viaAbility.status}`);
});

await check('invite: a person gets a login with the role picked and an email to set their password', async () => {
    const php = async (code) => {
        const out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; ${code}` });
        return out.text.slice(out.text.search(/[[{]/));
    };
    expectStatus(await site('POST', '/users', { name: 'Ana Reyes', email: 'ana@anypress.example', role: 'editor' }, { sign: false }), 401);
    expectStatus(await site('POST', '/users', { name: 'Ana Reyes', email: 'ana@anypress.example', role: 'subscriber' }), 400);
    expectStatus(await site('POST', '/users', { name: 'Ana Reyes', email: 'not-an-email', role: 'editor' }), 400);
    const made = await site('POST', '/users', { name: 'Ana Reyes', email: 'ana@anypress.example', role: 'editor' });
    expectStatus(made, 201);
    expect(made.data.login === 'ana' && made.data.role === 'editor' && made.data.emailed === true, `answer: ${JSON.stringify(made.data)}`);
    expectStatus(await site('POST', '/users', { name: 'Ana Again', email: 'ana@anypress.example', role: 'administrator' }), 409);
    const second = await site('POST', '/users', { name: 'Ana Other', email: 'ana@other.example', role: 'administrator' });
    expect(second.status === 201 && second.data.login === 'ana2' && second.data.role === 'administrator', `second ana: ${JSON.stringify(second.data)}`);
    // WordPress logins are 60 characters at most: a long email's login is cut to fit, and its number still fits.
    const long = 'a'.repeat(70);
    const longOne = await site('POST', '/users', { name: 'Long One', email: `${long}@anypress.example`, role: 'editor' });
    const longTwo = await site('POST', '/users', { name: 'Long Two', email: `${long}@other.example`, role: 'editor' });
    expect(longOne.status === 201 && longOne.data.login === 'a'.repeat(60), `long login: ${JSON.stringify(longOne.data)}`);
    expect(longTwo.status === 201 && longTwo.data.login === `${'a'.repeat(59)}2`, `long login taken: ${JSON.stringify(longTwo.data)}`);

    const mail = (await listEmails(php)).find((m) => m.to.some((to) => to.includes('ana@anypress.example')));
    expect(mail, 'no email to ana@anypress.example');
    const url = /\S*wp-login\.php\?\S+/.exec(mail.text);
    expect(url, `no set-password link in: ${mail.text.slice(0, 300)}`);
    const params = new URL(url[0].replace(/[<>]/g, '')).searchParams;
    expect(params.get('action') === 'rp', `not a set-password link: ${url[0]}`);
    const link = [url[0], params.get('key'), params.get('login')];
    // Following the link and choosing a password, as wp-login.php's reset form does, then signing in with it.
    const signedIn = JSON.parse(await php(`
$u = check_password_reset_key(${JSON.stringify(link[1])}, ${JSON.stringify(link[2])});
if (is_wp_error($u)) { echo json_encode(['error' => $u->get_error_code()]); return; }
reset_password($u, 'Sourdough-42-rye');
$in = wp_authenticate(${JSON.stringify(link[2])}, 'Sourdough-42-rye');
echo json_encode(is_wp_error($in) ? ['error' => $in->get_error_code()] : ['login' => $in->user_login, 'roles' => $in->roles, 'name' => $in->display_name]);`));
    expect(signedIn.login === 'ana' && signedIn.roles.includes('editor') && signedIn.name === 'Ana Reyes', `sign-in: ${JSON.stringify(signedIn)}`);
});

await check('redirects: old addresses of a rebuilt site answer 301 to their new pages through Rank Math', async () => {
    const php = async (code) => {
        const out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; ${code}` });
        return out.text.slice(out.text.search(/[[{]/));
    };
    // Rank Math is on in every store; on Playground it is off by this point (the blueprint's activation doesn't stay), so turn it on.
    const on = await php(`require_once ABSPATH . 'wp-admin/includes/plugin.php'; $r = activate_plugin('seo-by-rank-math/rank-math.php'); echo json_encode(['error' => is_wp_error($r) ? $r->get_error_message() : null]);`);
    expect(JSON.parse(on).error === null, `Rank Math on: ${on}`);
    const made = JSON.parse(await php(`
\\RankMath\\Helper::update_modules(['redirections' => 'off']);
$about = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'About', 'post_name' => 'about']);
$draft = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Team']);
echo json_encode(['about' => $about, 'draft' => $draft, 'link' => get_permalink($about)]);`));
    expectStatus(await site('GET', '/redirects', undefined, { sign: false }), 401);
    expectStatus(await site('GET', '/redirects'), 409);
    expectStatus(await site('POST', '/redirects', { redirects: [] }), 400);
    const added = await site('POST', '/redirects', {
        redirects: [
            { from: 'https://old-site.example/about-us/', to: made.about },
            { from: 'services.html?ref=menu', to: '/about/' },
            { from: '/', to: made.about },
            { from: '/about', to: made.about },
            { from: '/team', to: made.draft },
            { from: '/gone', to: 'https://elsewhere.example/' },
            { from: '/loop', to: '/loop' },
            { from: ['/a-list'], to: made.about },
        ],
    });
    expectStatus(added, 201);
    expect(added.data.added.map((a) => a.from).join() === '/about-us,/services.html', `added: ${JSON.stringify(added.data)}`);
    expect(added.data.skipped.length === 6, `skipped: ${JSON.stringify(added.data.skipped)}`);
    // An old address that isn't text is reported as empty, not as PHP's "Array".
    expect(added.data.skipped[5].from === '', `skipped list address: ${JSON.stringify(added.data.skipped[5])}`);
    const again = await site('POST', '/redirects', { redirects: [{ from: '/about-us', to: made.about }] });
    expectStatus(again, 200);
    expect(/already redirects/.test(again.data.skipped[0]?.reason ?? ''), `again: ${JSON.stringify(again.data)}`);
    const list = await site('GET', '/redirects');
    expectStatus(list, 200);
    expect(list.data.redirects.some((r) => r.from === '/about-us' && r.to === made.link && r.code === 301), `list: ${JSON.stringify(list.data)}`);
    for (const old of ['/about-us', '/about-us/', '/About-Us', '/services.html']) {
        const res = await fetch(`${base}${old}`, { redirect: 'manual' });
        expect(res.status === 301 && new URL(res.headers.get('location'), base).pathname === '/about/', `${old}: HTTP ${res.status} to ${res.headers.get('location')}`);
    }
});

await check("seo: a rebuilt site keeps its search engines' site checks, each page's search title and description in Rank Math, and its linked documents", async () => {
    const php = async (code) => {
        const out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; require_once ABSPATH . 'wp-admin/includes/plugin.php'; ${code}` });
        return out.text.slice(out.text.search(/[[{]/));
    };
    await php(`deactivate_plugins('seo-by-rank-math/rank-math.php'); echo '{}';`);
    expectStatus(await site('GET', '/seo', undefined, { sign: false }), 401);
    expectStatus(await site('GET', '/seo'), 409);
    const on = await php(`$r = activate_plugin('seo-by-rank-math/rank-math.php'); echo json_encode(['error' => is_wp_error($r) ? $r->get_error_message() : null]);`);
    expect(JSON.parse(on).error === null, `Rank Math on: ${on}`);
    // A code as the search engine gives it, or its whole <meta> tag.
    const set = await site('PUT', '/seo', { verification: { google: 'abc-DEF_123', bing: '<meta name="msvalidate.01" content="0123ABCD" />' } });
    expectStatus(set, 200);
    expect(set.data.verification.google === 'abc-DEF_123' && set.data.verification.bing === '0123ABCD' && set.data.verification.yandex === null, `set: ${JSON.stringify(set.data)}`);
    expectStatus(await site('PUT', '/seo', { verification: { google: '"><script>alert(1)</script>' } }), 400);
    expectStatus(await site('PUT', '/seo', { verification: { myspace: 'x' } }), 400);
    expect((await site('GET', '/seo')).data.verification.google === 'abc-DEF_123', 'a refused change keeps the codes');

    // A page made with its old search title and description; a bad one makes no page.
    expectStatus(await site('POST', '/pages', { title: 'Broken', seo: { title: 5 } }), 400);
    const made = await site('POST', '/pages', { title: 'Our Services', status: 'publish', seo: { title: 'Our Services | Old Bakery', description: 'Fresh bread every morning.' } });
    expectStatus(made, 200);
    const read = await site('GET', `/pages/${made.data.id}`);
    expect(read.data.seo.title === 'Our Services | Old Bakery' && read.data.seo.description === 'Fresh bread every morning.', `page seo: ${JSON.stringify(read.data.seo)}`);
    expect(JSON.parse(await php(`echo json_encode(get_posts(['post_type' => 'page', 'title' => 'Broken', 'post_status' => 'any', 'fields' => 'ids']));`)).length === 0, 'a refused page is not made');

    // What search engines see: the site checks on the home page, the page's own title and description.
    const home = await (await fetch(`${base}/?seo=${Date.now()}`)).text();
    expect(home.includes('<meta name="google-site-verification" content="abc-DEF_123"') && home.includes('<meta name="msvalidate.01" content="0123ABCD"'), 'home page site checks');
    const page = await (await fetch(`${read.data.link}${read.data.link.includes('?') ? '&' : '?'}seo=${Date.now()}`)).text();
    expect(/<title>Our Services \| Old Bakery<\/title>/.test(page) && page.includes('<meta name="description" content="Fresh bread every morning."'), `page head: ${page.slice(0, 1500)}`);

    // A document the old site linked to goes into the media library, so its old address can redirect to it.
    await php(`file_put_contents(WPMU_PLUGIN_DIR . '/fake-pdf.php', <<<'PHP'
<?php
add_filter('pre_http_request', function ($pre, $args, $url) {
    if ($url !== 'https://www.w3.org/old-site/price-list.pdf') {
        return $pre;
    }
    file_put_contents($args['filename'], "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");

    return ['headers' => ['content-type' => 'application/pdf'], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => $args['filename']];
}, 10, 3);
PHP); echo '{}';`);
    const pdf = await site('POST', '/media', { url: 'https://www.w3.org/old-site/price-list.pdf' });
    expectStatus(pdf, 200);
    expect(/price-list\.pdf$/.test(pdf.data.url), `document: ${JSON.stringify(pdf.data)}`);
    expect(JSON.parse(await php(`echo json_encode(['mime' => get_post_mime_type(${pdf.data.id})]);`)).mime === 'application/pdf', 'saved as a PDF');
    await php(`unlink(WPMU_PLUGIN_DIR . '/fake-pdf.php'); echo '{}';`);

    // "" hands the description back to Rank Math.
    const cleared = await site('PUT', `/pages/${made.data.id}`, { seo: { description: '' } });
    expectStatus(cleared, 200);
    expect(cleared.data.seo.description === null && cleared.data.seo.title === 'Our Services | Old Bakery', `cleared: ${JSON.stringify(cleared.data.seo)}`);

    // A backslash in a search title is kept.
    const slashed = await site('PUT', `/pages/${made.data.id}`, { seo: { title: 'Bread \\ Cakes' } });
    expect(slashed.data?.seo?.title === 'Bread \\ Cakes', `slashed: ${JSON.stringify(slashed.data?.seo)}`);
});

await check("brand: AnyPress Client by default, the reseller's brand once anypress_brand_name is set", async () => {
    const names = async (brand) => {
        const out = await cli.playground.run({
            code: `<?php
require '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
update_option('anypress_brand_name', ${JSON.stringify(brand)});
$all = apply_filters('all_plugins', get_plugins());
$mine = $all[ANYPRESS_CLIENT_BASENAME];
echo json_encode(['name' => $mine['Name'], 'author' => $mine['Author'], 'menu' => AnyPressClient\\Core\\Brand::plugin_name(), 'mcp' => AnyPressClient\\Core\\Brand::name() . ' website']);
`,
        });
        return JSON.parse(out.text.slice(out.text.indexOf('{')));
    };
    const plain = await names('');
    expect(plain.name === 'AnyPress Client' && plain.menu === 'AnyPress Client' && plain.author === 'Otaku Solutions', `no brand: ${JSON.stringify(plain)}`);
    const branded = await names('Acme Agency');
    expect(branded.name === 'Acme Agency Client' && branded.menu === 'Acme Agency Client' && branded.author === 'Acme Agency' && branded.mcp === 'Acme Agency website', `Acme Agency: ${JSON.stringify(branded)}`);
    await names('');
});

const failed = results.filter(([ok]) => !ok).length;
console.log(`\n${results.length - failed} passed, ${failed} failed`);

if (SERVE) {
    console.log(`Left running at ${base} (Ctrl+C to stop).`);
} else {
    await cli[Symbol.asyncDispose]();
    process.exit(failed ? 1 : 0);
}
