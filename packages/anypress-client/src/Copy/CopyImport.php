<?php

namespace AnyPressClient\Copy;

/**
 * "A copy of my website", step 1 of 3: takes a read of another website (each page's blocks, stylesheets, pictures,
 * forms and menus, made by the AnyPress API's reader) and brings in everything the pages need: the site's stylesheets
 * and the files they use into uploads, every picture, video, drawing and animation into the Media Library, each form
 * as a Fluent Forms form, the site's visit counting as a FluentSnippets snippet, and its menus as WordPress menus.
 * Step 2 (CopyBuild) makes the pages in the editor; step 3 (CopyFinish) gives them their addresses and links.
 *
 * A read is `['url' => ..., 'pages' => [key => page]]`: key `home` is the home page, `programs__ai` is /programs/ai.
 * A read may also bring its own copies of the website's files (`'files' => ['base' => ..., 'map' => [address => name]]`,
 * kept by the AnyPress API for demos that run in a visitor's browser, which can't download them from the website): a
 * file in the map is taken from `base` . name instead of the website.
 */
class CopyImport
{
    /** Where a copy keeps what the next steps need: media map, form ids per page, menu ids, page ids. */
    public const STATE = 'anypress_copied_site_state';
    /** The read itself, in uploads, for the page build. */
    private const FOLDER = 'anypress-copied-site';
    /** Seconds between two downloads from the copied website, so a copy is one polite visit, never a flood. */
    private const PACE = 0.5;

    private array $log = [];
    private string $dir = '';
    private string $base = '';
    private string $host = '';
    private float $last = 0.0;
    /** The read's own copies of the website's files: address => name under $kept_base. */
    private array $kept = [];
    private string $kept_base = '';
    private int $stylesheets_wanted = 0;
    /** Files a stylesheet uses that could not be downloaded for a reason other than the website not having them. */
    private int $asset_failures = 0;
    /** The HTTP status of the last download (0: it never got an answer). */
    private int $last_status = 0;
    /** Stylesheets being copied, so one that imports itself (or a loop of them) ends. */
    private array $open_css = [];
    /** This import's own look folder, where its stylesheets and the ones they import are written. */
    private string $stage = '';
    /** Stylesheets this import has already copied: address => their copy's address (each is downloaded once per import). */
    private array $done_css = [];

    /** File types a stylesheet may point at that are kept beside it in uploads. */
    private const ASSET_TYPES = ['woff2', 'woff', 'ttf', 'otf', 'eot', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'cur', 'css'];
    private const SVG_NS = 'http://www.w3.org/2000/svg';
    private const XLINK_NS = 'http://www.w3.org/1999/xlink';
    /** Drawing elements: shapes, text, paint servers, clipping, masks and filters. */
    private const SVG_ELEMENTS = ['svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'metadata', 'style', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textPath', 'linearGradient', 'radialGradient', 'stop', 'pattern', 'clipPath', 'mask', 'marker', 'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix', 'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR', 'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting', 'feSpotLight', 'feTile', 'feTurbulence'];

    /** Drawing attributes: geometry, presentation, text, paint servers, filters, masks and markers (no events, no scripts). */
    private const SVG_ATTRIBUTES = ['id', 'class', 'style', 'lang', 'tabindex', 'role', 'focusable', 'version', 'baseProfile', 'viewBox', 'preserveAspectRatio', 'width', 'height', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr', 'd', 'points', 'pathLength', 'transform', 'href', 'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'opacity', 'color', 'display', 'visibility', 'overflow', 'clip-path', 'clip-rule', 'clipPathUnits', 'mask', 'maskUnits', 'maskContentUnits', 'mask-type', 'filter', 'filterUnits', 'primitiveUnits', 'gradientUnits', 'gradientTransform', 'spreadMethod', 'offset', 'stop-color', 'stop-opacity', 'patternUnits', 'patternContentUnits', 'patternTransform', 'marker-start', 'marker-mid', 'marker-end', 'markerWidth', 'markerHeight', 'markerUnits', 'refX', 'refY', 'orient', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant', 'font-stretch', 'letter-spacing', 'word-spacing', 'text-anchor', 'text-decoration', 'dominant-baseline', 'alignment-baseline', 'baseline-shift', 'writing-mode', 'direction', 'unicode-bidi', 'dx', 'dy', 'rotate', 'textLength', 'lengthAdjust', 'startOffset', 'method', 'spacing', 'side', 'in', 'in2', 'result', 'mode', 'operator', 'k1', 'k2', 'k3', 'k4', 'stdDeviation', 'edgeMode', 'values', 'type', 'tableValues', 'slope', 'intercept', 'amplitude', 'exponent', 'radius', 'scale', 'xChannelSelector', 'yChannelSelector', 'baseFrequency', 'numOctaves', 'seed', 'stitchTiles', 'flood-color', 'flood-opacity', 'lighting-color', 'surfaceScale', 'diffuseConstant', 'specularConstant', 'specularExponent', 'kernelMatrix', 'kernelUnitLength', 'order', 'divisor', 'bias', 'targetX', 'targetY', 'preserveAlpha', 'azimuth', 'elevation', 'z', 'pointsAtX', 'pointsAtY', 'pointsAtZ', 'limitingConeAngle', 'color-interpolation', 'color-interpolation-filters', 'color-rendering', 'shape-rendering', 'text-rendering', 'image-rendering', 'vector-effect', 'paint-order', 'mix-blend-mode', 'isolation', 'transform-origin', 'transform-box', 'requiredExtensions', 'systemLanguage', 'media', 'title'];

    /**
     * Runs the import. Returns a summary with `ok` false (and why in `log`) when a stylesheet or a picture could not be
     * brought in: a copy without them is not a copy, so no page is built from it. A complete import hands out the link
     * that builds its pages (`build`), with `$token` in it when the caller chose one (a demo knows its link in advance).
     */
    public function run(array $read, string $token = ''): array
    {
        // A whole website's files take minutes to bring in, paced for its server: no time limit, as WordPress's importer.
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $pages = array_filter((array) ($read['pages'] ?? []), 'is_array');
        if (!$pages) {
            return ['ok' => false, 'log' => ['The read has no pages.']];
        }
        $home = $pages['home'] ?? reset($pages);
        $this->host = (string) wp_parse_url((string) ($read['url'] ?? $home['url'] ?? ''), PHP_URL_HOST);
        $this->keep((array) ($read['files'] ?? []));
        $up = wp_upload_dir();
        $this->dir = $up['basedir'] . '/' . self::FOLDER;
        $this->base = $up['baseurl'] . '/' . self::FOLDER;
        wp_mkdir_p($this->dir . '/assets');
        // Nothing is built from this import until it has brought everything in: not ready before its read is written.
        $state = (array) get_option(self::STATE, []);
        $state['ready'] = false;
        $state['build'] = '';
        update_option(self::STATE, $state, false);
        file_put_contents($this->dir . '/read.json', (string) wp_json_encode(['url' => $read['url'] ?? $home['url'] ?? '', 'pages' => $pages])); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the copy's own files in uploads.

        // The stylesheets, and the ones they import, go into a folder of their own: the live copy keeps its look until
        // this import is complete.
        $this->stage = 'look-' . wp_generate_password(12, false);
        $this->done_css = [];
        $css = $this->stylesheets(array_values(array_unique(array_merge(...array_map(static fn ($p) => (array) ($p['css'] ?? []), array_values($pages))))));
        $all = [];
        foreach ($pages as $p) {
            foreach ((array) ($p['media'] ?? []) as $m) {
                $all[(string) $m['url']] = $m;
            }
        }
        $state['media'] = $this->media($all, (array) ($state['media'] ?? []));
        [$forms_by_sig, $page_forms, $gone] = $this->forms($pages, (array) ($state['forms'] ?? []));
        $this->analytics($home);
        // New menu posts: the published pages keep using the menus they have until this import's pages are built.
        $menus = $this->menus($pages, $state['media']);
        // Every stylesheet, every file they use and every picture, or no page is built from it (CopyBuild asks for `ready`).
        $ok = $css && count($css) === $this->stylesheets_wanted && 0 === $this->asset_failures && count(array_intersect_key($state['media'], $all)) === count($all);
        $state = $this->commit($ok, $token, ['home' => $home, 'css' => $css, 'media' => $state['media'], 'forms' => $forms_by_sig, 'pageForms' => $page_forms, 'gone' => $gone], $menus);
        $result = ['ok' => !empty($state['ready']), 'pages' => count($pages), 'css' => count($css), 'media' => count(array_intersect_key($state['media'], $all)), 'of' => count($all), 'forms' => array_values($forms_by_sig), 'menus' => $menus[0], 'log' => $this->log];
        if ($result['ok']) {
            $result['build'] = CopyBuild::link($state['build']);
        }
        return $result;
    }

    /**
     * This import's look and results into the copy's state, while no finish runs (CopyBuild::locked). A complete import
     * arms its build; the menus and forms the published pages use stay until its pages are built (CopyBuild::finish_once
     * retires them). An incomplete one removes its new look and menus and no form: the pages keep what the last complete
     * import made.
     */
    private function commit(bool $ok, string $token, array $made, array $menus): array
    {
        $state = CopyBuild::locked(function () use ($ok, $token, $made, $menus) {
            $ok = $ok && $this->look($made['home'], $made['css']);
            $state = (array) get_option(self::STATE, []);
            $state['media'] = $made['media'];
            $state['forms'] = $ok ? $made['forms'] : $made['forms'] + (array) ($state['forms'] ?? []);
            $state['ready'] = $ok;
            $state['build'] = $ok ? self::token($token) : '';
            if ($ok) {
                $state['retire'] = array_values(array_unique(array_merge((array) ($state['retire'] ?? []), self::menu_posts($state))));
                $state['gone'] = array_values(array_unique(array_merge((array) ($state['gone'] ?? []), $made['gone'])));
                [$state['menus'], $state['menuLooks'], $state['pageMenus']] = $menus;
                $state['pageForms'] = $made['pageForms'];
                $state['saved'] = [];
                $state['checks'] = [];
            }
            update_option(self::STATE, $state, false);
            return $state;
        }, MINUTE_IN_SECONDS);
        if (null === $state) {
            $this->log[] = 'The copy was being finished at the same time: import again.';
            $state = ['ready' => false, 'build' => '', 'media' => $made['media']];
        }
        if (empty($state['ready'])) {
            $this->drop_folder($this->stage);
            self::remove_menus(self::menu_posts(['menuLooks' => $menus[1]]));
        }
        return $state;
    }

    /** Every menu post a copy's state holds (the main menus and each look's). */
    private static function menu_posts(array $state): array
    {
        $ids = array_values((array) ($state['menus'] ?? []));
        foreach ((array) ($state['menuLooks'] ?? []) as $looks) {
            $ids = array_merge($ids, array_values((array) $looks));
        }
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    private static function remove_menus(array $ids): void
    {
        foreach ($ids as $id) {
            if ('wp_navigation' === get_post_type($id)) {
                wp_delete_post($id, true);
            }
        }
    }

    /**
     * Once an import's pages are built and finished: the menus and forms the pages used before go (menus to the bin,
     * forms only when nobody sent them). Returns the state without them and what was done.
     */
    public static function retire(array $state): array
    {
        foreach (array_diff(array_map('intval', (array) ($state['retire'] ?? [])), self::menu_posts($state)) as $id) {
            if ('wp_navigation' === get_post_type($id)) {
                wp_trash_post($id);
            }
        }
        $log = self::drop_forms(array_diff(array_map('intval', (array) ($state['gone'] ?? [])), array_map('intval', (array) ($state['forms'] ?? []))));
        $state['retire'] = [];
        $state['gone'] = [];
        return [$state, $log];
    }

    /** The build link's token: the one the caller chose (letters and digits, 16 to 64), or a new one. */
    private static function token(string $token): string
    {
        return preg_match('/^[A-Za-z0-9]{16,64}$/', $token) ? $token : wp_generate_password(32, false);
    }

    /**
     * The new look goes live: the staged stylesheets, then the last look's folder is removed, only once the saved look
     * names the new folder (a failed write leaves the live look, and its files, as they were).
     */
    private function look(array $home, array $css): bool
    {
        $before = (string) (CopiedSite::look()['stage'] ?? '');
        update_option(CopiedSite::LOOK, [
            'css' => $css,
            'stage' => $this->stage,
            'bodyClass' => (string) ($home['bodyClass'] ?? ''),
            'htmlClass' => (string) ($home['htmlClass'] ?? ''),
            'htmlStyle' => (string) ($home['htmlStyle'] ?? ''),
            'from' => (string) ($home['url'] ?? ''),
            'imported' => (string) time(),
        ]);
        if ((string) (CopiedSite::look()['stage'] ?? '') !== $this->stage) {
            $this->log[] = 'The new look could not be saved: the copy keeps its current look.';
            return false;
        }
        if ('' !== $before && $before !== $this->stage) {
            $this->drop_folder($before);
        }
        return true;
    }

    /** Removes one staged look's folder (its stylesheets and the ones they import; the fonts and pictures are shared). */
    private function drop_folder(string $stage): void
    {
        if (!preg_match('/^look-[A-Za-z0-9]{12}$/', $stage) || !is_dir($this->dir . '/' . $stage)) {
            return;
        }
        foreach ((array) glob($this->dir . '/' . $stage . '/*.css') as $file) {
            wp_delete_file((string) $file);
        }
        rmdir($this->dir . '/' . $stage); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the copy's own empty folder in uploads.
    }

    /** The read saved by the last import, for the page build. */
    public static function saved(): array
    {
        $file = wp_upload_dir()['basedir'] . '/' . self::FOLDER . '/read.json';
        return is_readable($file) ? (array) json_decode((string) file_get_contents($file), true) : []; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file in this site's uploads.
    }

    /** Takes the read's own copies of the website's files: names only as the API makes them. */
    private function keep(array $files): void
    {
        $base = (string) ($files['base'] ?? '');
        // Fetched like the website's own files (wp_safe_remote_get), so never from a private address on a real store.
        if (!preg_match('#^https?://#', $base)) {
            return;
        }
        $this->kept_base = trailingslashit($base);
        foreach ((array) ($files['map'] ?? []) as $url => $name) {
            if (is_string($name) && preg_match('/^copy-[0-9a-f]{16}\.[a-z0-9]{2,5}$/', $name)) {
                $this->kept[(string) $url] = $name;
            }
        }
    }

    /** A file from the copied website (or anywhere it points), paced for the copied website's own server. */
    private function get(string $url): ?string
    {
        if (isset($this->kept[$url])) {
            $r = wp_safe_remote_get($this->kept_base . $this->kept[$url], ['timeout' => 60]);
            if (!is_wp_error($r) && 200 === wp_remote_retrieve_response_code($r)) {
                return wp_remote_retrieve_body($r);
            }
            $this->log[] = 'Kept copy missing, taken from the website: ' . $url;
        }
        if ('' !== $this->host && wp_parse_url($url, PHP_URL_HOST) === $this->host) {
            /** Seconds between two downloads from the copied website (a test serving the files itself sets 0). */
            $wait = $this->last + (float) apply_filters('anypress_copied_site_pace', self::PACE, $url) - microtime(true);
            if ($wait > 0) {
                usleep((int) ($wait * 1000000));
            }
            $this->last = microtime(true);
        }
        $r = wp_safe_remote_get($url, ['timeout' => 60]);
        $this->last_status = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r);
        return 200 === $this->last_status ? wp_remote_retrieve_body($r) : null;
    }

    /** Each stylesheet copied into this import's own folder, with every file it points at (fonts, pictures) beside it. */
    private function stylesheets(array $urls): array
    {
        $stage = $this->stage;
        $this->stylesheets_wanted = count($urls);
        wp_mkdir_p($this->dir . '/' . $stage);
        $css = [];
        foreach ($urls as $i => $url) {
            $body = $this->get((string) $url);
            if (null === $body) {
                $this->log[] = 'Stylesheet missing: ' . $url;
                continue;
            }
            $this->open_css = [(string) $url => true];
            file_put_contents($this->dir . '/' . $stage . '/site-' . $i . '.css', $this->rewrite_css($body, (string) $url)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the copy's own files in uploads.
            $css[] = $this->base . '/' . $stage . '/site-' . $i . '.css';
        }
        return $css;
    }

    /** A stylesheet with the files it uses (imported stylesheets, fonts, pictures) moved to their copies in uploads. */
    private function rewrite_css(string $body, string $from): string
    {
        // `@import "x.css"` is `@import url("x.css")`: one form to copy.
        $body = (string) preg_replace('#@import\s+([\'"])([^\'"]+)\1#i', '@import url($1$2$1)', $body);
        return (string) preg_replace_callback('#url\(\s*([\'"]?)([^\'")]+)\1\s*\)#', fn ($m) => $this->asset($m[0], trim($m[2]), $from), $body);
    }

    private function asset(string $whole, string $ref, string $from): string
    {
        if (str_starts_with($ref, 'data:') || str_starts_with($ref, '#')) {
            return $whole;
        }
        $abs = \WP_Http::make_absolute_url($ref, $from);
        $name = substr(md5($abs), 0, 10) . '-' . sanitize_file_name(basename((string) wp_parse_url($abs, PHP_URL_PATH)));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($this->left_out($abs, $ext)) {
            return $whole;
        }
        $copy = $this->done_css[$abs] ?? $this->kept_asset($name, $ext);
        if ('' !== $copy) {
            return 'url(' . $copy . ')';
        }
        $file = $this->get($abs);
        if (null === $file) {
            $this->missing($abs);
            return $whole;
        }
        // A file without an extension is named by what it is; one that is none of the kept types stays out.
        $ext = '' !== $ext ? $ext : self::sniff($file);
        if ('' === $ext || !self::asset_is($ext, $file)) {
            $this->log[] = 'File left out (not the font, picture or stylesheet its name says): ' . $abs;
            return $whole;
        }
        $name .= str_ends_with($name, '.' . $ext) ? '' : '.' . $ext;
        if ('css' === $ext) {
            return 'url(' . $this->imported_css($abs, $name, $file) . ')';
        }
        file_put_contents($this->dir . '/assets/' . $name, $file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the copy's own files in uploads.
        return 'url(' . $this->base . '/assets/' . $name . ')';
    }

    /** Only fonts, pictures and stylesheets are written into uploads, and a stylesheet importing itself is left as it is. */
    private function left_out(string $abs, string $ext): bool
    {
        if ('' !== $ext && !in_array($ext, self::ASSET_TYPES, true)) {
            // Never a file the server might run or open as a page.
            $this->log[] = 'File left out (not a font, picture or stylesheet): ' . $abs;
            return true;
        }
        if (isset($this->open_css[$abs])) {
            $this->log[] = 'Stylesheet imports itself, left as it is: ' . $abs;
            return true;
        }
        return false;
    }

    /**
     * A stylesheet another one imports, copied into this import's look folder (so a failed import leaves the live
     * look's as they were), once per import however many sheets import it.
     */
    private function imported_css(string $abs, string $name, string $body): string
    {
        $this->open_css[$abs] = true;
        $body = $this->rewrite_css($body, $abs);
        unset($this->open_css[$abs]);
        file_put_contents($this->dir . '/' . $this->stage . '/' . $name, $body); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the copy's own files in uploads.
        $this->done_css[$abs] = $this->base . '/' . $this->stage . '/' . $name;
        return $this->done_css[$abs];
    }

    /**
     * The address of a font or picture already brought in by an earlier stylesheet ('' for none, and for stylesheets:
     * they are copied again by each import, as what they import may change).
     */
    private function kept_asset(string $name, string $ext): string
    {
        if ('css' === $ext) {
            return '';
        }
        $types = '' !== $ext ? [''] : array_map(static fn ($t) => '.' . $t, array_diff(self::ASSET_TYPES, ['css']));
        foreach ($types as $type) {
            if (file_exists($this->dir . '/assets/' . $name . $type)) {
                return $this->base . '/assets/' . $name . $type;
            }
        }
        return '';
    }

    /**
     * A file that could not be downloaded: the website not having it (404, 410, and other refusals of the page itself)
     * is logged, as the live site shows the same gap; no answer, a timeout, a server error or too many requests mean
     * the copy is incomplete.
     */
    private function missing(string $abs): void
    {
        $gap = $this->last_status >= 400 && $this->last_status < 500 && 429 !== $this->last_status;
        $this->log[] = ($gap ? 'File missing on the website (' . $this->last_status . '): ' : 'File not downloaded (' . ($this->last_status ?: 'no answer') . '): ') . $abs;
        $this->asset_failures += $gap ? 0 : 1;
    }

    /** The kept type a file without an extension is: a font or a picture by its content ('' for anything else). */
    public static function sniff(string $body): string
    {
        $magic = ['wOF2' => 'woff2', 'wOFF' => 'woff', 'OTTO' => 'otf', "\x00\x01\x00\x00" => 'ttf', 'true' => 'ttf'];
        if (isset($magic[substr($body, 0, 4)])) {
            return $magic[substr($body, 0, 4)];
        }
        $type = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
        $images = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif', 'image/vnd.microsoft.icon' => 'ico', 'image/x-icon' => 'ico'];
        if (isset($images[$type])) {
            return $images[$type];
        }
        if ('LP' === substr($body, 34, 2)) {
            return 'eot'; // An Embedded OpenType font's header says "LP" at byte 34.
        }
        return str_contains(substr(ltrim($body), 0, 512), '<svg') ? 'svg' : '';
    }

    /** Whether a file a stylesheet points at is what its type says: a font's signature, a picture, a plain drawing or plain CSS. */
    public static function asset_is(string $ext, string $body): bool
    {
        $fonts = ['woff2' => ['wOF2'], 'woff' => ['wOFF'], 'ttf' => ["\x00\x01\x00\x00", 'true'], 'otf' => ['OTTO', "\x00\x01\x00\x00"]];
        if (isset($fonts[$ext])) {
            return in_array(substr($body, 0, 4), $fonts[$ext], true);
        }
        if ('svg' === $ext) {
            return self::plain_svg($body);
        }
        if ('css' === $ext) {
            return !str_contains(strtolower($body), '<?php');
        }
        if ('eot' === $ext) {
            // An Embedded OpenType font: its header says "LP" at byte 34.
            return 'LP' === substr($body, 34, 2);
        }
        $type = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
        return str_starts_with($type, 'image/') && 'image/svg+xml' !== $type;
    }

    /**
     * Whether an SVG is a plain drawing: parsed as XML, every element a drawing element in the SVG namespace, every
     * attribute a plain one (no events, links only inside the drawing, styles without outside files).
     */
    public static function plain_svg(string $svg): bool
    {
        if (!str_contains($svg, '<svg') || preg_match('/<!(DOCTYPE|ENTITY)/i', $svg)) {
            return false;
        }
        $doc = new \DOMDocument();
        $was = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($was);
        // No doctype once decoded (a UTF-16 file hides `<!DOCTYPE` from the check on its bytes): its entities could hold script.
        if (!$loaded || null !== $doc->doctype || !$doc->documentElement || 'svg' !== $doc->documentElement->localName) {
            return false;
        }
        // No processing instruction (an xml-stylesheet loads a stylesheet from anywhere); the XML declaration isn't one.
        if ((new \DOMXPath($doc))->query('//processing-instruction()')->length) {
            return false;
        }
        foreach ($doc->getElementsByTagName('*') as $el) {
            if (self::SVG_NS !== $el->namespaceURI || !in_array($el->localName, self::SVG_ELEMENTS, true)) {
                return false;
            }
            if ('style' === $el->localName && !self::plain_css($el->textContent)) {
                return false;
            }
            foreach ($el->attributes as $at) {
                if (!self::svg_attribute($at)) {
                    return false;
                }
                if ('href' === $at->localName && !str_starts_with(trim($at->value), '#')) {
                    return false;
                }
                if (!self::plain_css($at->value)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** A drawing's attribute: one of the drawing attributes, in no namespace, or xlink's href and title, or xml's. */
    private static function svg_attribute(\DOMAttr $at): bool
    {
        $ns = (string) $at->namespaceURI;
        if ('' === $ns) {
            return in_array($at->localName, self::SVG_ATTRIBUTES, true) || (bool) preg_match('/^(aria-[a-z]+|data-[a-z0-9-]+)$/', $at->localName);
        }
        if (self::XLINK_NS === $ns) {
            return in_array($at->localName, ['href', 'title'], true);
        }
        return 'http://www.w3.org/XML/1998/namespace' === $ns && in_array($at->localName, ['space', 'lang'], true);
    }

    /** CSS in a drawing that loads nothing from outside it: no @import and url() only to the drawing's own parts. */
    private static function plain_css(string $css): bool
    {
        // Possessive: the space and quote before the address are never given back, so `url( '#g')` is checked at `#`.
        return !preg_match('/@import|javascript:|url\(\s*+[\'"]?+\s*+(?!#)/i', $css);
    }

    /** The original file behind a resized copy from Next.js's picture route (/_next/image?url=...). */
    public static function original(string $url): string
    {
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $q);
        if (str_contains((string) wp_parse_url($url, PHP_URL_PATH), '/_next/image') && !empty($q['url']) && is_string($q['url'])) {
            return \WP_Http::make_absolute_url($q['url'], $url);
        }
        return $url;
    }

    /** Each file once, into the Media Library: old address => ['id', 'url']. */
    private function media(array $all, array $map): array
    {
        $types = static function ($mimes) {
            return $mimes + ['svg' => 'image/svg+xml', 'json' => 'application/json', 'ico' => 'image/x-icon'];
        };
        $check = static function ($data, $file, $filename) {
            $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
            $type = ['svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'json' => 'application/json'][$ext] ?? null;
            return $type ? ['ext' => $ext, 'type' => $type, 'proper_filename' => false] : $data;
        };
        // Only while the copy's own files go in: drawings were checked as plain above, animations are the player's.
        add_filter('upload_mimes', $types);
        add_filter('wp_check_filetype_and_ext', $check, 10, 3);
        foreach ($all as $url => $m) {
            if (isset($map[$url]) && wp_get_attachment_url((int) $map[$url]['id']) === $map[$url]['url']) {
                continue;
            }
            unset($map[$url]);
            $added = $this->add_media((string) $url, $m);
            if ($added) {
                $map[$url] = $added;
            }
        }
        remove_filter('upload_mimes', $types);
        remove_filter('wp_check_filetype_and_ext', $check, 10);
        return $map;
    }

    private function add_media(string $url, array $m): ?array
    {
        $fetch = self::original($url);
        if ('svg' === ($m['kind'] ?? '') && isset($m['svg'])) {
            $body = (string) $m['svg'];
            $name = 'drawing-' . substr(md5($body), 0, 8) . '.svg';
        } else {
            $body = $this->get($fetch);
            $name = sanitize_file_name(basename((string) wp_parse_url($fetch, PHP_URL_PATH)));
        }
        if (null === $body) {
            $this->log[] = 'Picture or video missing: ' . $url;
            return null;
        }
        if (!pathinfo($name, PATHINFO_EXTENSION)) {
            // A file served without an extension (a made-up sharing picture): named by what it is.
            $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'][(new \finfo(FILEINFO_MIME_TYPE))->buffer($body)] ?? '';
            $name .= $ext ? '.' . $ext : '';
        }
        if (str_ends_with(strtolower($name), '.svg') && !self::plain_svg($body)) {
            $this->log[] = 'Drawing left out (not a plain drawing): ' . $url;
            return null;
        }
        $tmp = wp_tempnam($name);
        file_put_contents($tmp, $body); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the copy's own files in uploads.
        $id = media_handle_sideload(['name' => $name, 'tmp_name' => $tmp], 0, null, ['meta_input' => ['_anypress_copied_from' => $url]]);
        if (is_wp_error($id)) {
            $this->log[] = 'Picture or video refused: ' . $url . ': ' . $id->get_error_message();
            wp_delete_file($tmp);
            return null;
        }
        return ['id' => (int) $id, 'url' => (string) wp_get_attachment_url($id)];
    }

    /**
     * Each form once, as a Fluent Forms form with the copied fields, button and classes (the same form on several pages,
     * like a footer sign-up, is one form). Returns [form ids, form ids per page in page order].
     */
    private function forms(array $pages, array $old): array
    {
        if (!class_exists('\FluentForm\App\Services\Form\FormService')) {
            return [[], [], []];
        }
        $found = [];
        foreach ($pages as $key => $p) {
            self::find_forms((array) ($p['blocks'] ?? []), (string) $key, $found);
        }
        $sig = static fn (array $f): string => md5((string) wp_json_encode([$f['fields'] ?? [], $f['submit'] ?? []]));
        // Turnstile's box shows only once Cloudflare's script has run, so one page's read can miss it: the same form has
        // the box when any page's read found it, in the theme (dark or light) a read saw.
        $box = [];
        foreach ($found as $f) {
            $theme = in_array($f['turnstileTheme'] ?? '', ['dark', 'light'], true) ? $f['turnstileTheme'] : '';
            if (!empty($f['turnstile']) || $theme) {
                $box[$sig($f)] = $theme ?: ($box[$sig($f)] ?? 'auto');
            }
        }
        if ($box && !CopyForm::turnstile((string) reset($box))) {
            $this->log[] = "Cloudflare's check box left off the forms: add the site's own Turnstile keys in Fluent Forms, then import again.";
            $box = [];
        }
        $ids = [];
        $per = [];
        foreach ($found as $f) {
            if (!isset($ids[$sig($f)])) {
                // The same form as last time is written into the same Fluent Forms form, keeping its entries.
                $ids[$sig($f)] = (new CopyForm())->make($f, count($ids) + 1, $box[$sig($f)] ?? '', (int) ($old[$sig($f)] ?? 0));
            }
            $per[$f['page']][] = $ids[$sig($f)];
        }
        // Forms the website no longer has: removed only once this import's pages are built (retire).
        return [$ids, $per, array_values(array_diff(array_map('intval', $old), array_map('intval', $ids)))];
    }

    /**
     * A form the website no longer has goes, unless people have sent it: then it stays, with their entries (a replacing
     * form has other fields, so its entries are not moved into it). Returns what was kept.
     */
    private static function drop_forms(array $gone): array
    {
        $log = [];
        if (!class_exists('\FluentForm\App\Models\Form')) {
            return $log;
        }
        foreach (array_unique(array_filter($gone)) as $id) {
            if (0 === \FluentForm\App\Models\Submission::where('form_id', $id)->count()) {
                \FluentForm\App\Models\FormMeta::where('form_id', $id)->delete();
                \FluentForm\App\Models\Form::where('id', $id)->delete();
            } elseif (\FluentForm\App\Models\Form::find($id)) {
                $log[] = 'Form ' . $id . ' is no longer on the website; it stays in Fluent Forms with its entries.';
            }
        }
        return $log;
    }

    private static function find_forms(array $blocks, string $key, array &$found): void
    {
        foreach ($blocks as $b) {
            if ('fluentfom/guten-block' === ($b['name'] ?? '') && is_array($b['form'] ?? null)) {
                $found[] = ['page' => $key] + $b['form'];
            }
            self::find_forms((array) ($b['inner'] ?? []), $key, $found);
        }
    }

    /** The copied site's visit counting (Matomo, Google...), as a FluentSnippets snippet in the page head, once. */
    private function analytics(array $home): void
    {
        if (empty($home['analytics']) || !class_exists('\FluentSnippets\App\Model\Snippet') || get_option('anypress_copied_site_analytics')) {
            return;
        }
        $made = (new \FluentSnippets\App\Model\Snippet())->createSnippet(implode("\n\n", array_map('strval', (array) $home['analytics'])) . "\n", [
            'name' => __('Visit counting from the copied website', 'anypress-client'),
            /* translators: %s: the copied website's address. */
            'description' => sprintf(__('Copied from %s.', 'anypress-client'), (string) ($home['url'] ?? '')),
            'type' => 'js',
            'status' => 'published',
            'run_at' => 'wp_head',
            'group' => __('Copied website', 'anypress-client'),
        ]);
        if (is_string($made)) {
            \FluentSnippets\App\Helpers\Helper::cacheSnippetIndex();
            update_option('anypress_copied_site_analytics', $made, false);
        } else {
            $this->log[] = 'Visit counting not saved.';
        }
    }

    /**
     * The copied menus as WordPress menus (wp_navigation), each item with the copied site's classes. A site can draw
     * its menu differently on some pages (light words over the home page's photo, dark words elsewhere): the look most
     * pages use is the main menu, and each other look is a menu of its own, used only by its pages.
     *
     * @return array{0: array<string, int>, 1: array<string, array<string, int>>, 2: array<string, array<string, int>>}
     *   The main menus, every look's menu by its fingerprint, and the pages that use another look.
     */
    private function menus(array $pages, array $media): array
    {
        $titles = ['desktop' => __('Main menu', 'anypress-client'), 'phone' => __('Phone menu', 'anypress-client')];
        $ids = [];
        $pageMenus = [];
        $kept = [];
        foreach ($titles as $which => $title) {
            $groups = [];
            foreach ($pages as $key => $page) {
                $items = (array) ($page['menus'][$which]['items'] ?? []);
                if ($items) {
                    $groups[md5((string) wp_json_encode($items))][] = (string) $key;
                }
            }
            // Most pages first; on a tie, a look the home page doesn't use (the home page is the one drawn over a photo).
            uasort($groups, static fn ($a, $b) => (count($b) - count($a)) ?: ((int) in_array('home', $a, true) - (int) in_array('home', $b, true)));
            $n = 0;
            foreach ($groups as $sig => $keys) {
                $items = (array) $pages[$keys[0]]['menus'][$which]['items'];
                // A new post for each look: the menus the published pages use are left as they are until the build.
                $id = (int) wp_insert_post(wp_slash(['post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_title' => $n ? sprintf('%1$s (%2$d)', $title, $n + 1) : $title, 'post_content' => serialize_blocks(CopyMenuItems::blocks($items, $media))]));
                $kept[$which][$sig] = $id;
                if ($n) {
                    foreach ($keys as $key) {
                        $pageMenus[$key][$which] = $id;
                    }
                } else {
                    $ids[$which] = $id;
                }
                $n++;
            }
        }
        return [$ids, $kept, $pageMenus];
    }
}
