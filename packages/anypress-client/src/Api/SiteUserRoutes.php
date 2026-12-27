<?php

namespace AnyPressClient\Api;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Inviting someone to edit the website, from the owner's account page on the shop (through the AnyPress API's
 * POST /v1/tenants/invite, which refuses this path on its general site route so AI apps can't add people). The
 * person gets a WordPress login with the role picked and WordPress's own email with a link to set their password.
 * Used by SiteController.
 */
trait SiteUserRoutes
{
    /** The roles an owner can give: Editor runs pages and posts, Administrator runs everything. */
    private static array $invite_roles = ['editor', 'administrator'];

    /**
     * { name, email, role: editor|administrator } Answers the new login and whether WordPress's email went out
     * (emailed), 409 when the email already has one.
     */
    public function invite_user(WP_REST_Request $request)
    {
        $name = trim(sanitize_text_field((string) $request->get_param('name')));
        $email = sanitize_email((string) $request->get_param('email'));
        $role = (string) $request->get_param('role');
        if ($name === '') {
            return $this->bad('Send the person\'s name.');
        }
        if (!is_email($email)) {
            return $this->bad('Send a valid email address.');
        }
        if (!in_array($role, self::$invite_roles, true)) {
            return $this->bad('role must be editor or administrator.');
        }
        if (email_exists($email)) {
            return new WP_Error('anypress_user_exists', 'That email already has a login on this website.', ['status' => 409]);
        }

        $parts = preg_split('/\s+/', $name, 2) ?: [$name];
        $id = wp_insert_user([
            'user_login' => $this->free_login($email),
            'user_email' => $email,
            'user_pass' => wp_generate_password(24),
            'display_name' => $name,
            'nickname' => $name,
            'first_name' => $parts[0],
            'last_name' => $parts[1] ?? '',
            'role' => $role,
        ]);
        if (is_wp_error($id)) {
            return $id;
        }
        // WordPress's own "Login Details" email: the username and a link to set a password. wp_mail() says when it
        // fails only through wp_mail_failed, so the answer tells the shop whether the email went out.
        $emailed = true;
        $failed = static function () use (&$emailed): void {
            $emailed = false;
        };
        add_action('wp_mail_failed', $failed);
        wp_new_user_notification($id, null, 'user');
        remove_action('wp_mail_failed', $failed);
        $user = get_userdata($id);

        return new WP_REST_Response([
            'id' => $id,
            'login' => $user ? $user->user_login : '',
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'emailed' => $emailed,
        ], 201);
    }

    /**
     * A login made from the email's name part (jane.doe), with a number added when it is taken, kept within
     * WordPress's 60-character limit for logins.
     */
    private function free_login(string $email): string
    {
        $base = substr(sanitize_user(strtolower(strstr($email, '@', true) ?: 'editor'), true) ?: 'editor', 0, 60);
        $login = $base;
        $n = 2;
        while (username_exists($login)) {
            $login = substr($base, 0, 60 - strlen((string) $n)) . $n;
            $n++;
        }

        return $login;
    }
}
