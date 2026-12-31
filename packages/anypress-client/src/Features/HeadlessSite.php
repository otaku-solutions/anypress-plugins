<?php

namespace AnyPressClient\Features;

/**
 * A Headless store: the CRM, emails and support desk behind a website or app built somewhere else. It has no public
 * pages of its own, so a visit to one goes to the business's own website (Settings > General, "Your website's
 * address"), and search engines are told to leave it out. wp-admin, sign-in, the REST API and admin-ajax don't reach
 * template_redirect and keep working, and so do FluentCRM's own pages (its incoming webhooks, unsubscribe and email
 * preference links) and FluentCart's (`?fluent-cart=` payment webhooks, downloads and receipts), which they answer
 * on init before any page loads.
 */
class HeadlessSite
{
    /** The site type (roles.json key) this is for. */
    public const SITE_TYPE = 'headless';
    /** The business's own website, where front-end visits go. */
    public const SITE_URL = 'anypress_headless_site_url';

    public function __construct()
    {
        add_action('template_redirect', [$this, 'send_visitors_away'], 0);
        add_filter('robots_txt', [$this, 'robots_txt'], 99);
        add_filter('wp_robots', 'wp_robots_no_robots');
        add_action('admin_init', [$this, 'register_setting']);
    }

    /** Whether this store's site types include Headless (a store made before the rename says `back-office`). */
    public static function applies(): bool
    {
        if (!PluginBootstrap::is_store()) {
            return false;
        }
        $roles = RolesManager::current_names(array_map(static fn ($role) => trim((string) $role), (array) get_option(PluginBootstrap::TENANT_ROLES, [])));
        return in_array(self::SITE_TYPE, $roles, true);
    }

    public static function init(): void
    {
        if (self::applies()) {
            new self();
        }
    }

    /** The business's own website, or '' when the owner hasn't set it. */
    public static function site_url(): string
    {
        return esc_url_raw((string) get_option(self::SITE_URL, ''), ['http', 'https']);
    }

    /**
     * A page visit goes to the business's own website. Only GET and HEAD: anything sent to the store (a webhook,
     * a form) is left to whatever answers it; robots.txt and the site icon stay here. Without an address there is nowhere to send people, so the visit
     * gets a plain "not found" page.
     */
    public function send_visitors_away(): void
    {
        $method = strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET')));
        if (!in_array($method, ['GET', 'HEAD'], true) || is_robots() || is_favicon() || is_preview() || is_customize_preview()) {
            return;
        }
        $target = self::site_url();
        if ($target !== '') {
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the owner's own website, set in Settings.
            wp_redirect($target, 302, 'AnyPress');
            exit;
        }
        wp_die(
            esc_html__('This site has no public pages.', 'anypress-client'),
            esc_html__('Not found', 'anypress-client'),
            ['response' => 404]
        );
    }

    /** robots.txt keeps every crawler out. */
    public function robots_txt(): string
    {
        return "User-agent: *\nDisallow: /\n";
    }

    /** Settings > General: "Your website's address", where visits to the store's pages go. */
    public function register_setting(): void
    {
        register_setting('general', self::SITE_URL, [
            'type' => 'string',
            'sanitize_callback' => static fn ($value) => esc_url_raw(trim((string) $value), ['http', 'https']),
            'default' => '',
            'show_in_rest' => false,
        ]);
        add_settings_field(
            self::SITE_URL,
            esc_html__("Your website's address", 'anypress-client'),
            [$this, 'render_field'],
            'general',
            'default',
            ['label_for' => self::SITE_URL]
        );
    }

    public function render_field(): void
    {
        printf(
            '<input name="%1$s" type="url" id="%1$s" value="%2$s" class="regular-text code" placeholder="https://" /><p class="description">%3$s</p>',
            esc_attr(self::SITE_URL),
            esc_attr(self::site_url()),
            esc_html__('This site runs behind your own website or app and has no public pages: visitors who open one go to this address.', 'anypress-client')
        );
    }
}
