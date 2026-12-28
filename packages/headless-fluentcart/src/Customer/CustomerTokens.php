<?php

namespace HeadlessFluentCart\Customer;

/**
 * Customer tokens: what an outside site sends in the Customer-Token header in place of a WordPress login. A token is
 * the user's id and 64 random hex characters. Only a hash of it is kept, one user meta row per token, so adding or
 * removing one never rewrites the others. Each row also keeps a fingerprint of the password it was given under:
 * when the password changes, by any route, the old tokens stop working.
 */
final class CustomerTokens
{
    public const HEADER = 'Customer-Token';
    private const META = '_headless_fluentcart_customer_token';
    /** Tokens kept per user; signing in again past this drops the oldest. */
    private const MAX = 10;

    /**
     * A new password ends every token the old one gave out.
     */
    public static function register(): void
    {
        add_action('wp_set_password', static function ($password, $userId): void {
            self::revokeAll((int) $userId);
        }, 10, 2);
        add_action('after_password_reset', static function ($user): void {
            self::revokeAll((int) $user->ID);
        });
    }

    /** Seconds a token lasts, 30 days unless the headless_fluentcart_customer_token_ttl filter says otherwise. */
    public static function ttl(): int
    {
        return max(300, (int) apply_filters('headless_fluentcart_customer_token_ttl', 30 * DAY_IN_SECONDS));
    }

    public static function issue(int $userId): string
    {
        $secret = bin2hex(random_bytes(32));
        add_user_meta($userId, self::META, self::hash($secret) . ':' . (time() + self::ttl()) . ':' . self::passwordPrint($userId));

        $rows = self::rows($userId);
        $now = time();
        $live = [];
        foreach ($rows as $row) {
            if ($row['expires'] <= $now) {
                delete_user_meta($userId, self::META, $row['raw']);
            } else {
                $live[] = $row;
            }
        }
        usort($live, static fn ($a, $b) => $a['expires'] <=> $b['expires']);
        foreach (array_slice($live, 0, max(0, count($live) - self::MAX)) as $row) {
            delete_user_meta($userId, self::META, $row['raw']);
        }
        return $userId . '.' . $secret;
    }

    /**
     * The user a token belongs to, or 0 when it is unknown, has ended, or was given under an older password.
     */
    public static function userOf(string $token): int
    {
        [$userId, $secret] = self::split($token);
        if (!$userId || !get_userdata($userId)) {
            return 0;
        }
        $hash = self::hash($secret);
        $print = self::passwordPrint($userId);
        foreach (self::rows($userId) as $row) {
            if (hash_equals($row['hash'], $hash)) {
                return $row['expires'] > time() && hash_equals($row['print'], $print) ? $userId : 0;
            }
        }
        return 0;
    }

    public static function revoke(string $token): void
    {
        [$userId, $secret] = self::split($token);
        if (!$userId) {
            return;
        }
        $hash = self::hash($secret);
        foreach (self::rows($userId) as $row) {
            if (hash_equals($row['hash'], $hash)) {
                delete_user_meta($userId, self::META, $row['raw']);
            }
        }
    }

    /**
     * Ends every token of a user, as when their password changes.
     */
    public static function revokeAll(int $userId): void
    {
        delete_user_meta($userId, self::META);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private static function split(string $token): array
    {
        if (!preg_match('/^([1-9][0-9]{0,19})\.([0-9a-f]{64})$/', $token, $m)) {
            return [0, ''];
        }
        return [(int) $m[1], $m[2]];
    }

    private static function hash(string $secret): string
    {
        return hash_hmac('sha256', $secret, wp_salt('auth'));
    }

    /**
     * A short fingerprint of the user's stored password hash, never the password itself.
     */
    private static function passwordPrint(int $userId): string
    {
        $user = get_userdata($userId);
        return substr(hash_hmac('sha256', $user ? (string) $user->user_pass : '', wp_salt('auth')), 0, 16);
    }

    /**
     * @return list<array{raw: string, hash: string, expires: int, print: string}>
     */
    private static function rows(int $userId): array
    {
        $rows = [];
        foreach ((array) get_user_meta($userId, self::META, false) as $raw) {
            $parts = explode(':', (string) $raw);
            if (count($parts) === 3) {
                $rows[] = ['raw' => (string) $raw, 'hash' => $parts[0], 'expires' => (int) $parts[1], 'print' => $parts[2]];
            }
        }
        return $rows;
    }
}
