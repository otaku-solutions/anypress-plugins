// Test of AnyPress Client's "A copy of my website" on WordPress Playground, as a website store: the AnyPress theme,
// the Website site type's plugins the copy uses (Fluent Forms, FluentCRM, FluentSnippets, AM LottiePlayer, Rank Math)
// from wordpress.org, and AnyPress Client from this checkout with ANYPRESS_TENANT_ROLES=website. Runs the three steps
// as an owner would: `wp anypress copy import` (here through its class), the page build in the page editor
// (the build link the import hands out) in a real browser, which also finishes the copy, then checks:
// - every stylesheet and picture came in, forms and menus were made;
// - every page saved with no invalid block, no Custom HTML block and nothing left out;
// - a copied page loads the copied stylesheets and only them, with its menus, switches and answers working;
// - a page that isn't copied is left as it was;
// - the build runs only from its own import's link, once; an import that fails part way changes nothing.
//
//   cd scripts/playground && npm ci
//   npm run copied-site                      # the stand-in website in copied-site/ (served by this test)
//   READ=<folder with pages/*.json> SHOTS=<folder> npm run copied-site   # a real read, with screenshots
//   npm run copied-site -- --serve           # then keeps the copy running to look at
//
// A real read downloads the website's files from the website itself, paced (one file every half second). Set
// COPY_CACHE=<folder> to keep them, so a second run downloads nothing.
//
// Needs packages/anypress-client/vendor (composer install), an anypress-api checkout next to this repository (or
// ANYPRESS_API_DIR), Playwright with Chromium, and network access to downloads.wordpress.org.

import { createServer } from 'node:http';
import { createRequire } from 'node:module';
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, extname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { wpCLI } from '@wp-playground/blueprints';
import { WP, WP_ZIP, storePhp } from './versions.mjs';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const API = process.env.ANYPRESS_API_DIR || resolve(ROOT, '../anypress-api');
const THEME = resolve(HERE, 'preview-zips/anypress.zip');
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9431);
const FILES_PORT = Number(process.env.COPY_FILES_PORT || 9432);
const SITE = `http://127.0.0.1:${PORT}`;
const STAND_IN = resolve(HERE, 'copied-site');
const READ = process.env.READ ? resolve(process.env.READ) : '';
const CACHE = process.env.COPY_CACHE ? resolve(process.env.COPY_CACHE) : '';
const SHOTS = process.env.SHOTS ? resolve(process.env.SHOTS) : '';
// The store template's versions (anypress-api templates/anypress-store/build.sh).
const PLUGINS = ['fluentform.7.0.1.zip', 'fluent-crm.3.3.7.zip', 'easy-code-manager.10.60.zip', 'am-lottieplayer.4.2.10.zip', 'seo-by-rank-math.1.0.285.zip'];

for (const [path, fix] of [[resolve(CLIENT, 'vendor/autoload.php'), 'run composer install in packages/anypress-client'], [resolve(API, 'templates/anypress-store/roles.json'), 'set ANYPRESS_API_DIR to an anypress-api checkout']]) {
    if (!existsSync(path)) {
        console.error(`${path} is missing: ${fix} first.`);
        process.exit(1);
    }
}

// The stand-in website's files (stylesheet, font, pictures), served the way a website serves them.
const TYPES = { '.css': 'text/css', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.json': 'application/json' };
// It also serves the read's own copies of some of them under /kept/, as the AnyPress API keeps them for demos.
const keptFiles = {};
const files = createServer((req, res) => {
    const path = decodeURIComponent(new URL(req.url, 'http://x').pathname);
    const file = join(STAND_IN, 'site', keptFiles[path.replace(/^\/kept\//, '')] ?? path);
    if (!file.startsWith(join(STAND_IN, 'site')) || !existsSync(file)) {
        res.writeHead(404).end();
        return;
    }
    res.writeHead(200, { 'content-type': TYPES[extname(file)] || 'application/octet-stream' }).end(readFileSync(file));
}).listen(FILES_PORT, '127.0.0.1');

/** The read: a real one (READ: pages/*.json) or the stand-in website's, pointed at this test's file server. */
function loadRead() {
    if (READ) {
        const dir = existsSync(join(READ, 'pages')) ? join(READ, 'pages') : READ;
        const pages = Object.fromEntries(readdirSync(dir).filter((f) => f.endsWith('.json')).map((f) => [f.replace(/\.json$/, ''), JSON.parse(readFileSync(join(dir, f), 'utf8'))]));
        return { url: (pages.home || Object.values(pages)[0]).url, pages };
    }
    const standIn = JSON.parse(readFileSync(join(STAND_IN, 'read.json'), 'utf8').replaceAll('http://stand-in.test', `http://127.0.0.1:${FILES_PORT}`));
    // The stylesheet and the first picture come with the read, kept elsewhere: the import takes those, not the website's.
    const home = standIn.pages.home;
    const map = {};
    for (const url of [home.css[0], home.media.find((m) => m.kind === 'image')?.url].filter(Boolean)) {
        const name = `copy-${createHash('sha256').update(url).digest('hex').slice(0, 16)}${extname(new URL(url).pathname)}`;
        map[url] = name;
        keptFiles[name] = new URL(url).pathname;
    }
    // The home page draws its menu its own way (light words over its photo), as many sites do.
    home.menus.desktop.items[0].aClass = 'on-photo';
    return { ...standIn, files: { base: `http://127.0.0.1:${FILES_PORT}/kept/`, map } };
}
const read = loadRead();

// Test only: WordPress may download from this test's own file server, and with COPY_CACHE each file comes from the
// folder once it was downloaded (and no pacing is needed then).
const testPlugin = `<?php
add_filter('http_request_host_is_external', static fn ($ok, $host) => $ok || '127.0.0.1' === $host, 10, 2);
add_filter('http_allowed_safe_ports', static fn ($ports) => array_merge($ports, [${FILES_PORT}]));
// Every address WordPress asks for, written down before the cache below can answer it.
add_filter('pre_http_request', static function ($pre, $args, $url) {
    file_put_contents('/wordpress/http-asked.txt', $url . "\n", FILE_APPEND);
    return $pre;
}, 1, 3);
if (is_dir('/cache')) {
    add_filter('pre_http_request', static function ($pre, $args, $url) {
        $file = '/cache/' . md5($url);
        return file_exists($file) ? ['headers' => [], 'body' => file_get_contents($file), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null] : $pre;
    }, 10, 3);
    add_action('http_api_debug', static function ($response, $context, $class, $args, $url) {
        if (!is_wp_error($response) && 200 === wp_remote_retrieve_response_code($response)) {
            file_put_contents('/cache/' . md5($url), wp_remote_retrieve_body($response));
        }
    }, 10, 5);
}
// The stand-in website is this test's own server, and a file already kept needs no download: no pacing for either.
add_filter('anypress_copied_site_pace', static fn ($pace, $url) => ('1' !== getenv('COPY_REAL') || file_exists('/cache/' . md5($url))) ? 0 : $pace, 10, 2);
`;

/** Behind a TLS-inspecting proxy (NODE_EXTRA_CA_CERTS), WordPress must trust its certificate too to download a real read. */
function extraCertificates() {
    const extra = process.env.NODE_EXTRA_CA_CERTS;
    if (!extra || !existsSync(extra)) return [];
    return [
        { step: 'writeFile', path: '/wordpress/wp-content/extra-ca.crt', data: readFileSync(extra, 'utf8') },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/0-test-certificates.php',
            data: `<?php
add_filter('http_request_args', function ($args) {
    $bundle = WP_CONTENT_DIR . '/test-ca-bundle.crt';
    if (!file_exists($bundle)) {
        file_put_contents($bundle, file_get_contents(ABSPATH . WPINC . '/certificates/ca-bundle.crt') . "\\n" . file_get_contents(WP_CONTENT_DIR . '/extra-ca.crt'));
    }
    $args['sslcertificates'] = $bundle;
    return $args;
});
`,
        },
    ];
}

const blueprint = {
    features: { networking: true },
    steps: [
        { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: true, WP_DEBUG_DISPLAY: false, AUTOMATIC_UPDATER_DISABLED: true, DISABLE_WP_CRON: true, WP_DISABLE_FATAL_ERROR_HANDLER: true } },
        { step: 'setSiteOptions', options: { permalink_structure: '/%postname%/' } },
        // WP-CLI, for `wp anypress copy finish` as an owner runs it.
        { step: 'writeFile', path: '/tmp/wp-cli.phar', data: { resource: 'url', url: 'https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar' } },
        { step: 'writeFile', path: '/wordpress/wp-cli.yml', data: 'require:\n  - /tmp/wp-cli-no-pager.php\n' },
        // WP-CLI 3 looks for a pager with `command -v less`, which crashes Playground's PHP: help prints as it is.
        { step: 'writeFile', path: '/tmp/wp-cli-no-pager.php', data: "<?php putenv('PAGER=');\n" },
        { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(THEME) }, options: { activate: true } },
        ...PLUGINS.map((zip) => ({ step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/${zip}` }, options: { activate: true } })),
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(resolve(API, 'templates/anypress-store/roles.json'), 'utf8') },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('COPY_REAL=${READ ? 1 : 0}'); define('ANYPRESS_TENANT_ROLES', 'website');\n` },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/1-copy-test.php', data: testPlugin },
        ...extraCertificates(),
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'writeFile', path: '/wordpress/copy-read.json', data: JSON.stringify(read) },
    ],
};

if (CACHE) mkdirSync(CACHE, { recursive: true });
const cli = await runCLI({
    command: 'server',
    wp: WP_ZIP,
    ...storePhp('website'),
    php: PHP,
    port: PORT,
    blueprint,
    mount: [{ hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' }, ...(CACHE ? [{ hostPath: CACHE, vfsPath: '/cache' }] : [])],
    verbosity: 'quiet',
});
console.log(`WordPress ${WP} on PHP ${PHP}, site type website, ${READ ? `read of ${read.url}` : 'the stand-in website'} (${Object.keys(read.pages).length} pages)`);

async function php(code) {
    const out = await cli.playground.run({ code: `<?php ini_set('display_errors', '1'); require '/wordpress/wp-load.php'; wp_set_current_user(1); ${code}` });
    const text = out.text.trim();
    return JSON.parse(text.slice(text.search(/[[{]/)));
}

/** `wp anypress copy finish`, run as the owner: [whether it succeeded, what it printed]. */
async function finishCommand() {
    try {
        return [true, (await wpCLI(cli.playground, { command: 'wp anypress copy finish --user=admin' })).text];
    } catch (error) {
        return [false, String(error?.message || error)];
    }
}

let failed = 0;
const check = (ok, what) => {
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${what}`);
    if (!ok) failed++;
};

const browser = await chromium.launch();
try {
    // Step 1: the import.
    const imported = await php(`echo wp_json_encode((new \\AnyPressClient\\Copy\\CopyImport())->run(json_decode(file_get_contents('/wordpress/copy-read.json'), true)));`);
    const buildLink = imported.build || '';
    const token = new URL(buildLink || 'http://x/?anypress-copy=').searchParams.get('anypress-copy') || '';
    check(/^[A-Za-z0-9]{32}$/.test(token), 'the import hands out its own build link, with a token of its own');
    if (!READ) {
        const kept = Object.entries(read.files.map);
        const wanted = (await php(`echo wp_json_encode(file(is_file('/wordpress/http-asked.txt') ? '/wordpress/http-asked.txt' : '/dev/null', FILE_IGNORE_NEW_LINES));`)).map((u) => new URL(u).pathname);
        check(kept.every(([url, name]) => wanted.includes(`/kept/${name}`) && !wanted.includes(new URL(url).pathname)), `the import took the ${kept.length} files the read kept from where they were kept, not from the website`);
    }
    check(imported.ok, `the import brought in ${imported.css} stylesheets and ${imported.media} of ${imported.of} pictures, videos and drawings${imported.log.length ? ` (${imported.log.slice(0, 5).join('; ')})` : ''}`);
    check(imported.forms.length > 0, `forms made in Fluent Forms: ${imported.forms.join(', ')}`);
    check(imported.menus.desktop > 0 && imported.menus.phone > 0, 'the main menu and the phone menu are WordPress menus');
    // A second import, where another menu look becomes the main one, makes new menu posts, one per look: the menus the
    // published pages use are not rewritten before its pages are built.
    const looks = await php(`$m = new ReflectionMethod(\\AnyPressClient\\Copy\\CopyImport::class, 'menus'); $i = new \\AnyPressClient\\Copy\\CopyImport();
        $look = fn ($t) => ['menus' => ['desktop' => ['items' => [['type' => 'link', 'label' => $t, 'url' => 'http://stand-in.test/']]]]];
        [, $kept] = $m->invoke($i, ['a1' => $look('A'), 'a2' => $look('A'), 'b1' => $look('B')], []);
        $words = static fn ($ids) => array_map(static fn ($id) => get_post($id)->post_content, $ids);
        $was = $words($kept['desktop']);
        [, $again] = $m->invoke($i, ['a1' => $look('A'), 'b1' => $look('B'), 'b2' => $look('B')], []);
        $same = $was === $words($kept['desktop']);
        foreach (array_merge(array_values($kept['desktop']), array_values($again['desktop'])) as $id) { wp_delete_post($id, true); }
        echo wp_json_encode(['before' => $kept['desktop'], 'after' => $again['desktop'], 'same' => $same]);`);
    check(looks.same && Object.values(looks.after).every((id) => !Object.values(looks.before).includes(id)) && new Set(Object.values(looks.after)).size === 2, `a new import makes its own menu posts, one per look, and leaves the ones in use as they are (${JSON.stringify(looks)})`);
    // A second import of the same forms writes into the same Fluent Forms forms (their ids on pages, their entries).
    const forms = await php(`$m = new ReflectionMethod(\\AnyPressClient\\Copy\\CopyImport::class, 'forms'); $state = get_option(\\AnyPressClient\\Copy\\CopyImport::STATE);
        [$again] = $m->invoke(new \\AnyPressClient\\Copy\\CopyImport(), json_decode(file_get_contents('/wordpress/copy-read.json'), true)['pages'], $state['forms']);
        echo wp_json_encode(['before' => array_values($state['forms']), 'after' => array_values($again), 'there' => array_map(fn ($id) => (bool) \\FluentForm\\App\\Models\\Form::find($id), array_values($again))]);`);
    check(JSON.stringify(forms.before) === JSON.stringify(forms.after) && forms.there.every(Boolean), `a new import keeps the copied forms (${forms.after.join(', ')})`);
    // Nothing is built from an import that did not bring everything in.
    const gate = await php(`$s = get_option(\\AnyPressClient\\Copy\\CopyImport::STATE); update_option(\\AnyPressClient\\Copy\\CopyImport::STATE, ['ready' => false] + $s, false);
        $q = new WP_REST_Request('GET', '/' . \\AnyPressClient\\Features\\PluginBootstrap::API_V1_NAMESPACE . '/copy/plan'); $q->set_param('token', '${token}'); $r = rest_do_request($q);
        update_option(\\AnyPressClient\\Copy\\CopyImport::STATE, $s, false); echo wp_json_encode(['status' => $r->get_status()]);`);
    check(409 === gate.status, `the page build refuses a copy whose import was incomplete (${gate.status})`);
    // Each step names its import: another import's token, or none, is refused, and the right one is not used up by it.
    const bound = await php(`$ns = '/' . \\AnyPressClient\\Features\\PluginBootstrap::API_V1_NAMESPACE . '/copy/'; $ask = function ($m, $route, $t, $more = []) use ($ns) { $q = new WP_REST_Request($m, $ns . $route); if (null !== $t) { $q->set_param('token', $t); } foreach ($more as $k => $v) { $q->set_param($k, $v); } return rest_do_request($q)->get_status(); };
        $other = 'OtherImport0000000000000000000000';
        echo wp_json_encode(['none' => $ask('GET', 'plan', null), 'other' => $ask('GET', 'plan', $other), 'finish' => $ask('POST', 'finish', $other), 'page' => $ask('POST', 'page', $other, ['key' => 'home', 'content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->']), 'early' => $ask('POST', 'finish', '${token}'), 'own' => $ask('GET', 'plan', '${token}'), 'saved' => (array) (get_option(\\AnyPressClient\\Copy\\CopyImport::STATE)['saved'] ?? []), 'armed' => get_option(\\AnyPressClient\\Copy\\CopyImport::STATE)['build'] === '${token}']);`);
    check(400 === bound.none && 409 === bound.other && 409 === bound.finish && 409 === bound.page && 0 === Object.keys(bound.saved).length && 200 === bound.own && bound.armed, `plan, a whole page save and finish from another import are refused, and leave this import's build armed (${JSON.stringify(bound)})`);
    // The finish waits for this import's pages: before any is built, the build's finish and \`wp anypress copy finish\` refuse.
    const [earlyOk, earlyText] = await finishCommand();
    const earlyArmed = await php(`echo wp_json_encode(['armed' => get_option(\\AnyPressClient\\Copy\\CopyImport::STATE)['build'] === '${token}']);`);
    check(409 === bound.early && !earlyOk && earlyText.includes('not built yet') && earlyArmed.armed, `finishing before this import's pages are built is refused, by the build (${bound.early}) and by \`wp anypress copy finish\` (${earlyText.trim().split('\n').pop()}), and the build stays armed`);
    // A copied page taking its address: a demo's untouched sample page there goes to the bin, someone's own page stays.
    const address = await php(`$mk = fn ($t, $slug, $c) => get_post(wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $t, 'post_name' => $slug, 'post_content' => $c]));
        $sample = $mk('Sample Team', 'check-team', 'Sample words'); update_post_meta($sample->ID, '_anypress_sample', md5('Sample words'));
        $own = get_post(wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Our Story', 'post_name' => 'check-story', 'post_content' => 'Our words', 'post_date' => '2026-06-01 10:00:00']));
        wp_update_post(['ID' => $own->ID, 'post_content' => 'Our own words']); update_post_meta($own->ID, '_edit_lock', time() . ':1'); // Changed later in the editor.
        // The store's starter page, still the words of the starter pattern the store registers (as anypress-patterns.php does).
        register_block_pattern('anypress/services', ['title' => 'Services', 'content' => 'Starter words']); register_block_pattern('anypress/about', ['title' => 'About us', 'content' => 'Starter about words']);
        update_option('anypress_starter_pages_made', time()); $starter = $mk('Services', 'services', 'Starter words');
        $apiAbout = $mk('About', 'about', 'Made through the REST API at a starter address'); // Someone's own, at a starter page's address, made while the starter pages were.
        $written = $mk('Prices', 'check-prices', 'Written in one go'); update_post_meta($written->ID, '_edit_lock', time() . ':1'); // Someone's own, written once in the editor.
        $agent = $mk('Pricing', 'check-pricing', 'Made through the REST API'); // Someone's own, made without the editor.
        $m = new ReflectionMethod(\\AnyPressClient\\Copy\\CopyFinish::class, 'take_address');
        $m->invoke(null, $mk('Team', 'team-copy', ''), 'check-team', '/check-team'); $copy = $mk('Story', 'story-copy', ''); $m->invoke(null, $copy, 'check-story', '/check-story'); $m->invoke(null, $mk('Services', 'services-copy', ''), 'services', '/services'); $m->invoke(null, $mk('Pricing', 'pricing-copy', ''), 'check-pricing', '/check-pricing'); $m->invoke(null, $mk('Prices', 'prices-copy', ''), 'check-prices', '/check-prices'); $aboutCopy = $mk('About copy', 'about-copy', ''); $m->invoke(null, $aboutCopy, 'about', '/about');
        echo wp_json_encode(['sample' => get_post_status($sample->ID), 'own' => get_post($own->ID)->post_status . ' ' . get_post($own->ID)->post_name, 'copy' => get_post($copy->ID)->post_name, 'starter' => get_post_status($starter->ID), 'written' => get_post_status($written->ID), 'agent' => get_post($agent->ID)->post_status . ' ' . get_post($agent->ID)->post_name, 'apiAbout' => get_post($apiAbout->ID)->post_status . ' ' . get_post($apiAbout->ID)->post_name]);
        foreach ([$starter->ID, $apiAbout->ID, $aboutCopy->ID] as $gone) { wp_delete_post($gone, true); } delete_option('anypress_starter_pages_made');`);
    check('trash' === address.sample && 'trash' === address.starter && 'publish check-story' === address.own && 'publish' === address.written && 'publish check-pricing' === address.agent && 'publish about' === address.apiAbout && 'check-story' !== address.copy, `a copied page's address: untouched sample and starter pages binned, pages someone wrote or made through the API kept, at a starter page's address too (${address.own}, ${address.written}, ${address.agent}, ${address.apiAbout}), copy at ${address.copy}`);

    const sample = await php(`echo wp_json_encode(['id' => (int) get_page_by_path('sample-page')?->ID]);`);
    // A demo's own sample pages, marked as the store template's Playground sample marks them: one as the demo wrote
    // it, one the visitor changed.
    const demo = await php(`$mk = function ($title, $content, $mark) { $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content]); update_post_meta($id, '_anypress_sample', $mark); return $id; };
        echo wp_json_encode(['untouched' => $mk('Sample Recipes', '<!-- wp:paragraph --><p>Pasta</p><!-- /wp:paragraph -->', md5('<!-- wp:paragraph --><p>Pasta</p><!-- /wp:paragraph -->')), 'changed' => $mk('Sample Story', '<!-- wp:paragraph --><p>Our own words</p><!-- /wp:paragraph -->', md5('older words'))]);`);
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    page.on('pageerror', (error) => console.log(`     (build screen error: ${error.message})`));
    // Signed in as the owner, through WordPress's own sign-in page (Playground's admin / password).
    await page.goto(`${SITE}/wp-login.php`, { waitUntil: 'load' });
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', 'password');
    await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);

    // A build link without the import's token starts nothing, even while the build is waiting to run.
    await page.goto(`${SITE}/wp-admin/post-new.php?post_type=page&anypress-copy=build`, { waitUntil: 'load', timeout: 120000 });
    await page.waitForTimeout(2000);
    check(!(await page.evaluate(() => !!window.anypressCopyBuild)), 'a build link without the import\'s token starts nothing while the build waits');
    // A page with a piece the editor can't make stops the build before any page is saved; the build can run again.
    const saves = [];
    page.on('request', (r) => r.url().includes('copy%2Fpage') || r.url().includes('/copy/page') ? saves.push(r.url()) : null);
    await page.route(/copy(%2F|\/)plan/, async (route) => {
        const answer = await route.fetch();
        const plan = await answer.json();
        plan.pages[Object.keys(plan.pages).pop()].blocks.push({ name: 'nobody/unregistered', attrs: {}, inner: [] });
        await route.fulfill({ response: answer, json: plan });
    });
    await page.goto(buildLink, { waitUntil: 'load', timeout: 600000 });
    await page.waitForFunction(() => window.anypressCopyResult, null, { timeout: 600000, polling: 500 });
    const stopped = await page.evaluate(() => window.anypressCopyResult);
    check(!!stopped.error && stopped.error.includes('nobody/unregistered') && saves.length === 0, `a page with a piece that can't be made stops the build before any page is saved (${saves.length} saved: ${stopped.error})`);
    await page.unroute(/copy(%2F|\/)plan/);
    saves.length = 0;

    // Step 2 and 3: the page build in the page editor, which finishes the copy.
    await page.goto(buildLink, { waitUntil: 'load', timeout: 600000 });
    if (!page.url().includes(`anypress-copy=${token}`)) throw new Error(`the build screen did not open (${page.url()})`);
    await page.waitForFunction(() => window.anypressCopyResult, null, { timeout: 1800000, polling: 1000 });
    const built = await page.evaluate(() => window.anypressCopyResult);
    check(!built.error, `the page build ran${built.error ? `: ${built.error}` : ''}`);
    for (const [key, p] of Object.entries(built.pages || {})) {
        check(p.invalid === 0 && p.html === 0 && p.missing.length === 0, `${key}: ${p.total} blocks, ${p.invalid} invalid, ${p.html} Custom HTML${p.missing.length ? `, left out: ${p.missing.join(', ')}` : ''}`);
    }
    check(built.finished?.pages === Object.keys(read.pages).length, `the finish gave ${built.finished?.pages} pages their addresses and changed ${built.finished?.linksReplaced} links to the copies`);
    // Built once per import: the same build link opened again (sent by someone else) starts nothing.
    await page.goto(buildLink, { waitUntil: 'load', timeout: 120000 });
    await page.waitForTimeout(3000);
    const again = await page.evaluate(() => ({ script: !!window.anypressCopyBuild, result: !!window.anypressCopyResult }));
    const replan = await php(`$q = new WP_REST_Request('GET', '/' . \\AnyPressClient\\Features\\PluginBootstrap::API_V1_NAMESPACE . '/copy/plan'); $q->set_param('token', '${token}'); $r = rest_do_request($q); echo wp_json_encode(['status' => $r->get_status()]);`);
    const [builtOk, builtText] = await finishCommand();
    check(!again.script && !again.result && 409 === replan.status && !builtOk && builtText.includes('already built'), `the build link does nothing once the copy is built (plan answers ${replan.status}, and \`wp anypress copy finish\` is refused too: ${builtText.trim().split('\n').pop()})`);
    // A stylesheet's url() to a file that isn't a font, picture or stylesheet, or isn't what its name says, is never written.
    const kept = await php(`$i = new \\AnyPressClient\\Copy\\CopyImport(); $d = new ReflectionProperty($i, 'dir'); $dir = wp_upload_dir()['basedir'] . '/anypress-check'; wp_mkdir_p($dir . '/assets'); $d->setValue($i, $dir);
        add_filter('pre_http_request', static fn ($pre, $args, $url) => str_starts_with($url, 'http://stand-in.test/') ? ['headers' => [], 'body' => '<?php echo 1;', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null] : $pre, 5, 3);
        $m = new ReflectionMethod($i, 'asset'); $out = [];
        foreach (['payload.php', 'page.html', 'fake.png'] as $f) { $out[$f] = $m->invoke($i, 'url(' . $f . ')', $f, 'http://stand-in.test/style.css'); }
        echo wp_json_encode(['out' => $out, 'log' => (new ReflectionProperty($i, 'log'))->getValue($i), 'files' => array_values(array_diff(scandir($dir . '/assets'), ['.', '..']))]);`);
    check(0 === kept.files.length && kept.out['payload.php'] === 'url(payload.php)' && kept.log.some((l) => l.includes('its name says') && l.includes('fake.png')), `files a stylesheet points at that aren't fonts or pictures, or aren't what their names say, stay out of uploads (${kept.log.join(' | ')})`);

    // Stylesheets a stylesheet imports (quoted or url(), nested, relative to the sheet that imports them, one that imports
    // itself back left as it is), a picture without an extension named by what it is, a file the website doesn't have
    // only logged, and one that never came making the import incomplete.
    const nested = await php(`$i = new \\AnyPressClient\\Copy\\CopyImport(); $dir = wp_upload_dir()['basedir'] . '/anypress-nested'; wp_mkdir_p($dir . '/assets'); wp_mkdir_p($dir . '/look-nestedcheck0');
        (new ReflectionProperty($i, 'dir'))->setValue($i, $dir); (new ReflectionProperty($i, 'base'))->setValue($i, 'http://copy.test/up'); (new ReflectionProperty($i, 'stage'))->setValue($i, 'look-nestedcheck0');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $files = ['a.css' => '@import "b.css"; @import url(\\'sub/c.css\\'); .a{background:url(pic)}', 'b.css' => '@import url(a.css); .b{color:red}', 'sub/c.css' => '.c{background:url(../pic)}', 'pic' => $png];
        $asked = [];
        add_filter('pre_http_request', static function ($pre, $args, $url) use ($files, &$asked) {
            if (!str_starts_with($url, 'http://nested.test/')) { return $pre; }
            $path = substr($url, strlen('http://nested.test/'));
            $asked[$path] = ($asked[$path] ?? 0) + 1;
            if ('slow.png' === $path) { return new WP_Error('http_request_failed', 'Operation timed out'); }
            return ['headers' => [], 'body' => $files[$path] ?? '', 'response' => ['code' => isset($files[$path]) ? 200 : 404, 'message' => ''], 'cookies' => [], 'filename' => null];
        }, 5, 3);
        (new ReflectionProperty($i, 'open_css'))->setValue($i, ['http://nested.test/a.css' => true]);
        $m = new ReflectionMethod($i, 'rewrite_css'); $f = new ReflectionProperty($i, 'asset_failures');
        $a = $m->invoke($i, $files['a.css'], 'http://nested.test/a.css'); $before = $f->getValue($i);
        // Another sheet of the same import importing the same ones: each is downloaded once per import.
        (new ReflectionProperty($i, 'open_css'))->setValue($i, ['http://nested.test/other.css' => true]);
        $other = $m->invoke($i, '@import "b.css"; @import "sub/c.css";', 'http://nested.test/other.css');
        $gone = $m->invoke($i, '.g{background:url(gone.png)}', 'http://nested.test/a.css'); $afterGone = $f->getValue($i);
        $m->invoke($i, '.s{background:url(slow.png)}', 'http://nested.test/a.css');
        $read = []; $shared = array_values(array_diff(scandir($dir . '/assets'), ['.', '..']));
        foreach (['assets', 'look-nestedcheck0'] as $sub) { foreach (array_diff(scandir($dir . '/' . $sub), ['.', '..']) as $w) { $read[$sub . '/' . $w] = file_get_contents($dir . '/' . $sub . '/' . $w); } }
        echo wp_json_encode(['a' => $a, 'other' => $other, 'asked' => $asked, 'gone' => $gone, 'files' => $read, 'shared' => $shared, 'log' => (new ReflectionProperty($i, 'log'))->getValue($i), 'before' => $before, 'afterGone' => $afterGone, 'after' => $f->getValue($i)]);`);
    const sheet = (part) => Object.entries(nested.files).find(([n]) => n.startsWith('look-') && n.endsWith(part)) || ['', ''];
    const pics = Object.keys(nested.files).filter((n) => n.endsWith('-pic.png'));
    check(!nested.a.includes('nested.test') && sheet('-b.css')[1].includes('url(a.css)') && sheet('-c.css')[1].includes('/assets/' + pics[0].split('/').pop()) && pics.length === 1 && nested.log.some((l) => l.includes('imports itself')),
        `stylesheets it imports, quoted or url(), nested and relative to their own sheet, are copied, and one importing itself back is left as it is (${Object.keys(nested.files).join(', ')})`);
    check(nested.shared.every((n) => !n.endsWith('.css')) && nested.a.includes('/look-nestedcheck0/'), `imported stylesheets are written in the import's own look folder, never the shared one (${nested.shared.join(', ')})`);
    check(1 === nested.asked['b.css'] && 1 === nested.asked['sub/c.css'] && !nested.other.includes('nested.test'), `a stylesheet two sheets import is downloaded once per import (${JSON.stringify(nested.asked)})`);
    check(0 === nested.before && 0 === nested.afterGone && nested.gone.includes('gone.png') && 1 === nested.after, `a file the website doesn't have is only logged; one that never came makes the import incomplete (${nested.log.filter((l) => !l.includes('imports')).join(' | ')})`);

    // Cloudflare's always-passing test keys only on a test site such as this one; a real site's forms get no check box.
    const keys = await php(`$saved = get_option('_fluentform_turnstile_details'); delete_option('_fluentform_turnstile_details');
        $test = \\AnyPressClient\\Copy\\CopyForm::test_site(); add_filter('anypress_copied_site_test_site', '__return_false');
        $real = \\AnyPressClient\\Copy\\CopyForm::turnstile('light'); $left = get_option('_fluentform_turnstile_details');
        update_option('_fluentform_turnstile_details', $saved, false); echo wp_json_encode(['test' => $test, 'real' => $real, 'left' => $left]);`);
    check(keys.test && false === keys.real && false === keys.left, `Cloudflare's test keys go on a test site only (Playground is one: ${keys.test}; a real site gets none: ${keys.real})`);

    // A copied page as a visitor sees it.
    const visitor = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const view = await visitor.newPage();
    const home = await view.goto(`${SITE}/`, { waitUntil: 'load' });
    const styles = await view.evaluate(() => [...document.querySelectorAll('link[rel=stylesheet]')].map((l) => l.id));
    check(home.status() === 200, 'the copied home page is the home page');
    check(styles.some((id) => id.startsWith('anypress-copied-0')), 'it loads the copied stylesheets');
    check(styles.every((id) => /^(anypress-copied-|admin-bar|dashicons|am-lottieplayer|gb-lottie)/.test(id)), `and only them (${styles.join(', ')})`);
    check(await view.locator('nav.anypress-copy-nav--desktop').count() === 1, 'the main menu is drawn as the copied site draws it');
    if (!READ) {
        check(await view.locator('nav.anypress-copy-nav--desktop a.on-photo').count() === 1, 'the home page draws its menu its own way, as the site does');
    }
    check(await view.locator('[data-wp-interactive]').count() > 0, 'its controls run on the Interactivity API');
    if (SHOTS) {
        mkdirSync(SHOTS, { recursive: true });
        // Motion stilled, as the comparison with the live pages is shot: scroll-in pieces show where they settle.
        const still = await (await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' })).newPage();
        for (const key of Object.keys(read.pages)) {
            // Its address after the finish (the build saved it before the page took the copied site's address).
            const link = built.finished?.links?.[key];
            if (!link) continue;
            // Embedded calendars and videos keep the network busy: wait for the page and its pictures, at the page's height
            // (a full-page shot of a short window picks smaller pictures).
            await still.goto(link, { waitUntil: 'load', timeout: 120000 });
            // Scrolled through once, as a visitor would, so pieces that come in on scroll are in.
            for (let y = 0; y < 30000; y += 400) {
                await still.evaluate((top) => window.scrollTo(0, top), y);
                await still.waitForTimeout(40);
            }
            await still.evaluate(() => window.scrollTo(0, 0));
            const height = await still.evaluate(() => document.documentElement.scrollHeight);
            await still.setViewportSize({ width: 1440, height: Math.min(height, 30000) });
            await still.evaluate(() => Promise.all([...document.images].map((img) => (img.complete ? null : new Promise((done) => { img.onload = img.onerror = done; setTimeout(done, 10000); })))));
            await still.waitForTimeout(800);
            await still.screenshot({ path: join(SHOTS, `${key}-1440.png`), fullPage: true });
            await still.setViewportSize({ width: 1440, height: 1000 });
        }
    }

    // The phone menu opens and closes.
    const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    const tap = await phone.newPage();
    await tap.goto(`${SITE}/`, { waitUntil: 'load' });
    const open = tap.locator('nav.anypress-copy-nav--phone .wp-block-navigation__responsive-container-open');
    if (await open.count()) {
        await open.first().click();
        check(await tap.locator('nav.anypress-copy-nav--phone .wp-block-navigation__responsive-container.is-menu-open').count() === 1, 'the phone menu opens');
    } else {
        check(false, 'the phone menu has its open button');
    }

    // The stand-in website's controls, clicked through as a visitor.
    if (!READ) {
        await view.goto(`${SITE}/`, { waitUntil: 'load' });
        const price = () => view.locator('.price:visible').first().textContent();
        check((await price()).trim() === '$40 a month', 'the plans show the first state as the page loads');
        await view.locator('.plan:visible button.tab', { hasText: 'Yearly' }).click();
        check((await price()).trim() === '$400 a year', 'a tab picks its state');
        const second = view.locator('.a').nth(1);
        check(!(await second.isVisible()), 'an answer starts shut, as on the site');
        await view.locator('button.q', { hasText: 'How long' }).click();
        check(await second.isVisible(), 'its question opens it');
        const first = await view.locator('.word').first().textContent();
        await view.waitForTimeout(3000);
        check((await view.locator('.word').first().textContent()) !== first, 'the headline\'s words take turns');
        await view.locator('a.open-window').click();
        check(await view.locator('dialog[data-anypress-window="kiln"][open]').count() === 1, 'the link opens its window');
        check(await view.locator('form.frm-fluent-form input[name="email"]').count() > 0, 'the sign-up form is a Fluent Forms form');
        check(await view.locator('form.frm-fluent-form input[name="phone"][type="tel"]').count() > 0, 'a phone field comes in as a phone input, without Fluent Forms Pro');
        check(await view.locator('.cf-turnstile, [data-sitekey]').count() > 0, 'with Cloudflare\'s check box, as on the site');
        const about = await view.locator('.hero-copy a', { hasText: 'See how we work' }).getAttribute('href');
        check(about === `${SITE}/about/`, `links to a copied page go to the copy (${about})`);
        await view.goto(about, { waitUntil: 'load' });
        check(await view.locator('nav.anypress-copy-nav--desktop a').count() > 0 && await view.locator('nav.anypress-copy-nav--desktop a.on-photo').count() === 0, 'and the other pages draw it their way');
        check((await view.title()).startsWith('About us'), `the page keeps its own title (${await view.title()})`);
        // Rank Math prints these; the copy sets them on the page as Rank Math keeps them.
        const seo = await php(`$id = url_to_postid('${about}'); echo wp_json_encode(['title' => get_post_meta($id, 'rank_math_title', true), 'description' => get_post_meta($id, 'rank_math_description', true), 'image' => get_post_meta($id, 'rank_math_facebook_image', true)]);`);
        check(seo.title === 'About us | Harbor Lane Studio' && seo.description === 'Who makes the pieces.', 'its search title and description are set in Rank Math');
        check(seo.image.includes('/wp-content/uploads/'), `and its sharing picture, from the Media Library (${seo.image})`);
    }

    const after = await php(`echo wp_json_encode(['untouched' => get_post_status(${demo.untouched}), 'changed' => get_post_status(${demo.changed})]);`);
    check(after.untouched === 'trash', `a demo's sample page nothing replaced goes to the bin (${after.untouched})`);
    check(after.changed === 'publish', `a sample page the visitor changed stays (${after.changed})`);

    // A page that isn't a copy is left as it was.
    if (sample.id) {
        await view.goto(`${SITE}/?page_id=${sample.id}`, { waitUntil: 'load' });
        const own = await view.evaluate(() => [...document.querySelectorAll('link[rel=stylesheet]')].map((l) => l.id));
        check(!own.some((id) => id.startsWith('anypress-copied')), 'a page that isn\'t a copy loads none of the copied styles');
    }

    // A contributor can't put script onto a copied page: this plugin's own directives and unknown attributes in a block's
    // anypressAttrs never reach the page, even once an editor publishes it.
    const low = await php(`$u = wp_insert_user(['user_login' => 'contrib-check', 'user_pass' => wp_generate_password(), 'role' => 'contributor']); wp_set_current_user($u);
        $attrs = ['data-wp-bind--srcdoc' => 'state.x', 'data-wp-context' => '{"x":"<script>alert(1)</script>"}', 'data-wp-interactive' => 'core/x', 'DATA-WP-ON--CLICK' => 'actions.x', 'srcdoc' => '<script>alert(1)</script>', 'onclick' => 'alert(1)', 'data-note' => 'kept'];
        $id = wp_insert_post(wp_slash(['post_type' => 'page', 'post_status' => 'pending', 'post_title' => 'Contributor check', 'post_name' => 'contributor-check', 'page_template' => \\AnyPressClient\\Copy\\CopiedSite::TEMPLATE, 'post_content' => '<!-- wp:group ' . serialize_block_attributes(['anypressAttrs' => $attrs]) . ' --><div class="wp-block-group"><p>x</p></div><!-- /wp:group -->']));
        wp_set_current_user(1); update_post_meta($id, '_wp_page_template', \\AnyPressClient\\Copy\\CopiedSite::TEMPLATE); wp_update_post(['ID' => $id, 'post_status' => 'publish']);
        echo wp_json_encode(['id' => $id, 'user' => $u, 'link' => get_permalink($id)]);`);
    await view.goto(low.link, { waitUntil: 'load' });
    const lowHtml = await view.evaluate(() => document.querySelector('[data-note]')?.outerHTML || '');
    await php(`wp_delete_post(${low.id}, true); require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user(${low.user}); echo '{}';`);
    check(lowHtml.includes('data-note="kept"') && !/data-wp-|srcdoc|onclick/i.test(lowHtml), `a contributor's directives and script attributes on a copied page are dropped (${lowHtml})`);

    // A later import leaves alone what the published pages use until its own pages are built: the look and its
    // stylesheets, the menus (as they read) and the forms. `live` notes them; `same()` says which are as they were.
    const live = `$look = get_option(\\AnyPressClient\\Copy\\CopiedSite::LOOK); $state = get_option(\\AnyPressClient\\Copy\\CopyImport::STATE);
        $dir = wp_upload_dir()['basedir'] . '/anypress-copied-site/' . $look['stage'];
        $sums = static function () use ($dir) { $out = []; foreach (glob($dir . '/*.css') as $f) { $out[basename($f)] = md5_file($f); } return $out; }; $css = $sums();
        $menuIds = array_values(array_unique(array_merge(array_values($state['menus']), ...array_map('array_values', array_values($state['menuLooks'])))));
        $menus = static fn () => array_map(static fn ($id) => get_post_status($id) . ' ' . md5((string) get_post($id)?->post_content), array_combine($menuIds, $menuIds)); $menusBefore = $menus();
        $navs = static fn () => count(get_posts(['post_type' => 'wp_navigation', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids'])); $navsBefore = $navs();
        $formIds = array_values($state['forms']); $forms = static fn () => array_map(static fn ($id) => (bool) \\FluentForm\\App\\Models\\Form::find($id), $formIds);
        $same = static fn () => ['look' => get_option(\\AnyPressClient\\Copy\\CopiedSite::LOOK) === $look, 'css' => $sums() === $css && count($css) > 0, 'menus' => $menus() === $menusBefore && count($menusBefore) > 0, 'navs' => $navs() === $navsBefore, 'forms' => count($formIds) > 0 && !in_array(false, $forms(), true)];
        $read = json_decode(file_get_contents('/wordpress/copy-read.json'), true);
        $strip = function ($blocks) use (&$strip) { $out = []; foreach ((array) $blocks as $b) { if (is_array($b) && isset($b['form'])) { continue; } if (is_array($b) && isset($b['inner'])) { $b['inner'] = $strip($b['inner']); } $out[] = $b; } return $out; };
        foreach ($read['pages'] as $k => $p) { $read['pages'][$k]['blocks'] = $strip($p['blocks'] ?? []); }`;

    // An import whose stylesheet fails wherever it is fetched from (the website, or the copy the read kept of it).
    const failedImport = await php(`${live}
        $sheet = reset($read['pages'])['css'][0]; $injected = 0;
        $bad = array_values(array_filter([(string) wp_parse_url($sheet, PHP_URL_PATH), isset($read['files']['map'][$sheet]) ? (string) wp_parse_url($read['files']['base'] . $read['files']['map'][$sheet], PHP_URL_PATH) : '']));
        add_filter('pre_http_request', static function ($pre, $args, $url) use ($bad, &$injected) {
            if (!in_array((string) wp_parse_url($url, PHP_URL_PATH), $bad, true)) { return $pre; }
            $injected++;
            return ['headers' => [], 'body' => '', 'response' => ['code' => 500, 'message' => ''], 'cookies' => [], 'filename' => null];
        }, 20, 3);
        $result = (new \\AnyPressClient\\Copy\\CopyImport())->run($read);
        echo wp_json_encode(['ok' => $result['ok'], 'build' => $result['build'] ?? null, 'injected' => $injected, 'bad' => $bad] + $same());`);
    check(failedImport.injected > 0 && false === failedImport.ok && !failedImport.build && failedImport.look && failedImport.css && failedImport.menus && failedImport.navs && failedImport.forms, `an import whose stylesheet failed (${failedImport.injected} downloads of ${failedImport.bad.join(', ')} answered 500) keeps the look, its stylesheets, the menus as they read and the forms, makes no menus, and hands out no build link (${JSON.stringify(failedImport)})`);
    const [failedOk, failedText] = await finishCommand();
    check(!failedOk && failedText.includes('did not bring in'), `after it, \`wp anypress copy finish\` refuses to change any page (${failedText.trim().split('\n').pop()})`);

    // An import whose new look could not be saved keeps the old look's files and arms no build.
    const lookFailed = await php(`${live}
        add_filter('pre_update_option_' . \\AnyPressClient\\Copy\\CopiedSite::LOOK, static fn ($value, $old) => $old, 10, 2);
        $result = (new \\AnyPressClient\\Copy\\CopyImport())->run($read);
        echo wp_json_encode(['ok' => $result['ok'], 'build' => $result['build'] ?? null, 'log' => array_values(array_filter($result['log'], static fn ($l) => str_contains($l, 'look')))] + $same());`);
    check(false === lookFailed.ok && !lookFailed.build && lookFailed.look && lookFailed.css && lookFailed.menus && lookFailed.navs && lookFailed.log.length > 0, `an import whose new look could not be saved keeps the old look and its stylesheets and arms no build (${JSON.stringify(lookFailed)})`);

    // A complete import of the site without its forms: the pages keep their menus and forms until its pages are built,
    // then the old menus go to the bin and the forms nobody sent go.
    const later = await php(`${live}
        $result = (new \\AnyPressClient\\Copy\\CopyImport())->run($read); $waiting = $same();
        [$state, $log] = \\AnyPressClient\\Copy\\CopyImport::retire(get_option(\\AnyPressClient\\Copy\\CopyImport::STATE));
        echo wp_json_encode(['ok' => $result['ok'], 'menusWaiting' => $waiting['menus'], 'formsWaiting' => $waiting['forms'], 'menusAfter' => array_values(array_unique(array_map(static fn ($m) => explode(' ', $m)[0], $menus()))), 'formsAfter' => $forms(), 'kept' => $log]);`);
    check(later.ok && later.menusWaiting && later.formsWaiting && 'trash' === later.menusAfter.join() && later.formsAfter.filter(Boolean).length === later.kept.length, `a complete import keeps the menus and forms the pages use until its pages are built, then retires them (${JSON.stringify(later)})`);
} catch (error) {
    check(false, String(error?.stack || error));
}

await browser.close();
if (process.argv.includes('--serve')) {
    // Keeps the copy running to look at (Ctrl+C stops it).
    console.log(`Serving the copy at ${SITE}/ (wp-admin as admin / password)`);
    await new Promise(() => {});
}
files.close();
await cli[Symbol.asyncDispose]?.();
process.exit(failed ? 1 : 0);
