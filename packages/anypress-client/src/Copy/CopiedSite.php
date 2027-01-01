<?php

namespace AnyPressClient\Copy;

/**
 * Pages copied from another website ("A copy of my website") keep that site's look while every piece stays a block:
 * the site's own stylesheets (copied into uploads), its page and body classes, and its own page template, on the site
 * and in the editor's canvas. Blocks carry what core blocks can't hold in `anypressAttrs` (CopiedBlocks puts it back
 * when they render); copied menus are CopiedMenus. Nothing here runs on a page that isn't a copied one.
 */
class CopiedSite
{
    /** The copied site's look: `css` (local stylesheet addresses), `bodyClass`, `htmlClass`, `htmlStyle`. */
    public const LOOK = 'anypress_copied_site';
    /** The page template a copied page uses (the page alone, laid out by the copied site's stylesheets). */
    public const TEMPLATE = 'copied-page';
    /** The core blocks a copy uses, which take the `anypressAttrs` setting. */
    private const BLOCKS = ['core/group', 'core/heading', 'core/paragraph', 'core/list', 'core/list-item', 'core/details', 'core/image', 'core/video', 'core/navigation', 'core/navigation-link', 'core/navigation-submenu'];
    /** Style handles that stay on a copied page: its own, the admin bar's and the animation player's. */
    private const KEEP_STYLES = '/^(anypress-copied-|admin-bar|dashicons|am-lottieplayer|gb-lottie)/';

    public function __construct()
    {
        add_action('init', [$this, 'register']);
        add_filter('register_block_type_args', [$this, 'block_args'], 10, 2);
        add_action('wp', [$this, 'page_setup']);
        add_action('wp_enqueue_scripts', [$this, 'page_styles'], 20);
        add_action('wp_print_styles', [$this, 'only_own_styles'], 100);
        add_action('enqueue_block_assets', [$this, 'editor_styles']);
        add_filter('block_editor_settings_all', [$this, 'editor_settings'], 10, 2);
        add_action('admin_print_styles', [$this, 'keep_admin_look'], 1);
        // A copied page keeps its own template even as the home page (the theme's front-page template would win otherwise).
        add_filter('frontpage_template_hierarchy', [$this, 'template_first']);
        add_filter('page_template_hierarchy', [$this, 'template_first']);
        new CopiedBlocks();
        new CopiedMenus();
    }

    /** The copied site's look, as the import saved it. */
    public static function look(): array
    {
        return (array) get_option(self::LOOK, []);
    }

    /** Whether the page being shown (on the site, not in wp-admin) is a copied page. */
    public static function here(): bool
    {
        return !is_admin() && is_singular() && self::is_copied(get_queried_object_id());
    }

    /** Whether a post uses the copied page template. */
    public static function is_copied($post): bool
    {
        return (bool) $post && self::TEMPLATE === get_page_template_slug($post);
    }

    public function register(): void
    {
        register_block_template('anypress-client//' . self::TEMPLATE, [
            'title' => __('Copied website page', 'anypress-client'),
            'description' => __('The page alone, laid out by the copied website\'s own stylesheets.', 'anypress-client'),
            'post_types' => ['page'],
            'content' => '<!-- wp:post-content {"tagName":"div"} /-->',
        ]);
        wp_register_script_module('anypress-copied-site', self::asset('view.js'), ['@wordpress/interactivity'], ANYPRESS_CLIENT_VERSION);
        // Registered now: a block theme draws the page before wp_head, and blocks add their own rules to it as they render.
        wp_register_style('anypress-copied-site', self::asset('copied-site.css'), [], ANYPRESS_CLIENT_VERSION);
    }

    /** The blocks a copy uses take `anypressAttrs`: the piece's own tag, aria and data attributes, and its controls. */
    public function block_args(array $args, string $name): array
    {
        if (in_array($name, self::BLOCKS, true)) {
            $args['attributes']['anypressAttrs'] = ['type' => 'object'];
        }
        return $args;
    }

    /** A copied page: WordPress's own additions that the copied stylesheets don't expect stay off. */
    public function page_setup(): void
    {
        if (!self::here()) {
            return;
        }
        remove_filter('render_block', 'wp_render_layout_support_flag');
        remove_action('wp_head', 'print_emoji_detection_script', 7);
        remove_action('wp_print_styles', 'print_emoji_styles');
        remove_action('wp_enqueue_scripts', 'wp_enqueue_block_template_skip_link');
        remove_action('wp_footer', 'the_block_template_skip_link');
        // The theme's fonts stay off: a theme font with the copied site's font name would take its place.
        remove_action('wp_head', 'wp_print_font_faces', 50);
        remove_action('wp_head', 'wp_print_font_faces_from_style_variations', 50);
        add_filter('run_wptexturize', '__return_false');
        add_filter('body_class', [$this, 'body_class']);
        add_filter('language_attributes', [$this, 'html_attributes']);
    }

    public function body_class(array $classes): array
    {
        return array_merge($classes, self::classes((string) (self::look()['bodyClass'] ?? '')));
    }

    public function html_attributes(string $out): string
    {
        $look = self::look();
        $class = implode(' ', self::classes((string) ($look['htmlClass'] ?? '')));
        $style = trim((string) ($look['htmlStyle'] ?? ''));
        return $out . ('' !== $class ? ' class="' . esc_attr($class) . '"' : '') . ('' !== $style ? ' style="' . esc_attr($style) . '"' : '');
    }

    /** The copied site's stylesheets and the copy's own, on a copied page. */
    public function page_styles(): void
    {
        if (!self::here()) {
            return;
        }
        foreach (self::stylesheets() as $i => $url) {
            wp_enqueue_style('anypress-copied-' . $i, $url, [], self::version());
        }
        wp_enqueue_style('anypress-copied-site');
    }

    /** Only the copied site's stylesheets, the admin bar's and the animation player's stay on a copied page. */
    public function only_own_styles(): void
    {
        if (!self::here()) {
            return;
        }
        foreach ((array) wp_styles()->queue as $handle) {
            if (!preg_match(self::KEEP_STYLES, (string) $handle)) {
                wp_dequeue_style($handle);
            }
        }
    }

    /** In the editor a copied page looks as it does on the site: its own stylesheets in the editor's canvas. */
    public function editor_styles(): void
    {
        if (!is_admin() || !self::is_copied(get_post())) {
            return;
        }
        foreach (self::stylesheets() as $i => $url) {
            wp_enqueue_style('anypress-copied-editor-' . $i, $url, [], self::version());
        }
    }

    /**
     * The editor's canvas for a copied page drops the theme's own colours, fonts and layout, and gets the copied site's
     * page-wide rules (its fonts hang on classes of the page itself), so blocks look the same in the editor as on the site.
     */
    public function editor_settings(array $settings, $context): array
    {
        if (!self::is_copied($context->post ?? null)) {
            return $settings;
        }
        unset($settings['__experimentalFeatures']['layout']);
        $settings['__experimentalFeatures']['useRootPaddingAwareAlignments'] = false;
        $settings['styles'] = array_values(array_filter((array) ($settings['styles'] ?? []), static fn ($style): bool => empty($style['isGlobalStyles']) && !in_array($style['__unstableType'] ?? '', ['globalStyles', 'theme'], true)));
        $editor = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/copied-site/copied-site-editor.css'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file in this plugin.
        $settings['styles'][] = ['css' => self::page_rules() . $editor, '__unstableType' => 'user', 'isGlobalStyles' => false];
        return $settings;
    }

    /** The screen around the editor's canvas keeps WordPress's look (the canvas has its own copy of the copied styles). */
    public function keep_admin_look(): void
    {
        foreach ((array) wp_styles()->queue as $handle) {
            if (str_starts_with((string) $handle, 'anypress-copied-editor-')) {
                wp_dequeue_style($handle);
            }
        }
    }

    public function template_first(array $templates): array
    {
        $id = (int) get_queried_object_id();
        return $id && self::is_copied($id) ? array_merge([self::TEMPLATE], $templates) : $templates;
    }

    /** The copied site's rules for its page-wide classes (on <html> and <body>), set on the editor's canvas. */
    private static function page_rules(): string
    {
        $look = self::look();
        $classes = self::classes(($look['htmlClass'] ?? '') . ' ' . ($look['bodyClass'] ?? ''));
        $css = '';
        foreach (self::stylesheets() as $url) {
            $file = str_replace(content_url(), WP_CONTENT_DIR, $url);
            $text = is_readable($file) ? (string) file_get_contents($file) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file in this site's uploads.
            foreach ($classes as $class) {
                if (preg_match_all('/(?<=^|[}\s])\.' . preg_quote($class, '/') . '\s*\{[^}]*\}/', $text, $rules)) {
                    foreach ($rules[0] as $rule) {
                        $css .= ':root,.editor-styles-wrapper' . substr($rule, (int) strpos($rule, '{'));
                    }
                }
            }
        }
        return $css;
    }

    /** The copied stylesheets' version: when the copy was last imported, so browsers fetch a new import. */
    private static function version(): string
    {
        return (string) (self::look()['imported'] ?? ANYPRESS_CLIENT_VERSION);
    }

    /** The copied site's stylesheets: addresses in this site's uploads only. */
    private static function stylesheets(): array
    {
        $uploads = wp_get_upload_dir()['baseurl'];
        return array_values(array_filter(array_map('strval', (array) (self::look()['css'] ?? [])), static fn (string $url): bool => str_starts_with($url, $uploads . '/')));
    }

    /** Class names from a space-separated list, each one a valid class name. */
    public static function classes(string $names): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim($names), -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn (string $c): bool => (bool) preg_match('/^-?[_a-zA-Z][-_a-zA-Z0-9:\/\[\].%]*$/', $c)));
    }

    /** The address of a file in assets/copied-site. */
    public static function asset(string $file): string
    {
        return plugins_url('assets/copied-site/' . $file, dirname(__DIR__, 2) . '/anypress-client.php');
    }
}
