<?php

namespace AnyPressClient\Copy;

/**
 * One copied form as a Fluent Forms form, made through Fluent Forms' own services and models: the copied fields with
 * their classes, the button's words and classes, Cloudflare's check box where the site had one, and for a sign-up form
 * (an email and nothing longer) a FluentCRM list with FluentCRM's confirmation email.
 */
class CopyForm
{
    /** Copied field types => Fluent Forms elements. */
    private const ELEMENTS = ['email' => 'input_email', 'textarea' => 'textarea', 'number' => 'input_number', 'url' => 'input_url'];

    /**
     * Makes the form, or writes it into form `$id` when that form still exists (a new import keeps the form, its id on
     * pages and its entries); returns its id. `$turnstile` is the box's theme ('' for no box).
     */
    public function make(array $f, int $n, string $turnstile, int $id = 0): int
    {
        $defaults = fluentformLoadFile('Services/FormBuilder/DefaultElements.php');
        $built = [];
        foreach (array_values((array) ($f['fields'] ?? [])) as $k => $field) {
            $built[] = self::field((array) $defaults, (array) $field, $n, $k);
        }
        if ('' !== $turnstile) {
            foreach ((array) $defaults as $group) {
                if (isset($group['turnstile'])) {
                    $el = $group['turnstile'];
                    $el['uniqElKey'] = 'el_copy_' . $n . '_turnstile';
                    $built[] = $el;
                    break;
                }
            }
        }
        $form = ($id ? \FluentForm\App\Models\Form::find($id) : null) ?: (new \FluentForm\App\Services\Form\FormService())->store(['predefined' => 'blank_form', 'type' => 'form']);
        $structure = json_decode((string) $form->form_fields, true);
        $structure['fields'] = $built;
        $structure['submitButton']['settings']['button_ui']['text'] = (string) ($f['submit']['text'] ?? __('Send', 'anypress-client'));
        // The copied stylesheets colour the button: Fluent Forms' own colours stay off.
        $structure['submitButton']['settings']['background_color'] = '';
        $structure['submitButton']['settings']['color'] = '';
        $structure['submitButton']['attributes']['class'] = (string) ($f['submit']['className'] ?? '');
        /* translators: %d: the form's number. */
        $form->title = sprintf(__('Copied form %d', 'anypress-client'), $n);
        $form->form_fields = wp_json_encode($structure);
        $form->save();
        \FluentForm\App\Models\FormMeta::persist($form->id, 'anypress_copy_classes', (string) ($f['className'] ?? ''));
        if (self::is_sign_up((array) ($f['fields'] ?? []))) {
            self::sign_up((int) $form->id, (array) $f['fields']);
        }
        return (int) $form->id;
    }

    private static function field(array $defaults, array $field, int $n, int $k): array
    {
        $element = self::ELEMENTS[$field['type'] ?? ''] ?? 'input_text';
        $el = $defaults[isset($defaults['general'][$element]) ? 'general' : 'advanced'][$element];
        $el['attributes']['name'] = (string) (($field['name'] ?? '') ?: 'field_' . $k);
        $el['attributes']['placeholder'] = (string) ($field['placeholder'] ?? '');
        if ('tel' === ($field['type'] ?? '')) {
            // Fluent Forms' own phone field needs Pro; a text input of type tel keeps the field and the phone keyboard.
            $el['attributes']['type'] = 'tel';
        }
        // Fluent Forms' own class stays: its script finds the fields by it (first-typing spam check, validation).
        $el['attributes']['class'] = trim('ff-el-form-control ' . ($field['className'] ?? ''));
        $el['settings']['label'] = (string) ($field['label'] ?? '');
        $el['settings']['label_placement'] = 'hide_label';
        $el['settings']['validation_rules']['required']['value'] = !empty($field['required']) || 'input_email' === $element;
        unset($el['editor_options']['template_options']);
        $el['uniqElKey'] = 'el_copy_' . $n . '_' . $k;
        return $el;
    }

    /** A sign-up form: an email field, at most three fields and no long text. */
    public static function is_sign_up(array $fields): bool
    {
        $types = array_map(static fn ($x) => (string) ($x['type'] ?? ''), $fields);
        return in_array('email', $types, true) && count($fields) <= 3 && !in_array('textarea', $types, true);
    }

    /** Sign-ups go to FluentCRM's "Website sign-ups" list, with FluentCRM's confirmation email. */
    private static function sign_up(int $id, array $fields): void
    {
        if (!class_exists('\FluentCrm\App\Models\Lists')) {
            return;
        }
        $email = '';
        foreach (array_values($fields) as $k => $x) {
            if ('email' === ($x['type'] ?? '')) {
                $email = (string) (($x['name'] ?? '') ?: 'field_' . $k);
                break;
            }
        }
        $list = \FluentCrm\App\Models\Lists::firstOrCreate(['slug' => 'website-sign-ups'], ['title' => __('Website sign-ups', 'anypress-client')]);
        \FluentForm\App\Models\FormMeta::persist($id, 'fluentcrm_feeds', [
            'name' => __('Website sign-ups', 'anypress-client'), 'first_name' => '', 'last_name' => '', 'full_name' => '',
            'email' => '{inputs.' . $email . '}', 'other_fields' => [], 'company_fields' => [],
            'list_id' => (int) $list->id, 'tag_ids' => [], 'tag_ids_selection_type' => 'simple', 'tag_routers' => [],
            'skip_if_exists' => false, 'double_opt_in' => true, 'force_subscribe' => false, 'skip_primary_data' => false,
            'conditionals' => ['conditions' => [], 'status' => false, 'type' => 'all'], 'run_events_only' => [], 'remove_tags' => [], 'enabled' => true,
        ]);
        // The thank-you line says what happens next, not Fluent Forms' contact-form default.
        $settings = \FluentForm\App\Models\FormMeta::retrieve('formSettings', $id, []);
        $settings = is_array($settings) ? $settings : (array) json_decode((string) $settings, true);
        $settings['confirmation']['messageToShow'] = __('Thanks! Check your email to confirm your sign-up.', 'anypress-client');
        \FluentForm\App\Models\FormMeta::persist($id, 'formSettings', $settings);
    }

    /**
     * Cloudflare's check box needs the site's own Cloudflare keys, which a copy cannot carry. With the owner's keys in
     * Fluent Forms (Global Settings > Turnstile) the box is added. On a test site (WordPress Playground, a local or
     * development site) it runs on Cloudflare's published test keys, which always pass. On a real site without keys
     * the box is left off, so no form runs on keys that check nothing. Returns whether the box can be added.
     */
    public static function turnstile(string $theme): bool
    {
        if (get_option('_fluentform_turnstile_details')) {
            return true;
        }
        if (!self::test_site()) {
            return false;
        }
        update_option('_fluentform_turnstile_details', ['siteKey' => '1x00000000000000000000AA', 'secretKey' => '1x0000000000000000000000000000000AA', 'invisible' => 'no', 'appearance' => 'always', 'theme' => $theme], false);
        update_option('_fluentform_turnstile_keys_status', true, false);
        update_option('_fluentform_turnstile_enabled', 'yes', false);
        return true;
    }

    /** A site for trying things: WordPress Playground (PHP built for WebAssembly), or a local or development site. */
    public static function test_site(): bool
    {
        $test = in_array(wp_get_environment_type(), ['local', 'development'], true) || str_contains(strtolower(php_uname()), 'emscripten') || str_contains(strtolower(php_uname('m')), 'wasm');
        /** Whether this site is a test site, where a copy's forms may use Cloudflare's always-passing test keys. */
        return (bool) apply_filters('anypress_copied_site_test_site', $test);
    }
}
