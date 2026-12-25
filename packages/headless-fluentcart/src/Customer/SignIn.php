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
 * statements: each try is counted before the code is compared, and only the request whose delete removes the code
 * row may use it. So parallel requests can neither use one code twice nor get more than five guesses.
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
        [$codeKey, $triesKey] = self::keys($email);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-statement writes keep the code single-use; never cached.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", $codeKey, $triesKey));
        $wpdb->insert($wpdb->options, ['option_name' => $triesKey, 'option_value' => '0', 'autoload' => 'off']);
        $wpdb->insert($wpdb->options, ['option_name' => $codeKey, 'option_value' => self::hash($code) . ':' . (time() + self::CODE_TTL), 'autoload' => 'off']);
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
     * True for the one request that uses a right, unexpired code. The try is counted first, in one statement that
     * fails once five are spent, and the code row is removed in one statement only one request can win.
     */
    private static function useCode(string $email, string $code): bool
    {
        global $wpdb;
        [$codeKey, $triesKey] = self::keys($email);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- see the class note: these must not go through the cache.
        $counted = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s AND option_value + 0 < %d", $triesKey, self::CODE_TRIES));
        if (!$counted) {
            return false;
        }
        $stored = explode(':', (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $codeKey)));
        if (count($stored) !== 2 || (int) $stored[1] <= time()) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", $codeKey, $triesKey));
            return false;
        }
        if (!preg_match('/^\d{6}$/', $code) || !hash_equals($stored[0], self::hash($code))) {
            return false;
        }
        $won = $wpdb->delete($wpdb->options, ['option_name' => $codeKey]);
        $wpdb->delete($wpdb->options, ['option_name' => $triesKey]);
        // phpcs:enable
        return (bool) $won;
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, wp_salt('auth'));
    }

    /**
     * @return array{0: string, 1: string} The code's option name and its tries' option name.
     */
    private static function keys(string $email): array
    {
        $key = self::CODE_OPTION . md5(strtolower($email));
        return [$key, $key . '_tries'];
    }

    private static function refused(): WP_Error
    {
        return new WP_Error('headless_fluentcart_sign_in_failed', __('That email and password or code did not work.', 'headless-fluentcart'), ['status' => 401]);
    }
}
