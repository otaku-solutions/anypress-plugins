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

    /** File types a stylesheet may point at that are kept beside it in uploads. */
    private const ASSET_TYPES = ['woff2', 'woff', 'ttf', 'otf', 'eot', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'cur', 'css'];
    private const SVG_NS = 'http://www.w3.org/2000/svg';
    private const XLINK_NS = 'http://www.w3.org/1999/xlink';
    /** Drawing elements: shapes, text, paint servers, clipping, masks and filters. */
    private const SVG_ELEMENTS = ['svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'metadata', 'style', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textPath', 'linearGradient', 'radialGradient', 'stop', 'pattern', 'clipPath', 'mask', 'marker', 'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix', 'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR', 'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting', 'feSpotLight', 'feTile', 'feTurbulence'];

    /**
     * Runs the import. Returns a summary with `ok` false (and why in `log`) when a stylesheet or a picture could not be
     * brought in: a copy without them is not a copy, so no page is built from it.
     */
    public function run(array $read): array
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
        file_put_contents($this->dir . '/read.json', (string) wp_json_encode(['url' => $read['url'] ?? $home['url'] ?? '', 'pages' => $pages])); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the copy's own files in uploads.

        $state = (array) get_option(self::STATE, []);
        $state['ready'] = false; // Until this import has brought everything in.
        update_option(self::STATE, $state, false);
        $css = $this->stylesheets(array_values(array_unique(array_merge(...array_map(static fn ($p) => (array) ($p['css'] ?? []), array_values($pages))))));
        update_option(CopiedSite::LOOK, [
            'css' => $css,
            'bodyClass' => (string) ($home['bodyClass'] ?? ''),
            'htmlClass' => (string) ($home['htmlClass'] ?? ''),
            'htmlStyle' => (string) ($home['htmlStyle'] ?? ''),
            'from' => (string) ($home['url'] ?? ''),
            'imported' => (string) time(),
        ]);
        $all = [];
        foreach ($pages as $p) {
            foreach ((array) ($p['media'] ?? []) as $m) {
                $all[(string) $m['url']] = $m;
            }
        }
        $state['media'] = $this->media($all, (array) ($state['media'] ?? []));
        [$state['forms'], $state['pageForms']] = $this->forms($pages, (array) ($state['forms'] ?? []));
        $forms = array_values($state['forms']);
        $this->analytics($home);
        [$state['menus'], $state['menuLooks'], $state['pageMenus']] = $this->menus($pages, $state['media'], (array) ($state['menus'] ?? []), (array) ($state['menuLooks'] ?? []));
        // Every stylesheet and every picture, or no page is built from it (CopyBuild asks for `ready`).
        $ok = $css && count($css) === $this->stylesheets_wanted && count(array_intersect_key($state['media'], $all)) === count($all);
        $state['ready'] = $ok;
        // The page build runs once for this import: the build screen starts nothing without it (CopyBuild).
        $state['build'] = $ok;
        update_option(self::STATE, $state, false);
        return ['ok' => $ok, 'pages' => count($pages), 'css' => count($css), 'media' => count(array_intersect_key($state['media'], $all)), 'of' => count($all), 'forms' => $forms, 'menus' => $state['menus'], 'log' => $this->log];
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
        return (!is_wp_error($r) && 200 === wp_remote_retrieve_response_code($r)) ? wp_remote_retrieve_body($r) : null;
    }

    /** Each stylesheet copied into uploads, with every file it points at (fonts, pictures) beside it. */
    private function stylesheets(array $urls): array
    {
        $this->stylesheets_wanted = count($urls);
        $css = [];
        foreach ($urls as $i => $url) {
            $body = $this->get((string) $url);
            if (null === $body) {
                $this->log[] = 'Stylesheet missing: ' . $url;
                continue;
            }
            $body = (string) preg_replace_callback('#url\(\s*([\'"]?)([^\'")]+)\1\s*\)#', fn ($m) => $this->asset($m[0], $m[2], (string) $url), $body);
            file_put_contents($this->dir . '/site-' . $i . '.css', $body); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the copy's own files in uploads.
            $css[] = $this->base . '/site-' . $i . '.css';
        }
        return $css;
    }

    private function asset(string $whole, string $ref, string $from): string
    {
        if (str_starts_with($ref, 'data:') || str_starts_with($ref, '#')) {
            return $whole;
        }
        $abs = \WP_Http::make_absolute_url($ref, $from);
        $name = substr(md5($abs), 0, 10) . '-' . sanitize_file_name(basename((string) wp_parse_url($abs, PHP_URL_PATH)));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ASSET_TYPES, true)) {
            // Only fonts, pictures and stylesheets are written into uploads: never a file the server might run or open as a page.
            $this->log[] = 'File left out (not a font, picture or stylesheet): ' . $abs;
            return $whole;
        }
        if (!file_exists($this->dir . '/assets/' . $name)) {
            $file = $this->get($abs);
            if (null === $file) {
                $this->log[] = 'File missing: ' . $abs;
                return $whole;
            }
            if (!self::asset_is($ext, $file)) {
                $this->log[] = 'File left out (not the font, picture or stylesheet its name says): ' . $abs;
                return $whole;
            }
            file_put_contents($this->dir . '/assets/' . $name, $file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the copy's own files in uploads.
        }
        return 'url(' . $this->base . '/assets/' . $name . ')';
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
        if (!$loaded || !$doc->documentElement || 'svg' !== $doc->documentElement->localName) {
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
                if (!in_array((string) $at->namespaceURI, ['', self::XLINK_NS, 'http://www.w3.org/XML/1998/namespace'], true) || str_starts_with(strtolower($at->localName), 'on')) {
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

    /** CSS in a drawing that loads nothing from outside it: no @import and url() only to the drawing's own parts. */
    private static function plain_css(string $css): bool
    {
        return !preg_match('/@import|javascript:|url\(\s*[\'"]?\s*(?!#)/i', $css);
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
            return [[], []];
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
        $ids = [];
        $per = [];
        foreach ($found as $f) {
            if (!isset($ids[$sig($f)])) {
                // The same form as last time is written into the same Fluent Forms form, keeping its entries.
                $ids[$sig($f)] = (new CopyForm())->make($f, count($ids) + 1, $box[$sig($f)] ?? '', (int) ($old[$sig($f)] ?? 0));
            }
            $per[$f['page']][] = $ids[$sig($f)];
        }
        // A form the website no longer has goes, unless people have sent it: then it stays with their entries.
        foreach (array_diff(array_map('intval', $old), $ids) as $gone) {
            if (0 === \FluentForm\App\Models\Submission::where('form_id', $gone)->count()) {
                \FluentForm\App\Models\FormMeta::where('form_id', $gone)->delete();
                \FluentForm\App\Models\Form::where('id', $gone)->delete();
            }
        }
        if ($box) {
            CopyForm::turnstile_test_keys((string) reset($box));
        }
        return [$ids, $per];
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
    private function menus(array $pages, array $media, array $ids, array $looks): array
    {
        $titles = ['desktop' => __('Main menu', 'anypress-client'), 'phone' => __('Phone menu', 'anypress-client')];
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
            if (!$groups) {
                continue;
            }
            // Most pages first; on a tie, a look the home page doesn't use (the home page is the one drawn over a photo).
            uasort($groups, static fn ($a, $b) => (count($b) - count($a)) ?: ((int) in_array('home', $a, true) - (int) in_array('home', $b, true)));
            $n = 0;
            $before = array_map('intval', (array) ($looks[$which] ?? []));
            $taken = [];
            foreach ($groups as $sig => $keys) {
                $items = (array) $pages[$keys[0]]['menus'][$which]['items'];
                $post = ['post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_title' => $n ? sprintf('%1$s (%2$d)', $title, $n + 1) : $title, 'post_content' => serialize_blocks(CopyMenuItems::blocks($items, $media))];
                // Each look keeps its own menu post; the main menu's post only if no other look holds it.
                $old = (int) ($before[$sig] ?? 0);
                if (!$old && !$n && !in_array((int) ($ids[$which] ?? 0), $before, true)) {
                    $old = (int) ($ids[$which] ?? 0);
                }
                if ($old && !in_array($old, $taken, true) && get_post($old)) {
                    $post['ID'] = $old;
                }
                $id = (int) wp_insert_post(wp_slash($post));
                $taken[] = $id;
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
