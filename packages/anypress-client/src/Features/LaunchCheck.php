<?php

namespace AnyPressClient\Features;

use FluentCrm\App\Services\Helper as CrmHelper;
use FluentForm\App\Models\Form;
use FluentForm\App\Models\FormMeta;
use FluentForm\App\Models\Submission;
use FluentForm\App\Modules\Form\FormFieldsParser;
use FluentForm\App\Services\Form\SubmissionHandlerService;
use Throwable;

/**
 * The store's part of the launch check, which the AnyPress API runs once the website's own domain points at it
 * (anypress-api docs/launch-check.md). The API checks the website from outside, then calls POST /site/launch-check
 * (SiteController) with what it found. Here every Fluent Forms form on a published page takes a test entry, filled in
 * from its own fields; a form linked to FluentCRM must add the test contact. The test entries and contacts are
 * deleted again, nothing is sent to any other service, and no email goes out while the forms are tested. Then the
 * owner gets the whole list by email from the website itself, which is the email check.
 */
class LaunchCheck
{
    /** Published pages and posts read for search engine settings, at most (the API reads each from outside). */
    private const MAX_PAGES = 30;
    /** Forms tested, at most. */
    private const MAX_FORMS = 20;
    /** The address test entries use: .invalid never receives email, and the platform's mail service drops it. */
    private const TEST_DOMAIN = 'launch-check.invalid';

    /** Paths of the home page and the published pages and posts, for the API's search engine check. */
    public static function pages(): array
    {
        $home = untrailingslashit((string) wp_parse_url(home_url('/'), PHP_URL_PATH));
        $paths = ['/'];
        $ids = get_posts([
            'post_type' => ['page', 'post'],
            'post_status' => 'publish',
            'numberposts' => self::MAX_PAGES,
            'orderby' => 'menu_order date',
            'fields' => 'ids',
            'lang' => '',
        ]);
        foreach ($ids as $id) {
            $path = self::relative_path((string) get_permalink($id), $home);
            if ($path !== null) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * A page's address below the home path (`$home`, no trailing slash), with its query kept so plain permalinks such
     * as `/?page_id=11` stay apart, or null when it isn't on this website.
     */
    public static function relative_path(string $url, string $home): ?string
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        if ($path === '' && $query === '') {
            return null;
        }
        if ($home !== '' && strpos($path, $home) !== 0) {
            return null;
        }

        return '/' . ltrim(substr($path, strlen($home)), '/') . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Runs the store's checks after the API's own (`$items`), emails the owner the whole list when `$to` is given, and
     * answers the list with whether the email went out.
     *
     * @param list<array{id: string, title: string, status: string, detail: string}> $items
     * @return array{items: list<array{id: string, title: string, status: string, detail: string}>, emailed: bool}
     */
    public static function run(string $domain, ?string $to, array $items): array
    {
        $items = array_merge(self::clean_items($items), self::forms());
        if ($to === null) {
            // A check run again from the owner's card sends no email, so email isn't on its list.
            return ['items' => $items, 'emailed' => false];
        }

        $email = self::item('email', 'Email from your website', 'pass', sprintf('This email came from your website at %s, so its email works.', $domain));
        $sent = self::send($to, $domain, array_merge($items, [$email]));
        $items[] = $sent ? $email : self::item(
            'email',
            'Email from your website',
            'fail',
            'Your website could not send email. Check the sending domain on your website\'s card in your account, or write to support.'
        );

        return ['items' => $items, 'emailed' => $sent];
    }

    /** The API's items, kept only as far as they have the expected shape and plain text. */
    private static function clean_items(array $items): array
    {
        $clean = [];
        foreach ($items as $item) {
            if (!is_array($item) || !in_array($item['status'] ?? null, ['pass', 'warn', 'fail'], true)) {
                continue;
            }
            $clean[] = self::item(
                sanitize_key((string) ($item['id'] ?? '')),
                sanitize_text_field((string) ($item['title'] ?? '')),
                $item['status'],
                sanitize_text_field((string) ($item['detail'] ?? ''))
            );
        }

        return $clean;
    }

    private static function item(string $id, string $title, string $status, string $detail): array
    {
        return ['id' => $id, 'title' => $title, 'status' => $status, 'detail' => $detail];
    }

    /** One item per form on a published page; none when Fluent Forms isn't running. */
    private static function forms(): array
    {
        if (!class_exists(SubmissionHandlerService::class) || !class_exists(Form::class)) {
            return [];
        }
        $ids = self::placed_form_ids();
        if (!$ids) {
            return [self::item('forms', 'Forms send their entries', 'pass', 'No published page has a form, so there was nothing to test.')];
        }

        $items = [];
        foreach (array_slice($ids, 0, self::MAX_FORMS) as $id) {
            $form = Form::find($id);
            if ($form && $form->status === 'published') {
                $items[] = self::test_form($form);
            }
        }

        return $items;
    }

    /** Ids of the Fluent Forms forms on published pages, posts, templates and synced patterns, in the order first found. */
    private static function placed_form_ids(): array
    {
        $posts = get_posts([
            'post_type' => ['page', 'post', 'wp_template', 'wp_template_part', 'wp_block'],
            'post_status' => 'publish',
            'numberposts' => 100,
            's' => 'fluentf',
            'lang' => '',
        ]);
        $ids = [];
        foreach ($posts as $post) {
            $ids = array_merge($ids, self::form_ids_in((string) $post->post_content));
        }

        return array_values(array_unique($ids));
    }

    /** The form ids a piece of content shows: [fluentform id="3"] shortcodes and Fluent Forms blocks. */
    public static function form_ids_in(string $content): array
    {
        preg_match_all('/\[fluentform\b[^\]]*?\bid\s*=\s*["\']?(\d+)/i', $content, $shortcodes);
        preg_match_all('/<!--\s*wp:fluentfom\/guten-block\s+\{[^}]*"formId"\s*:\s*"?(\d+)/i', $content, $blocks);

        return array_values(array_unique(array_map('intval', array_merge($shortcodes[1], $blocks[1]))));
    }

    /**
     * Test data for a form's inputs (FormFieldsParser::getInputs with element, attributes, rules, options, raw): every
     * required field, every email field and every name part filled in. A string when the form can't be filled in by
     * itself: what it needs.
     *
     * @return array<string, mixed>|string
     */
    public static function fill(array $inputs, string $email)
    {
        $data = [];
        foreach ($inputs as $name => $input) {
            $element = (string) ($input['element'] ?? '');
            $required = !empty($input['rules']['required']['value']);
            $is_name = strpos((string) $name, 'names[') === 0;
            if (!$required && $element !== 'input_email' && !$is_name) {
                continue;
            }
            $value = self::value($element, $input, $email, (string) $name);
            if ($value === null) {
                if ($required) {
                    return in_array($element, ['input_file', 'input_image'], true) ? 'a file upload' : ($element === 'signature' ? 'a signature' : 'a field it can\'t fill in');
                }
                continue;
            }
            self::set($data, (string) $name, $value);
        }

        return $data;
    }

    /** A value that passes the field's own checks, or null for fields a test can't fill in. */
    private static function value(string $element, array $input, string $email, string $name)
    {
        $options = array_keys(array_filter((array) ($input['options'] ?? []), fn ($label, $key) => $key !== '', ARRAY_FILTER_USE_BOTH));
        $min = $input['rules']['min']['value'] ?? null;
        switch ($element) {
            case 'input_email':
                return $email;
            case 'input_number':
            case 'rangeslider':
                return is_numeric($min) ? $min : 1;
            case 'input_url':
                return 'https://example.com';
            case 'phone':
                return '+12025550100';
            case 'input_password':
                return 'Launch-check-' . wp_generate_password(8, false);
            case 'terms_and_condition':
            case 'gdpr_agreement':
                return 'on';
            case 'net_promoter_score':
                return 9;
            case 'input_date':
                $format = (string) ($input['raw']['settings']['date_format'] ?? '');
                return gmdate($format !== '' ? $format : 'Y-m-d');
            case 'select_country':
                return 'US';
            case 'select':
            case 'input_radio':
            case 'ratings':
                return $options ? (string) $options[0] : null;
            case 'input_checkbox':
            case 'multi_select':
                return $options ? [(string) $options[0]] : null;
            case 'input_file':
            case 'input_image':
            case 'signature':
            case 'input_hidden':
                return null;
        }
        if (str_ends_with($name, '[country]')) {
            return 'US';
        }
        if (str_ends_with($name, '[zip]')) {
            return '10001';
        }

        return 'Launch check';
    }

    /** Sets `names[first_name]`-style keys in nested arrays, as a browser would send them. */
    private static function set(array &$data, string $name, $value): void
    {
        if (!preg_match('/^([^\[]+)((\[[^\]]*\])*)$/', $name, $m) || $m[2] === '') {
            $data[$name] = $value;
            return;
        }
        $ref = &$data[$m[1]];
        preg_match_all('/\[([^\]]*)\]/', $m[2], $parts);
        foreach ($parts[1] as $part) {
            if (!is_array($ref)) {
                $ref = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
    }

    /** The Email Address setting of each FluentCRM link (feed) on the form that is switched on. */
    private static function crm_emails(int $form_id): array
    {
        if (!function_exists('FluentCrmApi')) {
            return [];
        }
        $emails = [];
        foreach (FormMeta::where('form_id', $form_id)->where('meta_key', 'fluentcrm_feeds')->get() as $feed) {
            $settings = json_decode((string) $feed->value, true);
            if (is_array($settings) && !empty($settings['enabled']) && $settings['enabled'] !== 'false') {
                $emails[] = (string) ($settings['email'] ?? '');
            }
        }

        return $emails;
    }

    /**
     * Whether a FluentCRM link's Email Address setting takes the test address: a form field (`{inputs.email}`) that
     * the test entry filled in with it. Anything else (a fixed address, the signed-in user's) could reach a real
     * contact, so that form isn't tested.
     */
    public static function crm_email_is_test(string $setting, array $data, string $email): bool
    {
        if (!preg_match('/^\{inputs\.([^}]+)\}$/', trim($setting), $m)) {
            return false;
        }
        $value = $data;
        foreach (explode('.', $m[1]) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return false;
            }
            $value = $value[$key];
        }

        return $value === $email;
    }

    /** Submits one test entry through Fluent Forms itself, checks where it went, and takes it out again. */
    private static function test_form($form): array
    {
        $id = 'form-' . (int) $form->id;
        $title = sprintf('Form: %s', sanitize_text_field((string) $form->title));
        if (!empty($form->has_payment)) {
            return self::item($id, $title, 'warn', 'Not tested: this form takes payments. Send one small test payment yourself.');
        }
        $email = 'test-' . strtolower(wp_generate_password(10, false)) . '@' . self::TEST_DOMAIN;
        $data = self::fill(FormFieldsParser::getInputs($form, ['element', 'attributes', 'rules', 'options', 'raw']), $email);
        if (is_string($data)) {
            return self::item($id, $title, 'warn', sprintf('Not tested: it needs %s. Fill it in once yourself on your website.', $data));
        }
        $crm_emails = self::crm_emails((int) $form->id);
        foreach ($crm_emails as $setting) {
            if (!self::crm_email_is_test($setting, $data, $email)) {
                return self::item($id, $title, 'warn', 'Not tested: its FluentCRM link takes the email address from somewhere other than the form\'s email field, so a test could change a real contact. Fill it in once yourself and check the contact in FluentCRM.');
            }
        }
        $crm = $crm_emails !== [];

        $off = self::quiet();
        $insert_id = 0;
        try {
            $result = (new SubmissionHandlerService())->handleSubmission($data, (int) $form->id);
            $insert_id = (int) ($result['insert_id'] ?? 0);
        } catch (Throwable $e) {
            $off();
            return self::item($id, $title, method_exists($e, 'errors') ? 'warn' : 'fail', self::submit_error($e));
        }
        $contact = $crm ? FluentCrmApi('contacts')->getContact($email) : null;
        $off();

        $entry = $insert_id ? Submission::find($insert_id) : null;
        if ($insert_id) {
            Submission::remove([$insert_id], (int) $form->id);
        }
        if ($contact) {
            CrmHelper::deleteContacts([(int) $contact->id]);
        }
        if (!$entry) {
            return self::item($id, $title, 'fail', 'A test entry was not saved. Open the form in wp-admin (Fluent Forms) and check its settings, or write to support.');
        }
        if ($entry->status === 'spam') {
            return self::item($id, $title, 'warn', 'A test entry was marked as spam. Check Fluent Forms > Global Settings > Security, so real visitors are not caught too.');
        }
        if ($crm && !$contact) {
            return self::item($id, $title, 'fail', 'A test entry arrived but did not reach FluentCRM. Open the form\'s Settings & Integrations > Configure Integrations and check its FluentCRM link and email field.');
        }
        if (!$crm && function_exists('FluentCrmApi')) {
            return self::item($id, $title, 'warn', 'A test entry arrived, but this form does not add people to FluentCRM. Add a FluentCRM link under the form\'s Settings & Integrations if you want to follow up with them.');
        }

        return self::item($id, $title, 'pass', $crm ? 'A test entry arrived and reached FluentCRM.' : 'A test entry arrived.');
    }

    /** What a refused or failed test entry says, for the owner. */
    private static function submit_error(Throwable $e): string
    {
        if (method_exists($e, 'errors')) {
            $messages = [];
            $errors = (array) $e->errors();
            array_walk_recursive($errors, function ($message) use (&$messages) {
                if (is_string($message) && $message !== '') {
                    $messages[] = sanitize_text_field($message);
                }
            });
            return sprintf('Not tested: the form turned the test entry away (%s). Fill it in once yourself on your website.', implode('; ', array_slice(array_unique($messages), 0, 3)) ?: 'no reason given');
        }

        return sprintf('The form gave an error when a test entry was sent (%s). Write to support.', sanitize_text_field($e->getMessage()));
    }

    /**
     * Keeps a test entry to itself: no email at all, only the FluentCRM link of the form's integrations (no webhooks,
     * sheets or other services), and none of the checks a real visitor's browser passes (nonce, captcha, spam
     * token). Answers the function that puts everything back.
     */
    private static function quiet(): callable
    {
        $filters = [
            // First of all pre_wp_mail filters, so nothing else (a mail log) sees the email either.
            ['pre_wp_mail', fn () => true, PHP_INT_MIN],
            ['fluentform/global_notification_active_types', fn ($types) => array_intersect_key((array) $types, ['fluentcrm_feeds' => true])],
            ['fluentform/notifying_async_fluentcrm', '__return_false'],
            ['fluentform/nonce_verify', '__return_false'],
            ['fluentform/disable_captcha', '__return_true'],
            ['fluentform/honeypot_status', '__return_false'],
            ['fluentform/token_based_spam_protection_status', '__return_false'],
            ['fluentform/akismet_check_spam', '__return_false'],
            ['fluentform/cleantalk_check_spam', '__return_false'],
        ];
        foreach ($filters as $filter) {
            add_filter($filter[0], $filter[1], $filter[2] ?? PHP_INT_MAX);
        }

        return function () use ($filters) {
            foreach ($filters as $filter) {
                remove_filter($filter[0], $filter[1], $filter[2] ?? PHP_INT_MAX);
            }
        };
    }

    /** The result email to the owner, from the website itself. */
    private static function send(string $to, string $domain, array $items): bool
    {
        $marks = ['pass' => 'Passed', 'warn' => 'Needs a look', 'fail' => 'Fix'];
        $open = count(array_filter($items, fn ($i) => $i['status'] !== 'pass'));
        $name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $subject = $open
            ? sprintf('%s is live: %d %s to fix', $domain, $open, $open === 1 ? 'thing' : 'things')
            : sprintf('%s is live: all checks passed', $domain);
        $lead = $open
            ? sprintf('%s is live at %s. We checked it the way visitors and search engines see it: %d of %d %s a look.', $name, $domain, $open, count($items), $open === 1 ? 'item needs' : 'items need')
            : sprintf('%s is live at %s. We checked it the way visitors and search engines see it, and all %d checks passed.', $name, $domain, count($items));
        $lines = array_map(fn ($i) => sprintf('%s: %s. %s', $marks[$i['status']], $i['title'], $i['detail']), $items);
        $body = $lead . "\n\n" . implode("\n\n", $lines) . "\n\nThe same list is on your website's card in your account, with a Check again button for after you fix something.";

        return (bool) wp_mail($to, $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);
    }
}
