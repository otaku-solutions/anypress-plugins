<?php

namespace AnyPressClient\Api;

use WP_Error;
use WP_REST_Request;

/**
 * What search engines read besides the pages themselves, kept in Rank Math (on in every store) so owners see and
 * change it under Rank Math > General Settings: the site checks Google Search Console, Bing Webmaster Tools and
 * others put on the home page, and each page's search title and description. A rebuilt site keeps its old ones, so
 * its Search Console stays verified and its search results read the same. Used by SiteController.
 */
trait SiteSeoRoutes
{
    /** Each search engine's site check: its name here => [Rank Math's setting, the meta tag Rank Math prints]. */
    private static array $verification_tags = [
        'google' => ['google_verify', 'google-site-verification'],
        'bing' => ['bing_verify', 'msvalidate.01'],
        'baidu' => ['baidu_verify', 'baidu-site-verification'],
        'yandex' => ['yandex_verify', 'yandex-verification'],
        'pinterest' => ['pinterest_verify', 'p:domain_verify'],
        'norton' => ['norton_verify', 'norton-safeweb-site-verification'],
    ];

    /** The site checks set now: { verification: { google: code|null, bing: ..., ... } }. */
    public function get_seo(WP_REST_Request $request)
    {
        $missing = $this->seo_unavailable();
        if ($missing) {
            return $missing;
        }
        $general = (array) get_option('rank-math-options-general', []);
        $codes = [];
        foreach (self::$verification_tags as $name => [$setting]) {
            $code = trim((string) ($general[$setting] ?? ''));
            $codes[$name] = $code === '' ? null : $code;
        }

        return ['verification' => $codes];
    }

    /**
     * { verification: { google?, bing?, baidu?, yandex?, pinterest?, norton? } } Each a code as the search engine
     * gives it, or the whole <meta> tag it gives; "" removes one. The others stay as they are.
     */
    public function update_seo(WP_REST_Request $request)
    {
        $missing = $this->seo_unavailable();
        if ($missing) {
            return $missing;
        }
        $given = $request->get_param('verification');
        if (!is_array($given) || $given === []) {
            return $this->bad('Send verification: an object of search engine => code (google, bing, baidu, yandex, pinterest, norton).');
        }
        $general = (array) get_option('rank-math-options-general', []);
        foreach ($given as $name => $value) {
            if (!isset(self::$verification_tags[$name])) {
                return $this->bad(sprintf('%s is not a search engine Rank Math checks the site for: use google, bing, baidu, yandex, pinterest or norton.', sanitize_text_field((string) $name)));
            }
            $code = self::verification_code($value);
            if ($code === null) {
                return $this->bad(sprintf('The %s code should be the code from its site check, or the <meta> tag it gives.', $name));
            }
            $general[self::$verification_tags[$name][0]] = $code;
        }
        update_option('rank-math-options-general', $general);

        return $this->get_seo($request);
    }

    /** A page's search title and description, as Rank Math keeps them; null where Rank Math makes its own. */
    private function page_seo(int $id): array
    {
        $title = (string) get_post_meta($id, 'rank_math_title', true);
        $description = (string) get_post_meta($id, 'rank_math_description', true);

        return ['title' => $title === '' ? null : $title, 'description' => $description === '' ? null : $description];
    }

    /**
     * The Rank Math meta { title?, description? } sets for a page, as meta key => plain text ("" goes back to Rank
     * Math's own), checked before anything is saved; [] when none was sent.
     */
    private function page_seo_changes($seo)
    {
        if ($seo === null) {
            return [];
        }
        if (!is_array($seo) || array_diff(array_keys($seo), ['title', 'description']) !== []) {
            return $this->bad('seo takes title and description.');
        }
        $changes = [];
        foreach (['title' => 'rank_math_title', 'description' => 'rank_math_description'] as $field => $key) {
            if (!array_key_exists($field, $seo)) {
                continue;
            }
            if (!is_string($seo[$field])) {
                return $this->bad(sprintf('seo.%s must be text.', $field));
            }
            $changes[$key] = sanitize_text_field($seo[$field]);
        }

        return $changes;
    }

    private function save_page_seo(int $id, array $changes): void
    {
        foreach ($changes as $key => $text) {
            if ($text === '') {
                delete_post_meta($id, $key);
            } else {
                update_post_meta($id, $key, wp_slash($text));
            }
        }
    }

    /** The code alone, from a code or a whole <meta ... content="..."> tag; null when it isn't one. */
    private static function verification_code($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^<meta\b[^>]*\bcontent\s*=\s*["\']([^"\']*)["\']/i', $value, $m)) {
            $value = trim($m[1]);
        }

        return preg_match('#^[A-Za-z0-9_\-.:=+/]{0,200}$#', $value) ? $value : null;
    }

    private function seo_unavailable(): ?WP_Error
    {
        return class_exists('\RankMath\Helper')
            ? null
            : new WP_Error('anypress_seo_unavailable', 'Rank Math is not on on this website, so search settings cannot be kept.', ['status' => 409]);
    }
}
