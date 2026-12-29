<?php

namespace AnyPressHost\Features;

use Exception;
use AnyPressHost\Commerce\Commerce;
use AnyPressHost\Core\ProvisioningApi;
use AnyPressHost\Core\Tenant;

/**
 * What a customer can change on their website: its address (own domain) and the domain its email is sent from.
 * Used by the account page's forms (UserAccountSubscriptionsSettings) and by the account REST API (AccountController),
 * so both behave the same. Callers check first that the signed-in user owns the subscription.
 */
class WebsiteSettings
{
    public const INVALID_DOMAIN_MESSAGE = 'Please enter a valid domain name, like example.com.';
    public const GENERIC_ERROR_MESSAGE = 'That did not work. Please try again later or contact support.';

    private ProvisioningApi $provisioning_api;

    public function __construct(ProvisioningApi $provisioning_api)
    {
        $this->provisioning_api = $provisioning_api;
    }

    /**
     * Subscriptions of the customer that show a website (it has a store, or one is being set up), newest first.
     *
     * @return array<int|string>
     */
    public static function customer_websites(int $user_id): array
    {
        $commerce = Commerce::adapter();
        if ($commerce === null || $user_id === 0) {
            return [];
        }

        return array_values(array_filter($commerce->get_customer_subscription_ids($user_id), fn ($subscription_id) => Tenant::shown_to_customer(
            $commerce->get_subscription_meta($subscription_id, Tenant::TENANT_EXTERNAL_ID_META),
            $commerce->get_subscription_meta($subscription_id, Tenant::TENANT_STATE)
        )));
    }

    /** A domain as the customer typed it, lowercased and trimmed. */
    public static function normalize_domain($domain): string
    {
        return strtolower(trim(sanitize_text_field((string) $domain)));
    }

    /**
     * Makes $domain the website's main address. The old address is removed five minutes later, so visitors are not
     * cut off while DNS catches up. The same address again changes nothing.
     *
     * @return string the website's address
     * @throws WebsiteSettingsError when the domain is not valid (invalid input) or the API refuses or fails
     */
    public function change_address($subscription_id, $domain): string
    {
        $domain = self::normalize_domain($domain);
        if (!UserAccountSubscriptionsSettings::is_valid_hostname($domain)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::invalid_input(self::INVALID_DOMAIN_MESSAGE);
        }

        $commerce = Commerce::require_adapter();
        $external_id = $commerce->get_subscription_meta($subscription_id, Tenant::TENANT_EXTERNAL_ID_META);
        $current_domain = $commerce->get_subscription_meta($subscription_id, Tenant::DOMAIN_NAME_META);
        if ($domain === $current_domain) {
            return $domain;
        }

        try {
            $this->provisioning_api->add_tenant_domain([
                'external_id' => $external_id,
                'domain_name' => $domain,
            ]);
        } catch (Exception $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::from_api($e);
        }

        $commerce->update_subscription_meta($subscription_id, Tenant::DOMAIN_NAME_META, $domain);
        if ($current_domain) {
            wp_schedule_single_event(time() + 300, 'remove_tenant_old_domain', [$external_id, $current_domain]);
        }

        return $domain;
    }

    /**
     * The website's own sending domain (domainName, status, DNS records), or null while it sends from the platform's
     * address.
     *
     * @throws WebsiteSettingsError when the API can't be reached
     */
    public function get_email_sender($subscription_id)
    {
        try {
            return $this->provisioning_api->get_mail_domain($this->external_id($subscription_id));
        } catch (Exception $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::from_api($e);
        }
    }

    /**
     * Sends the website's email from no-reply@$domain once its DNS records are verified.
     *
     * @return mixed the new sending domain (domainName, status, DNS records)
     * @throws WebsiteSettingsError when the domain is not valid (invalid input) or the API refuses or fails
     */
    public function set_email_sender($subscription_id, $domain)
    {
        $domain = self::normalize_domain($domain);
        if (!UserAccountSubscriptionsSettings::is_valid_hostname($domain)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::invalid_input(self::INVALID_DOMAIN_MESSAGE);
        }

        try {
            return $this->provisioning_api->set_mail_domain($this->external_id($subscription_id), $domain);
        } catch (Exception $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::from_api($e);
        }
    }

    /**
     * Moves the website's email back to the platform's address.
     *
     * @throws WebsiteSettingsError when the API refuses or fails
     */
    public function remove_email_sender($subscription_id): void
    {
        try {
            $this->provisioning_api->remove_mail_domain($this->external_id($subscription_id));
        } catch (Exception $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::from_api($e);
        }
    }

    /**
     * The Domain Connect link that adds the DNS records for $domain at its DNS host, or why there is none when the
     * host could make one (`conflict`, from the API and written for the customer: say, an older DKIM key already on
     * the domain). Null when the host can't (no Domain Connect, or not the platform's template) or the answer is not
     * a safe https link.
     *
     * @param string $service website (the website's address) or email (its sending domain)
     * @return array{url: string|null, dns_provider: string, conflict: string|null}|null
     * @throws WebsiteSettingsError when the API can't be reached
     */
    public function domain_connect_link($subscription_id, string $domain, string $service): ?array
    {
        try {
            $link = $this->provisioning_api->domain_connect($this->external_id($subscription_id), $domain, $service);
        } catch (Exception $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::from_api($e);
        }
        $provider = is_string($link->dnsProvider ?? null) ? $link->dnsProvider : '';
        $conflict = is_string($link->conflict ?? null) ? trim($link->conflict) : '';
        if ($conflict !== '') {
            return ['url' => null, 'dns_provider' => $provider, 'conflict' => $conflict];
        }
        if (empty($link->supported) || empty($link->url) || !is_string($link->url) || strpos($link->url, 'https://') !== 0) {
            return null;
        }

        return ['url' => $link->url, 'dns_provider' => $provider, 'conflict' => null];
    }

    /**
     * What the customer changes at their DNS host to point $domain at the website: who runs its DNS (null when the
     * nameservers could not be looked up), the records to delete (addresses it has now that aren't the website's),
     * the records to add, whether it already points only at the website, and the one-click link when the DNS host
     * offers one.
     *
     * @return array{domain: string, dns_host: string|null, nameservers: string[], points_here: bool,
     *     remove: list<array{type: string, name: string, value: string}>, add: list<array{type: string, name: string, value: string}>,
     *     connect_url: string|null, conflict: string|null}
     * @throws WebsiteSettingsError for a domain that isn't valid or can't be used, or when the API can't be reached
     */
    public function domain_setup($subscription_id, string $domain): array
    {
        $domain = self::normalize_domain($domain);
        if (!UserAccountSubscriptionsSettings::is_valid_hostname($domain)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::invalid_input(self::INVALID_DOMAIN_MESSAGE);
        }
        try {
            $setup = $this->provisioning_api->domain_setup($this->external_id($subscription_id), $domain);
        } catch (Exception $e) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::from_api($e);
        }

        $add = [];
        foreach (is_object($setup) && is_array($setup->records ?? null) ? $setup->records : [] as $record) {
            if (is_object($record) && is_string($record->type ?? null) && is_string($record->value ?? null) && $record->value !== '') {
                $add[] = ['type' => $record->type, 'name' => is_string($record->name ?? null) ? $record->name : '@', 'value' => $record->value];
            }
        }
        if (!$add) {
            // An answer with no records to add is no use to the customer: show the general records instead.
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not printed here; every place that shows the message escapes it.
            throw WebsiteSettingsError::from_api(new Exception('The domain setup answer had no records'));
        }
        $wanted = array_column($add, 'value');
        $name = $add[0]['name'];
        $remove = [];
        foreach (is_array($setup->currentAddresses ?? null) ? $setup->currentAddresses : [] as $address) {
            if (is_string($address) && !in_array($address, $wanted, true)) {
                $remove[] = ['type' => strpos($address, ':') !== false ? 'AAAA' : 'A', 'name' => $name, 'value' => $address];
            }
        }
        $host = $setup->dnsHost ?? null;
        $connect = $setup->connect ?? null;
        $url = is_object($connect) && !empty($connect->supported) && is_string($connect->url ?? null) && strpos($connect->url, 'https://') === 0
            ? $connect->url : null;
        $conflict = is_object($connect) && is_string($connect->conflict ?? null) && trim($connect->conflict) !== '' ? trim($connect->conflict) : null;

        return [
            'domain' => $domain,
            'dns_host' => is_object($host) && is_string($host->name ?? null) && $host->name !== '' ? $host->name : null,
            'nameservers' => is_object($host) && is_array($host->nameservers ?? null) ? array_values(array_filter($host->nameservers, 'is_string')) : [],
            'points_here' => !empty($setup->pointsHere),
            'remove' => $remove,
            'add' => $add,
            'connect_url' => $url,
            'conflict' => $conflict,
        ];
    }

    /**
     * The launch check of the website's own domain: whether it has run, and each item with its result. Null when
     * the website has no own domain or the API can't be reached (the card then shows nothing).
     *
     * @return array{domain: string, done: bool, checked_at: string|null, emailed_to: string|null, items: array<array{title: string, status: string, detail: string}>}|null
     */
    public function launch_check($subscription_id): ?array
    {
        try {
            $answer = $this->provisioning_api->get_launch_check($this->external_id($subscription_id));
        } catch (Exception $e) {
            return null;
        }

        return self::launch_check_from($answer);
    }

    /** Asks the API to run the launch check again; true when it will. */
    public function recheck_launch($subscription_id): bool
    {
        try {
            $answer = $this->provisioning_api->recheck_launch($this->external_id($subscription_id));
        } catch (Exception $e) {
            return false;
        }

        return self::launch_check_from($answer) !== null;
    }

    /** @return array{domain: string, done: bool, checked_at: string|null, emailed_to: string|null, items: array<array{title: string, status: string, detail: string}>}|null */
    private static function launch_check_from($answer): ?array
    {
        $check = is_object($answer) ? ($answer->launchCheck ?? null) : null;
        if (!is_object($check) || !is_string($check->domainName ?? null)) {
            return null;
        }
        $items = [];
        foreach (is_array($check->items ?? null) ? $check->items : [] as $item) {
            if (is_object($item) && is_string($item->title ?? null) && in_array($item->status ?? null, ['pass', 'warn', 'fail'], true)) {
                $items[] = ['title' => $item->title, 'status' => $item->status, 'detail' => is_string($item->detail ?? null) ? $item->detail : ''];
            }
        }

        return [
            'domain' => $check->domainName,
            'done' => ($check->status ?? '') === 'done',
            'checked_at' => is_string($check->checkedAt ?? null) ? $check->checkedAt : null,
            'emailed_to' => is_string($check->emailedTo ?? null) ? $check->emailedTo : null,
            'items' => $items,
        ];
    }

    /** The API's own explanation for a refused request (400), else a generic message. */
    public static function api_error_message(Exception $e): string
    {
        if (preg_match('/^Failed: 400 - (.*)$/s', $e->getMessage(), $m)) {
            $body = json_decode($m[1]);
            if (isset($body->message) && is_string($body->message)) {
                return $body->message;
            }
        }
        return self::GENERIC_ERROR_MESSAGE;
    }

    private function external_id($subscription_id): string
    {
        $commerce = Commerce::adapter();

        return $commerce === null ? '' : (string) $commerce->get_subscription_meta($subscription_id, Tenant::TENANT_EXTERNAL_ID_META);
    }
}
