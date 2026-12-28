<?php

namespace AnyPressExport;

defined('ABSPATH') || exit;

/**
 * The files beside WordPress (not in wp-content) that search engines and ad networks read at the site's top level:
 * robots.txt, ads.txt and app-ads.txt, llms.txt, and the ownership files Google, Bing, Yandex, Baidu and Pinterest
 * ask a site to keep. They go into the export under root/, so the moved site still answers them. Only these names,
 * only plain files of at most MAX_BYTES each.
 */
final class RootFiles
{
    public const MAX_BYTES = 65536;
    public const NAMES = '/^(robots\.txt|ads\.txt|app-ads\.txt|llms\.txt|BingSiteAuth\.xml|google[0-9a-f]{8,32}\.html|yandex_[0-9a-f]{8,32}\.html|baidu_verify_[A-Za-z0-9_-]{4,40}\.html|pinterest-[0-9a-f]{4,40}\.html)$/D';

    /**
     * Each such file in `$dir`, as name => contents, sorted by name.
     *
     * @return array<string, string>
     */
    public static function read(string $dir): array
    {
        $dir = rtrim($dir, '/');
        $names = is_dir($dir) ? scandir($dir) : false;
        $found = [];
        foreach ($names === false ? [] : $names as $name) {
            $path = "$dir/$name";
            if (!preg_match(self::NAMES, $name) || is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > self::MAX_BYTES) continue;
            // A file that grew past the limit since filesize() is left out, never cut short.
            $text = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file beside WordPress, read whole.
            if ($text !== false && strlen($text) <= self::MAX_BYTES) $found[$name] = $text;
        }
        ksort($found);
        return $found;
    }
}
