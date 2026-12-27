<?php

namespace Tests\Unit\Features;

use Brain\Monkey\Functions;
use Exception;
use Mockery;
use Tests\FakeCommerceAdapter;
use Tests\Unit\TestCase;
use AnyPressHost\Commerce\Commerce;
use AnyPressHost\Core\ProvisioningApi;
use AnyPressHost\Core\Tenant;
use AnyPressHost\Features\WebsiteInvite;

class WebsiteInviteTest extends TestCase
{
    private const SUBSCRIPTION_ID = 42;
    private const OWNER_ID = 7;

    private $api;
    private WebsiteInvite $invite;

    protected function setUp(): void
    {
        parent::setUp();
        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();
        Functions\when('sanitize_text_field')->returnArg();
        Functions\when('sanitize_email')->alias('trim');
        Functions\when('sanitize_key')->alias(fn ($key) => strtolower((string) $key));
        Functions\when('wp_unslash')->returnArg();
        Functions\when('selected')->alias(fn ($a, $b, $echo = true) => (string) $a === (string) $b ? ' selected=\'selected\'' : '');
        Functions\when('is_email')->alias(fn ($email) => (bool) filter_var($email, FILTER_VALIDATE_EMAIL));
        Functions\when('get_current_user_id')->justReturn(self::OWNER_ID);
        Functions\when('wp_nonce_field')->justReturn('<input type="hidden" name="anypress_invite_nonce" value="good">');
        Functions\when('wp_verify_nonce')->alias(fn ($nonce, $action) => $nonce === 'good' && $action === 'anypress_invite_' . self::SUBSCRIPTION_ID ? 1 : false);
        $this->api = Mockery::mock(ProvisioningApi::class);
        $this->invite = new WebsiteInvite($this->api);
        Commerce::reset();
        $cart = new FakeCommerceAdapter();
        $cart->customer_id = self::OWNER_ID;
        $cart->meta[self::SUBSCRIPTION_ID] = [Tenant::TENANT_EXTERNAL_ID_META => 'ext-123'];
        Commerce::register($cart);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        Commerce::reset();
        parent::tearDown();
    }

    private function post(array $fields): void
    {
        $_POST = $fields + ['invite_send' => '1', 'anypress_invite_nonce' => 'good'];
    }

    private function rendered(): string
    {
        ob_start();
        $this->invite->render(self::SUBSCRIPTION_ID);

        return (string) ob_get_clean();
    }

    public function test_the_owner_invites_an_editor(): void
    {
        $this->post(['invite_name' => 'Ana Reyes', 'invite_email' => 'ana@example.com', 'invite_role' => 'editor']);
        $this->api->expects('invite_user')->with('ext-123', 'Ana Reyes', 'ana@example.com', 'editor')->andReturn((object) ['login' => 'ana']);

        $html = $this->rendered();

        $this->assertStringContainsString('Invite sent to ana@example.com', $html);
        $this->assertStringContainsString('<details class="anypress-acct-panel" open>', $html);
    }

    public function test_the_form_offers_editor_and_administrator_with_its_nonce(): void
    {
        $this->api->shouldNotReceive('invite_user');

        $html = $this->rendered();

        $this->assertStringContainsString('Invite someone to edit', $html);
        $this->assertStringContainsString('<option value="editor" selected=\'selected\'>', $html);
        $this->assertStringContainsString('<option value="administrator">', $html);
        $this->assertStringContainsString('id="invite_email_42"', $html);
        $this->assertStringContainsString('for="invite_email_42"', $html);
        $this->assertStringContainsString('name="anypress_invite_nonce"', $html);
        $this->assertStringNotContainsString(' open>', $html);
    }

    public function test_only_the_owner_with_the_nonce_can_invite(): void
    {
        $this->api->shouldNotReceive('invite_user');

        $this->post(['invite_name' => 'Eve', 'invite_email' => 'eve@example.com', 'invite_role' => 'administrator', 'anypress_invite_nonce' => 'bad']);
        $this->invite->handle(self::SUBSCRIPTION_ID);

        Functions\when('get_current_user_id')->justReturn(99);
        $this->post(['invite_name' => 'Eve', 'invite_email' => 'eve@example.com', 'invite_role' => 'administrator']);
        $this->invite->handle(self::SUBSCRIPTION_ID);

        $this->assertTrue(true);
    }

    public function test_a_missing_name_a_bad_email_or_another_role_is_refused_here(): void
    {
        $this->api->shouldNotReceive('invite_user');

        $this->post(['invite_name' => '', 'invite_email' => 'ana@example.com', 'invite_role' => 'editor']);
        $this->assertStringContainsString('Enter their name and a valid email address.', $this->rendered());

        $this->post(['invite_name' => 'Ana', 'invite_email' => 'not-an-email', 'invite_role' => 'editor']);
        $this->assertStringContainsString('Enter their name and a valid email address.', $this->rendered());

        $this->post(['invite_name' => 'Ana', 'invite_email' => 'ana@example.com', 'invite_role' => 'subscriber']);
        $this->assertStringContainsString('Pick Editor or Administrator.', $this->rendered());
    }

    public function test_the_websites_reason_is_shown_escaped_when_it_refuses(): void
    {
        $this->post(['invite_name' => 'Ana', 'invite_email' => 'ana@example.com', 'invite_role' => 'editor']);
        $this->api->expects('invite_user')->andThrow(new Exception('Failed: 409 - {"statusCode":409,"message":"That email already has a login <b>here</b>."}'));

        $html = $this->rendered();

        $this->assertStringContainsString('That email already has a login &lt;b&gt;here&lt;/b&gt;.', $html);
        $this->assertStringNotContainsString('Invite sent', $html);
    }

    public function test_a_refused_invite_keeps_what_the_owner_typed(): void
    {
        $this->post(['invite_name' => 'Ana "A" Reyes', 'invite_email' => 'ana@example.com', 'invite_role' => 'administrator']);
        $this->api->expects('invite_user')->andThrow(new Exception('Failed: 409 - {"message":"That email already has a login on this website."}'));

        $html = $this->rendered();

        $this->assertStringContainsString('value="Ana &quot;A&quot; Reyes"', $html);
        $this->assertStringContainsString('value="ana@example.com"', $html);
        $this->assertStringContainsString('<option value="administrator" selected=\'selected\'>', $html);
    }

    public function test_a_login_made_without_its_email_says_how_to_get_the_link(): void
    {
        $this->post(['invite_name' => 'Ana', 'invite_email' => 'ana@example.com', 'invite_role' => 'editor']);
        $this->api->expects('invite_user')->andReturn((object) ['login' => 'ana', 'emailed' => false]);

        $html = $this->rendered();

        $this->assertStringContainsString('could not send the email', $html);
        $this->assertStringContainsString('Lost your password?', $html);
        $this->assertStringNotContainsString('Invite sent', $html);
        $this->assertStringContainsString('value=""', $html);
    }

    public function test_an_api_failure_says_to_try_again(): void
    {
        $this->post(['invite_name' => 'Ana', 'invite_email' => 'ana@example.com', 'invite_role' => 'editor']);
        $this->api->expects('invite_user')->andThrow(new Exception('Failed: 502 - {"message":"The store did not answer: timeout at 10.0.0.5"}'));

        $html = $this->rendered();

        $this->assertStringContainsString('The invite could not be sent right now.', $html);
        $this->assertStringNotContainsString('10.0.0.5', $html);
    }
}
