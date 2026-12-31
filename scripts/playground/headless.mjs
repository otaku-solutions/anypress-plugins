// Test of a Headless store on WordPress Playground: the shop, CRM, emails and support desk behind a website or app
// built somewhere else. The AnyPress theme, the Headless site type's business plugins from wordpress.org at the store
// template's versions (FluentCRM, Fluent Forms, Fluent Support, FluentCart, FluentSMTP sending simulated emails),
// Headless FluentCart and AnyPress Client from this checkout with ANYPRESS_TENANT_ROLES=headless, and FluentBooking as
// a plugin the type leaves off. The outside app is played by this script, over HTTP, the way the business's own app
// would call the store:
//
// - The store has no public pages: a page visit gets "not found" until the owner sets their website's address in
//   Settings > General, then goes there; robots.txt keeps crawlers out; sign-in, FluentCRM's unsubscribe link and
//   Headless FluentCart's product list keep answering. A store made as Back Office (the old name) gets the same plugins.
// - FluentCRM's incoming webhook adds a contact with tags by name ("Trial"), then moves them on ("Customer" added,
//   "Trial" taken off), the way an app passes on a Stripe payment.
// - AnyPress Client's "Tag Applied" trigger (free FluentCRM has none) starts an automation set to "Customer" once,
//   and not for other tags or a second "Customer".
// - Stripe events (checkout, cancel, invoice paid and failed, past due, plan change, trial ending, expired checkout,
//   refund, dispute), signed and checked by Stripe's own SDK, go through the
//   AnyPress SDK's Headless helper (anypress-api sdk/typescript) to the same webhook and move the tags.
// - Fluent Support's REST API, signed in with a WordPress application password, opens a ticket for the contact.
//
//   cd scripts/playground && npm ci
//   npm run headless          # exit 1 on a failure
//
// Needs packages/anypress-client/vendor and packages/headless-fluentcart/vendor (composer install in each), an anypress-api checkout next to this repository (its
// store template's roles.json and build.sh; or ANYPRESS_API_DIR), and network access to downloads.wordpress.org.

import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { WP, WP_ZIP, storePhp } from './versions.mjs';
import { captureEmails, listEmails } from './emails.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const HEADLESS = resolve(ROOT, 'packages/headless-fluentcart');
const API = process.env.ANYPRESS_API_DIR || resolve(ROOT, '../anypress-api');
const TEMPLATE = resolve(API, 'templates/anypress-store');
const THEME = resolve(HERE, 'preview-zips/anypress.zip');
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9431);
const TYPE = 'headless';

for (const [path, fix] of [[resolve(CLIENT, 'vendor/autoload.php'), 'run composer install in packages/anypress-client'], [resolve(HEADLESS, 'vendor/autoload.php'), 'run composer install in packages/headless-fluentcart'], [resolve(TEMPLATE, 'roles.json'), 'set ANYPRESS_API_DIR to an anypress-api checkout']]) {
    if (!existsSync(path)) {
        console.error(`${path} is missing: ${fix} first.`);
        process.exit(1);
    }
}

// The store template's pins (build.sh lines are "<slug> <version> <sha256>").
const pins = Object.fromEntries([...readFileSync(resolve(TEMPLATE, 'build.sh'), 'utf8').matchAll(/^([a-z0-9-]+) (\S+) [0-9a-f]{64}$/gm)].map((m) => [m[1], m[2]]));
const SLUGS = ['fluent-crm', 'fluentform', 'fluent-support', 'fluent-smtp', 'fluent-cart', 'fluent-booking'];
for (const slug of SLUGS) {
    if (!pins[slug]) {
        console.error(`build.sh has no pin for ${slug}.`);
        process.exit(1);
    }
}
const roles = JSON.parse(readFileSync(resolve(TEMPLATE, 'roles.json'), 'utf8'));
if (!roles[TYPE]) {
    console.error(`roles.json has no ${TYPE} site type.`);
    process.exit(1);
}

const blueprint = {
    features: { networking: true },
    steps: [
        captureEmails,
        { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: true, WP_DEBUG_DISPLAY: false, AUTOMATIC_UPDATER_DISABLED: true, DISABLE_WP_CRON: true, FLUENTMAIL_SIMULATE_EMAILS: true, WP_ENVIRONMENT_TYPE: 'local' } },
        { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(THEME) }, options: { activate: true } },
        ...SLUGS.map((slug) => ({ step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/${slug}.${pins[slug]}.zip` }, options: { activate: true } })),
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(resolve(TEMPLATE, 'roles.json'), 'utf8') },
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); define('ANYPRESS_TENANT_ROLES', '${TYPE}');\n` },
        { step: 'activatePlugin', pluginPath: 'headless-fluentcart/headless-fluentcart.php' },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
    ],
};

const cli = await runCLI({
    command: 'server',
    wp: WP_ZIP,
    ...storePhp(TYPE),
    php: PHP,
    port: PORT,
    blueprint,
    mount: [
        { hostPath: CLIENT, vfsPath: '/wordpress/wp-content/plugins/anypress-client' },
        { hostPath: HEADLESS, vfsPath: '/wordpress/wp-content/plugins/headless-fluentcart' },
    ],
    verbosity: 'quiet',
});
const base = cli.serverUrl.replace(/\/$/, '');
console.log(`WordPress ${WP} on PHP ${PHP}, site type ${TYPE} (FluentCRM ${pins['fluent-crm']}, Fluent Support ${pins['fluent-support']})`);

async function php(code) {
    const out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; ${code}` });
    const text = out.text.trim();
    const start = text.search(/[[{]/);
    if (start < 0) throw new Error(`no JSON from PHP: ${text.slice(0, 400)}`);
    return JSON.parse(text.slice(start));
}

let failed = 0;
const check = (ok, what, detail = '') => {
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${what}${!ok && detail ? `: ${detail}` : ''}`);
    if (!ok) failed++;
};

try {
    // The site type's plugins: the business ones on, FluentBooking (not in Headless) off.
    const active = await php(`
        echo wp_json_encode([
            'cart' => is_plugin_active('fluent-cart/fluent-cart.php'),
            'headless' => is_plugin_active('headless-fluentcart/headless-fluentcart.php'),
            'crm' => is_plugin_active('fluent-crm/fluent-crm.php'),
            'forms' => is_plugin_active('fluentform/fluentform.php'),
            'support' => is_plugin_active('fluent-support/fluent-support.php'),
            'smtp' => is_plugin_active('fluent-smtp/fluent-smtp.php'),
            'booking' => is_plugin_active('fluent-booking/fluent-booking.php'),
        ]);
    `);
    check(active.crm && active.forms && active.support && active.smtp, 'FluentCRM, Fluent Forms, Fluent Support and FluentSMTP are on', JSON.stringify(active));
    check(active.cart && active.headless, 'FluentCart and Headless FluentCart are on', JSON.stringify(active));
    check(!active.booking, 'FluentBooking, which Headless leaves out, is off');
    const oldName = await php(`
        $roles = json_decode(file_get_contents(WP_PLUGIN_DIR . '/anypress-client-data/roles.json'), true);
        $plan = fn ($types) => \\AnyPressClient\\Features\\RolesManager::plan_for(\\AnyPressClient\\Features\\RolesManager::current_names($types), $roles);
        echo wp_json_encode(['old' => $plan(['back-office']), 'new' => $plan(['headless'])]);
    `);
    check(oldName.old.matched && JSON.stringify(oldName.old) === JSON.stringify(oldName.new), 'a store made as Back Office gets the Headless plugins', JSON.stringify(oldName.old));

    // No public pages: "not found" until the owner sets their website's address, then visits go there.
    const visit = (path) => fetch(`${base}${path}`, { redirect: 'manual' });
    let home = await visit('/');
    check(home.status === 404 && (await home.text()).includes('This site has no public pages.'), 'without an address, a page visit is not found', String(home.status));
    await php(`update_option('anypress_headless_site_url', 'https://takewon.anypress.example'); echo '{}';`);
    home = await visit('/');
    check(home.status === 302 && home.headers.get('location') === 'https://takewon.anypress.example', "a page visit goes to the business's own website", `${home.status} ${home.headers.get('location')}`);
    const page = await visit('/?p=1');
    check(page.status === 302, 'so does a post', String(page.status));
    const preview = await visit('/?preview=true&p=1');
    check(preview.status === 302, 'so does a visitor asking for a preview', String(preview.status));
    const robots = await visit('/robots.txt').then((r) => r.text());
    check(/^User-agent: \*\r?\nDisallow: \/\r?\n/m.test(robots), 'robots.txt keeps crawlers out', robots.slice(0, 200));
    const login = await visit('/wp-login.php');
    check(login.status === 200, 'the sign-in page still opens', String(login.status));
    const field = await php(`
        wp_set_current_user(1);
        require_once ABSPATH . 'wp-admin/includes/template.php';
        // Only AnyPress Client's own admin_init step: other plugins' would redirect to their set-up screens.
        foreach ($GLOBALS['wp_filter']['admin_init']->callbacks as $callbacks) {
            foreach ($callbacks as $callback) {
                if (is_array($callback['function']) && $callback['function'][0] instanceof \\AnyPressClient\\Features\\HeadlessSite) {
                    call_user_func($callback['function']);
                }
            }
        }
        global $wp_settings_fields;
        echo wp_json_encode(['field' => isset($wp_settings_fields['general']['default']['anypress_headless_site_url'])]);
    `);
    check(field.field === true, "Settings > General has \"Your website's address\"", JSON.stringify(field));

    // The shop for the business's own website: Headless FluentCart lists a product made in FluentCart.
    await php(`
        wp_set_current_user(1);
        $product = \\FluentCart\\App\\Models\\Product::query()->create(['post_title' => 'Pro Plan', 'post_excerpt' => 'Clips every month.', 'post_content' => '<p>Clips every month.</p>', 'post_status' => 'publish', 'post_type' => 'fluent-products', 'post_name' => 'pro-plan']);
        $made = $product->variants()->createMany([['variation_title' => 'Monthly', 'item_price' => 2900, 'compare_price' => 0, 'stock_status' => 'in-stock', 'payment_type' => 'onetime', 'fulfillment_type' => 'digital', 'manage_stock' => 0, 'total_stock' => 0, 'available' => 0, 'serial_index' => 1, 'item_status' => 'active', 'other_info' => ['payment_type' => 'onetime']]]);
        $product->detail()->create(['post_id' => $product->ID, 'fulfillment_type' => 'digital', 'variation_type' => 'simple', 'manage_stock' => 0, 'stock_availability' => 'in-stock', 'min_price' => 2900, 'max_price' => 2900, 'default_variation_id' => $made->first()->id]);
        echo '{}';
    `);
    const products = await fetch(`${base}/wp-json/headless-fluentcart/v1/products`, { headers: { accept: 'application/json' } });
    const productText = await products.text();
    check(products.status === 200 && productText.includes('Pro Plan'), "Headless FluentCart lists the shop's products", `${products.status} ${productText.slice(0, 300)}`);

    // The owner's set-up: an incoming webhook, and an automation that starts on "Customer", tags the contact
    // "Welcome Sent" and sends a welcome email, saved the way FluentCRM's editor saves one (saveEmailAction).
    const setup = await php(`
        $customer = \\FluentCrm\\App\\Models\\Tag::firstOrCreate(['slug' => 'customer'], ['title' => 'Customer']);
        $welcomed = \\FluentCrm\\App\\Models\\Tag::firstOrCreate(['slug' => 'welcome-sent'], ['title' => 'Welcome Sent']);
        $hook = (new \\FluentCrm\\App\\Models\\Webhook())->store(['name' => 'Takewon app', 'tags' => [], 'lists' => [], 'status' => 'subscribed']);
        $funnel = \\FluentCrm\\App\\Models\\Funnel::create([
            'type' => 'funnels', 'title' => 'Email: Customer Welcome', 'trigger_name' => 'anypress_crm_tag_applied', 'status' => 'published',
            'settings' => ['tags' => [$customer->id]], 'conditions' => ['run_multiple' => 'no'],
        ]);
        \\FluentCrm\\App\\Models\\FunnelSequence::create([
            'funnel_id' => $funnel->id, 'action_name' => 'add_contact_to_tag', 'title' => 'Tag Welcome Sent', 'type' => 'sequence',
            'sequence' => 1, 'status' => 'published', 'settings' => ['tags' => [$welcomed->id]], 'delay' => 0, 'c_delay' => 0,
        ]);
        $email = \\FluentCrm\\App\\Models\\FunnelCampaign::create(array_merge(\\FluentCrm\\App\\Models\\FunnelCampaign::getMock(), [
            'parent_id' => $funnel->id, 'type' => 'funnel_email_campaign', 'title' => $funnel->title . ' (' . $funnel->id . ')',
            'email_subject' => 'Welcome to Takewon, {{contact.first_name}}', 'email_body' => '<p>Hi {{contact.first_name}}, your Takewon account is ready.</p>',
        ]));
        \\FluentCrm\\App\\Models\\FunnelSequence::create([
            'funnel_id' => $funnel->id, 'action_name' => 'send_custom_email', 'title' => 'Welcome email', 'type' => 'sequence',
            'sequence' => 2, 'status' => 'published', 'delay' => 0, 'c_delay' => 0,
            'settings' => ['reference_campaign' => $email->id, 'send_email_to_type' => 'contact', 'send_email_custom' => '', 'campaign' => []],
        ]);
        // What FluentCRM does when an automation is saved in its editor: note which triggers published automations use.
        (new \\FluentCrm\\App\\Hooks\\Handlers\\FunnelHandler())->resetFunnelIndexes();
        $triggers = apply_filters('fluentcrm_funnel_triggers', []);
        $admin = get_user_by('login', 'admin');
        if (!\\FluentSupport\\App\\Services\\Helper::getAgentByUserId($admin->ID)) {
            FluentSupportApi('agents')->createAgentWithOrWithoutWpUser(['email' => $admin->user_email, 'first_name' => 'Site', 'last_name' => 'Owner', 'user_id' => $admin->ID]);
        }
        [$password] = WP_Application_Passwords::create_new_application_password($admin->ID, ['name' => 'Takewon app']);
        echo wp_json_encode([
            'url' => $hook->value['url'], 'funnel' => $funnel->id, 'trigger' => $triggers['anypress_crm_tag_applied'] ?? null,
            'password' => $password, 'user' => 'admin',
        ]);
    `);
    check(setup.trigger?.label === 'Tag Applied', 'FluentCRM lists the "Tag Applied" trigger without Pro', JSON.stringify(setup.trigger));
    const hookUrl = setup.url.replace(/^https?:\/\/[^/]+/, base);

    const webhook = async (body) => {
        const res = await fetch(hookUrl, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) });
        const text = await res.text();
        try {
            return JSON.parse(text);
        } catch {
            return { success: false, text: text.slice(0, 300) };
        }
    };
    const contact = () => php(`
        $c = \\FluentCrm\\App\\Models\\Subscriber::where('email', 'ava@anypress.example')->first();
        echo wp_json_encode($c ? [
            'name' => trim($c->first_name . ' ' . $c->last_name),
            'tags' => $c->tags->pluck('title')->toArray(),
            'runs' => \\FluentCrm\\App\\Models\\FunnelSubscriber::where('funnel_id', ${setup.funnel})->where('subscriber_id', $c->id)->count(),
            'enrolment' => \\FluentCrm\\App\\Models\\FunnelSubscriber::where('funnel_id', ${setup.funnel})->where('subscriber_id', $c->id)->value('id'),
        ] : null);
    `);

    // Sign-up in the app: a new contact on a trial. Tags go by name, as an outside app knows them.
    const signup = await webhook({ email: 'ava@anypress.example', first_name: 'Ava', last_name: 'Reyes', tags: ['Trial'] });
    check(signup.success === true, 'the webhook takes a new contact', JSON.stringify(signup));
    let ava = await contact();
    check(ava?.name === 'Ava Reyes' && ava.tags.includes('Trial'), 'the contact is in FluentCRM, tagged Trial', JSON.stringify(ava));
    const unsubscribe = (await php(`
        $c = \\FluentCrm\\App\\Models\\Subscriber::where('email', 'ava@anypress.example')->first();
        echo wp_json_encode(['url' => add_query_arg(['fluentcrm' => 1, 'route' => 'unsubscribe', 'secure_hash' => fluentCrmGetContactManagedHash($c->id)], home_url('/'))]);
    `)).url.replace(/^https?:\/\/[^/]+/, base);
    const unsubscribePage = await fetch(unsubscribe, { redirect: 'manual' });
    check(unsubscribePage.status === 200, "FluentCRM's unsubscribe link still opens its page", `${unsubscribePage.status} ${unsubscribePage.headers.get('location')}`);
    check(ava?.runs === 0, 'the Customer automation has not started for a Trial tag', JSON.stringify(ava));

    // Payment in the app (Stripe's checkout.session.completed): Customer added, Trial taken off.
    const paid = await webhook({ email: 'ava@anypress.example', tags: ['Customer'], detach_tags: ['Trial'] });
    check(paid.success === true, 'the webhook updates the contact', JSON.stringify(paid));
    ava = await contact();
    check(ava?.tags.includes('Customer') && !ava.tags.includes('Trial'), 'Customer is added and Trial taken off', JSON.stringify(ava));
    check(ava?.runs === 1, 'the "Tag Applied" automation started for Customer', JSON.stringify(ava));
    check(ava?.tags.includes('Welcome Sent'), "the automation's first step ran", JSON.stringify(ava));
    const welcome = (await listEmails(php)).filter((m) => m.to.some((to) => to.includes('ava@anypress.example')));
    check(
        welcome.length === 1 && welcome[0].subject === 'Welcome to Takewon, Ava' && welcome[0].html.includes('Hi Ava, your Takewon account is ready.'),
        "FluentCRM sends the automation's welcome email to her, filled in",
        JSON.stringify(welcome.map((m) => [m.to, m.subject])),
    );

    // A cancel takes Customer off, then a new payment adds it back: a real second "tag added" event, and the
    // automation still runs once per contact (the same enrolment, not a fresh one).
    const firstEnrolment = ava?.enrolment;
    await webhook({ email: 'ava@anypress.example', detach_tags: ['Customer'], tags: ['Cancelled'] });
    ava = await contact();
    check(!ava?.tags.includes('Customer'), 'a cancel takes Customer off', JSON.stringify(ava));
    await webhook({ email: 'ava@anypress.example', tags: ['Customer'], detach_tags: ['Cancelled'] });
    ava = await contact();
    check(ava?.tags.includes('Customer'), 'paying again adds Customer back', JSON.stringify(ava));
    check(ava?.runs === 1 && ava.enrolment === firstEnrolment, 'adding Customer again does not start it again', JSON.stringify(ava));
    check((await listEmails(php)).filter((m) => m.subject.startsWith('Welcome to Takewon')).length === 1, 'and does not send the welcome email twice');

    // Help in the app: a ticket through Fluent Support's REST API, signed in with the application password.
    const auth = `Basic ${Buffer.from(`${setup.user}:${setup.password}`).toString('base64')}`;
    const res = await fetch(`${base}/wp-json/fluent-support/v2/tickets`, {
        method: 'POST',
        headers: { 'content-type': 'application/json', authorization: auth },
        body: JSON.stringify({
            ticket: { title: 'My clips stopped exporting', content: '<p>The export button does nothing since this morning.</p>', priority: 'normal' },
            newCustomer: { first_name: 'Ava', last_name: 'Reyes', email: 'ava@anypress.example' },
        }),
    });
    const made = await res.json().catch(() => ({}));
    check(res.ok && made?.ticket?.id > 0, 'the app opens a ticket through Fluent Support', `${res.status} ${JSON.stringify(made).slice(0, 300)}`);
    const ticket = await php(`
        $t = \\FluentSupport\\App\\Models\\Ticket::with('customer')->orderBy('id', 'desc')->first();
        echo wp_json_encode($t ? ['title' => $t->title, 'email' => $t->customer->email ?? null] : null);
    `);
    check(ticket?.email === 'ava@anypress.example' && ticket.title === 'My clips stopped exporting', "the ticket is in Fluent Support under the contact's email", JSON.stringify(ticket));

    // Payments in the app, end to end: Stripe events signed and checked by Stripe's own SDK, turned into contact
    // updates by the AnyPress SDK's Headless helper, sent to the same webhook. Runs when the anypress-api checkout
    // has the helper and its node_modules (npm ci there).
    const helperPath = resolve(API, 'sdk/typescript/src/headless.ts');
    const stripePath = resolve(API, 'node_modules/stripe/package.json');
    if (existsSync(helperPath) && existsSync(stripePath)) {
        const { contactUpdateFromStripe, sendContactUpdate } = await import(pathToFileURL(helperPath).href);
        const { default: Stripe } = await import(pathToFileURL(createRequire(stripePath).resolve('stripe')).href);
        const stripe = new Stripe('sk_test_headless');
        const secret = 'whsec_headless_playground';
        const handle = async (type, object, options, previous) => {
            const data = previous ? { object, previous_attributes: previous } : { object };
            const payload = JSON.stringify({ id: `evt_${type.replace(/\W/g, '_')}`, object: 'event', type, data });
            const event = stripe.webhooks.constructEvent(payload, stripe.webhooks.generateTestHeaderString({ payload, secret }), secret);
            const update = contactUpdateFromStripe(event, options);
            if (update) await sendContactUpdate(hookUrl, update);
        };
        const ben = async () => php(`
            $c = \\FluentCrm\\App\\Models\\Subscriber::where('email', 'ben@anypress.example')->first();
            echo wp_json_encode($c ? ['name' => trim($c->first_name . ' ' . $c->last_name), 'tags' => $c->tags->pluck('title')->toArray(),
                'runs' => \\FluentCrm\\App\\Models\\FunnelSubscriber::where('funnel_id', ${setup.funnel})->where('subscriber_id', $c->id)->count()] : null);
        `);
        await webhook({ email: 'ben@anypress.example', tags: ['Trial'] });
        await handle('checkout.session.completed', { payment_status: 'paid', customer_details: { email: 'ben@anypress.example', name: 'Ben Ito' }, metadata: { plan: 'Pro' } });
        let b = await ben();
        check(b?.name === 'Ben Ito' && b.tags.includes('Customer') && b.tags.includes('Pro') && !b.tags.includes('Trial'), 'Stripe checkout: Customer and the plan added, Trial off', JSON.stringify(b));
        check(b?.runs === 1 && b.tags.includes('Welcome Sent'), 'Stripe checkout starts the "Tag Applied" automation', JSON.stringify(b));
        await handle('customer.subscription.deleted', { customer: 'cus_ben', metadata: { plan: 'Pro' } }, { email: 'ben@anypress.example' });
        b = await ben();
        check(b?.tags.includes('Cancelled') && !b.tags.includes('Customer') && !b.tags.includes('Pro'), 'Stripe cancel: Cancelled added, Customer and the plan off', JSON.stringify(b));
        await handle('invoice.paid', { customer_email: 'ben@anypress.example' });
        b = await ben();
        check(b?.tags.includes('Customer') && !b.tags.includes('Cancelled') && b.runs === 1, 'Stripe invoice paid: Customer back, Cancelled off, automation not started again', JSON.stringify(b));
        await handle('charge.refunded', { refunded: true, billing_details: { email: 'ben@anypress.example' } });
        b = await ben();
        check(b?.tags.includes('Refunded') && !b.tags.includes('Customer'), 'Stripe full refund: Refunded added, Customer off', JSON.stringify(b));
        const asBen = { email: 'ben@anypress.example' };
        await handle('invoice.payment_failed', { customer_email: 'ben@anypress.example' });
        await handle('customer.subscription.updated', { status: 'past_due', metadata: { plan: 'Pro' } }, asBen, { status: 'active' });
        b = await ben();
        check(b?.tags.includes('Payment Failed') && b.tags.includes('Past Due'), 'Stripe failed renewal: Payment Failed and Past Due added', JSON.stringify(b));
        await handle('customer.subscription.updated', { status: 'active', metadata: { plan: 'Team' } }, asBen, { status: 'past_due', metadata: { plan: 'Pro' } });
        b = await ben();
        check(b?.tags.includes('Team') && !b.tags.includes('Pro') && !b.tags.includes('Past Due') && !b.tags.includes('Payment Failed'), 'Stripe plan change back to active: the new plan on, the old plan, Past Due and Payment Failed off', JSON.stringify(b));
        await handle('customer.subscription.trial_will_end', { status: 'trialing' }, asBen);
        await handle('checkout.session.expired', { mode: 'subscription', customer_details: { email: 'ben@anypress.example' } });
        await handle('charge.dispute.created', { charge: 'ch_ben', reason: 'fraudulent' }, asBen);
        b = await ben();
        check(['Trial Ending', 'Checkout Abandoned', 'Disputed'].every((tag) => b?.tags.includes(tag)), 'Stripe trial ending, expired checkout and dispute: each tag added', JSON.stringify(b));
        await handle('checkout.session.completed', { payment_status: 'paid', customer_details: { email: 'ben@anypress.example' }, metadata: { plan: 'Team' } });
        b = await ben();
        check(b?.tags.includes('Customer') && !b.tags.includes('Trial Ending') && !b.tags.includes('Checkout Abandoned'), 'Stripe paid checkout takes off Trial Ending and Checkout Abandoned', JSON.stringify(b));
    } else {
        console.log(`skip the Stripe events (no ${helperPath} or ${stripePath})`);
    }

    // Nothing a stranger can do: a wrong webhook address and no password are both turned away.
    const wrong = await fetch(hookUrl.replace(/hash=[^&]+/, 'hash=not-a-real-hash'), { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ email: 'x@anypress.example', tags: ['Customer'] }) }).then((r) => r.json()).catch(() => ({}));
    check(wrong.success === false, 'a wrong webhook address is refused', JSON.stringify(wrong));
    const anon = await fetch(`${base}/wp-json/fluent-support/v2/tickets`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ ticket: { title: 'x', content: 'x' }, newCustomer: { email: 'x@anypress.example' } }) });
    check(anon.status === 401 || anon.status === 403, 'opening a ticket without the password is refused', String(anon.status));
} catch (error) {
    check(false, 'the test ran to the end', String(error?.stack || error));
}

if (process.argv.includes('--serve')) {
    console.log(`Leaving the site at ${base} (admin / password). Ctrl+C to stop.`);
} else {
    await cli[Symbol.asyncDispose]?.();
    process.exit(failed ? 1 : 0);
}
