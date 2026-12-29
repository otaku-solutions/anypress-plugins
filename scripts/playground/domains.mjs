// Domains on the shop's Website page (AnyPress Host) on WordPress Playground, with a fake AnyPress API. A domain the
// customer already has: "Check it" names who runs its DNS and lists the records to delete and to add there, and says
// Connected once it points at the website. A new one: the customer searches, picks a name, fills in the owner, and
// lands on FluentCart's checkout with a yearly "Domain" subscription; paying it registers the domain through the API,
// and a renewal renews it. "Invite someone to edit" sends a name, email and role to the API's invite route.
//
//   npm run domains        # screenshots in shots/domains/

import { mkdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { WP_ZIP, storePhp } from './versions.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const HOST = resolve(HERE, '../../packages/anypress-host');
const OUT = resolve(HERE, 'shots/domains');
mkdirSync(OUT, { recursive: true });

const cli = await runCLI({
    command: 'server',
    wp: WP_ZIP,
    ...storePhp(),
    php: '8.3',
    port: Number(process.env.PLAYGROUND_PORT || 9431),
    blueprint: {
        steps: [
            { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: '/tmp/debug.log', WP_DEBUG_DISPLAY: false } },
            { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(resolve(HERE, 'preview-zips/anypress.zip')) }, options: { activate: true } },
            { step: 'installPlugin', pluginData: { resource: 'wordpress.org/plugins', slug: 'fluent-cart' }, options: { activate: true } },
            { step: 'mkdir', path: '/wordpress/wp-content/mu-plugins' },
            { step: 'cp', fromPath: '/wordpress/wp-content/anypress-preview/fake-api.php', toPath: '/wordpress/wp-content/mu-plugins/fake-api.php' },
            { step: 'cp', fromPath: '/wordpress/wp-content/anypress-shop/sqlite-json.php', toPath: '/wordpress/wp-content/mu-plugins/0-sqlite-json.php' },
            { step: 'activatePlugin', pluginPath: 'anypress-host/anypress-host.php' },
        ],
    },
    mount: [
        { hostPath: HOST, vfsPath: '/wordpress/wp-content/plugins/anypress-host' },
        { hostPath: resolve(HERE, 'domains'), vfsPath: '/wordpress/wp-content/anypress-preview' },
        { hostPath: resolve(HERE, 'shop-preview'), vfsPath: '/wordpress/wp-content/anypress-shop' },
    ],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
const php = async (code) => (await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; ${code}` })).text;
console.log(await php("require '/wordpress/wp-content/anypress-preview/seed.php';"));
await php("flush_rewrite_rules(false);");

const fail = async (msg) => {
    console.error('FAIL:', msg);
    console.error(await php("echo @file_get_contents('/tmp/debug.log');"));
    process.exit(1);
};

const { chromium } = createRequire(import.meta.url)('playwright');
const browser = await chromium.launch();
for (const [label, width, height] of [['desk', 1440, 900], ['phone', 390, 844]]) {
    const page = await browser.newPage({ viewport: { width, height } });
    await page.goto(`${base}/wp-login.php`);
    await page.fill('#user_login', 'shopper');
    await page.fill('#user_pass', 'password');
    await page.click('#wp-submit');
    await page.waitForLoadState('networkidle');

    const portal = await php("echo \\FluentCart\\App\\Services\\URL::getCustomerDashboardUrl('website');");
    await page.goto(portal.trim(), { waitUntil: 'networkidle' });
    // A domain the customer already has, with its DNS at Wix and still pointing at the old site.
    const own = page.locator('details.anypress-acct-panel', { hasText: 'Use your own domain' });
    if (!(await own.count())) { await page.screenshot({ path: resolve(OUT, 'debug.png'), fullPage: true }); await fail('no "Use your own domain" section on the Website page'); }
    await own.locator('summary').click();
    await own.locator('#domain_name').fill('MyBakery.org');
    await own.locator('button[value=check]').click();
    await page.waitForLoadState('networkidle');
    const setup = page.locator('.anypress-domain-setup');
    const text = (await setup.count()) ? await setup.innerText() : '';
    for (const want of ['Not connected yet', 'Wix runs the DNS for this domain (nameservers ns1.wix.com, ns2.wix.com)', 'Delete these records', '185.230.63.107', 'Add these records', '203.0.113.10']) {
        if (!text.includes(want)) { console.log(text || (await page.innerText('body')).slice(0, 1500)); await fail(`domain check is missing "${want}"`); }
    }
    await page.locator('details.anypress-acct-panel', { hasText: 'Use your own domain' }).screenshot({ path: resolve(OUT, `${label}-own-domain.png`) });
    await page.locator('details.anypress-acct-panel', { hasText: 'Use your own domain' }).locator('#domain_name').fill('ready.example');
    await page.locator('button[value=check]').click();
    await page.waitForLoadState('networkidle');
    const ready = await page.locator('.anypress-domain-setup').innerText();
    if (!ready.includes('Connected') || !ready.includes('ready.example points to your website') || ready.includes('Add these records')) await fail(`connected domain: ${ready}`);
    await page.locator('details.anypress-acct-panel', { hasText: 'Use your own domain' }).screenshot({ path: resolve(OUT, `${label}-own-domain-connected.png`) });

    // Once the website's own domain points here: the launch check's list, then "Check again".
    await php("$s = \\FluentCart\\App\\Models\\Subscription::query()->where('item_name', 'Website Small')->orderBy('id', 'desc')->first(); $s->updateMeta('anypress_domain_name', 'ready.example');");
    await page.goto(portal.trim(), { waitUntil: 'networkidle' });
    await own.locator('summary').click();
    const launch = page.locator('.anypress-launch-check');
    const launchText = (await launch.count()) ? await launch.innerText() : '';
    for (const want of ['Launch check', '1 thing to fix', 'Passed', 'Secure address (https)', 'Fix', 'Form: Contact', 'no FluentCRM contact was made']) {
        if (!launchText.includes(want)) { console.log(launchText || (await own.innerText())); await fail(`launch check is missing "${want}"`); }
    }
    await own.screenshot({ path: resolve(OUT, `${label}-launch-check.png`) });
    await launch.locator('button[name=launch_recheck]').click();
    await page.waitForLoadState('networkidle');
    const again = await page.locator('.anypress-launch-check').innerText();
    if (!again.includes('Checking again')) await fail(`Check again: ${again}`);
    const recheck = JSON.parse(await php("echo wp_json_encode(get_option('fake_api_calls'));")).filter((c) => c.method === 'POST' && c.url.includes('/v1/tenants/launch-check?externalId=ext-bakery'));
    if (!recheck.length) await fail('Check again did not reach the API');
    await php("$s = \\FluentCart\\App\\Models\\Subscription::query()->where('item_name', 'Website Small')->orderBy('id', 'desc')->first(); $s->updateMeta('anypress_domain_name', 'bakery.stores.example'); delete_option('fake_launch_again');");
    console.log('  ok    the launch check of the website\'s own domain, with what to fix, and Check again');
    await page.goto(portal.trim(), { waitUntil: 'networkidle' });

    // Invite someone to edit: an email the website already has is refused with its reason, a new one is sent.
    const invitePanel = () => page.locator('details.anypress-acct-panel', { hasText: 'Invite someone to edit' });
    if (!(await invitePanel().count())) await fail('no "Invite someone to edit" section on the Website page');
    const sendInvite = async (email, role = 'editor') => {
        if ((await invitePanel().getAttribute('open')) === null) await invitePanel().locator('summary').click();
        await invitePanel().locator('[name=invite_name]').fill('Ana Reyes');
        await invitePanel().locator('[name=invite_email]').fill(email);
        await invitePanel().locator('[name=invite_role]').selectOption(role);
        await invitePanel().locator('button[name=invite_send]').click();
        await page.waitForLoadState('networkidle');
        return invitePanel().innerText();
    };
    const taken = await sendInvite('taken@anypress.example', 'administrator');
    if (!taken.includes('That email already has a login on this website.')) await fail(`taken email: ${taken}`);
    // A refused invite keeps what the owner typed, the role included.
    const kept = [await invitePanel().locator('[name=invite_email]').inputValue(), await invitePanel().locator('[name=invite_role]').inputValue()];
    if (kept[0] !== 'taken@anypress.example' || kept[1] !== 'administrator') await fail(`refused invite lost the form: ${kept}`);
    const noMail = await sendInvite('nomail@anypress.example');
    if (!noMail.includes('could not send the email') || noMail.includes('Invite sent')) await fail(`email not sent: ${noMail}`);
    const sent = await sendInvite('ana@anypress.example');
    if (!sent.includes('Invite sent to ana@anypress.example')) await fail(`invite: ${sent}`);
    const inviteCall = JSON.parse(await php("echo wp_json_encode(get_option('fake_api_calls'));")).filter((c) => c.url.includes('/v1/tenants/invite') && c.body?.email === 'ana@anypress.example').at(-1);
    if (!inviteCall || inviteCall.method !== 'POST' || inviteCall.body.role !== 'editor' || inviteCall.body.name !== 'Ana Reyes') await fail(`invite call: ${JSON.stringify(inviteCall)}`);
    await invitePanel().screenshot({ path: resolve(OUT, `${label}-invite.png`) });
    await page.goto(portal.trim(), { waitUntil: 'networkidle' });

    const section = page.locator('details.anypress-acct-domains');
    if (!(await section.count())) { await page.screenshot({ path: resolve(OUT, 'debug.png'), fullPage: true }); console.log((await page.innerText('body')).slice(0, 1500)); await fail('no "Get your own domain" section on the Website page'); }
    await section.locator('summary').click();
    await section.locator('input[type=search]').fill('mybakery');
    await section.locator('button[type=submit]').click();
    await page.waitForLoadState('networkidle');
    const list = page.locator('.anypress-acct-domain-list li');
    if ((await list.count()) !== 2) await fail(`expected 2 available names, got ${await list.count()}`);
    const first = await list.first().innerText();
    // API $15 then $17 a year, plus the shop's $3: one yearly price of $20.
    if (!first.includes('mybakery.com') || !first.includes('$20.00 a year')) await fail(`price line: ${first}`);
    await page.screenshot({ path: resolve(OUT, `${label}-search.png`), fullPage: true });

    await page.fill('input[name="contact[phone]"]', '+1.5125550100');
    await page.fill('input[name="contact[address1]"]', '1 Main St');
    await page.fill('input[name="contact[city]"]', 'Austin');
    await page.fill('input[name="contact[state]"]', 'TX');
    await page.fill('input[name="contact[zip]"]', '78701');
    await page.click('.anypress-acct-domain-buy button[type=submit]');
    await page.waitForLoadState('networkidle');
    const checkout = await page.content();
    if (!checkout.includes('Domain mybakery.com')) console.log((await page.innerText('body')).slice(0, 1200));
    if (!checkout.includes('Domain mybakery.com')) await fail(`checkout does not show the domain (at ${page.url()})`);
    await page.screenshot({ path: resolve(OUT, `${label}-checkout.png`), fullPage: true });
    await page.close();
}
await browser.close();

// Paying: an order for the checkout's cart is paid, then renewed, through the Host plugin's handlers.
const result = await php(`
    $cart = \\FluentCart\\App\\Models\\Cart::query()->where('cart_group', 'instant')->orderBy('created_at', 'desc')->first();
    $item = $cart ? $cart->cart_data[0] : null;
    echo wp_json_encode(['item' => $item]);
`);
console.log('cart item:', result);
const item = JSON.parse(result).item;
if (!item || item.other_info?.payment_type !== 'subscription' || item.other_info?.repeat_interval !== 'yearly') await fail('the cart item is not a yearly subscription');

const paid = await php(`
    $store = new \\AnyPressHost\\Commerce\\FluentCart\\FluentCartStore();
    $domains = new \\AnyPressHost\\Commerce\\FluentCart\\FluentCartDomains(
        new \\AnyPressHost\\Core\\ProvisioningApi(new \\AnyPressHost\\Core\\HttpService(new \\AnyPressHost\\Core\\ConfigService())),
        new \\AnyPressHost\\Commerce\\FluentCart\\FluentCartAdapter($store), $store
    );
    $cart = \\FluentCart\\App\\Models\\Cart::query()->where('cart_group', 'instant')->orderBy('created_at', 'desc')->first();
    $customer = \\FluentCart\\App\\Models\\Customer::query()->where('email', 'shopper@example.com')->first();
    // Orders made directly, without FluentCart's own events (its emails need a full checkout).
    $order = \\FluentCart\\App\\Models\\Order::query()->create(['customer_id' => $customer->id, 'status' => 'processing', 'payment_status' => 'paid', 'type' => 'subscription', 'total_amount' => 2000, 'currency' => 'USD']);
    $renewal = \\FluentCart\\App\\Models\\Order::query()->create(['customer_id' => $customer->id, 'status' => 'completed', 'payment_status' => 'paid', 'type' => 'renewal', 'parent_id' => $order->id, 'total_amount' => 2000, 'currency' => 'USD']);
    $domains->save_quote_on_order(['cart' => $cart, 'order' => $order]);
    $domains->order_paid(['order' => $order]);
    $domains->order_paid(['order' => $order]);
    $domains->renewed(['order' => $renewal, 'main_order' => $order]);
    echo wp_json_encode(get_option('fake_api_calls'));
`);
const calls = JSON.parse(paid).filter((c) => c.method === 'POST' && c.url.includes('/domains/'));
console.log('API calls:', JSON.stringify(calls, null, 1));
if (calls.length !== 2) await fail(`expected one buy and one renew, got ${calls.length} POSTs`);
if (!calls[0].url.includes('/domains/buy?externalId=ext-bakery') || !/^fluentcart-order-\d+-domain$/.test(calls[0].body.reference) || calls[0].body.contact.city !== 'Austin') await fail('buy call');
if (!calls[1].url.includes('/domains/bought/renew') || !/^fluentcart-renewal-\d+$/.test(calls[1].body.reference)) await fail('renew call');
console.log('OK: own domain check, invite, search, checkout, registration and renewal');
await cli[Symbol.asyncDispose]?.();
process.exit(0);
