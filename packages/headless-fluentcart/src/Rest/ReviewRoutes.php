<?php

namespace HeadlessFluentCart\Rest;

use FluentCart\App\Models\Product;
use HeadlessFluentCart\Customer\CustomerTokens;
use HeadlessFluentCart\Customer\FluentCartCall;
use HeadlessFluentCart\Plugin;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * A product's reviews, through FluentCart's own review routes (fluent-cart/v2/public/reviews), so the shop's review
 * settings (who may review, moderation, star ratings) apply as on FluentCart's own product pages.
 */
final class ReviewRoutes
{
    private const PRODUCT = '(?P<product>[a-z0-9_-]+)';

    public static function register(): void
    {
        register_rest_route(Plugin::REST_NAMESPACE, '/products/' . self::PRODUCT . '/reviews', [
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [self::class, 'list'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'page'       => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
                    'per_page'   => ['type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 50],
                    'rating'     => ['type' => 'integer', 'default' => 0, 'minimum' => 0, 'maximum' => 5],
                    'sort_by'    => ['type' => 'string', 'default' => 'created_at', 'enum' => ['created_at', 'rating']],
                    'sort_order' => ['type' => 'string', 'default' => 'DESC', 'enum' => ['ASC', 'DESC']],
                    'verified'   => ['type' => 'boolean', 'default' => false],
                ],
            ],
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [self::class, 'submit'],
                'permission_callback' => [self::class, 'reviewer'],
                'args'                => [
                    'rating'         => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
                    'title'          => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                    'content'        => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_textarea_field'],
                    'reviewer_name'  => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                    'reviewer_email' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_email'],
                ],
            ],
        ]);
        register_rest_route(Plugin::REST_NAMESPACE, '/products/' . self::PRODUCT . '/reviews/summary', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'summary'],
            'permission_callback' => [self::class, 'reviewer'],
        ]);
    }

    /**
     * Who is reviewing: the customer of a Customer-Token when one is sent, otherwise a guest, whom FluentCart takes
     * only when the shop lets anyone review.
     *
     * @return true|WP_Error
     */
    public static function reviewer(WP_REST_Request $request)
    {
        $token = (string) $request->get_header(CustomerTokens::HEADER);
        if ($token === '') {
            wp_set_current_user(0);
            return true;
        }
        return CustomerRoutes::signedIn($request);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function list(WP_REST_Request $request)
    {
        $id = self::productId($request);
        if (is_wp_error($id)) {
            return $id;
        }
        $params = [
            'page'       => (int) $request->get_param('page'),
            'per_page'   => (int) $request->get_param('per_page'),
            'sort_by'    => (string) $request->get_param('sort_by'),
            'sort_order' => (string) $request->get_param('sort_order'),
        ];
        if ((int) $request->get_param('rating') > 0) {
            $params['rating'] = (int) $request->get_param('rating');
        }
        if ($request->get_param('verified')) {
            $params['verified_only'] = 1;
        }
        [$status, $data] = FluentCartCall::run('GET', '/public/reviews/' . $id, $params);
        // The outside site draws its own reviews: FluentCart's HTML for its product page is left out.
        unset($data['reviews_html']);
        return new WP_REST_Response($data, $status);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function summary(WP_REST_Request $request)
    {
        $id = self::productId($request);
        if (is_wp_error($id)) {
            return $id;
        }
        [$status, $data] = FluentCartCall::run('GET', '/public/reviews/' . $id . '/summary');
        unset($data['stars_html']);
        return new WP_REST_Response($data, $status);
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function submit(WP_REST_Request $request)
    {
        $id = self::productId($request);
        if (is_wp_error($id)) {
            return $id;
        }
        $params = [
            'title'   => (string) $request->get_param('title'),
            'content' => (string) $request->get_param('content'),
        ];
        if ($request->get_param('rating') !== null) {
            $params['rating'] = (int) $request->get_param('rating');
        }
        if (!get_current_user_id()) {
            $params['reviewer_name'] = (string) $request->get_param('reviewer_name');
            $params['reviewer_email'] = (string) $request->get_param('reviewer_email');
        }
        [$status, $data] = FluentCartCall::run('POST', '/public/reviews/' . $id, $params);
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }

    /**
     * A published product's id, from the id or slug in the address.
     *
     * @return int|WP_Error
     */
    private static function productId(WP_REST_Request $request)
    {
        $key = (string) $request['product'];
        $query = Product::query()->where('post_status', 'publish');
        $product = ctype_digit($key) ? $query->where('ID', (int) $key)->first() : $query->where('post_name', $key)->first();
        if (!$product) {
            return new WP_Error('headless_fluentcart_product_not_found', __('No published product has that id or slug.', 'headless-fluentcart'), ['status' => 404]);
        }
        return (int) $product->ID;
    }
}
