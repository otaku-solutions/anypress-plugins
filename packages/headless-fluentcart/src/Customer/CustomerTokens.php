<?php

namespace HeadlessFluentCart\Customer;

/**
 * Customer tokens: what an outside site sends in the Customer-Token header in place of a WordPress login. A token is
 * the user's id and 64 random hex characters; only a hash of it is kept, in the user's meta, with when it ends.
 */
final class CustomerTokens
{
    public const HEADER = 'Customer-Token';
    private const META = '_headless_fluentcart_customer_tokens';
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
        $tokens = self::live($userId);
        $tokens[self::hash($secret)] = time() + self::ttl();
        asort($tokens);
        $tokens = array_slice($tokens, -self::MAX, null, true);
        update_user_meta($userId, self::META, $tokens);
        return $userId . '.' . $secret;
    }

    /**
     * The user a token belongs to, or 0 when it is unknown or has ended.
     */
    public static function userOf(string $token): int
    {
        [$userId, $secret] = self::split($token);
        if (!$userId || !get_userdata($userId)) {
            return 0;
        }
        $expires = self::live($userId)[self::hash($secret)] ?? 0;
        return $expires > time() ? $userId : 0;
    }

    public static function revoke(string $token): void
    {
        [$userId, $secret] = self::split($token);
        if (!$userId) {
            return;
        }
        $tokens = self::live($userId);
        unset($tokens[self::hash($secret)]);
        update_user_meta($userId, self::META, $tokens);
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
     * @return array<string, int>
     */
    private static function live(int $userId): array
    {
        $tokens = get_user_meta($userId, self::META, true);
        $now = time();
        return array_filter(is_array($tokens) ? array_map('intval', $tokens) : [], static fn ($expires) => $expires > $now);
    }
}
