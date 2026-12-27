<?php

namespace HeadlessFluentCart;

use WP_Error;

/**
 * Updates from the plugin's GitHub releases, through WordPress's own update screens. The plugin header's Update URI
 * points at the GitHub repository, so WordPress asks this class (update_plugins_github.com) and never wordpress.org.
 *
 * A release is offered only when it carries headless-fluentcart.zip, SHA256SUMS and headless-fluentcart.zip.sig.
 * Before WordPress installs it, the zip must match its checksum and the signature must verify against the release
 * key built into the plugin, so a changed download is refused and the installed plugin is left as it was.
 */
final class Updates
{
    public const REPOSITORY = 'otaku-solutions/anypress-plugins';
    private const SLUG = 'headless-fluentcart';
    private const TAG_PREFIX = 'headless-fluentcart-v';
    private const CACHE = 'headless_fluentcart_release';
    private const CACHE_TTL = 43200; // 12 hours, as WordPress's own update check
    private const FAILURE_TTL = 3600;
    private const SIGNATURE_CONTEXT = 'anypress-release-v1';

    /**
     * base64 ed25519 public keys that may sign releases: the same keys as AnyPressUpdater\Updater::PUBLIC_KEYS. Change
     * both together when the release key is rotated (docs/releases.md); scripts/release/verify.php checks a Headless
     * FluentCart release against this list before it is uploaded.
     */
    public const PUBLIC_KEYS = ['EvYSSAFV7TEuOLASVbTujen1qFCbdH7uuxn8eXo5WCw='];

    public static function register(string $pluginFile): void
    {
        $basename = plugin_basename($pluginFile);
        add_filter('update_plugins_github.com', static fn ($update, $data, $file) => $file === $basename ? self::offer($update) : $update, 10, 3);
        add_filter('plugins_api', [self::class, 'details'], 10, 3);
        add_filter('upgrader_pre_download', [self::class, 'download'], 10, 2);
        add_action('upgrader_process_complete', [self::class, 'forget']);
    }

    /**
     * @param mixed $update
     * @return mixed
     */
    private static function offer($update)
    {
        $release = self::latest();
        if (!$release) {
            return $update;
        }
        if (version_compare($release['version'], HEADLESS_FLUENTCART_VERSION, '<=')) {
            // Up to date: an entry at the installed version, so WordPress lists it as updatable and offers auto-updates.
            return ['slug' => self::SLUG, 'version' => HEADLESS_FLUENTCART_VERSION, 'url' => $release['url'], 'package' => '', 'requires_php' => '8.1'];
        }
        return [
            'slug'         => self::SLUG,
            'version'      => $release['version'],
            'url'          => $release['url'],
            'package'      => $release['zip'],
            'requires_php' => '8.1',
        ];
    }

    /**
     * "View details" on the Plugins screen.
     *
     * @param mixed $result
     * @param mixed $action
     * @param mixed $args
     * @return mixed
     */
    public static function details($result, $action = null, $args = null)
    {
        if ($action !== 'plugin_information' || !is_object($args) || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }
        $release = self::latest();
        if (!$release) {
            return $result;
        }
        return (object) [
            'name'          => 'Headless FluentCart',
            'slug'          => self::SLUG,
            'version'       => $release['version'],
            'author'        => 'Otaku Solutions',
            'homepage'      => $release['url'],
            'download_link' => $release['zip'],
            'requires_php'  => '8.1',
            'sections'      => ['changelog' => wpautop(esc_html($release['notes']))],
        ];
    }

    /**
     * Downloads the release itself and lets WordPress install it only when the checksum and signature hold.
     *
     * @param mixed $reply
     * @param mixed $package
     * @return mixed
     */
    public static function download($reply, $package)
    {
        if ($reply !== false || !is_string($package) || !self::isOwnZip($package)) {
            return $reply;
        }
        $release = self::latest();
        if (!$release || $package !== $release['zip']) {
            return new WP_Error(
                'headless_fluentcart_update_not_verified',
                __('This Headless FluentCart download could not be checked against its checksum and signature, so nothing was changed. Reload the Plugins screen and try again.', 'headless-fluentcart')
            );
        }
        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $file = wp_tempnam(self::SLUG . '.zip');
        $response = wp_safe_remote_get($release['zip'], ['stream' => true, 'filename' => $file] + self::requestArgs(300));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            wp_delete_file($file);
            return is_wp_error($response) ? $response : new WP_Error(
                'headless_fluentcart_update_download_failed',
                __('The Headless FluentCart update could not be downloaded from GitHub.', 'headless-fluentcart')
            );
        }
        $sums = wp_remote_retrieve_body(wp_remote_get($release['sums'], self::requestArgs(15)));
        $signature = trim(wp_remote_retrieve_body(wp_remote_get($release['sig'], self::requestArgs(15))));
        $actual = (string) hash_file('sha256', $file);
        if (!self::listedSum($sums, $actual) || !self::signatureValid($release['version'], $actual, $signature, self::PUBLIC_KEYS)) {
            wp_delete_file($file);
            return new WP_Error(
                'headless_fluentcart_update_not_verified',
                /* translators: %s: the version that was downloaded */
                sprintf(__('The Headless FluentCart %s download did not match its checksum and signature, so nothing was changed.', 'headless-fluentcart'), $release['version'])
            );
        }
        return $file;
    }

    /**
     * Whether $package is the headless-fluentcart.zip of one of this plugin's releases.
     */
    public static function isOwnZip(string $package): bool
    {
        $prefix = 'https://github.com/' . self::REPOSITORY . '/releases/download/' . self::TAG_PREFIX;
        $name = '/' . self::SLUG . '.zip';
        return strpos($package, $prefix) === 0 && substr($package, -strlen($name)) === $name;
    }

    /**
     * Request settings for GitHub, with a plain User-Agent instead of WordPress's, which names the site.
     *
     * @return array{timeout: int, headers: array<string, string>, user-agent: string}
     */
    private static function requestArgs(int $timeout): array
    {
        return ['timeout' => $timeout, 'headers' => [], 'user-agent' => 'Headless FluentCart/' . HEADLESS_FLUENTCART_VERSION];
    }

    /**
     * Asks GitHub again after any update, so the Plugins screen doesn't keep offering what was just installed.
     */
    public static function forget(): void
    {
        delete_site_transient(self::CACHE);
    }

    /**
     * Whether SHA256SUMS lists headless-fluentcart.zip with this checksum.
     */
    public static function listedSum(string $sums, string $sha256): bool
    {
        foreach (preg_split('/\R/', $sums) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{64})\s+\*?headless-fluentcart\.zip$/', trim($line), $m) && hash_equals($m[1], $sha256)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether $signature (base64) signs "anypress-release-v1\nheadless-fluentcart\n<version>\n<sha256>" with one of the keys.
     *
     * @param string[] $keys
     */
    public static function signatureValid(string $version, string $sha256, string $signature, array $keys): bool
    {
        $raw = self::bytes($signature, SODIUM_CRYPTO_SIGN_BYTES);
        if ($raw === null) {
            return false;
        }
        $message = self::SIGNATURE_CONTEXT . "\n" . self::SLUG . "\n" . $version . "\n" . $sha256;
        foreach ($keys as $key) {
            $public = self::bytes($key, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
            try {
                if ($public !== null && sodium_crypto_sign_verify_detached($raw, $message, $public)) {
                    return true;
                }
            } catch (\SodiumException $e) {
                continue;
            }
        }
        return false;
    }

    /**
     * The bytes of a base64 value of the given length, or null.
     */
    private static function bytes(string $base64, int $length): ?string
    {
        try {
            $raw = sodium_base642bin($base64, SODIUM_BASE64_VARIANT_ORIGINAL);
        } catch (\SodiumException $e) {
            return null;
        }
        return strlen($raw) === $length ? $raw : null;
    }

    /**
     * The newest stable release with its three files, from GitHub's public releases list, cached for 12 hours.
     *
     * @return array{version: string, url: string, zip: string, sums: string, sig: string, notes: string}|null
     */
    private static function latest(): ?array
    {
        $cached = get_site_transient(self::CACHE);
        if (is_array($cached)) {
            return $cached['release'] ?? null;
        }
        $args = self::requestArgs(10);
        $args['headers']['Accept'] = 'application/vnd.github+json';
        $response = wp_remote_get('https://api.github.com/repos/' . self::REPOSITORY . '/releases?per_page=50', $args);
        $releases = json_decode((string) wp_remote_retrieve_body($response), true);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200 || !is_array($releases)) {
            set_site_transient(self::CACHE, ['release' => null], self::FAILURE_TTL);
            return null;
        }
        $release = self::pick($releases);
        set_site_transient(self::CACHE, ['release' => $release], self::CACHE_TTL);
        return $release;
    }

    /**
     * The newest stable Headless FluentCart release in GitHub's list that has all three files.
     *
     * @param array<int, mixed> $releases
     * @return array{version: string, url: string, zip: string, sums: string, sig: string, notes: string}|null
     */
    public static function pick(array $releases): ?array
    {
        $best = null;
        foreach ($releases as $release) {
            if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease'])) {
                continue;
            }
            $tag = (string) ($release['tag_name'] ?? '');
            $version = strpos($tag, self::TAG_PREFIX) === 0 ? substr($tag, strlen(self::TAG_PREFIX)) : '';
            if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
                continue;
            }
            $files = [];
            foreach ((array) ($release['assets'] ?? []) as $asset) {
                $url = (string) ($asset['browser_download_url'] ?? '');
                if (strpos($url, 'https://github.com/' . self::REPOSITORY . '/releases/download/') === 0) {
                    $files[(string) ($asset['name'] ?? '')] = $url;
                }
            }
            if (!isset($files['headless-fluentcart.zip'], $files['SHA256SUMS'], $files['headless-fluentcart.zip.sig'])) {
                continue;
            }
            if ($best === null || version_compare($version, $best['version'], '>')) {
                $best = [
                    'version' => $version,
                    'url'     => esc_url_raw((string) ($release['html_url'] ?? '')),
                    'zip'     => $files['headless-fluentcart.zip'],
                    'sums'    => $files['SHA256SUMS'],
                    'sig'     => $files['headless-fluentcart.zip.sig'],
                    'notes'   => (string) ($release['body'] ?? ''),
                ];
            }
        }
        return $best;
    }
}
