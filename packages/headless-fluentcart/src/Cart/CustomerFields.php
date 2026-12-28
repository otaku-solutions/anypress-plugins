<?php

namespace HeadlessFluentCart\Cart;

/**
 * The checkout fields an outside site may set on a cart: FluentCart's own checkout form field names, cleaned.
 * Saved-address ids are left out, as they belong to a signed-in customer.
 */
final class CustomerFields
{
    private const ADDRESS_PARTS = ['full_name', 'first_name', 'last_name', 'company_name', 'phone', 'country', 'address_1', 'address_2', 'city', 'state', 'postcode'];

    private const OTHER = ['billing_email', 'ship_to_different', 'order_notes', 'is_business', 'fct_billing_tax_id', 'billing_legal_registration_id'];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        $names = self::OTHER;
        foreach (['billing', 'shipping'] as $type) {
            foreach (self::ADDRESS_PARTS as $part) {
                if ($type === 'shipping' && in_array($part, ['first_name', 'last_name'], true)) {
                    continue;
                }
                $names[] = $type . '_' . $part;
            }
        }
        return $names;
    }

    /**
     * Keeps the known fields and cleans each one. Unknown fields are dropped.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public static function clean(array $input): array
    {
        $clean = [];
        foreach (self::names() as $name) {
            if (!array_key_exists($name, $input) || !is_scalar($input[$name])) {
                continue;
            }
            $value = (string) $input[$name];
            switch ($name) {
                case 'billing_email':
                    $value = sanitize_email($value);
                    break;
                case 'order_notes':
                    $value = sanitize_textarea_field($value);
                    break;
                case 'ship_to_different':
                case 'is_business':
                    $value = in_array(strtolower($value), ['1', 'true', 'yes'], true) ? 'yes' : 'no';
                    break;
                case 'billing_country':
                case 'shipping_country':
                    $value = strtoupper(substr(sanitize_text_field($value), 0, 2));
                    break;
                default:
                    $value = sanitize_text_field($value);
            }
            $clean[$name] = $value;
        }
        return $clean;
    }
}
