<?php

namespace AnyPressClient\Features;

/**
 * A clean wp-admin on a store: the plugins that come with the website (every plugin roles.json lists) don't ask the
 * owner to upgrade to a paid version, leave a review or try another product, and don't show their own notices. Their
 * setup is done when the store is made (the template's presets and the owner's details from the purchase), and what
 * is set up or connected is on Dashboard > Your plan. The owner's own plugins are left as they are.
 *
 * Also hidden: WordPress's update notices for what the store's version manages (WordPress itself and the included
 * plugins), and screens owners have no use for (the theme and plugin file editors, the background-job list).
 *
 * Admin requests only, and only on a store. A site can turn it off with the anypress_client/clean_admin filter.
 */
class CleanAdmin
{
    /** Submenu titles that sell something rather than do something. */
    public const UPSELL_MENU = '/\b(upgrade|go pro|get pro|pro features|premium|pricing|add-?ons|extensions|try [a-z]+!?|[a-z]+ sale|deals?)\b/i';

    /** An included plugin's own help, support or documentation page: links to its maker's docs and support forum. */
    public const HELP_MENU = '/^\s*(help|support|help\s*(&|&amp;|and)\s*support|get help|documentation|docs)\s*$/i';

    /** Plugins screen links that sell something or ask for a review. */
    public const UPSELL_LINK = '/\b(upgrade|go pro|get pro|unlock pro|pro version|premium|pricing|buy|review|rate us|rate it|add-?ons|check update)\b/i';

    /**
     * Wording of a banner or box selling an included plugin's Pro version ("Unlock more with Fluent Forms Pro",
     * "Bookmarking tickets is a pro feature. Please upgrade ..."). Their apps draw these without a hook, so they are
     * found by their text. A plugin's licence screen and a short "Pro" tag next to a locked option don't match.
     */
    public const PROMO_TEXT = '^\\s*(unlock more with [\\w ]{1,40} pro|upgrade to [\\w ]{1,40} pro\\b[^.]{0,60}\\.?|love [\\w ]{1,30}\\? upgrade to pro[^.!]{0,60}[.!]?|unlock pro features|[\\w ,]{1,60} (is|are) an? pro feature\\. please upgrade[^.]{0,80}\\.?|integrations available in [\\w ]{1,40} pro)\\s*$';

    /** Screens a store owner never needs. */
    public const HIDDEN_SCREENS = [
        'index.php' => ['update-core.php'],
        'tools.php' => ['action-scheduler', 'theme-editor.php', 'plugin-editor.php'],
        'themes.php' => ['theme-editor.php'],
        'plugins.php' => ['plugin-editor.php'],
    ];

    /** @var string[]|null plugin folders (or single-file plugins) the template manages */
    private static ?array $managed = null;

    /** @var string[]|null plugin folders this store's site type turns on (null: no site type found, hide nothing) */
    private static ?array $planned = null;

    public function __construct()
    {
        if (!is_admin() || !PluginBootstrap::is_store()) {
            return;
        }
        // Before the admin menu is built (admin_menu runs before admin_init).
        add_action('init', [$this, 'hooks'], 1);
    }

    public function hooks(): void
    {
        if (!apply_filters('anypress_client/clean_admin', true) || self::managed_folders() === []) {
            return;
        }
        foreach (['admin_notices', 'all_admin_notices', 'user_admin_notices'] as $hook) {
            add_action($hook, [$this, 'drop_managed_notices'], PHP_INT_MIN);
        }
        add_action('admin_menu', [$this, 'tidy_menu'], PHP_INT_MAX);
        add_filter('plugin_action_links', [$this, 'plugin_links'], PHP_INT_MAX, 2);
        add_filter('plugin_row_meta', [$this, 'plugin_links'], PHP_INT_MAX, 2);
        // A plugin's own plugin_action_links_<file> filter runs after the general one, so filter that too.
        add_action('load-plugins.php', [$this, 'plugin_links_per_plugin']);
        // Included plugins this site type doesn't use stay off and out of the Plugins screen.
        add_filter('all_plugins', [$this, 'hide_unplanned_plugins'], PHP_INT_MAX);
        add_filter('plugin_auto_update_setting_html', [$this, 'auto_update_html'], PHP_INT_MAX, 2);
        add_filter('site_transient_update_plugins', [$this, 'hide_managed_updates']);
        add_filter('wp_get_update_data', [$this, 'update_counts'], PHP_INT_MAX);
        add_filter('admin_footer_text', '__return_empty_string', PHP_INT_MAX);
        // The platform's own must-use plugins and drop-ins (page cache, mail, plan limits) are not the owner's to manage.
        add_filter('show_advanced_plugins', [$this, 'hide_platform_plugins'], PHP_INT_MAX, 2);
        add_filter('update_footer', '__return_empty_string', PHP_INT_MAX);
        add_action('admin_head', [$this, 'hide_in_page_upsells']);
        // FluentCRM's own switches for a host with its own help: its Tutorial buttons, docs links and review box.
        add_filter('fluent_crm/show_docs', '__return_false');
        add_filter('fluent_crm/show_review_widget', '__return_false');
        // FluentHub draws its own sidebar from the Fluent plugins' menus, so tidy that one too.
        add_filter('fluent_toolkit/unified_apps', [$this, 'tidy_hub_apps'], PHP_INT_MAX);
    }

    /**
     * FluentHub's sidebar: each Fluent app's items and sub-items lose the ones that sell something or are the
     * plugin's own help pages, as in the WordPress menu.
     *
     * @param mixed $apps
     * @return mixed
     */
    public function tidy_hub_apps($apps)
    {
        if (!is_array($apps)) {
            return $apps;
        }
        $drop = static function ($items) use (&$drop) {
            if (!is_array($items)) {
                return $items;
            }
            foreach ($items as $key => $item) {
                $title = trim(wp_strip_all_tags((string) ($item['title'] ?? '')));
                if ($title !== '' && (preg_match(self::UPSELL_MENU, $title) || preg_match(self::HELP_MENU, $title))) {
                    unset($items[$key]);
                } elseif (isset($item['sub_menu'])) {
                    $items[$key]['sub_menu'] = $drop($item['sub_menu']);
                }
            }
            return $items;
        };
        foreach ($apps as $slug => $app) {
            if (is_array($app) && isset($app['items'])) {
                $apps[$slug]['items'] = $drop($app['items']);
            }
        }
        return $apps;
    }

    /** The folders of the plugins any site type turns on (and the MCP Adapter). */
    public static function managed_folders(): array
    {
        if (self::$managed !== null) {
            return self::$managed;
        }
        $roles = file_exists(AdminRolesSettings::ROLES_FILE_PATH) ? json_decode((string) file_get_contents(AdminRolesSettings::ROLES_FILE_PATH), true) : null;
        $files = is_array($roles) ? RolesManager::managed_plugins($roles) : [];

        self::$managed = array_values(array_unique(array_map(static fn ($file) => explode('/', $file)[0], $files)));

        return self::$managed;
    }

    /** The folders of the plugins this store's site type turns on (and the MCP Adapter, and Polylang while Languages is on), or null when no site type matches. */
    public static function planned_folders(): ?array
    {
        if (self::$planned !== null) {
            return self::$planned === ['*'] ? null : self::$planned;
        }
        $roles = file_exists(AdminRolesSettings::ROLES_FILE_PATH) ? json_decode((string) file_get_contents(AdminRolesSettings::ROLES_FILE_PATH), true) : null;
        $user_roles = array_values(array_filter(array_map('strval', (array) get_option(PluginBootstrap::TENANT_ROLES, []))));
        $plan = is_array($roles) ? RolesManager::plan_for($user_roles, $roles) : ['matched' => []];
        if ($plan['matched'] === []) {
            self::$planned = ['*'];

            return null;
        }
        $files = Languages::with_polylang(array_merge($plan['plugins'], [McpServer::PLUGIN]));

        self::$planned = array_values(array_unique(array_map(static fn ($file) => explode('/', $file)[0], $files)));

        return self::$planned;
    }

    /** On the Plugins screen: no rows for included plugins this site type doesn't use (they are off and can't be used here). */
    public function hide_unplanned_plugins($plugins)
    {
        $planned = self::planned_folders();
        if (!is_array($plugins) || $planned === null) {
            return $plugins;
        }
        foreach (array_keys($plugins) as $file) {
            if (self::is_managed((string) $file) && !in_array(explode('/', (string) $file)[0], $planned, true)) {
                unset($plugins[$file]);
            }
        }

        return $plugins;
    }

    /** The store's version keeps the included plugins up to date, so their rows don't offer auto-updates. */
    public function auto_update_html($html, $plugin_file)
    {
        return self::is_managed((string) $plugin_file) ? '' : $html;
    }

    /** Whether a plugin file (as WordPress names it, e.g. fluent-crm/fluent-crm.php) comes with the website. */
    public static function is_managed(string $plugin_file): bool
    {
        return in_array(explode('/', $plugin_file)[0], self::managed_folders(), true);
    }

    /** The plugin folder a callback's code is in, or null for WordPress itself and anything outside wp-content/plugins. */
    public static function plugin_of($callback): ?string
    {
        if ($callback === null) {
            return null;
        }
        try {
            if (is_string($callback) && str_contains($callback, '::')) {
                $callback = explode('::', $callback, 2);
            }
            if (is_array($callback) && count($callback) === 2) {
                $file = (new \ReflectionMethod($callback[0], $callback[1]))->getFileName();
            } elseif ($callback instanceof \Closure || (is_string($callback) && function_exists($callback))) {
                $file = (new \ReflectionFunction($callback))->getFileName();
            } elseif (is_object($callback) && method_exists($callback, '__invoke')) {
                $file = (new \ReflectionMethod($callback, '__invoke'))->getFileName();
            } else {
                return null;
            }
        } catch (\ReflectionException $e) {
            return null;
        }
        $dir = wp_normalize_path(WP_PLUGIN_DIR) . '/';
        $file = wp_normalize_path((string) $file);
        if (!str_starts_with($file, $dir)) {
            return null;
        }

        return explode('/', substr($file, strlen($dir)))[0];
    }

    /** Removes the notices the included plugins add, and WordPress's own update notice, before they print. */
    public function drop_managed_notices(): void
    {
        global $wp_filter;
        $hook = current_filter();
        remove_action('admin_notices', 'update_nag', 3);
        remove_action('network_admin_notices', 'update_nag', 3);
        remove_action('admin_notices', 'maintenance_nag', 10);
        if (!isset($wp_filter[$hook])) {
            return;
        }
        foreach ($wp_filter[$hook]->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $plugin = self::plugin_of($callback['function']);
                if ($plugin !== null && in_array($plugin, self::managed_folders(), true)) {
                    remove_action($hook, $callback['function'], $priority);
                }
            }
        }
    }

    /** Takes out menu items that sell something, the included plugins' own help pages, and screens owners have no use for. */
    public function tidy_menu(): void
    {
        global $submenu;
        foreach (self::HIDDEN_SCREENS as $parent => $pages) {
            foreach ($pages as $page) {
                remove_submenu_page($parent, $page);
            }
        }
        foreach ((array) $submenu as $parent => $items) {
            // Only the included plugins' own menus: an owner's plugin keeps its Extensions or Add-ons page.
            $parent_plugin = self::plugin_of(self::page_callback(get_plugin_page_hookname((string) $parent, '')));
            foreach ((array) $items as $i => $item) {
                $title = trim(wp_strip_all_tags((string) ($item[0] ?? '')));
                if ($title === '' || (!preg_match(self::UPSELL_MENU, $title) && !preg_match(self::HELP_MENU, $title))) {
                    continue;
                }
                $plugin = self::plugin_of(self::page_callback(get_plugin_page_hookname((string) ($item[2] ?? ''), (string) $parent))) ?? $parent_plugin;
                if ($plugin !== null && in_array($plugin, self::managed_folders(), true)) {
                    unset($submenu[$parent][$i]);
                }
            }
        }
    }

    /** On the Plugins screen, an included plugin's row keeps its Settings links but loses upgrade and review links. */
    public function plugin_links($links, $plugin_file)
    {
        if (!is_array($links) || !self::is_managed((string) $plugin_file)) {
            return $links;
        }

        return array_filter($links, static fn ($link) => !preg_match(self::UPSELL_LINK, wp_strip_all_tags((string) $link)));
    }

    public function plugin_links_per_plugin(): void
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach (array_keys(get_plugins()) as $file) {
            if (self::is_managed($file)) {
                add_filter('plugin_action_links_' . $file, [$this, 'plugin_links'], PHP_INT_MAX, 2);
            }
        }
    }

    /** The store's version brings new copies of the included plugins, so WordPress doesn't offer to update them. */
    public function hide_managed_updates($updates)
    {
        if (!is_object($updates) || empty($updates->response) || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            return $updates;
        }
        foreach (array_keys((array) $updates->response) as $file) {
            if (self::is_managed((string) $file)) {
                $updates->no_update[$file] = $updates->response[$file];
                unset($updates->response[$file]);
            }
        }

        return $updates;
    }

    /** WordPress itself comes with the store's version too: no "Updates" count for it in the menu. */
    public function update_counts($data)
    {
        if (!is_array($data) || !isset($data['counts']['wordpress'])) {
            return $data;
        }
        $data['counts']['wordpress'] = 0;
        $data['counts']['total'] = (int) ($data['counts']['plugins'] ?? 0) + (int) ($data['counts']['themes'] ?? 0) + (int) ($data['counts']['translations'] ?? 0);
        $data['title'] = '';

        return $data;
    }

    /**
     * No Must-Use or Drop-ins tab on the Plugins screen: they list what AnyPress runs the store with, which the owner
     * can't change (and on a reseller's store would show AnyPress's name to the reseller's clients).
     */
    public function hide_platform_plugins($show, $type)
    {
        return in_array($type, ['mustuse', 'dropins'], true) ? false : $show;
    }

    /**
     * Upgrade buttons inside the included plugins' own screens (their apps draw them, so there is no hook): hidden by
     * their text, also when the app redraws. Only on those screens.
     */
    public function hide_in_page_upsells(): void
    {
        if (!$this->on_managed_screen()) {
            return;
        }
        ?>
        <style>
            .rank-math-unlock-pro-notice, .rank-math-unlock-pro-box, .ff_card_pro, .ff_upgrade_btn_large, .fls_dash_promo, .rank-math-pro-cta, .rank-math-anniversary-wrapper, .fct-congrats-modal,
            .nt-topbar__plan, .nt-create__tile:has(.nt-pro-badge), .nt-optin.is-help, .nt-help__card, .nt-help__others,
            #wpbody a[href*="/pricing"], #wpbody a[href*="rankmath.com/pro"], #wpbody a[href*="utm_medium=upgrade"] { display: none !important; }
            body.el-popup-parent--hidden { overflow: auto !important; }
        </style>
        <script>
        (function () {
            var sell = /^\s*(upgrade( to pro| now)?|go pro|get pro|buy pro|buy now|unlock( with)? pro|unlock|leave a review|write a review|rate us|review [\w ]+ on WordPress\.org\.?|try [a-z]+!?)\s*(\(opens in a new (window|tab)\))?\s*$/i;
            var promo = new RegExp(<?php echo wp_json_encode(self::PROMO_TEXT); ?>, 'i');
            function size(el) {
                return (el.textContent || '').trim().length;
            }
            // Whether a wrapper holds more than one Pro pitch of this length: more than a heading, a line and one
            // button, or a wrapper next to one just like it (a card in a row of cards).
            function more(at, cur, own) {
                return size(at) > own + 150 || at.querySelectorAll('a, button, input, select, textarea').length > 1 || Array.prototype.some.call(at.children, function (c) {
                    return c !== cur && c.tagName === cur.tagName && c.className === cur.className;
                });
            }
            // The box a Pro pitch sits in: its widest wrapper that holds only the pitch.
            function box(el, stop) {
                var own = size(el), best = el, at = el.parentElement;
                while (at && at !== stop && !more(at, best, own)) {
                    best = at;
                    at = at.parentElement;
                }
                best.dataset.anypressHidden = String(own);
                return best;
            }
            function tidy(root) {
                (root.querySelectorAll ? root : document).querySelectorAll('#wpbody a, #wpbody button').forEach(function (el) {
                    if (!el.dataset.anypressSeen && sell.test(el.textContent || '')) {
                        el.style.display = 'none';
                    }
                    el.dataset.anypressSeen = '1';
                });
                var body = document.getElementById('wpbody-content');
                if (!body) return;
                // An app still filling in its screen can make a wrapper look like the pitch's box for a moment: once
                // it holds more, show it again and look for the box afresh.
                body.querySelectorAll('[data-anypress-hidden]').forEach(function (el) {
                    var own = +el.dataset.anypressHidden, pitch = el.dataset.anypressPromo ? el : el.querySelector('[data-anypress-promo]'), cur = pitch, grew = false;
                    // The pitch must still read as one, and every wrapper from it up to the box must still hold only
                    // the pitch, as box() chose it.
                    while (cur && cur !== el && !grew) {
                        grew = more(cur.parentElement, cur, own);
                        cur = cur.parentElement;
                    }
                    if (!pitch || !promo.test(pitch.textContent || '') || grew || size(el) > own + 150 || el.querySelectorAll('a, button, input, select, textarea').length > 1) {
                        el.style.removeProperty('display');
                        delete el.dataset.anypressHidden;
                        delete el.dataset.anypressPromo;
                        el.querySelectorAll('[data-anypress-promo]').forEach(function (p) { delete p.dataset.anypressPromo; });
                    }
                });
                var walk = document.createTreeWalker(body, NodeFilter.SHOW_TEXT), hide = [], node;
                while ((node = walk.nextNode())) {
                    var el = node.parentElement;
                    if (el && node.textContent.trim() && !el.dataset.anypressPromo && size(el) <= 200 && el.querySelectorAll('a, button, input, select, textarea').length < 2 && promo.test(el.textContent || '')) {
                        el.dataset.anypressPromo = '1';
                        hide.push(box(el, body));
                    }
                }
                hide.forEach(function (el) { el.style.setProperty('display', 'none', 'important'); });
            }
            document.addEventListener('DOMContentLoaded', function () {
                tidy(document);
                // The whole page: some apps (FluentHub's shared workspace) move #wpbody into their own frame.
                var body = document.body;
                if (body && window.MutationObserver) {
                    var queued = false;
                    new MutationObserver(function () {
                        if (queued) return;
                        queued = true;
                        requestAnimationFrame(function () { queued = false; tidy(document); });
                    }).observe(body, { childList: true, subtree: true });
                }
            });
        })();
        </script>
        <?php
    }

    /** Whether the current screen belongs to one of the included plugins (a page=<slug> it registered). */
    private function on_managed_screen(): bool
    {
        global $pagenow;
        if ($pagenow === 'index.php' && empty($_GET['page'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen this is.
            return true; // the Dashboard home, where the included plugins put their widgets
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which screen this is.
        if ($page === '') {
            return false;
        }
        global $pagenow, $plugin_page;
        $plugin = self::plugin_of(self::page_callback(get_plugin_page_hookname($page, $pagenow === 'admin.php' ? '' : (string) $pagenow)));
        if ($plugin === null && isset($plugin_page)) {
            $plugin = self::plugin_of(self::page_callback(get_plugin_page_hookname((string) $plugin_page, get_admin_page_parent())));
        }

        return $plugin !== null && in_array($plugin, self::managed_folders(), true);
    }

    /** The function that draws an admin page, from its hook name. */
    public static function page_callback(?string $hookname)
    {
        global $wp_filter;
        if ($hookname === null || $hookname === '' || !isset($wp_filter[$hookname])) {
            return null;
        }
        foreach ($wp_filter[$hookname]->callbacks as $callbacks) {
            foreach ($callbacks as $callback) {
                return $callback['function'];
            }
        }

        return null;
    }
}
