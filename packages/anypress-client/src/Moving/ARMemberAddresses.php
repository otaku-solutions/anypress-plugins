<?php

namespace AnyPressClient\Moving;

use FluentCart\App\Models\CustomerAddresses;

/**
 * Members' postal addresses from ARMember's profile fields, as FluentCart billing and shipping addresses.
 *
 * ARMember has no address fields of its own apart from Country: a site adds its own (a "Mailing Address", a "City",
 * one "City, State, Zip"...), and ARMember lists every profile field, built-in ("default") or added ("other"), with
 * its label and the user meta key its value is saved under, in the arm_preset_form_fields option
 * (ARM_member_forms_Lite::arm_get_db_form_fields()). The meta key is the site's own, so fields are found by their
 * label. A combined "City, State, Zip" field is split into its parts.
 */
class ARMemberAddresses
{
    /** The parts of an address, in the order they're listed. */
    private const PARTS = ['address_1', 'address_2', 'city_state_zip', 'city', 'state', 'postcode', 'country'];

    /** @var array<string, string>|null part => meta key, worked out once per request. */
    private ?array $fields = null;
    /** @var array<string, string> part => the field's label. */
    private array $labels = [];

    /**
     * Which part of an address a profile field holds, from its label and meta key, or ''. A field that names a city and
     * a state or postcode together is 'city_state_zip'.
     */
    public static function part(string $label, string $meta_key): string
    {
        $text = strtolower(trim($label . ' ' . str_replace('_', ' ', $meta_key)));
        if ($meta_key === 'user_email' || preg_match('/\b(e-?mail|ip|web|url|website)\b/', $text)) {
            return '';
        }
        $city = (bool) preg_match('/\b(city|town)\b/', $text);
        $state = (bool) preg_match('/\b(state|province)\b/', $text);
        $zip = (bool) preg_match('/\b(zip|postal|post code|postcode)\b/', $text);
        if ($city && ($state || $zip)) {
            return 'city_state_zip';
        }
        if ($city) {
            return 'city';
        }
        if ($zip) {
            return 'postcode';
        }
        if ($meta_key === 'country' || preg_match('/\bcountry\b/', $text)) {
            return 'country';
        }
        if ($state) {
            return 'state';
        }
        if (preg_match('/\b(address 2|address line 2|line 2|apt|apartment|suite|unit)\b/', $text)) {
            return 'address_2';
        }
        if (preg_match('/\b(address|street|address line 1|line 1)\b/', $text)) {
            return 'address_1';
        }

        return '';
    }

    /**
     * The profile fields that hold address parts: part => meta key, the first field found for each part. Built-in
     * fields come before added ones, as ARMember lists them.
     *
     * @return array<string, string>
     */
    public function fields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }
        $this->fields = [];
        $this->labels = [];
        $saved = maybe_unserialize(get_option('arm_preset_form_fields', []));
        $saved = is_array($saved) ? $saved : [];
        foreach (array_merge((array) ($saved['default'] ?? []), (array) ($saved['other'] ?? [])) as $id => $field) {
            $field = (array) $field;
            $key = (string) (($field['meta_key'] ?? '') ?: str_replace(' ', '_', (string) $id));
            $label = wp_strip_all_tags(stripslashes((string) (($field['label'] ?? '') ?: $id)));
            $part = self::part($label, $key);
            if ($part !== '' && !isset($this->fields[$part])) {
                $this->fields[$part] = $key;
                $this->labels[$part] = $label;
            }
        }
        // A street address and its city are what make an address worth keeping: without either, none is used.
        if (!isset($this->fields['address_1']) && !isset($this->fields['city']) && !isset($this->fields['city_state_zip'])) {
            $this->fields = [];
            $this->labels = [];
        }

        return $this->fields;
    }

    /** The labels of the fields used, in address order, for the check to name. */
    public function labels(): array
    {
        $this->fields();

        return array_values(array_filter(array_map(fn ($part) => $this->labels[$part] ?? '', self::PARTS)));
    }

    /**
     * A member's address from their profile fields: FluentCart's address_1, address_2, city, state (FluentCart's state
     * code where it knows the state), postcode and country (a two-letter code), or [] when they have no street address
     * or city.
     */
    public function of(int $user_id): array
    {
        $values = [];
        foreach ($this->fields() as $part => $key) {
            $value = get_user_meta($user_id, $key, true);
            $values[$part] = is_scalar($value) ? trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $value))) : '';
        }
        if (($values['city_state_zip'] ?? '') !== '') {
            foreach (self::split($values['city_state_zip']) as $part => $value) {
                if (($values[$part] ?? '') === '') {
                    $values[$part] = $value;
                }
            }
        }
        unset($values['city_state_zip']);
        $values = array_merge(array_fill_keys(['address_1', 'address_2', 'city', 'state', 'postcode', 'country'], ''), $values);
        if ($values['address_1'] === '' && $values['city'] === '') {
            return [];
        }
        $values['country'] = self::country($values['country'], $values['state']);
        $values['state'] = self::state($values['state'], $values['country']);

        return $values;
    }

    /**
     * "Portland, OR 97201", "Portland, Oregon 97201-1234", "Portland OR 97201" or "Toronto, ON M5V 2T6" as city, state
     * and postcode. What can't be told apart stays in city.
     *
     * @return array{city: string, state: string, postcode: string}
     */
    public static function split(string $text): array
    {
        $text = trim($text, " ,\t");
        $postcode = '';
        if (preg_match('/[\s,]+(\d{5}(?:-\d{4})?|[A-Z]\d[A-Z]\s?\d[A-Z]\d|\d{4,6})$/i', ' ' . $text, $match)) {
            $postcode = strtoupper($match[1]);
            $text = trim(substr(' ' . $text, 0, -strlen($match[0])), " ,\t");
        }
        $city = $text;
        $state = '';
        if (strpos($text, ',') !== false) {
            $city = trim(substr($text, 0, strrpos($text, ',')), " ,");
            $state = trim(substr($text, strrpos($text, ',') + 1));
        } elseif (preg_match('/^(.+?)\s+([A-Z]{2})$/', $text, $match)) {
            [$city, $state] = [$match[1], $match[2]];
        }

        return ['city' => $city, 'state' => $state, 'postcode' => $postcode];
    }

    /** A country name or code as FluentCart's two-letter code; with none, the country the state is in, else the store's. */
    private static function country(string $value, string $state): string
    {
        $countries = self::localization() ? (array) self::localization()->countries() : [];
        if ($value !== '') {
            if (isset($countries[strtoupper($value)])) {
                return strtoupper($value);
            }
            foreach ($countries as $code => $name) {
                // FluentCart names some countries with their code after them: "United States (US)".
                if (strcasecmp((string) $name, $value) === 0 || strcasecmp(trim((string) preg_replace('/\s*\([A-Z]{2,3}\)$/', '', (string) $name)), $value) === 0) {
                    return (string) $code;
                }
            }
            $aliases = ['usa' => 'US', 'united states of america' => 'US', 'u.s.a.' => 'US', 'u.s.' => 'US', 'uk' => 'GB'];

            return $aliases[strtolower($value)] ?? $value;
        }
        $store = self::store_country();
        foreach (array_unique(array_filter([$store, 'US', 'CA', 'AU'])) as $code) {
            if ($state !== '' && self::state_code($state, $code) !== '') {
                return $code;
            }
        }

        return $store;
    }

    /** A state name or code as FluentCart's code for it in that country, or as written when FluentCart has no match. */
    private static function state(string $value, string $country): string
    {
        return $value !== '' && $country !== '' ? (self::state_code($value, $country) ?: $value) : $value;
    }

    private static function state_code(string $value, string $country): string
    {
        $states = self::localization() ? (array) self::localization()->states($country) : [];
        if (isset($states[strtoupper($value)])) {
            return strtoupper($value);
        }
        foreach ($states as $code => $name) {
            if (strcasecmp((string) $name, $value) === 0) {
                return (string) $code;
            }
        }

        return '';
    }

    private static function store_country(): string
    {
        return strtoupper((string) (((array) get_option('fluent_cart_store_settings', []))['store_country'] ?? ''));
    }

    private static function localization()
    {
        $class = '\FluentCart\App\Services\Localization\LocalizationManager';

        return class_exists($class) ? $class::getInstance() : null;
    }

    /**
     * Gives a FluentCart customer a primary billing and a primary shipping address from a member's profile, each only
     * when the customer has no address of that type yet. Returns the ids of the addresses made.
     *
     * @return int[]
     */
    public function give(int $customer, int $user_id, array &$located = []): array
    {
        $address = $this->of($user_id);
        if (!$address) {
            return [];
        }
        $user = get_userdata($user_id);
        $name = $user ? trim($user->first_name . ' ' . $user->last_name) : '';
        $made = [];
        foreach (['billing' => __('Billing', 'anypress-client'), 'shipping' => __('Shipping', 'anypress-client')] as $type => $label) {
            if (CustomerAddresses::where('customer_id', $customer)->where('type', $type)->exists()) {
                continue;
            }
            $row = CustomerAddresses::create($address + [
                'customer_id' => $customer,
                'is_primary' => 1,
                'type' => $type,
                'status' => 'active',
                'label' => $label,
                'name' => $name,
                'email' => $user ? (string) $user->user_email : '',
            ]);
            $made[] = (int) $row->id;
        }
        if ($made) {
            $fill = self::locate($customer, $address);
            if ($fill) {
                $located[$customer] = $fill;
            }
        }

        return $made;
    }

    /**
     * FluentCart's Customers list shows the customer's own country, state, city and postcode (columns on the customer,
     * not its addresses), so fill the empty ones from the address the member came across with. Returns the fields
     * filled, so undo can empty them again.
     *
     * @return array<string, string>
     */
    private static function locate(int $customer, array $address): array
    {
        $row = \FluentCart\App\Models\Customer::find($customer);
        if (!$row) {
            return [];
        }
        $fill = [];
        foreach (['country', 'state', 'city', 'postcode'] as $field) {
            if ((string) $row->{$field} === '' && (string) ($address[$field] ?? '') !== '') {
                $fill[$field] = (string) $address[$field];
            }
        }
        if ($fill) {
            \FluentCart\App\Models\Customer::where('id', $customer)->update($fill);
        }

        return $fill;
    }

    /**
     * Empties the location fields the switch filled on customers that stay after undo, where they still hold what the
     * switch put there (a later edit stays).
     *
     * @param array<int|string, array<string, string>> $located
     * @param int[] $kept Customers whose subscription undo kept, who keep their address.
     */
    public static function unlocate(array $located, array $kept): void
    {
        foreach ($located as $customer => $fill) {
            $customer = (int) $customer;
            if (in_array($customer, $kept, true)) {
                continue;
            }
            $row = \FluentCart\App\Models\Customer::find($customer);
            if (!$row) {
                continue;
            }
            $clear = [];
            foreach ((array) $fill as $field => $value) {
                if (in_array($field, ['country', 'state', 'city', 'postcode'], true) && (string) $row->{$field} === (string) $value) {
                    $clear[$field] = '';
                }
            }
            if ($clear) {
                \FluentCart\App\Models\Customer::where('id', $customer)->update($clear);
            }
        }
    }
}
