<?php

namespace Tests\Unit\Features;

use PHPUnit\Framework\Attributes\DataProvider;
use Brain\Monkey\Functions;
use Mockery;
use Tests\FakeCommerceAdapter;
use Tests\Unit\TestCase;
use AnyPressHost\Commerce\Commerce;
use AnyPressHost\Core\ProvisioningApi;
use AnyPressHost\Core\Tenant;
use AnyPressHost\Features\UserAccountSubscriptionsSettings;

class UserAccountSubscriptionsSettingsTest extends TestCase
{
    private const SUBSCRIPTION_ID = 42;
    private const OWNER_ID = 7;

    private $api;
    private UserAccountSubscriptionsSettings $settings;
    private FakeCommerceAdapter $cart;

    protected function setUp(): void
    {
        parent::setUp();
        Functions\stubTranslationFunctions();
        Functions\when('esc_url')->returnArg();
        Functions\when('wp_kses')->returnArg();
        $this->api = Mockery::mock(ProvisioningApi::class);
        $this->settings = new UserAccountSubscriptionsSettings($this->api);

        Functions\when('sanitize_text_field')->returnArg();
        Functions\when('wp_unslash')->returnArg();
        Functions\when('get_current_user_id')->justReturn(self::OWNER_ID);
        Functions\when('wp_verify_nonce')->alias(
            fn ($nonce, $action) => $nonce === 'good' && $action === 'anypress_update_domain_' . self::SUBSCRIPTION_ID
                || $nonce === 'mail' && $action === 'anypress_mail_domain_' . self::SUBSCRIPTION_ID ? 1 : false
        );
        Commerce::reset();
        $this->cart = new FakeCommerceAdapter();
        $this->cart->customer_id = self::OWNER_ID;
        $this->cart->meta[self::SUBSCRIPTION_ID] = [
            Tenant::TENANT_EXTERNAL_ID_META => 'ext-123',
            Tenant::DOMAIN_NAME_META => 'old.example.com',
        ];
        Commerce::register($this->cart);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        Commerce::reset();
        parent::tearDown();
    }

    public function test_owner_with_valid_nonce_changes_the_domain(): void
    {
        $_POST = ['domain_name' => 'Shop.Example.com', 'anypress_domain_nonce' => 'good'];

        $this->api->expects('add_tenant_domain')
            ->with(['external_id' => 'ext-123', 'domain_name' => 'shop.example.com']);
        Functions\expect('wp_schedule_single_event')
            ->once()
            ->with(Mockery::type('int'), 'remove_tenant_old_domain', ['ext-123', 'old.example.com']);

        $this->settings->handle_update_subscription_domain(self::SUBSCRIPTION_ID);

        $this->assertSame('shop.example.com', $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META]);
    }

    public function test_missing_or_wrong_nonce_changes_nothing(): void
    {
        // A forged cross-site POST has no valid nonce.
        $this->api->shouldNotReceive('add_tenant_domain');

        $_POST = ['domain_name' => 'evil.example.com'];
        $this->settings->handle_update_subscription_domain(self::SUBSCRIPTION_ID);

        $_POST = ['domain_name' => 'evil.example.com', 'anypress_domain_nonce' => 'bad'];
        $this->settings->handle_update_subscription_domain(self::SUBSCRIPTION_ID);

        $this->assertDomainUnchanged();
    }

    public function test_another_user_cannot_change_the_domain(): void
    {
        Functions\when('get_current_user_id')->justReturn(99);
        $_POST = ['domain_name' => 'evil.example.com', 'anypress_domain_nonce' => 'good'];

        $this->api->shouldNotReceive('add_tenant_domain');

        $this->settings->handle_update_subscription_domain(self::SUBSCRIPTION_ID);

        $this->assertDomainUnchanged();
    }

    public function test_no_cart_means_no_owner_and_no_change(): void
    {
        Commerce::reset();
        $_POST = ['domain_name' => 'shop.example.com', 'anypress_domain_nonce' => 'good'];

        $this->api->shouldNotReceive('add_tenant_domain');

        $this->settings->handle_update_subscription_domain(self::SUBSCRIPTION_ID);

        $this->assertDomainUnchanged();
    }

    public function test_attribute_injection_is_rejected_as_an_invalid_domain(): void
    {
        $_POST = ['domain_name' => "x' autofocus onfocus='alert(1)", 'anypress_domain_nonce' => 'good'];

        $this->api->shouldNotReceive('add_tenant_domain');

        $this->settings->handle_update_subscription_domain(self::SUBSCRIPTION_ID);

        $this->assertDomainUnchanged();
    }

    public function test_unchanged_domain_is_a_no_op(): void
    {
        $_POST = ['domain_name' => 'old.example.com', 'anypress_domain_nonce' => 'good'];

        $this->api->shouldNotReceive('add_tenant_domain');

        $this->settings->handle_update_subscription_domain(self::SUBSCRIPTION_ID);
    }

    #[DataProvider('hostnames')]
    public function test_is_valid_hostname(string $domain, bool $valid): void
    {
        $this->assertSame($valid, UserAccountSubscriptionsSettings::is_valid_hostname($domain));
    }

    public static function hostnames(): array
    {
        return [
            'apex' => ['example.com', true],
            'subdomain' => ['shop.example.co.uk', true],
            'hyphen' => ['my-shop.example.com', true],
            'no dot' => ['localhost', false],
            'empty' => ['', false],
            'quote' => ["example.com' onfocus='x", false],
            'space' => ['exa mple.com', false],
            'scheme' => ['https://example.com', false],
            'path' => ['example.com/path', false],
            'too long' => [str_repeat('a.', 127) . 'com', false],
        ];
    }

    public function test_render_escapes_the_stored_domain_and_includes_the_nonce(): void
    {
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = "x' onfocus='alert(1)";
        $this->stubDnsOptions([]);
        $this->api->allows('get_mail_domain')->andThrow(new \Exception('Failed: 404 - {}'));
        $this->api->allows('domain_connect')->andThrow(new \Exception('Failed: 404 - {}'));
        $this->api->allows('domain_setup')->andThrow(new \Exception('Failed: 400 - {}'));
        Functions\when('esc_attr')->alias(fn ($v) => htmlspecialchars($v, ENT_QUOTES));
        Functions\expect('wp_nonce_field')
            ->once()
            ->with('anypress_update_domain_' . self::SUBSCRIPTION_ID, 'anypress_domain_nonce', true, false)
            ->andReturn('<input type="hidden" name="anypress_domain_nonce" value="n">');

        ob_start();
        $this->settings->render_edit_domain(self::SUBSCRIPTION_ID);
        $html = ob_get_clean();

        $this->assertStringContainsString('name="anypress_domain_nonce"', $html);
        $this->assertStringContainsString('value="x&#039; onfocus=&#039;alert(1)"', $html);
        $this->assertStringNotContainsString("onfocus='alert(1)'", $html);
    }

    public function test_dns_instructions_show_the_configured_records(): void
    {
        $this->stubDnsOptions([
            'anypress_dns_a_records' => '203.0.113.10, 203.0.113.11',
            'anypress_dns_cname_target' => 'sites.example.net',
        ]);

        $html = $this->renderDnsInstructions();

        $this->assertStringContainsString('<b>A</b><code>203.0.113.10</code>', $html);
        $this->assertStringContainsString('<b>A</b><code>203.0.113.11</code>', $html);
        $this->assertStringContainsString('<b>CNAME</b><code>sites.example.net</code>', $html);
        $this->assertStringNotContainsString('wpcs.io', $html);
    }

    public function test_without_settings_customers_are_told_to_contact_support_even_with_a_leftover_region_setting(): void
    {
        $this->stubDnsOptions(['anypress_region' => 'us1']);

        $html = $this->renderDnsInstructions();

        $this->assertStringContainsString('contact support', $html);
        $this->assertStringNotContainsString('<code>', $html);
        $this->assertStringNotContainsString('wpcs.io', $html);
        $this->assertStringNotContainsString('54.166.55.112', $html);
    }

    public function test_only_the_configured_record_is_shown(): void
    {
        $this->stubDnsOptions(['anypress_dns_cname_target' => 'sites.example.net']);

        $html = $this->renderDnsInstructions();

        $this->assertStringContainsString('<b>CNAME</b><code>sites.example.net</code>', $html);
        $this->assertStringNotContainsString('A records', $html);
    }

    public function test_owner_sets_a_sending_domain(): void
    {
        $_POST = ['mail_domain_name' => ' Mail.Example.com ', 'anypress_mail_nonce' => 'mail'];
        $this->api->expects('set_mail_domain')->with('ext-123', 'mail.example.com');

        $this->settings->handle_mail_domain(self::SUBSCRIPTION_ID);
    }

    public function test_owner_removes_the_sending_domain(): void
    {
        $_POST = ['mail_domain_remove' => '1', 'anypress_mail_nonce' => 'mail'];
        $this->api->expects('remove_mail_domain')->with('ext-123');

        $this->settings->handle_mail_domain(self::SUBSCRIPTION_ID);
    }

    public function test_sending_domain_needs_the_mail_nonce_and_the_owner(): void
    {
        $this->api->shouldNotReceive('set_mail_domain');
        $this->api->shouldNotReceive('remove_mail_domain');

        $_POST = ['mail_domain_name' => 'evil.example.com'];
        $this->settings->handle_mail_domain(self::SUBSCRIPTION_ID);
        // The website domain form's nonce doesn't work for this form.
        $_POST = ['mail_domain_remove' => '1', 'anypress_mail_nonce' => 'good'];
        $this->settings->handle_mail_domain(self::SUBSCRIPTION_ID);

        $this->cart->customer_id = 99;
        $_POST = ['mail_domain_name' => 'evil.example.com', 'anypress_mail_nonce' => 'mail'];
        $this->settings->handle_mail_domain(self::SUBSCRIPTION_ID);
        $this->addToAssertionCount(1);
    }

    public function test_sending_domain_shows_the_api_reason_when_refused(): void
    {
        $_POST = ['mail_domain_name' => 'shop.anypress.io', 'anypress_mail_nonce' => 'mail'];
        $this->api->expects('set_mail_domain')
            ->andThrow(new \Exception('Failed: 400 - {"statusCode":400,"message":"shop.anypress.io belongs to the platform; use a domain the store owns"}'));
        $this->api->allows('get_mail_domain')->andReturn(null);
        $this->stubMailRender();

        $html = $this->renderMailSender();

        $this->assertStringContainsString('<p class="woocommerce-error anypress-acct-error">shop.anypress.io belongs to the platform; use a domain the store owns</p>', $html);
        $this->assertStringContainsString('name="mail_domain_name"', $html);
    }

    public function test_sending_domain_rejects_an_invalid_name(): void
    {
        $_POST = ['mail_domain_name' => "x' onfocus='y", 'anypress_mail_nonce' => 'mail'];
        $this->api->shouldNotReceive('set_mail_domain');
        $this->api->allows('get_mail_domain')->andReturn(null);
        $this->stubMailRender();

        $this->assertStringContainsString('Please enter a valid domain name', $this->renderMailSender());
    }

    public function test_pending_sending_domain_shows_its_records_escaped(): void
    {
        $this->api->allows('get_mail_domain')->with('ext-123')->andReturn(json_decode(json_encode([
            'domainName' => 'mail.example.com',
            'status' => 'pending',
            'records' => [
                ['type' => 'TXT', 'name' => 'tosend._domainkey', 'host' => 'tosend._domainkey.mail.example.com', 'value' => 'p=<abc>', 'priority' => null],
                ['type' => 'MX', 'name' => 'send', 'host' => 'send.mail.example.com', 'value' => 'feedback-smtp.us-east-1.amazonses.com', 'priority' => '10'],
            ],
        ])));
        $this->api->allows('domain_connect')->with('ext-123', 'mail.example.com', 'email')
            ->andReturn((object) ['dnsProvider' => 'Example DNS', 'supported' => true, 'url' => 'https://connect.dns.example/apply?domain=example.com']);
        $this->api->allows('domain_setup')->with('ext-123', 'mail.example.com')
            ->andReturn($this->domainSetup(['dnsHost' => ['name' => 'Wix', 'nameservers' => ['ns1.wix.com', 'ns2.wix.com']]]));
        $this->stubMailRender();

        $html = $this->renderMailSender();

        $this->assertStringContainsString('Wix runs the DNS for this domain.', $html);

        $this->assertStringContainsString('href="https://connect.dns.example/apply?domain=example.com"', $html);
        $this->assertStringContainsString('Connect automatically at Example DNS', $html);
        $this->assertStringContainsString('no-reply@mail.example.com', $html);
        $this->assertStringContainsString('Waiting for DNS records', $html);
        $this->assertStringContainsString('<code>p=&lt;abc&gt;</code>', $html);
        $this->assertStringContainsString('<td>10</td>', $html);
        $this->assertStringContainsString('name="mail_domain_remove"', $html);
    }

    public function test_sending_domain_section_is_hidden_when_the_api_has_none_to_offer(): void
    {
        $this->api->allows('get_mail_domain')->andThrow(new \Exception('Failed: 404 - Not Found'));
        $this->stubMailRender();

        $this->assertSame('', $this->renderMailSender());
    }

    public function test_connect_button_only_when_the_dns_host_has_the_template(): void
    {
        $this->stubMailRender();
        $this->api->allows('domain_connect')->with('ext-123', 'shop.example.com', 'website')
            ->andReturn((object) ['dnsProvider' => 'Example DNS', 'supported' => false, 'url' => null]);
        ob_start();
        $this->settings->render_connect_button(self::SUBSCRIPTION_ID, 'shop.example.com', 'website');
        $this->assertSame('', ob_get_clean());
    }

    public function test_connect_button_ignores_a_link_that_is_not_https(): void
    {
        $this->stubMailRender();
        $this->api->allows('domain_connect')
            ->andReturn((object) ['dnsProvider' => 'x', 'supported' => true, 'url' => 'javascript:alert(1)']);
        ob_start();
        $this->settings->render_connect_button(self::SUBSCRIPTION_ID, 'shop.example.com', 'website');
        $this->assertSame('', ob_get_clean());
    }

    public function test_says_why_there_is_no_connect_button_when_the_api_gives_a_reason(): void
    {
        $this->stubMailRender();
        $this->api->allows('domain_connect')->andReturn((object) [
            'dnsProvider' => 'Cloudflare',
            'supported' => false,
            'url' => null,
            'conflict' => 'tosend._domainkey.mail.example.com already has a different email signing (DKIM) key. Replace it <by hand>.',
        ]);
        ob_start();
        $this->settings->render_connect_button(self::SUBSCRIPTION_ID, 'mail.example.com', 'email');
        $html = ob_get_clean();
        $this->assertStringContainsString('One-click setup is off for this domain.', $html);
        $this->assertStringContainsString('already has a different email signing (DKIM) key. Replace it &lt;by hand&gt;.', $html);
        $this->assertStringNotContainsString('<a ', $html);
    }

    public function test_card_names_the_dns_host_and_lists_records_to_delete_and_add(): void
    {
        // Bought at one registrar, DNS at Wix, still pointing at the old site.
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->with('ext-123', 'example.org')->andReturn($this->domainSetup([
            'currentAddresses' => ['185.230.63.107', '203.0.113.10'],
            'dnsHost' => ['name' => 'Wix', 'nameservers' => ['ns1.wix.com', 'ns2.wix.com']],
        ]));

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('Not connected yet', $html);
        $this->assertStringContainsString('Wix runs the DNS for this domain (nameservers ns1.wix.com, ns2.wix.com)', $html);
        $this->assertStringContainsString('Delete these records.', $html);
        $this->assertStringContainsString('<b>A</b><span>Name</span><code>@</code><span>Value</span><code>185.230.63.107</code>', $html);
        $this->assertStringContainsString('Add these records:', $html);
        $this->assertSame(1, substr_count($html, '<code>203.0.113.10</code>'), 'the store address is to add, not to delete');
        $this->assertStringNotContainsString('Connected</span>', $html);
    }

    public function test_card_says_connected_once_the_domain_points_here(): void
    {
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->andReturn($this->domainSetup(['currentAddresses' => ['203.0.113.10'], 'pointsHere' => true]));
        $this->api->allows('get_launch_check')->andReturn((object) ['launchCheck' => null]);

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('<span class="anypress-acct-status is-ready"><i></i>Connected</span> example.org points to your website.', $html);
        $this->assertStringNotContainsString('Add these records', $html);
        $this->assertStringNotContainsString('Choose Use this domain', $html);
    }

    public function test_check_shows_a_new_domain_without_moving_the_website(): void
    {
        $_POST = ['domain_name' => 'New.Example.org', 'domain_action' => 'check', 'anypress_domain_nonce' => 'good'];
        $this->api->shouldNotReceive('add_tenant_domain');
        $this->api->allows('domain_setup')->with('ext-123', 'new.example.org')->andReturn($this->domainSetup([
            'dnsHost' => null,
            'connect' => ['dnsProvider' => 'Cloudflare', 'supported' => true, 'url' => 'https://dash.cloudflare.example/apply'],
        ]));

        $html = $this->renderDomainCard();

        $this->assertDomainUnchanged();
        $this->assertStringContainsString('Open the DNS settings for new.example.org where its DNS is managed.', $html);
        $this->assertStringContainsString('href="https://dash.cloudflare.example/apply"', $html);
        $this->assertStringNotContainsString('Delete these records', $html);
        $this->assertStringContainsString('value="new.example.org"', $html);
    }

    public function test_a_domain_that_cannot_be_used_shows_the_api_reason(): void
    {
        $_POST = ['domain_name' => 'taken.example.org', 'domain_action' => 'check', 'anypress_domain_nonce' => 'good'];
        $this->api->allows('domain_setup')->andThrow(new \Exception('Failed: 400 - {"statusCode":400,"message":"taken.example.org is used by another store"}'));

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('taken.example.org is used by another store', $html);
        $this->assertStringContainsString('For a domain like example.com', $html);
    }

    public function test_card_falls_back_to_the_general_records_when_the_api_is_down(): void
    {
        $this->api->allows('domain_setup')->andThrow(new \Exception('Failed: 503 - down'));

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('For a domain like example.com', $html);
        $this->assertStringContainsString('<code>203.0.113.10</code>', $html);
    }

    public function test_an_empty_check_says_the_domain_is_not_valid(): void
    {
        $_POST = ['domain_name' => '  ', 'domain_action' => 'check', 'anypress_domain_nonce' => 'good'];
        $this->api->shouldNotReceive('domain_setup');

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('Please enter a valid domain name', $html);
        $this->assertStringNotContainsString('anypress-domain-setup', $html);
    }

    public function test_a_refused_domain_shows_the_api_reason_and_what_it_needs(): void
    {
        $_POST = ['domain_name' => 'mybakery.org', 'domain_action' => 'use', 'anypress_domain_nonce' => 'good'];
        $this->api->allows('add_tenant_domain')->andThrow(new \Exception('Failed: 400 - {"statusCode":400,"message":"mybakery.org does not point to the store yet"}'));
        $this->api->allows('domain_setup')->with('ext-123', 'mybakery.org')->andReturn($this->domainSetup(['domainName' => 'mybakery.org', 'currentAddresses' => ['185.230.63.107']]));

        $html = $this->renderDomainCard();

        $this->assertDomainUnchanged();
        $this->assertStringContainsString('mybakery.org does not point to the store yet', $html);
        $this->assertStringContainsString('<code>185.230.63.107</code>', $html);
        $this->assertStringContainsString('value="mybakery.org"', $html);
    }

    public function test_a_check_on_one_card_does_not_carry_to_the_next(): void
    {
        $_POST = ['domain_name' => 'mybakery.org', 'domain_action' => 'check', 'anypress_domain_nonce' => 'good'];
        $this->api->allows('domain_setup')->andReturn($this->domainSetup([]));
        $this->renderDomainCard();

        // The next card on the same page is another website; the form's nonce is not for it.
        $other = self::SUBSCRIPTION_ID + 1;
        $this->cart->meta[$other] = [Tenant::TENANT_EXTERNAL_ID_META => 'ext-456', Tenant::DOMAIN_NAME_META => ''];
        ob_start();
        $this->settings->render_edit_domain($other);
        $html = ob_get_clean();

        $this->assertStringNotContainsString('mybakery.org', $html);
        $this->assertStringNotContainsString('anypress-domain-setup', $html);
    }

    public function test_an_answer_without_records_falls_back_to_the_general_records(): void
    {
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->andReturn(new \stdClass());

        $html = $this->renderDomainCard();

        $this->assertStringNotContainsString('anypress-domain-setup', $html);
        $this->assertStringContainsString('For a domain like example.com', $html);
    }

    public function test_connected_card_shows_the_launch_check_with_what_to_fix(): void
    {
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->andReturn($this->domainSetup(['pointsHere' => true]));
        $this->api->allows('get_launch_check')->with('ext-123')->andReturn($this->launchCheck([
            ['id' => 'https', 'title' => 'Secure address (https)', 'status' => 'pass', 'detail' => 'https://example.org/ opens with a valid certificate.'],
            ['id' => 'form-3', 'title' => 'Form: <Contact>', 'status' => 'fail', 'detail' => 'The test entry did not reach FluentCRM.'],
            ['id' => 'old-address', 'title' => 'Old address', 'status' => 'warn', 'detail' => 'Check the old address.'],
            ['id' => 'odd', 'title' => 'Unknown status', 'status' => 'maybe', 'detail' => ''],
        ]));

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('<h4>Launch check</h4>', $html);
        $this->assertStringContainsString('<span class="anypress-acct-status is-attention"><i></i>1 to fix</span>', $html);
        $this->assertStringContainsString('<li class="is-fail"><span class="anypress-launch-icon" aria-hidden="true">&#10005;</span><span class="anypress-launch-title">Form: &lt;Contact&gt;</span><span class="anypress-launch-label">Fix</span><p class="anypress-launch-detail">The test entry did not reach FluentCRM.</p></li>', $html);
        $this->assertStringContainsString('<li class="is-warn">', $html);
        $this->assertStringContainsString('<p>Checked December 29, 2026 12:00 pm</p>', $html);
        $this->assertStringContainsString('<span class="anypress-launch-title">Secure address (https)</span><span class="anypress-launch-label">Passed</span>', $html);
        // Fix first, then look, then passed.
        $this->assertLessThan(strpos($html, 'is-warn'), strpos($html, 'is-fail'));
        $this->assertLessThan(strpos($html, 'is-pass'), strpos($html, 'is-warn'));
        $this->assertStringNotContainsString('Unknown status', $html);
        $this->assertStringContainsString('name="launch_recheck"', $html);
    }

    public function test_launch_check_says_it_is_waiting_until_it_has_run(): void
    {
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->andReturn($this->domainSetup(['pointsHere' => true]));
        $this->api->allows('get_launch_check')->andReturn((object) ['launchCheck' => (object) ['domainName' => 'example.org', 'status' => 'waiting', 'items' => []]]);

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('We test your forms, emails and pages once your domain points here.', $html);
        $this->assertStringNotContainsString('name="launch_recheck"', $html);
    }

    public function test_no_launch_check_before_the_domain_points_here_or_when_the_api_is_down(): void
    {
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->andReturn($this->domainSetup([]));
        $this->api->shouldNotReceive('get_launch_check');
        $this->assertStringNotContainsString('Launch check', $this->renderDomainCard());
    }

    public function test_launch_check_is_hidden_when_the_api_cannot_say(): void
    {
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->andReturn($this->domainSetup(['pointsHere' => true]));
        $this->api->allows('get_launch_check')->andThrow(new \Exception('Failed: 503 - down'));

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('Connected', $html);
        $this->assertStringNotContainsString('Launch check', $html);
    }

    public function test_owner_runs_the_launch_check_again(): void
    {
        $_POST = ['launch_recheck' => '1', 'anypress_domain_nonce' => 'good'];
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->andReturn($this->domainSetup(['pointsHere' => true]));
        $this->api->expects('recheck_launch')->with('ext-123')->andReturn((object) ['launchCheck' => (object) ['domainName' => 'example.org', 'status' => 'waiting', 'items' => []]]);
        $this->api->allows('get_launch_check')->andReturn((object) ['launchCheck' => (object) ['domainName' => 'example.org', 'status' => 'waiting', 'items' => []]]);

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('<details class="anypress-acct-panel" open>', $html);
        $this->assertStringContainsString('Checking again. The result shows here within ten minutes.', $html);
    }

    public function test_check_again_says_so_when_the_api_turns_it_down(): void
    {
        $_POST = ['launch_recheck' => '1', 'anypress_domain_nonce' => 'good'];
        $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META] = 'example.org';
        $this->api->allows('domain_setup')->andReturn($this->domainSetup(['pointsHere' => true]));
        $this->api->expects('recheck_launch')->andThrow(new \Exception('Failed: 503 - down'));
        $this->api->allows('get_launch_check')->andReturn($this->launchCheck([
            ['id' => 'https', 'title' => 'Secure address (https)', 'status' => 'pass', 'detail' => ''],
        ]));

        $html = $this->renderDomainCard();

        $this->assertStringContainsString('<details class="anypress-acct-panel" open>', $html);
        $this->assertStringContainsString('<p class="is-error" role="alert">The check could not start again. Try again in a minute.</p>', $html);
        $this->assertStringNotContainsString('Checking again.', $html);
    }

    public function test_check_again_needs_the_nonce_and_the_owner(): void
    {
        $this->api->shouldNotReceive('recheck_launch');
        $_POST = ['launch_recheck' => '1', 'anypress_domain_nonce' => 'bad'];
        $this->settings->handle_launch_recheck(self::SUBSCRIPTION_ID);
        $_POST = ['launch_recheck' => '1', 'anypress_domain_nonce' => 'good'];
        $this->cart->customer_id = 99;
        $this->settings->handle_launch_recheck(self::SUBSCRIPTION_ID);
        $this->addToAssertionCount(1);
    }

    private function renderDomainCard(): string
    {
        $this->stubDnsOptions(['anypress_dns_a_records' => '203.0.113.10']);
        $this->api->allows('get_mail_domain')->andThrow(new \Exception('Failed: 404 - {}'));
        Functions\when('esc_attr')->alias(fn ($v) => htmlspecialchars($v, ENT_QUOTES));
        Functions\when('esc_url')->alias(fn ($v) => htmlspecialchars($v, ENT_QUOTES));
        Functions\when('sanitize_key')->alias(fn ($v) => strtolower(preg_replace('/[^a-z0-9_\-]/i', '', $v)));
        Functions\when('wp_nonce_field')->justReturn('');
        Functions\when('wp_date')->justReturn('December 29, 2026 12:00 pm');
        ob_start();
        $this->settings->render_edit_domain(self::SUBSCRIPTION_ID);
        return ob_get_clean();
    }

    /** An API domain-setup answer for example.org pointing nowhere yet, with $over replacing its fields. */
    private function domainSetup(array $over): object
    {
        return json_decode(json_encode(array_merge([
            'domainName' => 'example.org',
            'records' => [['type' => 'A', 'name' => '@', 'host' => 'example.org', 'value' => '203.0.113.10']],
            'currentAddresses' => [],
            'pointsHere' => false,
            'connect' => null,
            'dnsHost' => ['name' => 'Example DNS', 'nameservers' => ['ns1.dns.example']],
        ], $over)));
    }

    /** An API launch-check answer for example.org that has run, with these items. */
    private function launchCheck(array $items): object
    {
        return json_decode(json_encode(['launchCheck' => [
            'domainName' => 'example.org', 'status' => 'done', 'checkedAt' => '2026-12-29T20:00:00.000Z',
            'items' => $items, 'emailedTo' => 'owner@example.org',
        ]]));
    }

    private function stubMailRender(): void
    {
        Functions\when('esc_url')->alias(fn ($v) => htmlspecialchars($v, ENT_QUOTES));
        Functions\when('esc_html')->alias(fn ($v) => htmlspecialchars($v, ENT_QUOTES));
        Functions\when('wp_nonce_field')->justReturn('<input type="hidden" name="anypress_mail_nonce" value="n">');
    }

    private function renderMailSender(): string
    {
        ob_start();
        $this->settings->render_mail_sender(self::SUBSCRIPTION_ID);
        return ob_get_clean();
    }

    private function stubDnsOptions(array $options): void
    {
        Functions\when('get_option')->alias(fn ($name, $default = false) => $options[$name] ?? $default);
        Functions\when('esc_html')->alias(fn ($v) => htmlspecialchars($v, ENT_QUOTES));
    }

    private function renderDnsInstructions(): string
    {
        ob_start();
        $this->settings->render_dns_instructions();
        return ob_get_clean();
    }

    private function assertDomainUnchanged(): void
    {
        $this->assertSame('old.example.com', $this->cart->meta[self::SUBSCRIPTION_ID][Tenant::DOMAIN_NAME_META]);
    }
}
