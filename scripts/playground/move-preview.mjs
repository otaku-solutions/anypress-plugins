// The wordpress.org Preview of Otaku Migration for Fluent: runs packages/otaku-migration-for-fluent/.wordpress-org/blueprints/blueprint.json
// (published to wordpress.org as assets/blueprints/blueprint.json) as the Preview button does, with the plugin from wordpress.org.
// The sample course is PHP inside the blueprint. Only the AnyPress theme (its latest release in the published blueprint) comes from this
// checkout's preview zip instead. Checks: the blueprint boots; its landing page is the Courses switch with Tutor LMS found;
// the sample school has its course and three students; Check, Switch and Undo work on it.
//
//   cd scripts/playground && npm ci
//   npm run move-preview                  # exit 1 on a failure
//   npm run move-preview -- --serve       # leave the preview running at http://127.0.0.1:9409

import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runCLI } from '@wp-playground/cli';
import { WP_OVERRIDE } from './versions.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const BLUEPRINT = resolve(ROOT, 'packages/otaku-migration-for-fluent/.wordpress-org/blueprints/blueprint.json');
// The theme comes from its latest GitHub release: playground.wordpress.net fails to download the 3 MB zip from raw.githubusercontent.com
// (503 in the browser, 2026-12-26) and fetches release downloads through its CORS proxy.
const THEME_URL = 'https://github.com/otaku-solutions/anypress-theme/releases/latest/download/anypress.zip';
const PORT = Number(process.env.PLAYGROUND_PORT || 9409);
const SERVE = process.argv.includes('--serve');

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

const published = JSON.parse(readFileSync(BLUEPRINT, 'utf8'));
const urls = new Set();
const blueprint = structuredClone(published);
for (const step of blueprint.steps) {
    const data = step.data ?? step.themeData ?? step.pluginData;
    if (data?.resource === 'url') urls.add(data.url);
    if (step.themeData?.url === THEME_URL) step.themeData = { resource: 'literal', name: 'anypress.zip', contents: readFileSync(resolve(HERE, 'preview-zips/anypress.zip')) };
}

await check('the blueprint is what wordpress.org needs: plugin from wordpress.org, signed in, lands on the Courses switch', async () => {
    const plugin = published.steps.find((s) => s.step === 'installPlugin' && s.pluginData?.slug === 'otaku-migration-for-fluent');
    expect(plugin?.pluginData.resource === 'wordpress.org/plugins' && plugin.options?.activate === true, 'Otaku Migration for Fluent is not installed from wordpress.org and turned on');
    expect(published.login === true || published.steps.some((s) => s.step === 'login'), 'the visitor is not signed in');
    expect(published.landingPage === '/wp-admin/tools.php?page=otaku-migration-for-fluent&switch=course', published.landingPage);
    // Nothing from raw.githubusercontent.com: playground.wordpress.net fails to fetch it (503s, 2026-12-26).
    expect([...urls].join() === THEME_URL, `the only download outside wordpress.org is the theme's latest release: ${[...urls].join(', ')}`);
    expect(published.steps.some((s) => s.step === 'runPHP' && s.code.includes('EnrollmentModel::do_enroll')), 'the sample course is made in the blueprint');
});

const cli = await runCLI({ command: 'server', port: PORT, blueprint, verbosity: 'quiet', ...(WP_OVERRIDE ? { wp: WP_OVERRIDE } : {}) });
const base = cli.serverUrl.replace(/\/$/, '');

async function php(code) {
    const out = await cli.playground.run({ code: `<?php require '/wordpress/wp-load.php'; wp_set_current_user(1); ${code}` });
    const text = out.text.trim();
    const start = text.search(/[[{]/);
    return start < 0 ? text : JSON.parse(text.slice(start));
}
const page = () => php(`require_once ABSPATH . 'wp-admin/includes/admin.php'; set_current_screen('tools_page_otaku-migration-for-fluent'); do_action('admin_menu'); $_GET['switch'] = 'course';
    $hook = get_plugin_page_hook('otaku-migration-for-fluent', 'tools.php'); ob_start(); if ($hook) { do_action($hook); } echo json_encode(['hook' => $hook, 'html' => ob_get_clean()]);`);
const press = (act) => php(`$_POST = $_REQUEST = ['action' => 'otaku_migration', 'switch' => 'course', 'act' => '${act}', 'from' => 'tutor', '_wpnonce' => wp_create_nonce('otaku_migration'), '_wp_http_referer' => '/wp-admin/tools.php?page=otaku-migration-for-fluent'];
    add_filter('wp_redirect', function ($to) { echo json_encode(['redirect' => $to, 'result' => get_transient('otaku_migration_result_1')]); return false; });
    do_action('admin_post_otaku_migration');`);
const course = () => php(`global $wpdb; $p = $wpdb->prefix;
    $c = $wpdb->get_row("SELECT id, title FROM {$p}fcom_spaces WHERE type = 'course'", ARRAY_A);
    $students = $c ? $wpdb->get_col($wpdb->prepare("SELECT u.user_login FROM {$p}fcom_space_user m JOIN {$p}users u ON u.ID = m.user_id WHERE m.space_id = %d AND m.role = 'student' ORDER BY u.user_login", $c['id'])) : [];
    $lessons = $c ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}fcom_posts WHERE space_id = %d AND type = 'course_lesson'", $c['id'])) : 0;
    $done = $c ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}fcom_post_reactions WHERE parent_id = %d AND object_type = 'lesson_completed'", $c['id'])) : 0;
    echo json_encode(['course' => $c, 'students' => $students, 'lessons' => $lessons, 'done' => $done]);`);

const site = await php(`echo json_encode(['wp' => get_bloginfo('version'), 'php' => PHP_VERSION, 'move' => defined('OTAKU_MIGRATION_VERSION') ? OTAKU_MIGRATION_VERSION : null, 'tutor' => defined('TUTOR_VERSION') ? TUTOR_VERSION : null, 'community' => defined('FLUENT_COMMUNITY_PLUGIN_VERSION') ? FLUENT_COMMUNITY_PLUGIN_VERSION : null, 'theme' => get_stylesheet()]);`);
console.log(`Preview at ${base}: WordPress ${site.wp}, PHP ${site.php}, Otaku Migration for Fluent ${site.move} (wordpress.org), Tutor LMS ${site.tutor}, FluentCommunity ${site.community}, theme ${site.theme}`);

await check('the plugins and the AnyPress theme are on', async () => {
    expect(site.move && site.tutor && site.community && site.theme === 'anypress', short(site));
});

await check('the sample school has its course, five lessons and three students at different points', async () => {
    const school = await php(`global $wpdb; echo json_encode([
        'courses' => wp_list_pluck(get_posts(['post_type' => 'courses', 'numberposts' => -1]), 'post_title'),
        'lessons' => count(get_posts(['post_type' => 'lesson', 'numberposts' => -1])),
        'enrolled' => count(get_posts(['post_type' => 'tutor_enrolled', 'post_status' => 'any', 'numberposts' => -1])),
        'emails' => $wpdb->get_col("SELECT user_email FROM {$wpdb->users} WHERE ID > 1 ORDER BY user_email")]);`);
    expect(JSON.stringify(school.courses) === '["Sourdough From Scratch"]' && school.lessons === 5 && school.enrolled === 3, short(school));
    expect(school.emails.every((e) => e.endsWith('@anypress.example')), `sample addresses: ${school.emails.join(', ')}`);
});

await check('opening wp-admin goes nowhere else first (no Tutor LMS setup wizard or welcome page)', async () => {
    const out = await php(`$_GET['page'] = 'otaku-migration-for-fluent'; $_GET['switch'] = 'course'; $GLOBALS['pagenow'] = 'tools.php';
        if (!defined('WP_ADMIN')) { define('WP_ADMIN', true); } require_once ABSPATH . 'wp-admin/includes/admin.php';
        add_filter('wp_redirect', function ($to) { echo json_encode(['redirect' => $to]); exit; }); do_action('admin_init'); echo json_encode(['redirect' => null]);`);
    expect(out.redirect === null, `wp-admin redirects to ${out.redirect}`);
});

await check('the landing page is the Courses switch, with Tutor LMS found', async () => {
    const { hook, html } = await page();
    expect(hook && html.includes('Courses into FluentCommunity') && html.includes('Tutor LMS'), short({ hook, html: html?.slice(0, 400) }));
    expect(['check', 'switch', 'undo'].every((a) => html.includes(`name="act" value="${a}"`)), 'Check, Switch and Undo');
});

await check('Check says the course would come across and changes nothing', async () => {
    const report = (await press('check')).result?.result;
    expect(report?.dry_run === true && report.preflight?.ready === true && report.preflight.sources.tutor.counts.courses === 1, short(report));
    expect(!(await course()).course, 'a course was made');
});

await check('Switch makes the FluentCommunity course with the three students and their progress', async () => {
    const report = (await press('switch')).result?.result;
    expect(report && report.dry_run === false && !report.errors, short(report));
    const made = await course();
    expect(made.course?.title === 'Sourdough From Scratch' && JSON.stringify(made.students) === '["leo","maya","sam"]', short(made));
    expect(made.lessons === 5 && made.done === 9, short(made));
});

await check('Undo takes the course back out', async () => {
    expect((await press('undo')).result?.result?.undo === true, 'undo failed');
    expect(!(await course()).course, 'the course is still there');
});

console.log(`\n${results.length - failed}/${results.length} passed`);
if (SERVE && !failed) {
    console.log(`Serving at ${base}${published.landingPage} (Ctrl+C to stop)`);
} else {
    await cli[Symbol.asyncDispose]?.();
    process.exit(failed ? 1 : 0);
}
