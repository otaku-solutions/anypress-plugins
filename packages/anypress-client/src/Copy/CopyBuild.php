<?php

namespace AnyPressClient\Copy;

/**
 * "A copy of my website", step 2 of 3: the copied pages are made in the page editor itself
 * (wp-admin/post-new.php?post_type=page&anypress-copy=<the import's token>, the link the import hands out), with each block's own createBlock and serialize, so every
 * page is saved exactly as its blocks save themselves and opens in the editor without a single "invalid block". Then
 * step 3 runs (CopyFinish). The routes give the page build the plan and save what it makes.
 */
class CopyBuild
{
    private const ROUTE = '/copy';
    /** The query flag that turns the page editor into the copy's build screen. */
    public const FLAG = 'anypress-copy';
    /** The lock an import's last write and a finish hold, so neither runs into the other (WordPress's upgrader lock). */
    private const LOCK = 'anypress_copied_site';

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'routes']);
        add_action('enqueue_block_editor_assets', [$this, 'build_screen']);
    }

    public static function allowed(): bool
    {
        return current_user_can('manage_options');
    }

    public function routes(): void
    {
        $ns = \AnyPressClient\Features\PluginBootstrap::API_V1_NAMESPACE;
        // Every step names the import it builds (the build link's token): a step from another import, or none, is refused.
        $token = ['token' => ['type' => 'string', 'required' => true, 'pattern' => '^[A-Za-z0-9]{16,64}$']];
        register_rest_route($ns, self::ROUTE . '/plan', ['methods' => 'GET', 'callback' => [$this, 'plan'], 'permission_callback' => [self::class, 'allowed'], 'args' => $token]);
        register_rest_route($ns, self::ROUTE . '/page', [
            'methods' => 'POST',
            'callback' => [$this, 'save_page'],
            'permission_callback' => [self::class, 'allowed'],
            'args' => [
                'key' => ['type' => 'string', 'required' => true, 'pattern' => '^[a-z0-9_-]+$'],
                'content' => ['type' => 'string', 'required' => true],
                'invalid' => ['type' => 'integer', 'default' => 0],
                'html' => ['type' => 'integer', 'default' => 0],
            ] + $token,
        ]);
        register_rest_route($ns, self::ROUTE . '/finish', ['methods' => 'POST', 'callback' => [$this, 'finish'], 'permission_callback' => [self::class, 'allowed'], 'args' => $token]);
    }

    /** The link that builds an import's pages: the page editor with the import's token. */
    public static function link(string $token): string
    {
        return admin_url('post-new.php?post_type=page&' . self::FLAG . '=' . rawurlencode($token));
    }

    /** The page editor, opened with the flag, builds the copied pages (build.js) once its blocks are registered. */
    public function build_screen(): void
    {
        // Only the link the import handed out starts the build: its token is the import's, unguessable and used once.
        $token = isset($_GET[self::FLAG]) ? sanitize_text_field(wp_unslash($_GET[self::FLAG])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the check; every save goes through the REST routes with their nonce.
        if ('' === $token || !self::allowed() || self::not_ready($token)) {
            return;
        }
        wp_enqueue_script('anypress-copy-build', CopiedSite::asset('build.js'), ['wp-blocks', 'wp-api-fetch', 'wp-data', 'wp-block-editor'], ANYPRESS_CLIENT_VERSION, true);
        wp_localize_script('anypress-copy-build', 'anypressCopyBuild', [
            'route' => '/' . \AnyPressClient\Features\PluginBootstrap::API_V1_NAMESPACE . self::ROUTE,
            'token' => $token,
            'home' => home_url('/'),
            'done' => esc_html__('Your copied website is ready.', 'anypress-client'),
            'working' => esc_html__('Making your copied pages', 'anypress-client'),
            'stopped' => esc_html__('Nothing was published: these copied pages are missing pieces:', 'anypress-client'),
        ]);
    }

    /**
     * What the build needs: every page's blocks with the copied site's picture addresses moved to their Media Library
     * copies (and their ids), each page's forms, the menus, in build order (home first, parents before their pages).
     */
    public function plan(\WP_REST_Request $request): \WP_REST_Response
    {
        $wait = self::not_ready((string) $request['token']);
        if ($wait) {
            return $wait;
        }
        $read = CopyImport::saved();
        $state = (array) get_option(CopyImport::STATE, []);
        $media = (array) ($state['media'] ?? []);
        $pages = [];
        foreach ((array) ($read['pages'] ?? []) as $key => $page) {
            $pages[(string) $key] = ['title' => self::title((string) ($page['title'] ?? '')), 'blocks' => self::remap((array) ($page['blocks'] ?? []), $media), 'menus' => self::remap((array) ($page['menus'] ?? []), $media)];
        }
        uksort($pages, static fn ($a, $b) => 'home' === $a ? -1 : ('home' === $b ? 1 : strcmp((string) $a, (string) $b)));
        return new \WP_REST_Response(['pages' => $pages, 'forms' => (array) ($state['pageForms'] ?? []), 'menus' => (array) ($state['menus'] ?? []), 'pageMenus' => (array) ($state['pageMenus'] ?? []), 'media' => array_values($media)]);
    }

    /** A page's own title: the part of the copied site's title before " | Site name". */
    public static function title(string $title): string
    {
        return trim(explode('|', $title)[0]);
    }

    /** Any copied picture address, anywhere in a value, becomes its Media Library copy's address. */
    public static function remap($value, array $media)
    {
        if (is_string($value)) {
            return $media[$value]['url'] ?? $value;
        }
        if (is_array($value)) {
            return array_map(static fn ($v) => self::remap($v, $media), $value);
        }
        return $value;
    }

    /** Saves one built page at its place (parents first: a parent the copied site has no page for is a draft). */
    public function save_page(\WP_REST_Request $request): \WP_REST_Response
    {
        $wait = self::not_ready((string) $request['token']);
        if ($wait) {
            return $wait;
        }
        $key = (string) $request['key'];
        $read = CopyImport::saved();
        if (!isset($read['pages'][$key])) {
            return new \WP_REST_Response(['message' => 'No such copied page.'], 404);
        }
        $state = (array) get_option(CopyImport::STATE, []);
        $ids = (array) ($state['pages'] ?? []);
        $path = 'home' === $key ? [] : explode('__', $key);
        $parent = 0;
        $last = count($path) - 1;
        for ($i = 0; $i < $last; $i++) {
            $pkey = implode('__', array_slice($path, 0, $i + 1));
            if (empty($ids[$pkey]) || !get_post((int) $ids[$pkey])) {
                $ids[$pkey] = (int) wp_insert_post(['post_type' => 'page', 'post_status' => isset($read['pages'][$pkey]) ? 'publish' : 'draft', 'post_title' => ucfirst(str_replace('-', ' ', $path[$i])), 'post_name' => $path[$i], 'post_parent' => $parent]);
            }
            $parent = (int) $ids[$pkey];
        }
        $post = [
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_title' => self::title((string) $read['pages'][$key]['title']) ?: __('Home', 'anypress-client'),
            'post_content' => (string) $request['content'],
            'post_parent' => $parent,
            'post_name' => $path ? end($path) : 'home-copy',
            'page_template' => CopiedSite::TEMPLATE,
        ];
        if (!empty($ids[$key]) && get_post((int) $ids[$key])) {
            $post['ID'] = (int) $ids[$key];
        }
        // Blocks were serialized by the editor: saved as they are, by someone who may edit the site's code anyway.
        $id = wp_insert_post(wp_slash($post), true);
        if (is_wp_error($id)) {
            return new \WP_REST_Response(['message' => $id->get_error_message()], 500);
        }
        update_post_meta($id, '_wp_page_template', CopiedSite::TEMPLATE);
        $ids[$key] = (int) $id;
        $state['pages'] = $ids;
        $state['checks'][$key] = ['invalid' => (int) $request['invalid'], 'html' => (int) $request['html']];
        // The finish waits for every page of this import to be saved (the import empties the list).
        $state['saved'][$key] = true;
        update_option(CopyImport::STATE, $state, false);
        return new \WP_REST_Response(['id' => (int) $id, 'link' => get_permalink($id)]);
    }

    public function finish(\WP_REST_Request $request): \WP_REST_Response
    {
        return self::finish_once((string) $request['token']);
    }

    /**
     * Step 3, once per import, after every one of its pages is saved: afterwards its build link, plan and saves are
     * refused until the next import. A finish whose links could not all be written can run again. `null` as the token:
     * the site's own command line.
     */
    public static function finish_once(?string $token): \WP_REST_Response
    {
        $done = self::locked(static fn () => self::not_ready($token) ?? self::unsaved() ?? self::finish_now());
        return $done ?? new \WP_REST_Response(['message' => __('The copy is being imported or finished right now. Try again in a minute.', 'anypress-client')], 409);
    }

    /** The answer while a page of this import was not saved yet: the finish would give addresses to half a copy. */
    private static function unsaved(): ?\WP_REST_Response
    {
        $state = (array) get_option(CopyImport::STATE, []);
        $missing = array_diff(array_map('strval', array_keys((array) (CopyImport::saved()['pages'] ?? []))), array_map('strval', array_keys((array) ($state['saved'] ?? []))));
        /* translators: %s: the copied pages not built yet, such as "home, about". */
        return $missing ? new \WP_REST_Response(['message' => sprintf(__('These copied pages are not built yet: %s. Open the build link to build them.', 'anypress-client'), implode(', ', $missing))], 409) : null;
    }

    private static function finish_now(): \WP_REST_Response
    {
        $result = (new CopyFinish())->run();
        $state = (array) get_option(CopyImport::STATE, []);
        $result['checks'] = (array) ($state['checks'] ?? []);
        if ($result['linksFailed'] > 0) {
            return new \WP_REST_Response(['message' => __('Some copied pages could not be saved with their new links. Finish the copy again.', 'anypress-client')] + $result, 500);
        }
        [$state, $retired] = CopyImport::retire($state);
        $state['build'] = '';
        update_option(CopyImport::STATE, $state, false);
        $result['log'] = array_merge($result['log'], $retired);
        return new \WP_REST_Response($result);
    }

    /**
     * Runs $work while no other import or finish writes the copy's state, waiting up to $wait seconds for one that
     * does. Null when it could not start. A lock older than an hour was left by a request that died.
     */
    public static function locked(callable $work, int $wait = 0)
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        $until = time() + $wait;
        while (!\WP_Upgrader::create_lock(self::LOCK)) {
            if (time() >= $until) {
                return null;
            }
            sleep(1);
        }
        try {
            return $work();
        } finally {
            \WP_Upgrader::release_lock(self::LOCK);
        }
    }

    /**
     * The answer while there is nothing to build: the last import did not bring everything in (nothing is built from an
     * incomplete copy), or its pages were already built (each import is built once, by the import that asked for it).
     */
    public static function not_ready(?string $token = null): ?\WP_REST_Response
    {
        $state = (array) get_option(CopyImport::STATE, []);
        if (empty($state['ready'])) {
            return new \WP_REST_Response(['message' => __('The last import of the website did not bring in every stylesheet and picture, so no page is built from it. Import it again.', 'anypress-client')], 409);
        }
        $build = is_string($state['build'] ?? null) ? $state['build'] : '';
        if ('' === $build) {
            return new \WP_REST_Response(['message' => __('These copied pages are already built. Import the website again to build them again.', 'anypress-client')], 409);
        }
        // null: the site's own command line, run by someone who can already change anything.
        return null === $token || hash_equals($build, $token) ? null : new \WP_REST_Response(['message' => __('This build belongs to another import of the website. Open the build link from the latest import.', 'anypress-client')], 409);
    }
}
