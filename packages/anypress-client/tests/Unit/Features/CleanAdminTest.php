<?php

namespace Tests\Unit\Features;

use Brain\Monkey\Functions;
use Tests\Unit\TestCase;
use AnyPressClient\Features\AdminRolesSettings;
use AnyPressClient\Features\CleanAdmin;

/**
 * A clean wp-admin: the plugins that come with the website lose their upgrade and review links and their update
 * offers; the owner's own plugins keep theirs.
 */
class CleanAdminTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!is_dir(AdminRolesSettings::ROLES_FILE_DIR_PATH)) {
            mkdir(AdminRolesSettings::ROLES_FILE_DIR_PATH, 0755, true);
        }
        file_put_contents(AdminRolesSettings::ROLES_FILE_PATH, json_encode([
            'website' => ['title' => 'Website', 'plugins' => ['fluentform/fluentform.php', 'automatorwp/automatorwp.php']],
            'highlevel' => ['title' => 'HighLevel site', 'ownPlugins' => true, 'plugins' => ['leadconnector/leadconnector.php']],
        ]));
        $cache = new \ReflectionProperty(CleanAdmin::class, 'managed');
        $cache->setAccessible(true);
        $cache->setValue(null, null);
        $planned = new \ReflectionProperty(CleanAdmin::class, 'planned');
        $planned->setAccessible(true);
        $planned->setValue(null, null);
        Functions\when('wp_strip_all_tags')->alias(fn ($s) => trim(strip_tags((string) $s)));
        Functions\when('wp_doing_cron')->justReturn(false);
        Functions\when('is_admin')->justReturn(false);
    }

    protected function tearDown(): void
    {
        @unlink(AdminRolesSettings::ROLES_FILE_PATH);
        parent::tearDown();
    }

    public function test_the_included_plugins_are_every_site_types_plugins(): void
    {
        $this->assertEqualsCanonicalizing(['mcp-adapter', 'polylang', 'fluentform', 'automatorwp', 'leadconnector'], CleanAdmin::managed_folders());
        $this->assertTrue(CleanAdmin::is_managed('fluentform/fluentform.php'));
        $this->assertFalse(CleanAdmin::is_managed('shortcodes-ultimate/shortcodes-ultimate.php'));
    }

    public function test_included_plugins_lose_upgrade_and_review_links_and_keep_settings(): void
    {
        $links = [
            'settings' => '<a href="admin.php?page=fluent_forms_settings">Settings</a>',
            'upgrade' => '<a href="https://fluentforms.com/pricing" style="color:red">Upgrade to Pro</a>',
            'review' => '<a href="https://wordpress.org/support/plugin/fluentform/reviews/">Rate us</a>',
            'docs' => '<a href="https://fluentforms.com/docs">Docs</a>',
            'check' => '<a href="#">Check Update</a>',
        ];
        $clean = new CleanAdmin();
        $this->assertSame(['settings', 'docs'], array_keys($clean->plugin_links($links, 'fluentform/fluentform.php')));
        // The owner's own plugin keeps everything.
        $this->assertSame($links, $clean->plugin_links($links, 'shortcodes-ultimate/shortcodes-ultimate.php'));
    }

    public function test_a_highlevel_site_does_not_list_the_other_site_types_plugins(): void
    {
        Functions\when('get_option')->justReturn(['highlevel']);
        $plugins = [
            'leadconnector/leadconnector.php' => ['Name' => 'LeadConnector'],
            'fluentform/fluentform.php' => ['Name' => 'Fluent Forms'],
            'automatorwp/automatorwp.php' => ['Name' => 'AutomatorWP'],
            'mcp-adapter/mcp-adapter.php' => ['Name' => 'MCP Adapter'],
            'shortcodes-ultimate/shortcodes-ultimate.php' => ['Name' => 'Shortcodes Ultimate'],
        ];
        $this->assertSame(
            ['leadconnector/leadconnector.php', 'mcp-adapter/mcp-adapter.php', 'shortcodes-ultimate/shortcodes-ultimate.php'],
            array_keys((new CleanAdmin())->hide_unplanned_plugins($plugins))
        );
    }

    public function test_without_a_site_type_every_plugin_is_listed(): void
    {
        Functions\when('get_option')->justReturn(['no-such-type']);
        $plugins = ['fluentform/fluentform.php' => [], 'leadconnector/leadconnector.php' => []];
        $this->assertSame($plugins, (new CleanAdmin())->hide_unplanned_plugins($plugins));
    }

    public function test_included_plugins_lose_add_ons_and_auto_update_links(): void
    {
        $clean = new CleanAdmin();
        $this->assertSame([], $clean->plugin_links(['<a href="#">Add-ons</a>'], 'automatorwp/automatorwp.php'));
        $this->assertSame('', $clean->auto_update_html('<a>Enable auto-updates</a>', 'automatorwp/automatorwp.php'));
        $this->assertSame('<a>Enable auto-updates</a>', $clean->auto_update_html('<a>Enable auto-updates</a>', 'shortcodes-ultimate/shortcodes-ultimate.php'));
    }

    public function test_updates_are_not_offered_for_the_included_plugins(): void
    {
        $updates = (object) [
            'response' => [
                'automatorwp/automatorwp.php' => (object) ['new_version' => '6.0.8'],
                'shortcodes-ultimate/shortcodes-ultimate.php' => (object) ['new_version' => '7.5.0'],
            ],
            'no_update' => [],
        ];
        $after = (new CleanAdmin())->hide_managed_updates($updates);
        $this->assertSame(['shortcodes-ultimate/shortcodes-ultimate.php'], array_keys($after->response));
        $this->assertArrayHasKey('automatorwp/automatorwp.php', $after->no_update);
    }

    public function test_menu_titles_that_sell(): void
    {
        foreach (['Upgrade to Pro', 'Try GamiPress! New', 'Add-ons', 'Addons', 'Go Pro'] as $title) {
            $this->assertMatchesRegularExpression(CleanAdmin::UPSELL_MENU, $title, $title);
        }
        // Owners add their own Pro licences, so a Licenses page stays.
        foreach (['Settings', 'Integrations', 'Automations', 'Reports', 'Tools', 'Entries', 'Licenses', 'License'] as $title) {
            $this->assertDoesNotMatchRegularExpression(CleanAdmin::UPSELL_MENU, $title, $title);
        }
    }

    public function test_fluentcrm_tutorials_and_review_box_are_off(): void
    {
        (new CleanAdmin())->hooks();
        $this->assertNotFalse(has_filter('fluent_crm/show_docs', '__return_false'));
        $this->assertNotFalse(has_filter('fluent_crm/show_review_widget', '__return_false'));
    }

    public function test_fluenthub_sidebar_loses_addons_and_help(): void
    {
        $apps = (new CleanAdmin())->tidy_hub_apps([
            'fluentcrm-admin' => ['title' => 'CRM', 'items' => [
                'dashboard' => ['title' => 'Dashboard', 'url' => '#/'],
                'settings' => ['title' => 'Settings', 'url' => '#/settings', 'sub_menu' => [
                    'general' => ['title' => 'General', 'url' => '#/settings'],
                    'license' => ['title' => 'License', 'url' => '#/settings/license'],
                    'docs' => ['title' => 'Documentation', 'url' => '#/documentation'],
                ]],
                'add-ons' => ['title' => 'Addons', 'url' => '#/add-ons'],
                'help' => ['title' => 'Help', 'url' => '#/documentation'],
            ]],
            'fluent-toolkit-settings' => ['disabled' => true, 'title' => 'FluentHub'],
        ]);
        $this->assertSame(['dashboard', 'settings'], array_keys($apps['fluentcrm-admin']['items']));
        $this->assertSame(['general', 'license'], array_keys($apps['fluentcrm-admin']['items']['settings']['sub_menu']));
        $this->assertSame(['disabled' => true, 'title' => 'FluentHub'], $apps['fluent-toolkit-settings']);
    }

    public function test_help_menu_titles(): void
    {
        foreach (['Help', 'Support', 'Help & Support', 'Help &amp; Support', 'Get Help', 'Documentation', 'Docs'] as $title) {
            $this->assertMatchesRegularExpression(CleanAdmin::HELP_MENU, $title, $title);
        }
        // Fluent Support's own help desk screens stay.
        foreach (['Fluent Support', 'Support Tickets', 'Tickets', 'Business Inboxes', 'Help Center', 'Settings'] as $title) {
            $this->assertDoesNotMatchRegularExpression(CleanAdmin::HELP_MENU, $title, $title);
        }
    }

    public function test_pro_banner_wording(): void
    {
        $promo = '/' . str_replace('/', '\\/', CleanAdmin::PROMO_TEXT) . '/i';
        foreach ([
            'Unlock more with Fluent Forms Pro',
            'Bookmarking tickets is a pro feature. Please upgrade to Fluent Support Pro to use this feature',
            'Upgrade to Fluent Support Pro to unlock this report.',
            'Upgrade to FluentCRM Pro to Get Incoming Webhooks',
            'Love Ninja Tables? Upgrade to Pro and get more exciting features!',
            'Unlock Pro Features',
            'Integrations available in Fluent Forms Pro',
        ] as $text) {
            $this->assertMatchesRegularExpression($promo, $text, $text);
        }
        // Licence screens, settings and the short tags next to a locked option stay.
        foreach ([
            'License', 'Enter your license key', 'Activate License', 'Pro', 'Available in Pro', 'Upgrade to Pro',
            'Settings', 'Your Bookmarked Tickets', 'Fluent Forms Pro is active', 'Payment Settings',
            // A whole screen that has a pitch somewhere in it is not the pitch.
            'Good evening, Welcome back to Fluent SupportResetYour Bookmarked TicketsBookmarking tickets is a pro feature. Please upgrade to Fluent Support Pro to use this featureToday\'s Active Tickets By ProductsNo product data availableAgent Performance TodayNo agent performance data available',
        ] as $text) {
            $this->assertDoesNotMatchRegularExpression($promo, $text, $text);
        }
    }
}
