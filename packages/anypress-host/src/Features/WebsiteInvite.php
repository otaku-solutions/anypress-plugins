<?php

namespace AnyPressHost\Features;

use Exception;
use AnyPressHost\Commerce\Commerce;
use AnyPressHost\Core\ProvisioningApi;
use AnyPressHost\Core\Tenant;

/**
 * "Invite someone to edit" on the customer's website card: a name, an email and Editor or Administrator. The API has
 * the website make the person's WordPress login and send WordPress's own email with a link to set their password.
 * Only the website's owner may send the form.
 */
class WebsiteInvite
{
    public const NONCE_FIELD = 'anypress_invite_nonce';
    public const NONCE_ACTION = 'anypress_invite_';
    private const ROLES = ['editor', 'administrator'];

    private ProvisioningApi $provisioning_api;
    private string $error = '';
    private string $sent_to = '';

    public function __construct(ProvisioningApi $provisioning_api)
    {
        $this->provisioning_api = $provisioning_api;
    }

    public function render($subscription_id): void
    {
        $this->handle($subscription_id);
        if ($this->external_id($subscription_id) === '') {
            return;
        }

        AccountStyles::print_once();
        echo '<details class="anypress-acct-panel"' . ($this->error !== '' || $this->sent_to !== '' ? ' open' : '') . '>';
        echo '<summary>' . esc_html__('Invite someone to edit', 'anypress-host') . '</summary>';
        echo '<div class="anypress-acct-panel-body">';
        if ($this->error !== '') {
            echo '<p class="woocommerce-error anypress-acct-error">' . esc_html($this->error) . '</p>';
        }
        if ($this->sent_to !== '') {
            /* translators: %s: the invited person's email address */
            echo '<p class="anypress-acct-status is-ready">' . esc_html(sprintf(__('Invite sent to %s. They get an email with a link to set their password, then sign in to your website.', 'anypress-host'), $this->sent_to)) . '</p>';
        }
        echo '<p>' . esc_html__('They get their own login to your website. An Editor can change pages, posts and images. An Administrator can change everything, including plugins and settings.', 'anypress-host') . '</p>';
        echo '<form method="post" action="" class="anypress-acct-form">'
            . wp_nonce_field(self::NONCE_ACTION . $subscription_id, self::NONCE_FIELD, true, false) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() markup.
            . '<label for="invite_name">' . esc_html__('Name', 'anypress-host')
            . ' <input type="text" class="input-text" name="invite_name" id="invite_name" required></label>'
            . '<label for="invite_email">' . esc_html__('Email', 'anypress-host')
            . ' <input type="email" class="input-text" name="invite_email" id="invite_email" required></label>'
            . '<label for="invite_role">' . esc_html__('Role', 'anypress-host')
            . ' <select name="invite_role" id="invite_role">'
            . '<option value="editor">' . esc_html__('Editor', 'anypress-host') . '</option>'
            . '<option value="administrator">' . esc_html__('Administrator', 'anypress-host') . '</option>'
            . '</select></label>'
            . '<button class="button anypress-acct-btn is-primary fct-btn fct-btn-primary" type="submit" name="invite_send" value="1">' . esc_html__('Send invite', 'anypress-host') . '</button>'
            . '</form>';
        echo '</div></details>';
    }

    /** Sends the invite from the form above. */
    public function handle($subscription_id): void
    {
        $this->error = '';
        $this->sent_to = '';
        if (!isset($_POST['invite_send'])) {
            return;
        }
        $nonce = isset($_POST[self::NONCE_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])) : '';
        if (!wp_verify_nonce($nonce, self::NONCE_ACTION . $subscription_id)) {
            return;
        }
        $commerce = Commerce::adapter();
        $owner_id = $commerce === null ? 0 : $commerce->get_customer_id($subscription_id);
        if ($owner_id === 0 || $owner_id !== get_current_user_id()) {
            return;
        }
        $external_id = $this->external_id($subscription_id);
        if ($external_id === '') {
            return;
        }

        $name = isset($_POST['invite_name']) ? trim(sanitize_text_field(wp_unslash($_POST['invite_name']))) : '';
        $email = isset($_POST['invite_email']) ? sanitize_email(wp_unslash($_POST['invite_email'])) : '';
        $role = isset($_POST['invite_role']) ? sanitize_key(wp_unslash($_POST['invite_role'])) : '';
        if ($name === '' || !is_email($email)) {
            $this->error = __('Enter their name and a valid email address.', 'anypress-host');
            return;
        }
        if (!in_array($role, self::ROLES, true)) {
            $this->error = __('Pick Editor or Administrator.', 'anypress-host');
            return;
        }

        try {
            $this->provisioning_api->invite_user($external_id, $name, $email, $role);
            $this->sent_to = $email;
        } catch (Exception $e) {
            $this->error = self::message($e);
        }
    }

    /** The API's own explanation for a refusal (a taken email, say); a general message for anything else. */
    private static function message(Exception $e): string
    {
        if (preg_match('/^Failed: (400|409) - (.*)$/s', $e->getMessage(), $m)) {
            $body = json_decode($m[2]);
            if (isset($body->message) && is_string($body->message)) {
                return $body->message;
            }
        }

        return __('The invite could not be sent right now. Please try again in a few minutes.', 'anypress-host');
    }

    private function external_id($subscription_id): string
    {
        $commerce = Commerce::adapter();

        return $commerce === null ? '' : (string) $commerce->get_subscription_meta($subscription_id, Tenant::TENANT_EXTERNAL_ID_META);
    }
}
