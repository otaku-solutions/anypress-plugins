// Headless FluentCart on a Playground store of the online-store site type (AnyPress Client on, ANYPRESS_TENANT_ROLES
// set): its routes under /wp-json/fluent-cart/store/v1 answer, an allowed outside site gets in, any other site's
// browser is turned away, and server calls (no Origin header) pass. Later phases add the product, cart, checkout and
// Stripe checks here.
//
//   npm run headless-fluentcart     # results in shots/headless-fluentcart/results.json
//
// Needs packages/anypress-client/vendor and packages/headless-fluentcart/vendor (composer install in each), an
// anypress-api checkout next to this repository (or ANYPRESS_API_DIR), and network access to downloads.wordpress.org.
// FluentCart is the store template's pinned version unless FLUENT_CART is set.

import { randomBytes } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';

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
        // Headless FluentCart is not in the store template yet, so the test's copy of roles.json adds it to the
        // online-store site type (AnyPress Client turns off every plugin a site type doesn't list).
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: JSON.stringify(rolesWithHeadless()) },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${SITE_KEY}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'activatePlugin', pluginPath: 'headless-fluentcart/headless-fluentcart.php' },
        { step: 'setSiteOptions', options: { blogname: 'Headless Test Shop', permalink_structure: '/%postname%/', headless_fluentcart: { allowed_origins: [ALLOWED], webhook_url: '', webhook_secret: 'test-secret' } } },
    ],
};

const cli = await runCLI({
    command: 'server',
    php: '8.3',
    wp: '7.1.4',
    port: 9431,
    blueprint,
    mount: [
        { hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' },
        { hostPath: HEADLESS, vfsPath: '/wordpress/wp-content/plugins/headless-fluentcart' },
    ],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
console.log(`Playground at ${base}, site type ${SITE_TYPE}, WordPress 7.1.4, PHP 8.3, FluentCart ${FLUENT_CART}`);

const results = [];
function check(name, ok, detail = '') {
    results.push({ name, ok: Boolean(ok), detail });
    console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
}
async function call(path, { method = 'GET', origin, body } = {}) {
    const headers = { Accept: 'application/json' };
    if (origin) headers.Origin = origin;
    if (body) headers['Content-Type'] = 'application/json';
    const res = await fetch(`${base}/wp-json/fluent-cart/store/v1${path}`, { method, headers, body: body ? JSON.stringify(body) : undefined });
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
    check('an allowed site gets in', allowed.status === 200, `HTTP ${allowed.status}`);
    check('an allowed site may read Cart-Token', (allowed.headers.get('access-control-expose-headers') || '').includes('Cart-Token'), allowed.headers.get('access-control-expose-headers') || 'no header');

    const preflight = await fetch(`${base}/wp-json/fluent-cart/store/v1/about`, { method: 'OPTIONS', headers: { Origin: ALLOWED, 'Access-Control-Request-Method': 'POST', 'Access-Control-Request-Headers': 'cart-token,content-type' } });
    check('an allowed site may send Cart-Token', (preflight.headers.get('access-control-allow-headers') || '').includes('Cart-Token'), preflight.headers.get('access-control-allow-headers') || 'no header');

    const other = await call('/about', { origin: 'https://someone-else.example' });
    check('any other site is turned away', other.status === 403 && other.json?.code === 'headless_fluentcart_origin_not_allowed', `HTTP ${other.status} ${other.json?.code || ''}`);

    const fluentOwn = await fetch(`${base}/wp-json/fluent-cart/v2/public/products`, { headers: { Origin: 'https://someone-else.example' } });
    check('FluentCart\'s own routes are left alone', fluentOwn.status !== 403 || !(await fluentOwn.text()).includes('headless_fluentcart'), `HTTP ${fluentOwn.status}`);
} finally {
    writeFileSync(resolve(OUT, 'results.json'), JSON.stringify({ siteType: SITE_TYPE, fluentCart: FLUENT_CART, results }, null, 2));
    await cli[Symbol.asyncDispose]?.();
}
const failed = results.filter((r) => !r.ok);
console.log(`${results.length - failed.length}/${results.length} passed`);
process.exit(failed.length ? 1 : 0);
