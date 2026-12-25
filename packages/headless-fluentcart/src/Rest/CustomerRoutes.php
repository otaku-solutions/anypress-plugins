<?php

namespace HeadlessFluentCart\Rest;

use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use HeadlessFluentCart\Customer\CustomerTokens;
use HeadlessFluentCart\Customer\SignIn;
use HeadlessFluentCart\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The customer's account: signing in for a customer token, then their profile, orders and subscriptions. The
 * account routes are FluentCart's own customer portal routes (fluent-cart/v2/customer-profile), run as the
 * customer the token belongs to, so they answer exactly what FluentCart's portal shows.
 */
final class CustomerRoutes
{
    private const UUID = '(?P<uuid>[a-zA-Z0-9-]{1,64})';
    private const PAGE_ARGS = [
        'page'     => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
        'per_page' => ['type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 100],
    ];

    public static function register(): void
    {
        register_rest_route(Plugin::REST_NAMESPACE, '/customer/sign-in', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'signIn'],
            'permission_callback' => '__return_true',
            'args'                => [
                'email'    => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_email'],
                'password' => ['type' => 'string', 'default' => ''],
                'code'     => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);
        register_rest_route(Plugin::REST_NAMESPACE, '/customer/sign-out', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'signOut'],
            'permission_callback' => [self::class, 'signedIn'],
        ]);

        $portal = [
            '/customer'                             => ['/profile', []],
            '/customer/orders'                      => ['/orders', self::PAGE_ARGS],
            '/customer/orders/' . self::UUID        => ['/orders/{uuid}', []],
            '/customer/subscriptions'               => ['/subscriptions', self::PAGE_ARGS],
            '/customer/subscriptions/' . self::UUID => ['/subscriptions/{uuid}', []],
        ];
        foreach ($portal as $route => [$path, $args]) {
            register_rest_route(Plugin::REST_NAMESPACE, $route, [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => static fn (WP_REST_Request $request) => self::portal('GET', $path, $request),
                'permission_callback' => [self::class, 'signedIn'],
                'args'                => $args,
            ]);
        }
    }

    /**
     * Email and password, or email and code, answer a token. Email alone sends a code.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function signIn(WP_REST_Request $request)
    {
        $email = (string) $request->get_param('email');
        $password = (string) $request->get_param('password');
        $code = (string) $request->get_param('code');

        if ($password === '' && $code === '') {
            SignIn::sendCode($email);
            return self::noStore(['sent' => true], 202);
        }
        $token = $password !== '' ? SignIn::withPassword($email, $password) : SignIn::withCode($email, $code);
        if (is_wp_error($token)) {
            return $token;
        }
        return self::noStore(['token' => $token, 'expires_in' => CustomerTokens::ttl()]);
    }

    public static function signOut(WP_REST_Request $request): WP_REST_Response
    {
        CustomerTokens::revoke((string) $request->get_header(CustomerTokens::HEADER));
        return self::noStore(['signed_out' => true]);
    }

    /**
     * Permission check for the account routes: a live customer token signs the customer in for this request only.
     *
     * @return true|WP_Error
     */
    public static function signedIn(WP_REST_Request $request)
    {
        $userId = CustomerTokens::userOf((string) $request->get_header(CustomerTokens::HEADER));
        if (!$userId) {
            return new WP_Error('headless_fluentcart_not_signed_in', __('Sign in first: send a live Customer-Token header.', 'headless-fluentcart'), ['status' => 401]);
        }
        if (EmailVerificationService::isRequired($userId)) {
            return new WP_Error('headless_fluentcart_confirm_email', __('This account\'s email is not confirmed yet: sign in with a code sent to it.', 'headless-fluentcart'), ['status' => 403]);
        }
        wp_set_current_user($userId);
        return true;
    }

    /**
     * Runs one of FluentCart's customer portal routes as the signed-in customer and answers what it answers.
     */
    private static function portal(string $method, string $path, WP_REST_Request $request): WP_REST_Response
    {
        $path = str_replace('{uuid}', (string) $request->get_param('uuid'), $path);
        $inner = new WP_REST_Request($method, '/fluent-cart/v2/customer-profile' . $path);
        foreach (['page', 'per_page'] as $param) {
            if ($request->get_param($param) !== null) {
                $inner->set_param($param, $request->get_param($param));
            }
        }
        $response = rest_ensure_response(rest_do_request($inner));
        $data = $response->get_data();
        return self::noStore(is_array($data) ? $data : [], $response->get_status());
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function noStore(array $data, int $status = 200): WP_REST_Response
    {
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }
}
