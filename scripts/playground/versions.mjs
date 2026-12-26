// The WordPress every Playground test runs: the version AnyPress stores run. The Update pins workflow
// moves it (.github/pins.json); PLAYGROUND_WP tries another, as the weekly WordPress beta run does.
export const WP = process.env.PLAYGROUND_WP || '7.1.5';
// From wordpress.org: Playground's own download host for a bare version isn't reachable everywhere.
export const WP_ZIP = `https://wordpress.org/wordpress-${WP}.zip`;
// Set only when a run tries another WordPress; tests that otherwise follow a blueprint's own version use it.
export const WP_OVERRIDE = process.env.PLAYGROUND_WP || '';
