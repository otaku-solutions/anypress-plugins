<?php

namespace Tests\Unit\Features;

use AnyPressClient\Features\CustomerPlanPage;
use Brain\Monkey\Functions;
use Tests\Unit\TestCase;

/**
 * FluentHub's shared Fluent sidebar lists AnyPress beside the Fluent apps, opening on Your plan, except on a
 * reseller's stores.
 */
class CustomerPlanPageTest extends TestCase
{
    private string $brand = '';

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('add_action')->justReturn(true);
        Functions\when('add_filter')->justReturn(true);
        Functions\when('get_option')->alias(fn ($name, $default = false) => $name === 'anypress_brand_name' ? $this->brand : $default);
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('__')->returnArg();
        Functions\when('admin_url')->alias(fn ($path = '') => 'https://example.test/wp-admin/' . $path);
        putenv('ANYPRESS_IS_TENANT=true');
        putenv('ANYPRESS_SITE_KEY=' . str_repeat('k', 48));
        Functions\when('plugins_url')->alias(fn ($path, $file) => 'https://example.test/wp-content/plugins/anypress-client/' . $path);
    }

    protected function tearDown(): void
    {
        putenv('ANYPRESS_IS_TENANT');
        putenv('ANYPRESS_SITE_KEY');
        parent::tearDown();
    }

    public function test_anypress_joins_the_fluent_sidebar_on_your_plan(): void
    {
        $apps = (new CustomerPlanPage())->add_fluent_toolkit_app(['fluent-crm' => ['title' => 'CRM']]);

        $this->assertArrayHasKey('fluent-crm', $apps);
        $app = $apps[CustomerPlanPage::PAGE];
        $this->assertSame('AnyPress', $app['title']);
        $this->assertSame('index.php', $app['parent_slug']);
        $this->assertFalse($app['disabled']);
        $this->assertSame('https://example.test/wp-admin/index.php?page=anypress-your-plan', $app['dashboard_url']);
        $this->assertStringEndsWith('assets/images/anypress-icon.svg', $app['icon']);
        $this->assertSame(
            ['Your plan', 'Download my site'],
            array_column(array_values($app['items']), 'title')
        );
        $this->assertSame('https://example.test/wp-admin/tools.php?page=anypress-download-site', $app['items']['download']['url']);
    }

    public function test_download_my_site_is_left_out_without_the_site_key(): void
    {
        putenv('ANYPRESS_SITE_KEY');

        $items = (new CustomerPlanPage())->add_fluent_toolkit_app([])[CustomerPlanPage::PAGE]['items'];

        $this->assertSame(['plan'], array_keys($items));
    }

    public function test_the_icon_is_a_file_fluenthub_can_show(): void
    {
        $this->assertFileExists(dirname(__DIR__, 3) . '/assets/images/anypress-icon.svg');
    }

    public function test_people_who_cannot_manage_the_site_do_not_get_it(): void
    {
        Functions\when('current_user_can')->justReturn(false);

        $apps = (new CustomerPlanPage())->add_fluent_toolkit_app([]);

        $this->assertTrue($apps[CustomerPlanPage::PAGE]['disabled']);
    }

    public function test_a_resellers_store_is_left_without_it(): void
    {
        $this->brand = 'Bright Sites';

        $apps = (new CustomerPlanPage())->add_fluent_toolkit_app(['fluent-crm' => ['title' => 'CRM']]);

        $this->assertSame(['fluent-crm' => ['title' => 'CRM']], $apps);
    }
}
