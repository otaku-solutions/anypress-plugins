// The WordPress every Playground test runs: the version AnyPress stores run. The Update pins workflow
// moves it (.github/pins.json); PLAYGROUND_WP tries another, as the weekly WordPress beta run does.
export const WP = process.env.PLAYGROUND_WP || '7.1.5';
// From wordpress.org: Playground's own download host for a bare version isn't reachable everywhere.
export const WP_ZIP = `https://wordpress.org/wordpress-${WP}.zip`;
// Set only when a run tries another WordPress; tests that otherwise follow a blueprint's own version use it.
export const WP_OVERRIDE = process.env.PLAYGROUND_WP || '';

// PHP as a store runs it (anypress-api src/provisioner/coolify/compose.ts, phpIni and uploadMb): Playground's own php.ini
// takes 2 GB uploads and has no time limit, so a move or import that only works past a store's limits would pass here.
// Community and everything stores take 512 MB uploads, the other site types (and the shop) 64 MB. Spread storePhp(<site
// type>) into every runCLI. PLAYGROUND_PROFILE=<folder> also turns on Xdebug's profiler and leaves a cachegrind file
// per request in that folder (open it in KCachegrind, QCachegrind or PhpStorm).
const PROFILE = process.env.PLAYGROUND_PROFILE;
export function storePhp(siteType) {
    const upload = ['community', 'everything'].includes(siteType) ? '512M' : '64M';
    return {
        'php-ini': {
            memory_limit: '256M',
            upload_max_filesize: upload,
            post_max_size: upload,
            max_execution_time: '120',
            ...(PROFILE ? { 'xdebug.mode': 'profile', 'xdebug.start_with_request': 'yes', 'xdebug.output_dir': '/profiles', 'xdebug.profiler_output_name': 'cachegrind.out.%t.%R' } : {}),
        },
        ...(PROFILE ? { xdebug: true, 'mount-before-install': [{ hostPath: PROFILE, vfsPath: '/profiles' }] } : {}),
    };
}
