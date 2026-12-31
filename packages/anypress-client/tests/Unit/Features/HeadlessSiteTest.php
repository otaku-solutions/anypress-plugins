<?php

namespace Tests\Unit\Features;

use AnyPressClient\Features\HeadlessSite;
use AnyPressClient\Features\PluginBootstrap;
use Brain\Monkey\Functions;
use Tests\Unit\TestCase;

/**
 * A Headless store has no public pages: page visits go to the business's own website, crawlers are kept out, and
 * anything sent to the store (webhooks, forms) is left alone.
 */
class HeadlessSiteTest extends TestCase
{
    private array $site_roles = [];
    private string $site_url = '';
    private bool $robots = false;
    private bool $preview = false;
    private bool $editor = false;
    /** @var string|false */
    private $was_tenant;
    private ?string $was_method;

    protected function setUp(): void
    {
        parent::setUp();
        $this->was_tenant = getenv('ANYPRESS_IS_TENANT');
        $this->was_method = $_SERVER['REQUEST_METHOD'] ?? null;
        putenv('ANYPRESS_IS_TENANT=true');
        Functions\when('get_option')->alias(fn ($name, $default = false) => match ($name) {
            PluginBootstrap::TENANT_ROLES => $this->site_roles,
            HeadlessSite::SITE_URL => $this->site_url,
            default => $default,
        });
        Functions\when('esc_url_raw')->returnArg();
        Functions\when('wp_parse_url')->alias(fn ($url, $part) => parse_url($url, $part));
        Functions\when('home_url')->justReturn('https://t-1.stores.anypress.example');
        Functions\when('current_user_can')->alias(fn () => $this->editor);
        Functions\when('sanitize_text_field')->returnArg();
        Functions\when('wp_unslash')->returnArg();
        Functions\when('is_preview')->alias(fn () => $this->preview);
        Functions\when('is_robots')->alias(fn () => $this->robots);
        Functions\when('is_favicon')->justReturn(false);
        Functions\when('is_customize_preview')->justReturn(false);
        Functions\when('esc_html__')->returnArg();
    }

    protected function tearDown(): void
    {
        putenv($this->was_tenant === false ? 'ANYPRESS_IS_TENANT' : 'ANYPRESS_IS_TENANT=' . $this->was_tenant);
        if ($this->was_method === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->was_method;
        }
        parent::tearDown();
    }

    public function test_applies_to_headless_stores_and_those_made_as_back_office(): void
    {
        $this->site_roles = ['headless'];
        $this->assertTrue(HeadlessSite::applies());
        $this->site_roles = ['website', ' back-office'];
        $this->assertTrue(HeadlessSite::applies());
        $this->site_roles = ['website'];
        $this->assertFalse(HeadlessSite::applies());
    }

    public function test_never_applies_off_a_store(): void
    {
        putenv('ANYPRESS_IS_TENANT');
        $this->site_roles = ['headless'];
        $this->assertFalse(HeadlessSite::applies());
    }

    public function test_a_page_visit_goes_to_the_business_website(): void
    {
        $this->site_url = 'https://anypress.example';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        Functions\expect('wp_redirect')->once()->with('https://anypress.example', 302, 'AnyPress')->andThrow(new \RuntimeException('redirected'));
        $this->expectExceptionMessage('redirected');
        $this->site()->send_visitors_away();
    }

    public function test_without_an_address_a_page_visit_is_not_found(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        Functions\expect('wp_redirect')->never();
        Functions\expect('wp_die')->once()->with('This site has no public pages.', 'Not found', ['response' => 404]);
        $this->site()->send_visitors_away();
    }

    public function test_anything_sent_to_the_store_is_left_alone(): void
    {
        $this->site_url = 'https://anypress.example';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Functions\expect('wp_redirect')->never();
        Functions\expect('wp_die')->never();
        $this->site()->send_visitors_away();
    }

    public function test_robots_txt_is_answered_here(): void
    {
        $this->site_url = 'https://anypress.example';
        $this->robots = true;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        Functions\expect('wp_redirect')->never();
        Functions\expect('wp_die')->never();
        $this->site()->send_visitors_away();
    }

    public function test_only_an_editor_previews_here(): void
    {
        $this->site_url = 'https://anypress.example';
        $this->preview = true;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->editor = true;
        Functions\expect('wp_redirect')->once()->with('https://anypress.example', 302, 'AnyPress')->andThrow(new \RuntimeException('redirected'));
        $this->site()->send_visitors_away(); // the editor's preview opens
        $this->editor = false;
        $this->expectExceptionMessage('redirected');
        $this->site()->send_visitors_away(); // a visitor asking for one goes to the website
    }

    public function test_the_store_itself_is_no_address_to_send_visitors_to(): void
    {
        $this->site_url = 'https://T-1.stores.anypress.example/';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        Functions\expect('wp_redirect')->never();
        Functions\expect('wp_die')->once()->with('This site has no public pages.', 'Not found', ['response' => 404]);
        $this->assertSame('', HeadlessSite::site_url());
        $this->site()->send_visitors_away();
    }

    public function test_robots_txt_keeps_crawlers_out(): void
    {
        $this->assertSame("User-agent: *\nDisallow: /\n", $this->site()->robots_txt());
    }

    private function site(): HeadlessSite
    {
        Functions\when('add_action')->justReturn(true);
        Functions\when('add_filter')->justReturn(true);
        return new HeadlessSite();
    }
}
