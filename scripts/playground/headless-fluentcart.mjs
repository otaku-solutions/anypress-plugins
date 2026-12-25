// Headless FluentCart on a Playground store of the online-store site type (AnyPress Client on, ANYPRESS_TENANT_ROLES
// set): its routes under /wp-json/fluent-cart/store/v1 answer, an allowed outside site gets in, any other site's
// browser is turned away, and server calls (no Origin header) pass. Then, on products, a coupon and two shipping
// rates made with FluentCart's own models: the product and category routes, and a whole cart through the Cart-Token
// header (add, change and take out items, a coupon, the shopper's address, a shipping rate), its totals checked
// against FluentCart's own sums. Later phases add the checkout and Stripe checks here.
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
        // Playground's SQLite has no MySQL GET_LOCK/RELEASE_LOCK, which FluentCart's rate limiter uses (stores run MariaDB).
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-sqlite-locks.php', data: "<?php add_action('init', function () { $GLOBALS['wpdb']->hide_errors(); }); add_filter('query', function ($q) { return preg_match('/^\\s*SELECT (GET|RELEASE)_LOCK\\(/i', $q) ? \"SELECT '1'\" : $q; });\n" },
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
    return JSON.parse(text.slice(text.search(/[[{"]/)));
}
async function call(path, { method = 'GET', origin, body, token } = {}) {
    const headers = { Accept: 'application/json' };
    if (origin) headers.Origin = origin;
    if (token) headers['Cart-Token'] = token;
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
    check('an allowed site gets in', allowed.status === 200 && allowed.headers.get('access-control-allow-origin') === ALLOWED, `HTTP ${allowed.status}, allow-origin ${allowed.headers.get('access-control-allow-origin')}`);
    check('an allowed site may read Cart-Token', (allowed.headers.get('access-control-expose-headers') || '').includes('Cart-Token'), allowed.headers.get('access-control-expose-headers') || 'no header');

    const preflight = await fetch(`${base}/wp-json/fluent-cart/store/v1/about`, { method: 'OPTIONS', headers: { Origin: ALLOWED, 'Access-Control-Request-Method': 'POST', 'Access-Control-Request-Headers': 'cart-token,content-type' } });
    check('an allowed site may send Cart-Token', preflight.ok && preflight.headers.get('access-control-allow-origin') === ALLOWED && (preflight.headers.get('access-control-allow-headers') || '').includes('Cart-Token'), preflight.headers.get('access-control-allow-headers') || 'no header');

    const other = await call('/about', { origin: 'https://someone-else.example' });
    check('any other site is turned away', other.status === 403 && other.json?.code === 'headless_fluentcart_origin_not_allowed', `HTTP ${other.status} ${other.json?.code || ''}`);

    const otherRoute = await fetch(`${base}/wp-json/wp/v2/types`, { headers: { Origin: ALLOWED } });
    check('other routes don\'t offer Cart-Token', !(otherRoute.headers.get('access-control-expose-headers') || '').includes('Cart-Token'), otherRoute.headers.get('access-control-expose-headers') || 'no header');
    const mixedCase = await fetch(`${base}/wp-json/Fluent-Cart/Store/V1/about`, { headers: { Origin: 'https://someone-else.example' } });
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
    const badToken = await call('/cart/update-item', { method: 'POST', token: 'f'.repeat(64), body: { id: seed.loaf.variations[0], quantity: 2 } });
    check('an unknown token is 404', badToken.status === 404 && badToken.json?.code === 'headless_fluentcart_cart_not_found', `HTTP ${badToken.status} ${badToken.json?.code || ''}`);

    const added = await call('/cart/add-item', { method: 'POST', origin: ALLOWED, body: { id: seed.loaf.variations[0], quantity: 2 } });
    const token = added.headers.get('cart-token');
    check('add-item starts a cart and sends its token', added.status === 200 && /^[a-f0-9]{64}$/.test(token || ''), `HTTP ${added.status} ${added.json?.code || ''}`);
    check('the cart holds 2 small loaves', added.json?.items?.length === 1 && added.json.items[0].quantity === 2 && added.json.totals?.subtotal === 1700, JSON.stringify(added.json?.totals));
    check('the cart is never cached', (added.headers.get('cache-control') || '').includes('no-store'), added.headers.get('cache-control') || 'no header');

    const more = await call('/cart/add-item', { method: 'POST', token, body: { id: seed.book.variations[0] } });
    check('a second item goes in the same cart', more.json?.items?.length === 2 && more.json.totals?.subtotal === 3200 && more.headers.get('cart-token') === token, JSON.stringify(more.json?.totals));
    check('a cart with a loaf needs shipping', more.json?.needs_shipping === true);

    const set = await call('/cart/update-item', { method: 'POST', token, body: { id: seed.loaf.variations[0], quantity: 1 } });
    check('update-item sets the quantity', set.json?.items?.find((i) => i.id === seed.loaf.variations[0])?.quantity === 1 && set.json.totals?.subtotal === 2350, JSON.stringify(set.json?.totals));

    const large = await call('/cart/add-item', { method: 'POST', token, body: { id: seed.loaf.variations[1] } });
    const gone = await call('/cart/remove-item', { method: 'POST', token, body: { id: seed.loaf.variations[1] } });
    check('remove-item takes one out', large.json?.items?.length === 3 && gone.json?.items?.length === 2 && gone.json.totals?.subtotal === 2350, `${large.json?.items?.length} then ${gone.json?.items?.length}`);

    const wrongCoupon = await call('/cart/apply-coupon', { method: 'POST', token, body: { code: 'NOPE' } });
    check('an unknown coupon is refused', wrongCoupon.status === 400, `HTTP ${wrongCoupon.status} ${wrongCoupon.json?.message || ''}`);
    const coupon = await call('/cart/apply-coupon', { method: 'POST', token, body: { code: 'SAVE10' } });
    check('a coupon takes 10% off', coupon.status === 200 && coupon.json?.coupons?.includes('SAVE10') && coupon.json.totals?.discount === 235, `HTTP ${coupon.status} ${JSON.stringify(coupon.json?.totals || coupon.json)}`);

    const customer = await call('/cart/update-customer', { method: 'POST', token, body: { billing_email: 'shopper@anypress.example', billing_full_name: 'Sam Shopper', billing_country: 'us', billing_state: 'CA', billing_city: 'Fresno', billing_address_1: '1 Main St', billing_postcode: '93701' } });
    check('update-customer keeps the shopper\'s details', customer.status === 200 && customer.json?.customer?.billing_email === 'shopper@anypress.example' && customer.json.customer.billing_country === 'US', `HTTP ${customer.status} ${customer.json?.code || ''}`);
    const rates = customer.json?.shipping?.rates || [];
    check('the address brings the shipping rates', rates.length === 2 && rates.some((r) => r.price === 500) && rates.some((r) => r.price === 1500), JSON.stringify(rates.map((r) => [r.id, r.price])));
    const badEmail = await call('/cart/update-customer', { method: 'POST', token, body: { billing_email: 'not-an-email' } });
    check('a bad email is refused', badEmail.status === 400, `HTTP ${badEmail.status}`);

    const express = await call('/cart/select-shipping-rate', { method: 'POST', token, body: { rate_id: String(seed.express) } });
    check('select-shipping-rate picks express', express.status === 200 && String(express.json?.shipping?.selected_rate) === String(seed.express) && express.json.totals?.shipping === 1500, `HTTP ${express.status} ${JSON.stringify(express.json?.totals || express.json)}`);

    const shown = await call('/cart', { token });
    const t = shown.json?.totals || {};
    check('the total adds up', t.total === t.subtotal - t.discount + t.shipping + t.fees + t.tax, JSON.stringify(t));
    const fc = await php(`
        $cart = \\FluentCart\\App\\Models\\Cart::query()->where('cart_hash', '${token}')->first();
        echo json_encode(['group' => $cart->cart_group, 'subtotal' => (int) $cart->getItemsSubtotal(), 'shipping' => (int) $cart->getShippingTotal(), 'total' => (int) $cart->getEstimatedTotal()]);`);
    check('totals match FluentCart\'s own', fc.subtotal === t.subtotal && fc.shipping === t.shipping && fc.total === t.total, JSON.stringify(fc));
    check('the cart is in the headless group', fc.group === 'headless', fc.group);

    const dropped = await call('/cart/remove-coupon', { method: 'POST', token, body: { code: 'SAVE10' } });
    check('remove-coupon takes the discount off', dropped.status === 200 && !dropped.json?.coupons?.length && dropped.json.totals?.discount === 0, JSON.stringify(dropped.json?.totals));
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
