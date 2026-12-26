<?php

namespace HeadlessFluentCart\Rest;

use FluentCart\App\Models\Product;
use HeadlessFluentCart\Plugin;
use HeadlessFluentCart\Products\ProductView;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Published products and their categories, open to anyone, like the shop's own product pages.
 */
final class ProductRoutes
{
    public const TAXONOMY = 'product-categories';

    public static function register(): void
    {
        register_rest_route(Plugin::REST_NAMESPACE, '/products', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'list'],
            'permission_callback' => '__return_true',
            'args'                => [
                'page'     => ['type' => 'integer', 'default' => 1, 'minimum' => 1, 'sanitize_callback' => 'absint'],
                'per_page' => ['type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100, 'sanitize_callback' => 'absint'],
                'search'   => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                'category' => ['type' => 'string', 'default' => '', 'sanitize_callback' => [self::class, 'slug']],
                'orderby'  => ['type' => 'string', 'default' => 'date', 'enum' => ['date', 'title', 'menu_order']],
                'order'    => ['type' => 'string', 'default' => 'desc', 'enum' => ['asc', 'desc']],
            ],
        ]);

        register_rest_route(Plugin::REST_NAMESPACE, '/products/(?P<product>[a-z0-9_-]+)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'single'],
            'permission_callback' => '__return_true',
            'args'                => [
                'product' => ['type' => 'string', 'sanitize_callback' => [self::class, 'slug']],
            ],
        ]);

        register_rest_route(Plugin::REST_NAMESPACE, '/categories', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [self::class, 'categories'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * The REST API passes the request as a second argument, which sanitize_title would take as its fallback title.
     *
     * @param mixed $value
     */
    public static function slug($value): string
    {
        return sanitize_title(is_scalar($value) ? (string) $value : '');
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function list(WP_REST_Request $request)
    {
        $perPage = (int) $request['per_page'];
        $page = (int) $request['page'];

        $query = Product::query()->where('post_status', 'publish')->with(['detail', 'variants']);

        $search = (string) $request['search'];
        if ($search !== '') {
            $query->where('post_title', 'like', '%' . $GLOBALS['wpdb']->esc_like($search) . '%');
        }

        $category = (string) $request['category'];
        if ($category !== '') {
            $term = get_term_by('slug', $category, self::TAXONOMY);
            if (!$term) {
                return new WP_Error('headless_fluentcart_unknown_category', __('There is no product category with that slug.', 'headless-fluentcart'), ['status' => 404]);
            }
            $ids = get_objects_in_term((int) $term->term_id, self::TAXONOMY);
            $ids = is_array($ids) ? array_map('intval', $ids) : [];
            $query->whereIn('ID', $ids ?: [0]);
        }

        $total = (int) (clone $query)->count();

        $orderColumns = ['date' => 'post_date', 'title' => 'post_title', 'menu_order' => 'menu_order'];
        $query->orderBy($orderColumns[(string) $request['orderby']], strtoupper((string) $request['order']));

        $products = $query->offset(($page - 1) * $perPage)->limit($perPage)->get();

        $items = [];
        foreach ($products as $product) {
            $items[] = ProductView::summary($product);
        }

        $response = new WP_REST_Response($items);
        $response->header('X-WP-Total', (string) $total);
        $response->header('X-WP-TotalPages', (string) (int) ceil($total / $perPage));
        return $response;
    }

    /**
     * One published product, by id or slug.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function single(WP_REST_Request $request)
    {
        $key = (string) $request['product'];
        $query = Product::query()->where('post_status', 'publish')->with(['detail', 'variants']);
        $product = ctype_digit($key) ? $query->where('ID', (int) $key)->first() : $query->where('post_name', $key)->first();

        if (!$product) {
            return new WP_Error('headless_fluentcart_product_not_found', __('No published product has that id or slug.', 'headless-fluentcart'), ['status' => 404]);
        }

        return new WP_REST_Response(ProductView::full($product));
    }

    public static function categories(): WP_REST_Response
    {
        $terms = get_terms(['taxonomy' => self::TAXONOMY, 'hide_empty' => false]);
        $items = [];
        if (is_array($terms)) {
            foreach ($terms as $term) {
                $items[] = [
                    'id'     => (int) $term->term_id,
                    'slug'   => (string) $term->slug,
                    'name'   => (string) $term->name,
                    'parent' => (int) $term->parent,
                    'count'  => (int) $term->count,
                ];
            }
        }
        return new WP_REST_Response($items);
    }
}
