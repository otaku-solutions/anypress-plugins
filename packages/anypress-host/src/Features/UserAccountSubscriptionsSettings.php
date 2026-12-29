<?php

namespace AnyPressHost\Features;

use Exception;
use AnyPressHost\Commerce\Commerce;
use AnyPressHost\Core\ConfigService;
use AnyPressHost\Core\ProvisioningApi;
use AnyPressHost\Core\Tenant;

class UserAccountSubscriptionsSettings
{
    public const DOMAIN_NONCE_FIELD = 'anypress_domain_nonce';
    public const DOMAIN_NONCE_ACTION = 'anypress_update_domain_';
    public const MAIL_NONCE_FIELD = 'anypress_mail_nonce';
    public const MAIL_NONCE_ACTION = 'anypress_mail_domain_';

    private ProvisioningApi $provisioningApi;
    private ConfigService $config;
    private WebsiteSettings $website_settings;
    private string $domain_error = '';
    /** The domain the customer last checked or tried to use on this page, to show what it needs. */
    private string $checked_domain = '';
    private string $mail_error = '';
    /** Whether the customer just asked for the launch check to run again on this card. */
    private bool $launch_rechecked = false;
    /** Whether the customer pressed "Check again" and the API turned it down or couldn't be reached. */
    private bool $launch_recheck_failed = false;
    private WebsiteInvite $invite;

    public function __construct(ProvisioningApi $provisioningApi, ?ConfigService $config = null)
    {
        $this->provisioningApi = $provisioningApi;
        $this->config = $config ?? new ConfigService();
        $this->website_settings = new WebsiteSettings($provisioningApi);
        $this->invite = new WebsiteInvite($provisioningApi);

        add_action('anypress_after_subscription_details_html', [$this, 'render_edit_domain'], 10, 1);
        add_action('remove_tenant_old_domain', [$this, 'remove_tenant_old_domain'], 1, 2);
        add_filter('wcs_view_subscription_actions', [$this, 'remove_subscription_actions'], 10, 1);
    }

    public function render_edit_domain($subscription_id)
    {
        if(!apply_filters('anypress_display_edit_domain_fields', true, $subscription_id))
        {
            return;
        }

        $this->handle_update_subscription_domain($subscription_id);
        $this->handle_launch_recheck($subscription_id);
        $commerce = Commerce::require_adapter();
        $domain_name = $commerce->get_subscription_meta($subscription_id, Tenant::DOMAIN_NAME_META);
        $base_domain_name = $commerce->get_subscription_meta($subscription_id, Tenant::BASE_DOMAIN_NAME_META);

        $current = (string) ($domain_name ?: $base_domain_name);
        $nonce_field = wp_nonce_field(self::DOMAIN_NONCE_ACTION . $subscription_id, self::DOMAIN_NONCE_FIELD, true, false);

        AccountStyles::print_once();
        echo '<details class="anypress-acct-panel"' . ($this->domain_error !== '' || $this->checked_domain !== '' || $this->launch_rechecked || $this->launch_recheck_failed ? ' open' : '') . '>';
        echo '<summary>' . esc_html__('Use your own domain', 'anypress-host') . ($current !== '' ? ' <small>' . esc_html(sprintf(
            /* translators: %s: the website's current address */
            __('Now: %s', 'anypress-host'),
            $current
        )) . '</small>' : '') . '</summary>';
        echo '<div class="anypress-acct-panel-body">';
        $custom_domain = (string) $commerce->get_subscription_meta($subscription_id, Tenant::DOMAIN_NAME_META);
        // After a name that wasn't a domain, show the error, not the website's current domain.
        $setup_domain = $this->checked_domain !== '' ? $this->checked_domain : ($this->domain_error === '' ? $custom_domain : '');
        $setup = null;
        if ($setup_domain !== '') {
            try {
                $setup = $this->website_settings->domain_setup($subscription_id, $setup_domain);
            } catch (WebsiteSettingsError $e) {
                if ($this->checked_domain !== '' && $this->domain_error === '') {
                    $this->domain_error = $e->getMessage();
                }
            }
        }

        if ($setup !== null) {
            $this->render_domain_setup($setup, $setup['domain'] === $custom_domain);
            if ($setup['points_here'] && $setup['domain'] === $custom_domain) {
                $this->render_launch_check($subscription_id, $nonce_field);
            }
        } else {
            $has_records = $this->config->get_dns_a_records() || $this->config->get_dns_cname_target() !== '';
            if ($has_records) {
                echo '<p class="anypress-acct-step">' . esc_html__('Type your domain and choose Check it: you will see who runs its DNS and exactly which records to change there.', 'anypress-host') . '</p>';
            }
            $this->render_dns_instructions();
        }
        if ($this->domain_error !== '') {
            echo '<p class="woocommerce-error anypress-acct-error">' . esc_html($this->domain_error) . '</p>';
        }
        $value = $this->checked_domain !== '' ? $this->checked_domain : $current;
        echo '<form method="post" action="" class="anypress-acct-form">'
            . $nonce_field // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() markup.
            . '<label for="domain_name">' . esc_html__('Your domain', 'anypress-host')
            . ' <input type="text" placeholder="example.com" class="input-text" name="domain_name" id="domain_name" value="' . esc_attr($value) . '">'
            . '</label>'
            . '<button class="button anypress-acct-btn fct-btn fct-btn-secondary" type="submit" name="domain_action" value="check">' . esc_html__('Check it', 'anypress-host') . '</button>'
            . '<button class="button anypress-acct-btn is-primary fct-btn fct-btn-primary" type="submit" name="domain_action" value="use">' . esc_html__('Use this domain', 'anypress-host') . '</button>'
            . '</form>';
        echo '</div></details>';

        $this->render_mail_sender($subscription_id);
        $this->invite->render($subscription_id);
    }

    /**
     * Which address the store's email (receipts, password resets) comes from, and a form to send it
     * from the customer's own domain: the DNS records to add, and its status until the platform has
     * verified them. Hidden when the API can't be reached or doesn't offer sending domains.
     */
    public function render_mail_sender($subscription_id)
    {
        $this->handle_mail_domain($subscription_id);
        $commerce = Commerce::adapter();
        $external_id = $commerce === null ? '' : (string) $commerce->get_subscription_meta($subscription_id, Tenant::TENANT_EXTERNAL_ID_META);
        if ($external_id === '') {
            return;
        }
        try {
            $mail_domain = $this->provisioningApi->get_mail_domain($external_id);
        } catch (Exception $e) {
            return;
        }

        $nonce_field = wp_nonce_field(self::MAIL_NONCE_ACTION . $subscription_id, self::MAIL_NONCE_FIELD, true, false);
        $status = $mail_domain ? (string) ($mail_domain->status ?? 'pending') : '';
        $labels = [
            'pending' => __('Waiting for DNS records', 'anypress-host'),
            'verified' => __('Sending', 'anypress-host'),
            'removing' => __('Being removed', 'anypress-host'),
        ];

        AccountStyles::print_once();
        echo '<details class="anypress-acct-panel"' . ($this->mail_error !== '' || $status === 'pending' ? ' open' : '') . '>';
        echo '<summary>' . esc_html__('Send email from your own domain', 'anypress-host')
            . ($mail_domain ? ' <small>' . esc_html($labels[$status] ?? $labels['pending']) . '</small>' : '') . '</summary>';
        echo '<div class="anypress-acct-panel-body">';
        if ($this->mail_error !== '') {
            echo '<p class="woocommerce-error anypress-acct-error">' . esc_html($this->mail_error) . '</p>';
        }
        $this->render_mail_sender_body($subscription_id, $mail_domain, $status, $nonce_field);
        echo '</div></details>';
    }

    /** Inside the email panel: the form to add a domain, or the domain's status and its records. */
    private function render_mail_sender_body($subscription_id, $mail_domain, string $status, string $nonce_field): void
    {
        if (!$mail_domain) {
            echo '<p>' . esc_html__('Your store sends its email (receipts, password resets) from our address. Add your own domain to send it from no-reply at that domain instead.', 'anypress-host') . '</p>';
            echo '<form method="post" action="" class="anypress-acct-form">'
                . $nonce_field // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() markup.
                . '<label for="mail_domain_name">' . esc_html__('Sending domain', 'anypress-host')
                . ' <input type="text" placeholder="example.com" class="input-text" name="mail_domain_name" id="mail_domain_name" value="">'
                . '</label>'
                . '<button class="button anypress-acct-btn is-primary fct-btn fct-btn-primary" type="submit">' . esc_html__('Use this domain', 'anypress-host') . '</button>'
                . '</form>';
            return;
        }

        echo '<p>' . wp_kses(sprintf(
            /* translators: %s: the address the store's email comes from */
            __('Sends from %s', 'anypress-host'),
            '<b>' . esc_html('no-reply@' . $mail_domain->domainName) . '</b>'
        ), ['b' => []]) . '</p>';

        if ($status === 'removing') {
            echo '<p>' . esc_html__('Your store goes back to sending from our address within 10 minutes.', 'anypress-host') . '</p>';
            return;
        }
        if ($status === 'pending') {
            $dns_host = $this->dns_host_name($subscription_id, (string) $mail_domain->domainName);
            if ($dns_host !== null) {
                echo '<p>' . esc_html(sprintf(
                    /* translators: %s: the domain's DNS host, such as Wix */
                    __('%s runs the DNS for this domain. Sign in there, open its DNS settings and add these records, even if you bought the domain somewhere else.', 'anypress-host'),
                    $dns_host
                )) . '</p>';
            } else {
                echo '<p>' . esc_html__('Add these records where the domain\'s DNS is managed.', 'anypress-host') . '</p>';
            }
            echo '<p>' . esc_html__('They are checked every 10 minutes and your store switches over on its own once they are found. Until then it sends from our address.', 'anypress-host') . '</p>';
            $this->render_connect_button($subscription_id, (string) $mail_domain->domainName, 'email');
        }
        $records = $mail_domain->records ?? null;
        if (is_array($records) && $records) {
            echo '<table class="anypress-mail-records"><thead><tr><th>' . esc_html__('Type', 'anypress-host') . '</th><th>' . esc_html__('Name', 'anypress-host') . '</th><th>'
                . esc_html__('Value', 'anypress-host') . '</th><th>' . esc_html__('Priority', 'anypress-host') . '</th></tr></thead><tbody>';
            foreach ($records as $record) {
                echo '<tr><td>' . esc_html((string) ($record->type ?? '')) . '</td>'
                    . '<td><code>' . esc_html((string) ($record->name ?? '')) . '</code></td>'
                    . '<td><code>' . esc_html((string) ($record->value ?? '')) . '</code></td>'
                    . '<td>' . esc_html(isset($record->priority) ? (string) $record->priority : '') . '</td></tr>';
            }
            echo '</tbody></table>';
        } else {
            echo '<p>' . esc_html__('The DNS records could not be loaded right now. Reload the page to try again.', 'anypress-host') . '</p>';
        }
        echo '<form method="post" action="" class="anypress-acct-form">'
            . $nonce_field // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() markup.
            . '<input type="hidden" name="mail_domain_remove" value="1">'
            . '<button class="button anypress-acct-btn fct-btn fct-btn-secondary" type="submit">' . esc_html__('Stop using this domain', 'anypress-host') . '</button>'
            . '</form>';
    }

    /**
     * "Connect automatically" when the domain's DNS host supports Domain Connect and has the platform's
     * template: it opens the host's page, which adds the records once the customer approves. When the API
     * says why it can't (an older DKIM key on the domain, say), that reason instead. Otherwise nothing is
     * shown and the records above are added by hand.
     */
    public function render_connect_button($subscription_id, string $domain_name, string $service)
    {
        $commerce = Commerce::adapter();
        $external_id = $commerce === null ? '' : (string) $commerce->get_subscription_meta($subscription_id, Tenant::TENANT_EXTERNAL_ID_META);
        if ($external_id === '') {
            return;
        }
        try {
            $link = $this->website_settings->domain_connect_link($subscription_id, $domain_name, $service);
        } catch (WebsiteSettingsError $e) {
            return;
        }
        if ($link === null) {
            return;
        }
        if ($link['conflict'] !== null) {
            echo '<p class="anypress-dns-conflict"><strong>' . esc_html__('One-click setup is off for this domain.', 'anypress-host') . '</strong> '
                . esc_html($link['conflict']) . '</p>';
            return;
        }
        $provider = $link['dns_provider'] !== '' ? $link['dns_provider'] : __('your DNS host', 'anypress-host');
        echo '<p><a class="button" href="' . esc_url($link['url']) . '" target="_blank" rel="noopener">'
            . esc_html(sprintf(
                /* translators: %s: the domain's DNS host, such as Cloudflare */
                __('Connect automatically at %s', 'anypress-host'),
                $provider
            )) . '</a> '
            . esc_html__('or add the records by hand.', 'anypress-host') . '</p>';
    }

    /** Adds or removes the store's sending domain from the form above; only its owner may. */
    public function handle_mail_domain($subscription_id)
    {
        $remove = isset($_POST['mail_domain_remove']);
        if (!$remove && !isset($_POST['mail_domain_name'])) {
            return;
        }

        $nonce = isset($_POST[self::MAIL_NONCE_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::MAIL_NONCE_FIELD])) : '';
        if (!wp_verify_nonce($nonce, self::MAIL_NONCE_ACTION . $subscription_id)) {
            return;
        }

        $commerce = Commerce::adapter();
        $owner_id = $commerce === null ? 0 : $commerce->get_customer_id($subscription_id);
        if ($owner_id === 0 || $owner_id !== get_current_user_id()) {
            return;
        }
        $external_id = (string) $commerce->get_subscription_meta($subscription_id, Tenant::TENANT_EXTERNAL_ID_META);
        if ($external_id === '') {
            return;
        }

        try {
            if ($remove) {
                $this->website_settings->remove_email_sender($subscription_id);
                return;
            }
            $this->website_settings->set_email_sender($subscription_id, sanitize_text_field(wp_unslash($_POST['mail_domain_name'])));
        } catch (WebsiteSettingsError $e) {
            $this->mail_error = $e->getMessage();
        }
    }

    /** DNS records for a custom domain, from the storefront's DNS settings. With neither set, the customer is told to contact support. */
    public function render_dns_instructions()
    {
        $a_records = $this->config->get_dns_a_records();
        $cname_target = $this->config->get_dns_cname_target();
        if (!$a_records && $cname_target === '') {
            echo '<div class="anypress-ip-instructions"><p>'
                . esc_html__('Custom domains are not set up on this store yet. Please contact support to connect your domain.', 'anypress-host')
                . '</p></div>';
            return;
        }

        echo '<div class="anypress-ip-instructions">';
        if ($a_records) {
            echo '<p class="anypress-acct-note">' . esc_html__('For a domain like example.com, add an A record for each of these:', 'anypress-host') . '</p><div class="anypress-acct-records">';
            foreach ($a_records as $ip) {
                echo '<div class="anypress-acct-record"><b>A</b><code>' . esc_html($ip) . '</code></div>';
            }
            echo '</div>';
        }
        if ($cname_target !== '') {
            echo '<p class="anypress-acct-note">' . esc_html__('For one like shop.example.com, add a CNAME record:', 'anypress-host') . '</p>'
                . '<div class="anypress-acct-records"><div class="anypress-acct-record"><b>CNAME</b><code>' . esc_html($cname_target) . '</code></div></div>';
        }
        echo '</div>';
    }

    public function handle_update_subscription_domain($subscription_id)
    {
        // One object renders every website's card on the page: start each card clean.
        $this->checked_domain = '';
        $this->domain_error = '';
        if (!isset($_POST['domain_name'])) {
            return;
        }

        // Only the subscription's owner, from this form (not a forged cross-site POST), may change the domain.
        $nonce = isset($_POST[self::DOMAIN_NONCE_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::DOMAIN_NONCE_FIELD])) : '';
        if (!wp_verify_nonce($nonce, self::DOMAIN_NONCE_ACTION . $subscription_id)) {
            return;
        }

        $commerce = Commerce::adapter();
        $owner_id = $commerce === null ? 0 : $commerce->get_customer_id($subscription_id);
        if ($owner_id === 0 || $owner_id !== get_current_user_id()) {
            return;
        }

        $domain = WebsiteSettings::normalize_domain(sanitize_text_field(wp_unslash($_POST['domain_name'])));
        $action = isset($_POST['domain_action']) ? sanitize_key(wp_unslash($_POST['domain_action'])) : 'use';
        if ($action === 'check') {
            if (!self::is_valid_hostname($domain)) {
                $this->domain_error = WebsiteSettings::INVALID_DOMAIN_MESSAGE;
                return;
            }
            $this->checked_domain = $domain;
            return;
        }
        try {
            $this->website_settings->change_address($subscription_id, $domain);
        } catch (WebsiteSettingsError $e) {
            // The address stays as it was. Say why when the customer can fix it (bad input, or the API's own
            // reason); a failed API call shows nothing, as before.
            if ($e->is_invalid_input() || $e->get_status() === 400) {
                $this->domain_error = $e->getMessage();
            }
            // Show what the domain still needs, unless the name itself was not a domain.
            if (self::is_valid_hostname($domain)) {
                $this->checked_domain = $domain;
            }
        }
    }

    /**
     * The launch check of the website's own domain, run once it points here: each item passed, to look at, or to
     * fix, with what to do, and a button to run it again. Shows nothing when the API can't say.
     */
    public function render_launch_check($subscription_id, string $nonce_field): void
    {
        $check = $this->website_settings->launch_check($subscription_id);
        if ($check === null) {
            return;
        }

        echo '<section class="anypress-launch"><div class="anypress-launch-head"><div><h4>' . esc_html__('Launch check', 'anypress-host') . '</h4>';
        if ($this->launch_rechecked || !$check['done']) {
            echo '</div><span class="anypress-acct-status is-busy"><i></i>' . esc_html__('Checking', 'anypress-host') . '</span></div>'
                . '<p class="anypress-launch-wait">' . esc_html($this->launch_rechecked
                    ? __('Checking again. The result shows here within ten minutes.', 'anypress-host')
                    : __('We test your forms, emails and pages once your domain points here. The result shows here within ten minutes, and we email it to you.', 'anypress-host')) . '</p></section>';
            return;
        }

        $to_fix = count(array_filter($check['items'], fn ($item) => $item['status'] === 'fail'));
        $to_look = count(array_filter($check['items'], fn ($item) => $item['status'] === 'warn'));
        $checked = $check['checked_at'] !== null ? strtotime($check['checked_at']) : false;
        if ($checked) {
            echo '<p>' . esc_html(sprintf(
                /* translators: %s: date and time the check ran */
                __('Checked %s', 'anypress-host'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), $checked)
            )) . '</p>';
        }
        echo '</div>';
        if ($to_fix > 0) {
            /* translators: %d: how many checks failed */
            echo '<span class="anypress-acct-status is-attention"><i></i>' . esc_html(sprintf(_n('%d to fix', '%d to fix', $to_fix, 'anypress-host'), $to_fix)) . '</span>';
        } elseif ($to_look > 0) {
            /* translators: %d: how many checks need a look */
            echo '<span class="anypress-acct-status is-busy"><i></i>' . esc_html(sprintf(_n('%d to look at', '%d to look at', $to_look, 'anypress-host'), $to_look)) . '</span>';
        } else {
            echo '<span class="anypress-acct-status is-ready"><i></i>' . esc_html__('All passed', 'anypress-host') . '</span>';
        }
        echo '</div>';

        // What to fix first, then what to look at, then what passed.
        $order = ['fail' => 0, 'warn' => 1, 'pass' => 2];
        $items = $check['items'];
        usort($items, fn ($a, $b) => $order[$a['status']] <=> $order[$b['status']]);
        $marks = [
            'pass' => ['&#10003;', __('Passed', 'anypress-host')],
            'warn' => ['!', __('Look', 'anypress-host')],
            'fail' => ['&#10005;', __('Fix', 'anypress-host')],
        ];
        echo '<ul class="anypress-launch-list">';
        foreach ($items as $item) {
            [$icon, $label] = $marks[$item['status']];
            echo '<li class="is-' . esc_attr($item['status']) . '">'
                . '<span class="anypress-launch-icon" aria-hidden="true">' . $icon . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed entity above.
                . '<span class="anypress-launch-title">' . esc_html($item['title']) . '</span>'
                . '<span class="anypress-launch-label">' . esc_html($label) . '</span>'
                . ($item['detail'] !== '' ? '<p class="anypress-launch-detail">' . esc_html($item['detail']) . '</p>' : '')
                . '</li>';
        }
        echo '</ul>';
        echo '<div class="anypress-launch-foot">' . ($this->launch_recheck_failed
                ? '<p class="is-error" role="alert">' . esc_html__('The check could not start again. Try again in a minute.', 'anypress-host') . '</p>'
                : '<p>' . esc_html__('Fixed something? Run the check again; no email is sent.', 'anypress-host') . '</p>')
            . '<form method="post" action="">'
            . $nonce_field // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() markup.
            . '<button class="button anypress-acct-btn fct-btn fct-btn-secondary" type="submit" name="launch_recheck" value="1">' . esc_html__('Check again', 'anypress-host') . '</button>'
            . '</form></div></section>';
    }

    /** "Check again" on the launch check; only the website's owner, from this card's form, may. */
    public function handle_launch_recheck($subscription_id): void
    {
        $this->launch_rechecked = false;
        $this->launch_recheck_failed = false;
        if (!isset($_POST['launch_recheck'])) {
            return;
        }
        $nonce = isset($_POST[self::DOMAIN_NONCE_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::DOMAIN_NONCE_FIELD])) : '';
        if (!wp_verify_nonce($nonce, self::DOMAIN_NONCE_ACTION . $subscription_id)) {
            return;
        }
        $commerce = Commerce::adapter();
        $owner_id = $commerce === null ? 0 : $commerce->get_customer_id($subscription_id);
        if ($owner_id === 0 || $owner_id !== get_current_user_id()) {
            return;
        }
        $this->launch_rechecked = $this->website_settings->recheck_launch($subscription_id);
        $this->launch_recheck_failed = !$this->launch_rechecked;
    }

    /**
     * What one domain needs, from the API: who runs its DNS, the records to delete and to add there (with the
     * one-click link when the DNS host has one), or that it already points at the website.
     *
     * @param array{domain: string, dns_host: string|null, nameservers: string[], points_here: bool, remove: array, add: array, connect_url: string|null, conflict: string|null} $setup
     * @param bool $in_use whether the website already uses this domain
     */
    public function render_domain_setup(array $setup, bool $in_use): void
    {
        $domain = $setup['domain'];
        echo '<div class="anypress-domain-setup">';
        if ($setup['points_here']) {
            echo '<p><span class="anypress-acct-status is-ready"><i></i>' . esc_html__('Connected', 'anypress-host') . '</span> ' . esc_html(sprintf(
                /* translators: %s: the customer's domain */
                __('%s points to your website.', 'anypress-host'),
                $domain
            )) . ($in_use ? '' : ' ' . esc_html__('Choose Use this domain to switch your website to it.', 'anypress-host')) . '</p>';
            echo '</div>';
            return;
        }

        echo '<p><span class="anypress-acct-status is-attention"><i></i>' . esc_html__('Not connected yet', 'anypress-host') . '</span> ' . esc_html(sprintf(
            /* translators: %s: the customer's domain */
            __('%s does not point to your website yet.', 'anypress-host'),
            $domain
        )) . '</p>';
        if ($setup['dns_host'] !== null) {
            echo '<p class="anypress-acct-step"><b>1.</b> ' . esc_html(sprintf(
                /* translators: 1: the domain's DNS host, such as Wix; 2: its nameservers; 3: the customer's domain */
                __('%1$s runs the DNS for this domain (nameservers %2$s). Sign in to %1$s and open the DNS settings for %3$s. Make the changes there, even if you bought the domain somewhere else.', 'anypress-host'),
                $setup['dns_host'],
                implode(', ', $setup['nameservers']),
                $domain
            )) . '</p>';
        } else {
            echo '<p class="anypress-acct-step"><b>1.</b> ' . esc_html(sprintf(
                /* translators: %s: the customer's domain */
                __('Open the DNS settings for %s where its DNS is managed.', 'anypress-host'),
                $domain
            )) . '</p>';
        }
        if ($setup['remove']) {
            echo '<p class="anypress-acct-step"><b>2.</b> ' . esc_html__('Delete these records. They point the domain somewhere else:', 'anypress-host') . '</p>';
            $this->render_records($setup['remove']);
        }
        echo '<p class="anypress-acct-step"><b>' . ($setup['remove'] ? '3.' : '2.') . '</b> ' . esc_html__('Add these records:', 'anypress-host') . '</p>';
        $this->render_records($setup['add']);
        if ($setup['conflict'] !== null) {
            echo '<p class="anypress-dns-conflict"><strong>' . esc_html__('One-click setup is off for this domain.', 'anypress-host') . '</strong> '
                . esc_html($setup['conflict']) . '</p>';
        } elseif ($setup['connect_url'] !== null) {
            echo '<p><a class="button" href="' . esc_url($setup['connect_url']) . '" target="_blank" rel="noopener">'
                . esc_html(sprintf(
                    /* translators: %s: the domain's DNS host, such as Cloudflare */
                    __('Connect automatically at %s', 'anypress-host'),
                    $setup['dns_host'] ?? __('your DNS host', 'anypress-host')
                )) . '</a> ' . esc_html__('or make the changes by hand.', 'anypress-host') . '</p>';
        }
        echo '<p class="anypress-acct-note">' . esc_html__('Changes can take up to an hour to show. Choose Check it again to see if it is connected.', 'anypress-host') . '</p>';
        echo '</div>';
    }

    /** Who runs $domain's DNS, read by the API from its nameservers; null when it can't say. */
    private function dns_host_name($subscription_id, string $domain): ?string
    {
        try {
            return $this->website_settings->domain_setup($subscription_id, $domain)['dns_host'];
        } catch (WebsiteSettingsError $e) {
            return null;
        }
    }

    /** @param list<array{type: string, name: string, value: string}> $records */
    private function render_records(array $records): void
    {
        echo '<div class="anypress-acct-records">';
        foreach ($records as $record) {
            echo '<div class="anypress-acct-record"><b>' . esc_html($record['type']) . '</b>'
                . '<span>' . esc_html__('Name', 'anypress-host') . '</span><code>' . esc_html($record['name']) . '</code>'
                . '<span>' . esc_html__('Value', 'anypress-host') . '</span><code>' . esc_html($record['value']) . '</code></div>';
        }
        echo '</div>';
    }

    public static function is_valid_hostname(string $domain): bool
    {
        return strlen($domain) <= 253
            && strpos($domain, '.') !== false
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    public function remove_tenant_old_domain($external_id, $old_domain_name)
    {
        $this->provisioningApi->delete_tenant_domain([
            'external_id' => $external_id,
            'old_domain_name' => $old_domain_name,
        ]);
    }

    public function remove_subscription_actions($actions)
    {
        if (isset($actions['resubscribe'])) {
            unset($actions['resubscribe']);
        }

        return $actions;
    }
}
