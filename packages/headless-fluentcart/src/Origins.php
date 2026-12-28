<?php

namespace HeadlessFluentCart;

/**
 * Site addresses (origins) allowed to call Headless FluentCart's routes from a browser.
 *
 * An origin is a scheme, host and optional port: https://shop.example.com or http://localhost:3000.
 * Only https is accepted, apart from localhost and 127.0.0.1 for local development.
 */
final class Origins
{
    /**
     * Turns what an admin typed (one address per line, or commas) into a clean list of origins.
     *
     * @return list<string>
     */
    public static function parse(string $typed): array
    {
        $origins = [];
        foreach (preg_split('/[\s,]+/', $typed) ?: [] as $line) {
            $origin = self::normalize($line);
            if ($origin !== null && !in_array($origin, $origins, true)) {
                $origins[] = $origin;
            }
        }
        return $origins;
    }

    /**
     * One address as an origin, or null when it isn't a usable one.
     */
    public static function normalize(string $address): ?string
    {
        $address = trim($address);
        if ($address === '') {
            return null;
        }
        $parts = wp_parse_url($address);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $local = in_array($host, ['localhost', '127.0.0.1'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            return null;
        }
        if (!preg_match('/\A[a-z0-9.-]+\z/', $host)) {
            return null;
        }
        $origin = $scheme . '://' . $host;
        // A browser leaves the scheme's own port out of its Origin header.
        $isDefaultPort = !empty($parts['port']) && (($scheme === 'https' && (int) $parts['port'] === 443) || ($scheme === 'http' && (int) $parts['port'] === 80));
        if (!empty($parts['port']) && !$isDefaultPort) {
            $origin .= ':' . (int) $parts['port'];
        }
        return $origin;
    }

    /**
     * Whether a request's Origin header is on the list. An empty header (a call from a server, or from the
     * WordPress site itself) is not a browser on another site, so it passes.
     *
     * @param list<string> $allowed
     */
    public static function allows(string $originHeader, array $allowed, string $siteOrigin): bool
    {
        if ($originHeader === '') {
            return true;
        }
        $origin = self::normalize($originHeader);
        if ($origin === null) {
            return false;
        }
        return $origin === $siteOrigin || in_array($origin, $allowed, true);
    }
}
