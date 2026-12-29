// AnyPress Client in FluentHub's shared Fluent sidebar, on WordPress Playground, on a website store (SITE_TYPE=<site
// type> for another), in a real browser at desktop and phone width: with FluentHub's unified layout and merged menus on,
// the sidebar lists AnyPress beside the Fluent apps, opens on Your plan and links to Download my site; a reseller's store (its own brand name) leaves AnyPress out of the sidebar.
//
//   cd scripts/playground && npm ci
//   npm run fluent-sidebar    # run the checks, exit 1 on a failure; screenshots in shots/fluent-sidebar/
//
// Needs Node 24.18+, Playwright with Chromium, packages/anypress-client/vendor (composer install there) and a
// waas-provisioning-api checkout next to this repository (its store template's roles.json; or ANYPRESS_API_DIR).

import { mkdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { WP_ZIP, storePhp } from './versions.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const ZIPS = resolve(HERE, 'preview-zips');
const PORT = Number(process.env.PLAYGROUND_PORT || 9432);
const SITE_TYPE = process.env.SITE_TYPE || 'website';
const API = resolve(process.env.ANYPRESS_API_DIR || resolve(ROOT, '../waas-provisioning-api'));
const ROLES = resolve(API, 'templates/anypress-store/roles.json');
const OUT = resolve(HERE, 'shots/fluent-sidebar');
mkdirSync(OUT, { recursive: true });
const zip = (name) => ({ resource: 'literal', name, contents: readFileSync(resolve(ZIPS, name)) });

const cli = await runCLI({
    command: 'server',
    wp: WP_ZIP,
    ...storePhp(SITE_TYPE),
    php: '8.3',
    port: PORT,
    blueprint: {
        login: true,
        steps: [
            { step: 'installTheme', themeData: zip('anypress.zip'), options: { activate: true } },
            { step: 'installPlugin', pluginData: zip('fluent-toolkit.zip'), options: { activate: true } },
            { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
            { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(ROLES, 'utf8') },
            { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=test-site-key-0123456789abcdef0123456789'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}'); define('ANYPRESS_API_URL', 'https://api.anypress.test');\n` },
            { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
            // The AnyPress API, for Download my site: no copy made yet.
            { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/anypress-test-api.php', data: "<?php add_filter('pre_http_request', fn ($answer, $args, $url) => str_starts_with($url, 'https://api.anypress.test/') ? ['response' => ['code' => 200], 'body' => '{\"download\":null}', 'headers' => [], 'cookies' => []] : $answer, 10, 3);\n" },
            // FluentHub's one layout for the Fluent plugins, with their menus merged into its sidebar.
            { step: 'runPHP', code: "<?php require '/wordpress/wp-load.php'; update_option('_fluent_kit_settings', array_merge((array) get_option('_fluent_kit_settings', []), ['uinified_ui' => 'yes', 'merge_admin_menus' => 'yes']));" },
        ],
    },
    mount: [{ hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' }],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
let failed = 0;
const check = (ok, label) => {
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${label}`);
    if (!ok) failed++;
};
const brand = (name) => cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; update_option('anypress_brand_name', '${name}');` });
const { chromium } = createRequire(import.meta.url)('playwright');
const browser = await chromium.launch();
console.log(`site type: ${SITE_TYPE}`);
for (const [label, width, height] of [['desktop', 1440, 900], ['phone', 390, 844]]) {
    await brand('');
    const context = await browser.newContext({ viewport: { width, height } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto(`${base}/wp-admin/index.php?page=anypress-your-plan`, { waitUntil: 'networkidle' });
    const products = await page.locator('.fui-product-name').allInnerTexts();
    check(products.some((t) => t.trim() === 'AnyPress'), `${label}: the Fluent sidebar lists AnyPress (${products.map((t) => t.trim()).join(', ')})`);
    const current = page.locator('.fui-product-section--current .fui-product-name');
    check((await current.count()) > 0 && (await current.first().innerText()).trim() === 'AnyPress', `${label}: AnyPress is the open app on Your plan`);
    check((await page.locator('h1, h2').filter({ hasText: /your plan/i }).count()) > 0, `${label}: Your plan's own page shows inside FluentHub's layout`);
    const sectionLinks = page.locator('.fui-product-section--current a');
    const hrefs = await sectionLinks.evaluateAll((as) => as.map((a) => a.getAttribute('href') || ''));
    check(hrefs.some((h) => h.includes('page=anypress-download-site')), `${label}: AnyPress links to Download my site`);
    await page.screenshot({ path: `${OUT}/${label}-your-plan.png`, fullPage: label === 'desktop' });
    const downloadHref = hrefs.find((h) => h.includes('page=anypress-download-site'));
    await page.goto(new URL(downloadHref || '/wp-admin/tools.php?page=anypress-download-site', `${base}/wp-admin/`).href, { waitUntil: 'networkidle' });
    const heading = await page.locator('h1').allInnerTexts();
    check(heading.some((t) => /download my site/i.test(t)), `${label}: Download my site still opens from the sidebar's link (${heading.join(', ')})`);
    await page.screenshot({ path: `${OUT}/${label}-download.png` });
    check(errors.length === 0, `${label}: no page errors${errors.length ? ` (${errors.join('; ')})` : ''}`);

    // A reseller's store: its own brand, so no AnyPress ribbon in the sidebar; Your plan stays reachable.
    await brand('Bright Sites');
    await page.goto(`${base}/wp-admin/index.php?page=anypress-your-plan`, { waitUntil: 'networkidle' });
    const resellerProducts = await page.locator('.fui-product-name').allInnerTexts();
    check(!resellerProducts.some((t) => /anypress|bright sites/i.test(t)), `${label}: a reseller's store leaves AnyPress out of the sidebar`);
    check((await page.locator('h1, h2').filter({ hasText: /your plan/i }).count()) > 0, `${label}: a reseller's store still opens Your plan`);
    await page.screenshot({ path: `${OUT}/${label}-reseller.png`, fullPage: label === 'desktop' });
    await context.close();
}
await browser.close();
await cli[Symbol.asyncDispose]?.();
console.log(failed ? `${failed} check(s) failed` : 'all checks passed');
process.exit(failed ? 1 : 0);
