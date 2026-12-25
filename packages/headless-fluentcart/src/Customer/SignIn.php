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
 */
final class SignIn
{
    private const CODE_META = '_headless_fluentcart_sign_in_code';
    private const GUEST_CODES = 'headless_fluentcart_guest_code_';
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
        $record = ['hash' => self::hash($code), 'expires' => time() + self::CODE_TTL, 'tries' => 0];
        if ($user) {
            update_user_meta($user->ID, self::CODE_META, $record);
        } else {
            set_transient(self::guestKey($email), $record, self::CODE_TTL);
        }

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
        $user = is_email($email) ? get_user_by('email', $email) : false;

        if ($user instanceof WP_User) {
            $record = get_user_meta($user->ID, self::CODE_META, true);
            $ok = self::matches($record, $code);
            if ($ok) {
                delete_user_meta($user->ID, self::CODE_META);
            } elseif (is_array($record)) {
                $record['tries']++;
                update_user_meta($user->ID, self::CODE_META, $record);
            }
            if (!$ok) {
                return self::refused();
            }
            EmailClaimService::confirmInboxProof($user->ID, $user->user_email);
            return CustomerTokens::issue($user->ID);
        }

        $key = self::guestKey($email);
        $record = is_email($email) ? get_transient($key) : false;
        $ok = self::matches($record, $code);
        if (!$ok) {
            if (is_array($record)) {
                $record['tries']++;
                set_transient($key, $record, max(1, $record['expires'] - time()));
            }
            return self::refused();
        }
        delete_transient($key);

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
     * @param mixed $record
     */
    private static function matches($record, string $code): bool
    {
        return is_array($record)
            && ($record['expires'] ?? 0) > time()
            && ($record['tries'] ?? 0) < self::CODE_TRIES
            && preg_match('/^\d{6}$/', $code)
            && hash_equals((string) ($record['hash'] ?? ''), self::hash($code));
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, wp_salt('auth'));
    }

    private static function guestKey(string $email): string
    {
        return self::GUEST_CODES . md5(strtolower($email));
    }

    private static function refused(): WP_Error
    {
        return new WP_Error('headless_fluentcart_sign_in_failed', __('That email and password or code did not work.', 'headless-fluentcart'), ['status' => 401]);
    }
}
