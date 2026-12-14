// End-to-end test of AnyPress Client's bbPress switch (`wp anypress bbpress switch` and the check-bbpress and
// switch-bbpress abilities) on WordPress Playground, as a community site: the AnyPress theme, FluentCommunity at the
// store template's version, and AnyPress Client from this checkout with ANYPRESS_TENANT_ROLES community. bbPress comes
// from wordpress.org and makes its own forums, topics and replies through its own functions (a category, a public, a
// private and a hidden closed forum, a sticky topic with tags, a closed topic, threaded, guest, blocked-member, spam and
// pending posts, a moderator, a subscriber and a favourite); then bbPress is switched off, as a moved-in community store
// has it. Checks: the check counts right and changes nothing; an editor is refused; the switch makes the group, spaces
// (privacy, closed forum, moderators, members), posts (author, date, sticky, closed, tags), comments (a reply to a reply
// under its reply, the guest's name) and the bookmark; bbPress's data is untouched; no email; it runs once; undo takes
// out only what it added; the command runs it again.
//
//   cd scripts/playground && npm ci
//   npm run bbpress            # exit 1 on a failure
//   npm run bbpress -- --serve # leave the site running at http://127.0.0.1:9407 (admin / password)
//   BBPRESS=2.6.23 FLUENT_COMMUNITY=2.18.0 npm run bbpress   # other releases
//
// Needs packages/anypress-client/vendor (composer install --no-dev in packages/anypress-client), a
// waas-provisioning-api checkout next to this repository (its store template's roles.json; or ANYPRESS_API_DIR), and
// network access to downloads.wordpress.org. Playground stores the database in SQLite, not MariaDB.

import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { wpCLI } from '@wp-playground/blueprints';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const CLIENT = resolve(ROOT, 'packages/anypress-client');
const API = process.env.ANYPRESS_API_DIR || resolve(ROOT, '../waas-provisioning-api');
const ROLES = resolve(API, 'templates/anypress-store/roles.json');
const THEME = resolve(HERE, 'preview-zips/anypress.zip');
const WP = process.env.PLAYGROUND_WP || '7.1.5';
const PHP = process.env.PLAYGROUND_PHP || '8.3';
const PORT = Number(process.env.PLAYGROUND_PORT || 9407);
const SERVE = process.argv.includes('--serve');
const SITE_TYPE = 'community';
const FLUENT_COMMUNITY = process.env.FLUENT_COMMUNITY || '2.18.0';
// Newest on wordpress.org unless set (checked 2026-12-13: bbPress 2.6.23).
const BBPRESS = process.env.BBPRESS || 'latest-stable';
const USER_TOKEN = randomBytes(24).toString('hex');

for (const [path, fix] of [[resolve(CLIENT, 'vendor/autoload.php'), 'run composer install --no-dev in packages/anypress-client'], [ROLES, 'set ANYPRESS_API_DIR to a waas-provisioning-api checkout']]) {
    if (!existsSync(path)) {
        console.error(`${path} is missing: ${fix} first.`);
        process.exit(1);
    }
}

const blueprint = {
    landingPage: '/portal/',
    login: SERVE,
    features: { networking: true },
    steps: [
        { step: 'defineWpConfigConsts', consts: { WP_DEBUG: true, WP_DEBUG_LOG: true, WP_DEBUG_DISPLAY: false, AUTOMATIC_UPDATER_DISABLED: true, DISABLE_WP_CRON: true } },
        { step: 'writeFile', path: '/tmp/wp-cli.phar', data: { resource: 'url', url: 'https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar' } },
        { step: 'writeFile', path: '/wordpress/wp-cli.yml', data: 'require:\n  - /tmp/wp-cli-no-pager.php\n' },
        // WP-CLI 3 looks for a pager with `command -v less`, which crashes Playground's PHP: help prints as it is.
        { step: 'writeFile', path: '/tmp/wp-cli-no-pager.php', data: "<?php putenv('PAGER=');\n" },
        { step: 'installTheme', themeData: { resource: 'literal', name: 'anypress.zip', contents: readFileSync(THEME) }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/fluent-community.${FLUENT_COMMUNITY}.zip` }, options: { activate: true } },
        { step: 'installPlugin', pluginData: { resource: 'url', url: `https://downloads.wordpress.org/plugin/bbpress.${BBPRESS}.zip` }, options: { activate: false } },
        { step: 'mkdir', path: '/wordpress/wp-content/plugins/anypress-client-data' },
        { step: 'writeFile', path: '/wordpress/wp-content/plugins/anypress-client-data/roles.json', data: readFileSync(ROLES, 'utf8') },
        // A store sold as a community site: its site type comes from the container's environment.
        { step: 'writeFile', path: '/wordpress/wp-content/mu-plugins/0-anypress-store-env.php', data: `<?php putenv('ANYPRESS_IS_TENANT=true'); putenv('ANYPRESS_SITE_KEY=${randomBytes(24).toString('hex')}'); define('ANYPRESS_TENANT_ROLES', '${SITE_TYPE}');\n` },
        {
            step: 'writeFile',
            path: '/wordpress/wp-content/mu-plugins/bbpress-test.php',
            data: `<?php
// Test only: X-Test-User: <token>:<login> signs the request in as that user; an editor checks permissions. Every
// email WordPress tries to send is counted in bbpress_test_mail.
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
$count = function () { update_option('bbpress_test_mail', (int) get_option('bbpress_test_mail', 0) + 1, false); };
add_action('wp_mail_succeeded', $count);
add_action('wp_mail_failed', $count);
`,
        },
        { step: 'activatePlugin', pluginPath: 'anypress-client/anypress-client.php' },
        { step: 'setSiteOptions', options: { blogname: 'bbPress move test', permalink_structure: '/%postname%/' } },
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

async function php(code) {
    let out;
    try {
        out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; wp_set_current_user(1); ${code}` });
    } catch (error) {
        const log = await cli.playground.readFileAsText('/wordpress/wp-content/debug.log').catch(() => '');
        throw new Error(`PHP failed (${String(error.message).split('\n')[0]}); debug.log ends: ${log.slice(-1500)}`);
    }
    const text = out.text.trim();
    return JSON.parse(text.slice(text.search(/[[{]/)));
}
async function wp(command) {
    const text = (await wpCLI(cli.playground, { command })).text.trim();
    const start = text.indexOf('{\n');
    return JSON.parse(text.slice(start < 0 ? text.indexOf('{') : start));
}
async function ability(name, input, { as = 'admin', method = 'POST' } = {}) {
    let url = `${base}/wp-json/wp-abilities/v1/abilities/anypress/${name}/run`;
    const headers = { 'content-type': 'application/json', 'x-test-user': `${USER_TOKEN}:${as}` };
    let body;
    if (method === 'GET') {
        if (input) url += `?${new URLSearchParams(Object.entries(input).map(([k, v]) => [`input[${k}]`, String(v)]))}`;
    } else {
        body = JSON.stringify({ input: input || {} });
    }
    const res = await fetch(url, { method, headers, body });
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
async function check(name, fn) {
    try {
        await fn();
        results.push(true);
        console.log(`  ok    ${name}`);
    } catch (error) {
        results.push(false);
        console.log(`  FAIL  ${name}\n        ${error.message}`);
    }
}
const expect = (condition, message) => {
    if (!condition) throw new Error(message);
};
const short = (value) => String(JSON.stringify(value)).slice(0, 900);
const row = (report, item) => report.compare.find((r) => r.item === item) || {};


// bbPress is turned on after AnyPress Client, as on a site before it moves in.
const on = await php(`activate_plugin('bbpress/bbpress.php'); echo json_encode(['ok' => is_plugin_active('bbpress/bbpress.php')]);`);
if (!on.ok) throw new Error('bbPress did not turn on');

// The forums, made by bbPress's own functions while it is on.
const seed = await php(String.raw`
$user = function ($login, $name) { $id = wp_insert_user(['user_login' => $login, 'user_email' => "$login@anypress.example", 'display_name' => $name, 'user_pass' => wp_generate_password(), 'role' => 'subscriber']); bbp_set_user_role($id, bbp_get_participant_role()); return $id; };
$u = ['ada' => $user('ada', 'Ada Lovelace'), 'grace' => $user('grace', 'Grace Hopper'), 'alan' => $user('alan', 'Alan Turing'), 'kat' => $user('kat', 'Katherine Johnson'), 'bob' => $user('bob', 'Bob Subscriber')];
bbp_set_user_role($u['kat'], bbp_get_blocked_role());
$forum = fn ($title, $parent = 0, $meta = [], $status = 'publish') => bbp_insert_forum(['post_title' => $title, 'post_content' => "About $title", 'post_parent' => $parent, 'post_status' => $status, 'post_author' => 1], $meta);
$cat = $forum('Community', 0, ['forum_type' => 'category']);
$general = $forum('General', $cat);
$lounge = $forum('Members Lounge', $cat, [], bbp_get_private_status_id());
$staff = $forum('Staff Room', 0, ['status' => 'closed'], bbp_get_hidden_status_id());
// An open, published forum in a hidden, closed category: it takes the category's privacy and closed rule.
$archive = $forum('Archive', 0, ['forum_type' => 'category', 'status' => 'closed'], bbp_get_hidden_status_id());
$forum('Old News', $archive);
$topic = fn ($forum, $by, $title, $text, $date, $status = 'publish') => bbp_insert_topic(['post_parent' => $forum, 'post_author' => $by, 'post_title' => $title, 'post_content' => $text, 'post_date' => $date, 'post_status' => $status], ['forum_id' => $forum]);
$reply = fn ($forum, $topic, $by, $text, $date, $to = 0) => bbp_insert_reply(['post_parent' => $topic, 'post_author' => $by, 'post_content' => $text, 'post_date' => $date], ['forum_id' => $forum, 'topic_id' => $topic, 'reply_to' => $to]);
$welcome = $topic($general, $u['grace'], 'Welcome to the forums', "Say <strong>hello</strong> here.\n\nSecond paragraph.<script>alert(1)</script>", '2024-02-01 09:00:00');
wp_set_post_terms($welcome, ['News', 'Welcome'], bbp_get_topic_tag_tax_id());
bbp_stick_topic($welcome);
$r1 = $reply($general, $welcome, $u['ada'], 'Hello from Ada', '2024-02-02 10:00:00');
$r2 = $reply($general, $welcome, $u['alan'], 'Replying to Ada', '2024-02-03 11:00:00', $r1);
$guest = $reply($general, $welcome, 0, 'A guest says hi', '2024-02-04 12:00:00');
update_post_meta($guest, '_bbp_anonymous_name', 'Visitor Vic');
update_post_meta($guest, '_bbp_anonymous_email', 'vic@anypress.example');
$reply($general, $welcome, $u['kat'], 'Blocked member wrote this', '2024-02-05 13:00:00');
bbp_spam_reply($reply($general, $welcome, $u['alan'], 'Buy cheap things', '2024-02-06 14:00:00'));
$closed = $topic($general, $u['ada'], 'Closed question', 'How do I reset my password?', '2024-03-01 09:00:00');
wp_set_post_terms($closed, ['Help'], bbp_get_topic_tag_tax_id());
$reply($general, $closed, $u['grace'], 'Use the lost password link.', '2024-03-02 09:00:00');
bbp_close_topic($closed);
$topic($general, $u['alan'], 'Waiting for approval', 'Pending topic', '2024-03-03 09:00:00', bbp_get_pending_status_id());
$chat = $topic($lounge, $u['alan'], 'Lounge chat', 'Members only talk', '2024-04-01 09:00:00');
bbp_add_user_favorite($u['ada'], $chat);
bbp_add_user_subscription($u['bob'], $lounge);
$topic($staff, $u['grace'], 'Staff notes', 'Only staff see this', '2024-05-01 09:00:00');
bbp_add_moderator($general, $u['grace']);
global $wpdb;
echo json_encode(['users' => $u, 'welcome' => $welcome, 'closed' => $closed, 'r1' => $r1, 'r2' => $r2, 'version' => bbp_get_version(), 'bbpress_rows' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('forum','topic','reply')") + (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type IN ('forum','topic','reply')")]);
`);
console.log(`WordPress ${WP} on PHP ${PHP} at ${base}, site type ${SITE_TYPE}, FluentCommunity ${FLUENT_COMMUNITY}, bbPress ${seed.version}`);


/** What FluentCommunity and bbPress hold now. */
const state = () =>
    php(`global $wpdb; $p = $wpdb->prefix;
    $spaces = $wpdb->get_results("SELECT s.id, s.title, s.privacy, s.description, s.settings, g.title AS grp FROM {$p}fcom_spaces s LEFT JOIN {$p}fcom_spaces g ON g.id = s.parent_id WHERE s.type = 'community' ORDER BY s.id", ARRAY_A);
    foreach ($spaces as &$s) { $s['settings'] = maybe_unserialize($s['settings']); $s['members'] = $wpdb->get_results($wpdb->prepare("SELECT u.user_login AS who, su.role FROM {$p}fcom_space_user su JOIN {$wpdb->users} u ON u.ID = su.user_id WHERE su.space_id = %d ORDER BY u.user_login", $s['id']), ARRAY_A); }
    $posts = $wpdb->get_results("SELECT f.id, f.title, f.user_id, f.created_at, f.is_sticky, f.meta, f.message_rendered, f.comments_count, s.title AS space FROM {$p}fcom_posts f LEFT JOIN {$p}fcom_spaces s ON s.id = f.space_id WHERE f.type NOT IN ('course_section','course_lesson') ORDER BY f.id", ARRAY_A);
    foreach ($posts as &$f) { $f['meta'] = maybe_unserialize($f['meta']); $f['topics'] = $wpdb->get_col($wpdb->prepare("SELECT t.title FROM {$p}fcom_term_feed tf JOIN {$p}fcom_terms t ON t.id = tf.term_id WHERE tf.post_id = %d ORDER BY t.title", $f['id'])); $f['comments'] = $wpdb->get_results($wpdb->prepare("SELECT id, parent_id, user_id, message_rendered AS body, created_at FROM {$p}fcom_post_comments WHERE post_id = %d ORDER BY id", $f['id']), ARRAY_A); }
    echo json_encode([
        'spaces' => $spaces,
        'groups' => $wpdb->get_col("SELECT title FROM {$p}fcom_spaces WHERE type = 'space_group' ORDER BY id"),
        'posts' => $posts,
        'comments' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}fcom_post_comments"),
        'topics' => $wpdb->get_col("SELECT title FROM {$p}fcom_terms WHERE taxonomy_name = 'post_topic' ORDER BY title"),
        'bookmarks' => $wpdb->get_results("SELECT u.user_login AS who, f.title FROM {$p}fcom_post_reactions r JOIN {$wpdb->users} u ON u.ID = r.user_id JOIN {$p}fcom_posts f ON f.id = r.object_id WHERE r.type = 'bookmark'", ARRAY_A),
        'profiles' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}fcom_xprofile"),
        'bbpress_rows' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('forum','topic','reply')") + (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type IN ('forum','topic','reply')"),
        'bbpress_on' => is_plugin_active('bbpress/bbpress.php'),
        'mail' => (int) get_option('bbpress_test_mail', 0),
        'editor_ok' => (bool) get_user_by('login', 'editor'),
    ]);`);

await check('the check finds bbPress with it on, and counts its live forums, topics and replies', async () => {
    const res = await ability('check-bbpress', {}, { method: 'GET' });
    const p = res.data.preflight;
    expect(res.status === 200 && p.ready, short(res));
    expect(JSON.stringify(p.sources.bbpress.counts) === JSON.stringify({ forums: 4, topics: 4, replies: 5 }), short(p.sources));
});

await check('bbPress switched off, the check still finds its forums, warns about pending and spam posts, and changes nothing', async () => {
    await php(`deactivate_plugins('bbpress/bbpress.php'); echo '[]';`);
    const res = await ability('check-bbpress', {}, { method: 'GET' });
    const p = res.data.preflight;
    expect(res.status === 200 && p.ready && JSON.stringify(p.sources.bbpress.counts) === JSON.stringify({ forums: 4, topics: 4, replies: 5 }), short(res));
    expect(p.warnings.some((w) => w.startsWith('1 topics and 1 replies are pending, spam or in the trash')), short(p.warnings));
    expect(res.data.lost.some((l) => l.startsWith('Topic subscriptions')), short(res.data.lost));
    const now = await state();
    expect(!now.bbpress_on && now.spaces.length === 0 && now.posts.length === 0 && now.bbpress_rows === seed.bbpress_rows, short(now));
});

await check('an editor can\'t run it', async () => {
    const res = await ability('switch-bbpress', {}, { as: 'editor' });
    expect(res.status === 403, short(res));
});

let report;
await check('the switch brings the forums across', async () => {
    const res = await ability('switch-bbpress', {});
    report = res.data;
    expect(res.status === 200 && report.dry_run === false, short(res));
    expect(row(report, 'forums').added === 4 && row(report, 'topics').added === 4 && row(report, 'replies').added === 5 && row(report, 'replies').missing === 0, short(report.compare));
    expect(report.fixed.some((f) => f.includes('guest')) && report.fixed.some((f) => f.includes('blocked in bbPress')), short(report.fixed));
});

let after;
const id = (login) => seed.users[login];
await check('categories are space groups; forums are spaces with their privacy, closed rule, moderators and members', async () => {
    after = await state();
    const [general, lounge, staff, old] = after.spaces;
    expect(after.groups.join() === 'Community,Archive' && after.spaces.length === 4, short([after.groups, after.spaces]));
    expect(general.title === 'General' && general.privacy === 'public' && general.grp === 'Community' && general.settings.restricted_post_only === 'no' && general.description === 'About General', short(general));
    expect(lounge.title === 'Members Lounge' && lounge.privacy === 'private' && lounge.grp === 'Community', short(lounge));
    expect(staff.title === 'Staff Room' && staff.privacy === 'secret' && staff.grp === null && staff.settings.restricted_post_only === 'yes', short(staff));
    expect(old.title === 'Old News' && old.privacy === 'secret' && old.grp === 'Archive' && old.settings.restricted_post_only === 'yes', short(old));
    expect(JSON.stringify(general.members) === JSON.stringify([{ who: 'ada', role: 'member' }, { who: 'alan', role: 'member' }, { who: 'grace', role: 'moderator' }]), short(general.members));
    expect(JSON.stringify(lounge.members) === JSON.stringify([{ who: 'alan', role: 'member' }, { who: 'bob', role: 'member' }]), short(lounge.members));
    expect(JSON.stringify(staff.members) === JSON.stringify([{ who: 'grace', role: 'member' }]), short(staff.members));
});

await check('topics are posts with their author, date, safe text and tags; sticky stays pinned and closed takes no comments', async () => {
    const by = Object.fromEntries(after.posts.map((f) => [f.title, f]));
    expect(after.posts.length === 4 && !by['Waiting for approval'], short(after.posts.map((f) => f.title)));
    const w = by['Welcome to the forums'];
    expect(w.user_id == id('grace') && w.created_at.startsWith('2024-02-01 09:00') && Number(w.is_sticky) === 1 && w.space === 'General', short(w));
    expect(w.message_rendered.includes('<strong>hello</strong>') && w.message_rendered.includes('<p>Second paragraph.') && !w.message_rendered.includes('<script'), w.message_rendered);
    expect(w.topics.join() === 'News,Welcome' && by['Closed question'].topics.join() === 'Help' && after.topics.join() === 'Help,News,Welcome', short([w.topics, after.topics]));
    expect(by['Closed question'].meta.comments_disabled === 'yes' && !by['Welcome to the forums'].meta.comments_disabled && Number(by['Closed question'].is_sticky) === 0, short(by['Closed question']));
    expect(by['Lounge chat'].space === 'Members Lounge' && by['Staff notes'].space === 'Staff Room', short(after.posts.map((f) => [f.title, f.space])));
});

await check('replies are comments: a reply to a reply under its reply, a guest\'s reply with their name, no spam', async () => {
    const w = after.posts.find((f) => f.title === 'Welcome to the forums');
    const c = w.comments;
    expect(c.length === 4 && Number(w.comments_count) === 4 && after.comments === 5, short(c));
    expect(c[0].user_id == id('ada') && c[0].parent_id === null && c[0].created_at.startsWith('2024-02-02 10:00'), short(c[0]));
    expect(c[1].user_id == id('alan') && c[1].parent_id == c[0].id, short(c[1]));
    expect(c[2].user_id == 1 && c[2].body.includes('Posted by Visitor Vic') && c[2].body.includes('A guest says hi') && c[2].parent_id === null, short(c[2]));
    expect(c[3].user_id == id('kat') && !c.some((x) => x.body.includes('cheap')), short(c[3]));
});

await check('favourites are bookmarks, and members have community profiles', async () => {
    expect(JSON.stringify(after.bookmarks) === JSON.stringify([{ who: 'ada', title: 'Lounge chat' }]), short(after.bookmarks));
    expect(after.profiles >= 4, short(after.profiles));
});

await check('bbPress\'s data is untouched and no email was sent', async () => {
    expect(after.bbpress_rows === seed.bbpress_rows && after.mail === 0, short({ rows: [after.bbpress_rows, seed.bbpress_rows], mail: after.mail }));
});

await check('it runs once', async () => {
    const res = await ability('switch-bbpress', {});
    expect(res.status === 409, short(res));
});

await check('undo stops, changing nothing, while the moved spaces hold a post the switch didn\'t make (new, or older and moved in)', async () => {
    const made = await php(`global $wpdb; $p = $wpdb->prefix;
        $space = (int) $wpdb->get_var("SELECT id FROM {$p}fcom_spaces WHERE title = 'Members Lounge'");
        $now = current_time('mysql');
        $wpdb->insert("{$p}fcom_posts", ['user_id' => 1, 'space_id' => $space, 'title' => 'Written later', 'message' => 'New', 'message_rendered' => '<p>New</p>', 'type' => 'text', 'status' => 'published', 'privacy' => 'public', 'slug' => 'written-later', 'created_at' => $now, 'updated_at' => $now]);
        echo wp_json_encode(['id' => (int) $wpdb->insert_id]);`);
    const res = await ability('switch-bbpress', { undo: true });
    const now = await state();
    expect(res.status === 409 && /written in the moved spaces/.test(JSON.stringify(res.data)) && now.spaces.length === 4 && now.posts.length === 5, short({ res, spaces: now.spaces.length, posts: now.posts.length }));
    // An older post moved into a moved space keeps its old date, and stops undo too.
    await php(`global $wpdb; $wpdb->update($wpdb->prefix . 'fcom_posts', ['created_at' => '2020-01-01 00:00:00'], ['id' => ${made.id}]); echo '{}';`);
    const old = await ability('switch-bbpress', { undo: true });
    expect(old.status === 409 && (await state()).spaces.length === 4, short(old));
    await php(`global $wpdb; $wpdb->delete($wpdb->prefix . 'fcom_posts', ['id' => ${made.id}]); echo '{}';`);
});

await check('undo takes out only what the switch added', async () => {
    const dry = await wp('wp anypress bbpress switch --user=admin --undo --dry-run --format=json');
    expect(dry.removed.spaces === 4 && dry.removed.groups === 2 && dry.removed.posts === 4 && dry.removed.comments === 5 && dry.removed.topics === 3 && dry.removed.reactions === 1, short(dry));
    const res = await ability('switch-bbpress', { undo: true });
    expect(res.status === 200 && res.data.undo, short(res));
    const now = await state();
    expect(now.spaces.length === 0 && now.groups.length === 0 && now.posts.length === 0 && now.comments === 0 && now.topics.length === 0 && now.bookmarks.length === 0 && now.profiles === 0, short(now));
    expect(now.bbpress_rows === seed.bbpress_rows && now.editor_ok, short(now));
});

await check('the command runs it again', async () => {
    const res = await wp('wp anypress bbpress switch --user=admin --format=json');
    expect(row(res, 'topics').added === 4 && row(res, 'forums').added === 4 && row(res, 'replies').added === 5, short(res.compare));
    const now = await state();
    expect(now.mail === 0 && now.bbpress_rows === seed.bbpress_rows, short(now));
});

const failed = results.filter((ok) => !ok).length;
console.log(`\n${results.length - failed} passed, ${failed} failed (site type ${SITE_TYPE})`);
if (!SERVE) {
    process.exit(failed ? 1 : 0);
}
