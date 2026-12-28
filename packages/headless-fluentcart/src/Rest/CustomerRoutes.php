<?php

namespace HeadlessFluentCart\Rest;

use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\API\API;
use FluentCart\Api\Resource\CustomerResource;
use HeadlessFluentCart\Customer\CustomerTokens;
use HeadlessFluentCart\Customer\FluentCartCall;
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
    private const ADDRESS = '(?P<address>[0-9]{1,20})';
    private const TEXT = ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'];
    private const PROFILE_ARGS = [
        'first_name' => self::TEXT,
        'last_name'  => self::TEXT,
    ];
    private const ADDRESS_ARGS = [
        'type'                  => ['type' => 'string', 'enum' => ['billing', 'shipping']],
        'label'                 => self::TEXT,
        'name'                  => self::TEXT,
        'address_1'             => ['type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
        'address_2'             => ['type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
        'city'                  => self::TEXT,
        'state'                 => self::TEXT,
        'postcode'              => self::TEXT,
        'country'               => self::TEXT,
        'company_name'          => self::TEXT,
        'vat_number'            => self::TEXT,
        'legal_registration_id' => self::TEXT,
    ];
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
            '/customer/downloads'                   => ['/downloads', self::PAGE_ARGS + ['search' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field']]],
            '/customer/reviews'                     => ['/reviews', self::PAGE_ARGS + ['type' => ['type' => 'string', 'default' => '', 'enum' => ['', 'pending']]]],
        ];

        // Writes, each one of FluentCart's own customer portal routes run as the signed-in customer.
        $writes = [
            ['/customer', WP_REST_Server::EDITABLE, '/update', self::PROFILE_ARGS],
            ['/customer/addresses', WP_REST_Server::CREATABLE, '/create-address', self::ADDRESS_ARGS],
            ['/customer/addresses/' . self::ADDRESS, WP_REST_Server::EDITABLE, '/edit-address', self::ADDRESS_ARGS],
            ['/customer/addresses/' . self::ADDRESS, WP_REST_Server::DELETABLE, '/delete-address', []],
            ['/customer/addresses/' . self::ADDRESS . '/primary', WP_REST_Server::CREATABLE, '/make-primary-address', ['type' => ['type' => 'string', 'required' => true, 'enum' => ['billing', 'shipping']]]],
            ['/customer/subscriptions/' . self::UUID . '/pause', WP_REST_Server::CREATABLE, '/subscriptions/{uuid}/pause', []],
            ['/customer/subscriptions/' . self::UUID . '/resume', WP_REST_Server::CREATABLE, '/subscriptions/{uuid}/resume', []],
        ];
        foreach ($writes as [$route, $methods, $path, $args]) {
            register_rest_route(Plugin::REST_NAMESPACE, $route, [
                'methods'             => $methods,
                'callback'            => static fn (WP_REST_Request $request) => self::write($path, $request),
                'permission_callback' => [self::class, 'signedIn'],
                'args'                => $args,
            ]);
        }
        register_rest_route(Plugin::REST_NAMESPACE, '/customer/subscriptions/' . self::UUID . '/cancel', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'cancel'],
            'permission_callback' => [self::class, 'signedIn'],
        ]);
        register_rest_route(Plugin::REST_NAMESPACE, '/customer/subscriptions/' . self::UUID . '/payment-method', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [self::class, 'changeCard'],
            'permission_callback' => [self::class, 'signedIn'],
            'args'                => [
                'payment_method_id' => ['type' => 'string', 'required' => true, 'pattern' => '^pm_[A-Za-z0-9_]{1,250}$'],
                'verified'          => ['type' => 'boolean', 'default' => false],
            ],
        ]);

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
     * Turns off auto-renew: the subscription runs to the end of the period it is paid for, through FluentCart's own
     * cancel, which also cancels it at Stripe.
     */
    public static function cancel(WP_REST_Request $request): WP_REST_Response
    {
        [$status, $data] = FluentCartCall::run('POST', '/customer-profile/subscriptions/' . $request->get_param('uuid') . '/cancel-auto-renew');
        return self::noStore($data, $status);
    }

    /**
     * Puts a new card on a Stripe subscription. The outside site makes the card with Stripe.js and sends its
     * PaymentMethod id; FluentCart checks it with Stripe first. When the bank wants the shopper to confirm, the
     * answer is requires_action with a client_secret for Stripe.js, and the call is sent again with verified true.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function changeCard(WP_REST_Request $request)
    {
        $customer = CustomerResource::getCurrentCustomer();
        $subscription = $customer ? Subscription::query()->where('uuid', (string) $request->get_param('uuid'))->where('customer_id', $customer->id)->first() : null;
        if (!$subscription) {
            return new WP_Error('headless_fluentcart_subscription_not_found', __('No such subscription on this account.', 'headless-fluentcart'), ['status' => 404]);
        }
        if ($subscription->current_payment_method !== 'stripe') {
            return new WP_Error('headless_fluentcart_not_stripe', __('Only Stripe subscriptions can change their card here.', 'headless-fluentcart'), ['status' => 422]);
        }
        $mode = $subscription->order ? $subscription->order->mode : 'current';
        $paymentMethodId = (string) $request->get_param('payment_method_id');
        $card = (new API())->getStripeObject('payment_methods/' . $paymentMethodId, [], $mode);
        if (is_wp_error($card) || !is_array($card) || ($card['type'] ?? '') !== 'card' || (!empty($card['customer']) && $card['customer'] !== $subscription->vendor_customer_id)) {
            return new WP_Error('headless_fluentcart_card_not_usable', __('That card cannot be used: make a new one with Stripe.js and send its id.', 'headless-fluentcart'), ['status' => 422]);
        }
        // "verified" is only the outside site's word: Stripe must hold a succeeded setup intent for this card and
        // customer before FluentCart is told to skip its own check.
        if ($request->get_param('verified') && !self::confirmedAtStripe($paymentMethodId, (string) $subscription->vendor_customer_id, $mode)) {
            return new WP_Error('headless_fluentcart_card_not_confirmed', __('The bank has not confirmed this card yet: finish the confirmation with Stripe.js, then send it again.', 'headless-fluentcart'), ['status' => 422]);
        }

        [$status, $data] = FluentCartCall::run('POST', '/customer-profile/subscriptions/' . $subscription->uuid . '/update-payment-method', [
            'data' => [
                'method'                 => 'stripe',
                'vendor_subscription_id' => (string) $subscription->vendor_subscription_id,
                'newPaymentMethod'       => $card,
                'verification_status'    => $request->get_param('verified') ? 'verified' : 'verify',
            ],
        ]);
        $result = (string) ($data['status'] ?? '');
        if ($result === 'requires_action') {
            return self::noStore(['status' => 'requires_action', 'client_secret' => (string) ($data['client_secret'] ?? '')]);
        }
        if ($status >= 400 || $result === 'failed') {
            return self::noStore(['code' => 'headless_fluentcart_card_failed', 'message' => (string) ($data['message'] ?? ''), 'data' => ['status' => 402]], 402);
        }
        $saved = is_array($data['data']['details'] ?? null) ? $data['data']['details'] : [];
        return self::noStore(['status' => 'updated', 'card' => array_intersect_key($saved, array_flip(['brand', 'last_4', 'exp_month', 'exp_year']))]);
    }

    /**
     * Whether Stripe has a succeeded setup intent for this card and customer, as the confirmation asked for by
     * FluentCart's own check leaves behind.
     */
    private static function confirmedAtStripe(string $paymentMethodId, string $customerId, string $mode): bool
    {
        $intents = (new API())->getStripeObject('setup_intents', ['payment_method' => $paymentMethodId, 'customer' => $customerId, 'limit' => 10], $mode);
        if (is_wp_error($intents) || !is_array($intents)) {
            return false;
        }
        foreach ((array) ($intents['data'] ?? []) as $intent) {
            if (is_array($intent) && ($intent['status'] ?? '') === 'succeeded' && ($intent['payment_method'] ?? '') === $paymentMethodId) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs one of FluentCart's customer portal write routes as the signed-in customer, with only the fields its
     * route here declares. FluentCart's address and profile forms ask for the account's email too: it is always the
     * customer's own, never one the outside site sends.
     */
    private static function write(string $path, WP_REST_Request $request): WP_REST_Response
    {
        $customer = CustomerResource::getCurrentCustomer();
        if (!$customer) {
            return self::noStore(['code' => 'headless_fluentcart_no_customer', 'message' => __('This account has no customer record yet: it makes one with its first order.', 'headless-fluentcart'), 'data' => ['status' => 404]], 404);
        }
        $path = str_replace('{uuid}', (string) $request->get_param('uuid'), $path);
        $params = [];
        foreach (array_keys($request->get_attributes()['args'] ?? []) as $key) {
            if ($request->has_param($key) && $request->get_param($key) !== null) {
                $params[$key] = $request->get_param($key);
            }
        }
        if ($request->get_param('address')) {
            $params[$path === '/edit-address' ? 'id' : 'addressId'] = (int) $request->get_param('address');
        }
        if ($path === '/update' || $path === '/create-address' || $path === '/edit-address') {
            $params['email'] = (string) $customer->email;
        }
        [$status, $data] = FluentCartCall::run('POST', '/customer-profile' . $path, $params);
        return self::noStore($data, $status);
    }

    /**
     * Runs one of FluentCart's customer portal routes as the signed-in customer and answers what it answers.
     */
    private static function portal(string $method, string $path, WP_REST_Request $request): WP_REST_Response
    {
        $path = str_replace('{uuid}', (string) $request->get_param('uuid'), $path);
        $params = array_filter([
            'page'     => $request->get_param('page'),
            'per_page' => $request->get_param('per_page'),
            'search'   => $request->get_param('search'),
            'type'     => $request->get_param('type'),
        ], static fn ($v) => $v !== null && $v !== '');
        [$status, $data] = FluentCartCall::run($method, '/customer-profile' . $path, $params);
        return self::noStore($data, $status);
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
