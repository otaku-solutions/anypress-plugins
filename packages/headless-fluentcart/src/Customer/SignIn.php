<?php

namespace HeadlessFluentCart\Customer;

use FluentCart\App\Models\Customer;
use FluentCart\App\Services\AuthService;
use FluentCart\App\Services\CustomerIdentity\EmailClaimService;
use WP_Error;
use WP_User;

/**
 * The two ways a customer signs in from an outside site: their WordPress password, or a 6-digit code sent to their
 * email. Either answers a customer token. A code also works for someone who bought as a guest: FluentCart makes
 * their account from their customer record, as its own portal does.
 *
 * A code and its count of tries are two rows in the options table, never autoloaded, written with single SQL
 * statements. Each code has its own random id, and its tries row is named after it: a try is counted on that row
 * before the code is compared, and only the request whose delete removes that exact code row may use it. So
 * parallel requests, even with a new code sent in between, can neither use a code twice nor get more than five
 * guesses at one.
 */
final class SignIn
{
    private const CODE_OPTION = 'headless_fluentcart_code_';
    private const CODE_TTL = 15 * MINUTE_IN_SECONDS;
    private const CODE_TRIES = 5;

    /**
     * @return string|WP_Error The customer token.
     */
    public static function withPassword(string $email, string $password)
    {
        $user = wp_authenticate($email, $password);
        if (is_wp_error($user)) {
            return self::refused();
        }
        return CustomerTokens::issue($user->ID);
    }

    /**
     * Sends a code when the address belongs to a user or a FluentCart customer. The answer is the same either way,
     * so nobody learns which addresses have accounts.
     */
    public static function sendCode(string $email): void
    {
        $email = sanitize_email($email);
        if (!is_email($email)) {
            return;
        }
        $user = get_user_by('email', $email);
        $customer = $user ? null : Customer::query()->where('email', $email)->first();
        if (!$user && !$customer) {
            return;
        }

        $code = (string) random_int(100000, 999999);
        global $wpdb;
        $codeKey = self::key($email);
        $id = bin2hex(random_bytes(8));
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-statement writes keep the code single-use; never cached.
        self::forget($codeKey);
        $wpdb->insert($wpdb->options, ['option_name' => $codeKey . '_tries_' . $id, 'option_value' => '0', 'autoload' => 'off']);
        $wpdb->insert($wpdb->options, ['option_name' => $codeKey, 'option_value' => self::hash($code) . ':' . (time() + self::CODE_TTL) . ':' . $id, 'autoload' => 'off']);
        // phpcs:enable

        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        /* translators: %s: the shop's name */
        $subject = sprintf(__('Your sign-in code for %s', 'headless-fluentcart'), $site);
        /* translators: 1: the 6-digit code, 2: minutes it lasts */
        $body = sprintf(__("Your sign-in code is %1\$s. It works for %2\$d minutes.\n\nIf you didn't ask for it, you can ignore this email.", 'headless-fluentcart'), $code, self::CODE_TTL / MINUTE_IN_SECONDS);
        wp_mail($email, $subject, $body);
    }

    /**
     * @return string|WP_Error The customer token.
     */
    public static function withCode(string $email, string $code)
    {
        $email = sanitize_email($email);
        if (!is_email($email) || !self::useCode($email, $code)) {
            return self::refused();
        }

        $user = get_user_by('email', $email);
        if ($user instanceof WP_User) {
            EmailClaimService::confirmInboxProof($user->ID, $user->user_email);
            return CustomerTokens::issue($user->ID);
        }

        $customer = Customer::query()->where('email', $email)->whereNull('user_id')->orderBy('id', 'ASC')->first()
            ?: Customer::query()->where('email', $email)->where('user_id', 0)->orderBy('id', 'ASC')->first();
        if (!$customer) {
            return self::refused();
        }
        $userId = AuthService::createUserFromCustomer($customer, false);
        if (is_wp_error($userId)) {
            return new WP_Error('headless_fluentcart_account_failed', $userId->get_error_message(), ['status' => 409]);
        }
        return CustomerTokens::issue((int) $userId);
    }

    /**
     * True for the one request that uses a right, unexpired code. The try is counted first on that code's own tries
     * row, in one statement that fails once five are spent, and the code row is removed only if it still holds the
     * very code that was compared, in one statement only one request can win.
     */
    private static function useCode(string $email, string $code): bool
    {
        global $wpdb;
        $codeKey = self::key($email);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- see the class note: these must not go through the cache.
        $raw = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $codeKey));
        $stored = explode(':', $raw);
        if (count($stored) !== 3 || !preg_match('/^[0-9a-f]{16}$/', $stored[2])) {
            return false;
        }
        if ((int) $stored[1] <= time()) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $codeKey, $raw));
            $wpdb->delete($wpdb->options, ['option_name' => $codeKey . '_tries_' . $stored[2]]);
            return false;
        }
        $counted = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s AND option_value + 0 < %d", $codeKey . '_tries_' . $stored[2], self::CODE_TRIES));
        if (!$counted || !preg_match('/^\d{6}$/', $code) || !hash_equals($stored[0], self::hash($code))) {
            return false;
        }
        /**
         * Fires when a code matched, just before it is used up: another request may still change it at this point.
         *
         * @param string $email
         */
        do_action('headless_fluentcart_sign_in_code_matched', $email);
        $won = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $codeKey, $raw));
        $wpdb->delete($wpdb->options, ['option_name' => $codeKey . '_tries_' . $stored[2]]);
        // phpcs:enable
        return (bool) $won;
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, wp_salt('auth'));
    }

    private static function key(string $email): string
    {
        return self::CODE_OPTION . md5(strtolower($email));
    }

    /**
     * Removes an address's code and the tries rows of every code it has had.
     */
    private static function forget(string $codeKey): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see the class note.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s OR option_name LIKE %s", $codeKey, $wpdb->esc_like($codeKey . '_tries_') . '%'));
    }

    private static function refused(): WP_Error
    {
        return new WP_Error('headless_fluentcart_sign_in_failed', __('That email and password or code did not work.', 'headless-fluentcart'), ['status' => 401]);
    }
}
