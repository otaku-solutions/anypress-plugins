<?php

namespace OtakuMigration;

if (!defined('ABSPATH')) {
    exit;
}

use OtakuMigration\Lib\Crm\CrmSwitch;
use OtakuMigration\Lib\Forms\FormsSwitch;
use OtakuMigration\Lib\Moving\CourseImport;
use OtakuMigration\Lib\Moving\NativeImport;
use OtakuMigration\Lib\Moving\StudioCartImport;
use OtakuMigration\Lib\Moving\ARMemberImport;
use OtakuMigration\Lib\Moving\BbPressImport;
use OtakuMigration\Lib\Shop\ShopSwitch;
use WP_Error;

/**
 * Tools, Migrate to Fluent: every switch with Check (a dry run that changes nothing), Switch and Undo. The page posts to
 * admin-post.php with a nonce, needs manage_options, and shows the last result for the signed-in user once. Tokens
 * typed in are used for that run only and never saved.
 */
class MovePage
{
    private const SLUG = 'otaku-migration-for-fluent';
    private const ACTION = 'otaku_migration';
    private const RESULT = 'otaku_migration_result_';
    private const GRADES = 'otaku_migration_grades';

    private FormsSwitch $forms;
    private ShopSwitch $shop;
    private CrmSwitch $crm;
    /** @var array<string, NativeImport> */
    private array $imports = [];

    public function __construct(FormsSwitch $forms, ShopSwitch $shop, CrmSwitch $crm, NativeImport ...$imports)
    {
        $this->forms = $forms;
        $this->shop = $shop;
        $this->crm = $crm;
        foreach ($imports as $import) {
            $this->imports[$import->key()] = $import;
        }
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
        add_action('admin_post_' . self::GRADES, [$this, 'grades']);
    }

    /**
     * Sends the course grades CSV (quiz scores and assignment submissions from the course plugin's own data) as a
     * download. It is built for this request only; nothing is saved.
     */
    public function grades(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Only an administrator can download grades.', 'otaku-migration-for-fluent'), 403);
        }
        check_admin_referer(self::GRADES);
        $course = $this->imports['course'] ?? null;
        $grades = $course instanceof CourseImport ? $course->grades(sanitize_key(wp_unslash($_POST['from'] ?? ''))) : null;
        if (!is_array($grades)) {
            wp_die(esc_html(is_wp_error($grades) ? $grades->get_error_message() : __('Unknown switch.', 'otaku-migration-for-fluent')), 400);
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="course-grades-' . sanitize_file_name($grades['source']) . '-' . gmdate('Y-m-d') . '.csv"');
        echo $grades['csv']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV file, not HTML; every cell is quoted (CourseGrades::csv()).
        exit;
    }

    public function menu(): void
    {
        $hook = add_management_page(__('Migrate to Fluent', 'otaku-migration-for-fluent'), __('Migrate to Fluent', 'otaku-migration-for-fluent'), 'manage_options', self::SLUG, [$this, 'render']);
        if ($hook) {
            add_action('admin_enqueue_scripts', function (string $page) use ($hook) {
                if ($page === $hook) {
                    $this->assets();
                }
            });
        }
    }

    /** The page's stylesheet and its in-page "are you sure?" step, on this page only. */
    private function assets(): void
    {
        $main = dirname(__DIR__) . '/otaku-migration-for-fluent.php';
        wp_enqueue_style(self::SLUG, plugins_url('assets/move.css', $main), [], OTAKU_MIGRATION_VERSION);
        wp_enqueue_script(self::SLUG, plugins_url('assets/move.js', $main), [], OTAKU_MIGRATION_VERSION, ['in_footer' => true]);
    }

    /**
     * Every switch: key => [title, the Fluent plugin it fills, what it brings across, its Dashicon, the group it sits in
     * when nothing is found ('online' for switches that read a service rather than a plugin), what it reads or needs].
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    private function switches(): array
    {
        return [
            'course' => [__('Courses', 'otaku-migration-for-fluent'), 'FluentCommunity', __('LearnDash, Tutor LMS or LifterLMS courses into FluentCommunity courses, with sections, lessons, students and their progress.', 'otaku-migration-for-fluent'), 'welcome-learn-more', 'site', __('Reads LearnDash, Tutor LMS or LifterLMS.', 'otaku-migration-for-fluent')],
            'community' => [__('Community', 'otaku-migration-for-fluent'), 'FluentCommunity', __('A BuddyPress or BuddyBoss community into an empty FluentCommunity: groups as spaces with members, posts, comments and reactions.', 'otaku-migration-for-fluent'), 'groups', 'site', __('Reads BuddyPress or BuddyBoss.', 'otaku-migration-for-fluent')],
            'bbpress' => [__('bbPress', 'otaku-migration-for-fluent'), 'FluentCommunity', __('bbPress forums into FluentCommunity: categories as space groups, forums as spaces with their members and moderators, topics as posts and replies as comments, with their authors and dates. Works with bbPress switched off.', 'otaku-migration-for-fluent'), 'format-chat', 'site', __('Reads bbPress\'s forums, topics and replies.', 'otaku-migration-for-fluent')],
            'memberpress' => [__('MemberPress', 'otaku-migration-for-fluent'), 'FluentCommunity', __('Everyone with an active MemberPress membership into the FluentCommunity space or course it opens, with a FluentCRM tag. Payments stay in MemberPress.', 'otaku-migration-for-fluent'), 'id-alt', 'site', __('Reads MemberPress memberships.', 'otaku-migration-for-fluent')],
            'forms' => [__('Forms', 'otaku-migration-for-fluent'), 'Fluent Forms', __('Contact Form 7, WPForms, Ninja Forms and Gravity Forms forms and entries into Fluent Forms, and the pages that show them.', 'otaku-migration-for-fluent'), 'feedback', 'site', __('Reads Contact Form 7, WPForms, Ninja Forms or Gravity Forms.', 'otaku-migration-for-fluent')],
            'shop' => [__('Shop', 'otaku-migration-for-fluent'), 'FluentCart', __('A WooCommerce shop into FluentCart with the FluentCart Migrator add-on: products, orders, customers, coupons and gallery images.', 'otaku-migration-for-fluent'), 'cart', 'site', __('Reads WooCommerce.', 'otaku-migration-for-fluent')],
            'edd' => [__('Digital shop', 'otaku-migration-for-fluent'), 'FluentCart', __('An Easy Digital Downloads 3 shop into FluentCart with the FluentCart Migrator add-on: downloads, orders, customers, coupons, subscriptions and licences, and the pages that show them.', 'otaku-migration-for-fluent'), 'download', 'site', __('Reads Easy Digital Downloads 3.', 'otaku-migration-for-fluent')],
            'surecart' => [__('SureCart', 'otaku-migration-for-fluent'), 'FluentCart', __('A SureCart store into FluentCart, read through the SureCart plugin: products and prices, customers, paid orders and active subscriptions. A subscription whose card SureCart saved in Stripe keeps charging that card when FluentCart\'s Stripe uses the same Stripe account.', 'otaku-migration-for-fluent'), 'store', 'site', __('Reads SureCart (connected to its store).', 'otaku-migration-for-fluent')],
            'studiocart' => [__('StudioCart', 'otaku-migration-for-fluent'), 'FluentCart', __('A StudioCart shop into FluentCart: products and payment plans, customers, paid orders and active Stripe subscriptions, which Stripe goes on charging. Works with StudioCart switched off.', 'otaku-migration-for-fluent'), 'products', 'site', __('Reads StudioCart\'s products, orders and subscriptions.', 'otaku-migration-for-fluent')],
            'armember' => [__('ARMember', 'otaku-migration-for-fluent'), 'FluentCart', __('ARMember members into FluentCart without resetting their dates: paid plans, members, past payments, and running subscriptions with their start and next due dates. Stripe ones keep charging in Stripe; ones members pay each period are billed by FluentCart. Works with ARMember switched off.', 'otaku-migration-for-fluent'), 'id', 'site', __('Reads ARMember\'s plans, payments and members.', 'otaku-migration-for-fluent')],
            'form-subscriptions' => [__('Form subscriptions', 'otaku-migration-for-fluent'), 'FluentCart', __('Fluent Forms\' Stripe subscriptions into FluentCart: a draft product per form, subscribers, and each subscription with its payments, which Stripe goes on charging. The forms keep working in Fluent Forms.', 'otaku-migration-for-fluent'), 'update', 'site', __('Reads Fluent Forms\' payments.', 'otaku-migration-for-fluent')],
            'crm' => [__('Contacts', 'otaku-migration-for-fluent'), 'FluentCRM', __('WooCommerce buyers (guests too), MailPoet and Newsletter subscribers into FluentCRM, with their lists and tags.', 'otaku-migration-for-fluent'), 'email-alt', 'site', __('Reads WooCommerce buyers, MailPoet or Newsletter.', 'otaku-migration-for-fluent')],
            'support' => [__('Help desk', 'otaku-migration-for-fluent'), 'Fluent Support', __('Awesome Support, SupportCandy or JS Help Desk tickets into Fluent Support, with replies, attachments, customers and agents.', 'otaku-migration-for-fluent'), 'sos', 'site', __('Reads Awesome Support, SupportCandy or JS Help Desk.', 'otaku-migration-for-fluent')],
            'affiliate' => [__('Affiliates', 'otaku-migration-for-fluent'), 'FluentAffiliate', __('AffiliateWP, Affiliates Manager, Solid Affiliate, SliceWP or Ultimate Affiliate Pro into an empty FluentAffiliate.', 'otaku-migration-for-fluent'), 'megaphone', 'site', __('Reads AffiliateWP, Affiliates Manager, Solid Affiliate, SliceWP or Ultimate Affiliate Pro.', 'otaku-migration-for-fluent')],
            'circle' => [__('Circle', 'otaku-migration-for-fluent'), 'FluentCommunity', __('A Circle community into an empty FluentCommunity through Circle\'s Admin API: spaces, members, posts, comments and courses. Needs an Admin API token, used for that run only.', 'otaku-migration-for-fluent'), 'admin-site-alt3', 'online', __('Needs an Admin API token from Circle, used once and never saved.', 'otaku-migration-for-fluent')],
            'skool' => [__('Skool', 'otaku-migration-for-fluent'), 'FluentCommunity', __('A Skool group\'s members into FluentCommunity, from the members CSV you export from the group\'s Members tab: WordPress users in one space or course, tagged in FluentCRM with their answers to the membership questions. Skool has no export for the classroom or posts, so those are rebuilt.', 'otaku-migration-for-fluent'), 'media-spreadsheet', 'online', __('Needs the members CSV from your Skool group\'s Members tab.', 'otaku-migration-for-fluent')],
            'calendly' => [__('Calendly', 'otaku-migration-for-fluent'), 'FluentBooking', __('A Calendly account into FluentBooking through Calendly\'s API: availability schedules, event types as booking types, and upcoming bookings. Needs a personal access token, used for that run only.', 'otaku-migration-for-fluent'), 'calendar-alt', 'online', __('Needs a personal access token from Calendly, used once and never saved.', 'otaku-migration-for-fluent')],
        ];
    }

    /**
     * The old plugins on this site that a switch reads (names), from quick checks only: no counting, so the list page
     * stays fast. Empty for a switch with nothing to read here, and for the online ones.
     *
     * @return string[]
     */
    private function found(string $key): array
    {
        if (isset($this->imports[$key]) && !in_array($key, ['community', 'bbpress', 'memberpress', 'circle', 'skool', 'calendly', 'surecart', 'studiocart', 'armember', 'form-subscriptions'], true)) {
            return array_values($this->imports[$key]->source_choices());
        }
        $checks = [
            'forms' => ['Contact Form 7' => class_exists('WPCF7'), 'WPForms' => function_exists('wpforms'), 'Ninja Forms' => class_exists('Ninja_Forms'), 'Gravity Forms' => class_exists('GFForms')],
            'shop' => ['WooCommerce' => class_exists('WooCommerce')],
            'edd' => ['Easy Digital Downloads' => class_exists('Easy_Digital_Downloads')],
            'crm' => ['WooCommerce' => class_exists('WooCommerce'), 'MailPoet' => defined('MAILPOET_VERSION'), 'Newsletter' => defined('NEWSLETTER_VERSION')],
            'community' => [defined('BP_PLATFORM_VERSION') ? 'BuddyBoss' : 'BuddyPress' => function_exists('bp_is_active')],
            // bbPress's forums are posts, so they stay when it is switched off.
            'bbpress' => ['bbPress' => BbPressImport::present()],
            'memberpress' => ['MemberPress' => defined('MEPR_VERSION')],
            'surecart' => ['SureCart' => defined('SURECART_PLUGIN_FILE')],
            // StudioCart's posts stay when it is switched off (it left wordpress.org), so look for them too.
            'form-subscriptions' => ['Fluent Forms' => defined('FLUENTFORM_VERSION') && get_option('__fluentform_payment_module_settings')],
            'studiocart' => ['StudioCart' => StudioCartImport::present()],
            // ARMember's tables stay when it is switched off (ARMember Lite left wordpress.org), so look for them.
            'armember' => ['ARMember' => ARMemberImport::present()],
        ];

        return array_keys(array_filter($checks[$key] ?? []));
    }

    /** Whether the switch has run here and not been undone; null where that can't be told cheaply. */
    private function switched(string $key): ?bool
    {
        if ($key === 'forms') {
            // Undo puts the old shortcodes back but keeps the converted forms for next time, so only switched pages and
            // widgets count.
            $state = FormsSwitch::state();

            return $state['pages'] !== [] || $state['widgets'] !== [];
        }
        if ($key === 'crm') {
            return CrmSwitch::state()['contacts'] !== [];
        }
        if (isset($this->imports[$key])) {
            // A run that stopped part way keeps done=false: not switched, though Undo still takes out what it added.
            return !empty($this->imports[$key]->state()['done']);
        }

        return null;
    }

    /** Extra fields a switch takes (name => JSON schema), besides "from". */
    private function fields(string $key): array
    {
        return isset($this->imports[$key]) ? $this->imports[$key]->inputs() : [];
    }

    public function handle(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Only an administrator can run these switches.', 'otaku-migration-for-fluent'), 403);
        }
        check_admin_referer(self::ACTION);
        $key = sanitize_key(wp_unslash($_POST['switch'] ?? ''));
        $act = sanitize_key(wp_unslash($_POST['act'] ?? ''));
        if (!isset($this->switches()[$key]) || !in_array($act, ['check', 'switch', 'undo'], true)) {
            wp_die(esc_html__('Unknown switch.', 'otaku-migration-for-fluent'), 400);
        }
        $input = ['from' => sanitize_key(wp_unslash($_POST['from'] ?? ''))];
        foreach ($this->fields($key) as $name => $schema) {
            if ($name === 'csv') {
                $input[$name] = self::upload();
                continue;
            }
            $value = trim(sanitize_text_field(wp_unslash($_POST[$name] ?? '')));
            $type = $schema['type'] ?? '';
            $input[$name] = $type === 'object' ? self::pairs($value) : ($type === 'boolean' ? $value === '1' : ($type === 'integer' ? absint($value) : $value));
            if (!empty($schema['enum']) && !in_array($input[$name], $schema['enum'], true)) {
                wp_die(esc_html__('Unknown choice.', 'otaku-migration-for-fluent'), 400);
            }
        }
        $result = $this->act($key, $act, $input);
        // The choices from a list (such as SureCart's test mode) and the boxes stay as picked on the page that comes back.
        $picked = array_intersect_key($input, array_filter($this->fields($key), fn ($schema) => !empty($schema['enum']) || ($schema['type'] ?? '') === 'boolean'));
        set_transient(self::RESULT . get_current_user_id(), ['switch' => $key, 'act' => $act, 'result' => $result, 'picked' => $picked], HOUR_IN_SECONDS);
        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'switch' => $key], admin_url('tools.php')) . '#report');
        exit;
    }

    /**
     * The CSV file sent with the form (the nonce was checked in handle()), read straight from PHP's upload folder and
     * never saved; '' without one, or when it isn't a .csv file.
     */
    private static function upload(): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is checked in handle(); a temporary file path is not text to sanitize.
        $file = isset($_FILES['csv']) && is_array($_FILES['csv']) ? $_FILES['csv'] : [];
        $tmp = isset($file['tmp_name']) ? (string) $file['tmp_name'] : '';
        $name = isset($file['name']) ? sanitize_file_name((string) $file['name']) : '';
        // phpcs:enable
        if ($tmp === '' || !is_uploaded_file($tmp) || (int) ($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            return '';
        }
        $type = wp_check_filetype($name, ['csv' => 'text/csv', 'txt' => 'text/plain']);
        if (!$type['ext']) {
            return '';
        }
        global $wp_filesystem;
        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        WP_Filesystem();
        $contents = $wp_filesystem ? $wp_filesystem->get_contents($tmp) : false;

        return is_string($contents) ? $contents : '';
    }

    /** "12:40, 13:41" into [12 => 40, 13 => 41]. */
    private static function pairs(string $value): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $value))) as $pair) {
            [$from, $to] = array_pad(array_map('absint', explode(':', $pair, 2)), 2, 0);
            if ($from && $to) {
                $out[$from] = $to;
            }
        }

        return $out;
    }

    /** @return array|WP_Error */
    private function act(string $key, string $act, array $input)
    {
        $dry = $act === 'check';
        if ($key === 'forms') {
            return $act === 'undo' ? $this->forms->undo() : $this->forms->run($dry);
        }
        if ($key === 'shop') {
            return $act === 'undo' ? $this->shop->undo() : $this->shop->run($dry);
        }
        if ($key === 'edd') {
            return $act === 'undo' ? $this->shop->undo(false, 'edd') : $this->shop->run($dry, 'edd');
        }
        if ($key === 'crm') {
            return $act === 'undo' ? $this->crm->undo() : $this->crm->run($dry);
        }
        $import = $this->imports[$key];
        if ($act === 'undo') {
            return $import->undo();
        }
        $import->configure($input);

        return $import->run($dry, (string) $input['from']);
    }


    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which switch to show; nothing is changed.
        $key = isset($_GET['switch']) ? sanitize_key(wp_unslash($_GET['switch'])) : '';
        echo '<div class="wrap otaku-migration">';
        if (isset($this->switches()[$key])) {
            $last = get_transient(self::RESULT . get_current_user_id());
            if (is_array($last) && $last['switch'] === $key) {
                delete_transient(self::RESULT . get_current_user_id());
            } else {
                $last = null;
            }
            $this->detail($key, $last);
        } else {
            $this->overview();
        }
        echo '</div>';
    }

    /** The list: what this site holds first, then the switches that read an online service, then the rest, folded. */
    private function overview(): void
    {
        echo '<h1>' . esc_html__('Migrate to Fluent', 'otaku-migration-for-fluent') . '</h1>';
        echo '<p class="otaku-migration-intro">' . esc_html__('Copy what an old plugin holds into the Fluent plugin that replaces it. Check first: it changes nothing. The old plugin is never touched, and Undo takes out what a switch added, which can include things added by hand since.', 'otaku-migration-for-fluent') . '</p>';
        $groups = ['site' => [], 'online' => [], 'other' => []];
        foreach ($this->switches() as $key => $switch) {
            $found = $this->found($key);
            $groups[$switch[4] === 'online' ? 'online' : ($found ? 'site' : 'other')][$key] = $found;
        }
        $this->group(__('Found on this site', 'otaku-migration-for-fluent'), $groups['site'], __('No plugin a switch reads is active on this site.', 'otaku-migration-for-fluent'));
        $this->group(__('From an online service', 'otaku-migration-for-fluent'), $groups['online'], '');
        if ($groups['other']) {
            /* translators: %d: how many switches. */
            echo '<details class="otaku-migration-group otaku-migration-other"><summary><h2>' . esc_html(sprintf(__('Not on this site (%d)', 'otaku-migration-for-fluent'), count($groups['other']))) . '</h2></summary>';
            $this->rows($groups['other']);
            echo '</details>';
        }
        echo '<p class="otaku-migration-help">' . esc_html__('Take a backup before you switch. Each switch also runs from WP-CLI as `wp otaku-migration <switch> switch`.', 'otaku-migration-for-fluent') . '</p>';
    }

    /** @param array<string, string[]> $rows */
    private function group(string $title, array $rows, string $empty): void
    {
        echo '<section class="otaku-migration-group"><h2>' . esc_html($title) . '</h2>';
        if (!$rows) {
            echo '<p class="otaku-migration-empty">' . esc_html($empty) . '</p>';
        }
        $this->rows($rows);
        echo '</section>';
    }

    /** @param array<string, string[]> $rows key => the old plugins found. */
    private function rows(array $rows): void
    {
        foreach ($rows as $key => $found) {
            [$title, $target, , $icon, $kind, $short] = $this->switches()[$key];
            $switched = $this->switched($key);
            if ($switched) {
                [$state, $class] = [__('Switched', 'otaku-migration-for-fluent'), 'done'];
            } elseif ($kind === 'online') {
                [$state, $class] = [$key === 'skool' ? __('Needs a CSV', 'otaku-migration-for-fluent') : __('Needs a token', 'otaku-migration-for-fluent'), 'need'];
            } elseif ($found) {
                [$state, $class] = [__('Ready', 'otaku-migration-for-fluent'), 'ready'];
            } else {
                [$state, $class] = [__('Not found', 'otaku-migration-for-fluent'), 'off'];
            }
            /* translators: %s: plugin names, such as "Tutor LMS". */
            $line = $found ? sprintf(__('Found: %s', 'otaku-migration-for-fluent'), implode(', ', $found)) : $short;
            echo '<div class="otaku-migration-row" id="switch-' . esc_attr($key) . '">';
            echo '<span class="otaku-migration-icon otaku-migration-' . esc_attr($class) . ' dashicons dashicons-' . esc_attr($icon) . '" aria-hidden="true"></span>';
            /* translators: 1: a switch, such as Courses. 2: a Fluent plugin, such as FluentCommunity. */
            echo '<div class="otaku-migration-name"><strong>' . esc_html($title) . '</strong> <span>' . esc_html(sprintf(__('into %s', 'otaku-migration-for-fluent'), $target)) . '</span><p>' . esc_html($line) . '</p></div>';
            echo '<span class="otaku-migration-state otaku-migration-' . esc_attr($class) . '">' . esc_html($state) . '</span>';
            echo '<a class="button' . ($class === 'ready' ? ' button-primary' : '') . '" href="' . esc_url($this->url($key)) . '">' . esc_html($class === 'off' ? __('Details', 'otaku-migration-for-fluent') : __('Open', 'otaku-migration-for-fluent')) . '<span class="screen-reader-text"> ' . esc_html($title) . '</span></a>';
            echo '</div>';
        }
    }

    private function url(string $key = ''): string
    {
        return add_query_arg($key === '' ? ['page' => self::SLUG] : ['page' => self::SLUG, 'switch' => $key], admin_url('tools.php'));
    }

    /** One switch: its steps (Check, Switch, then Undo if needed), its form, and the last result. */
    private function detail(string $key, ?array $last): void
    {
        [$title, $target, $what, $icon, $kind, $short] = $this->switches()[$key];
        $found = $this->found($key);
        $act = $last['act'] ?? '';
        $result = $last ? $last['result'] : null;
        $ok = is_array($result) && !($result['preflight']['blockers'] ?? $result['blockers'] ?? []);
        if ($ok && $act !== 'undo') {
            $step = $act === 'switch' ? 3 : 2;
        } else {
            $step = !$last && $this->switched($key) ? 3 : 1;
        }
        echo '<p><a href="' . esc_url($this->url()) . '">&larr; ' . esc_html__('All switches', 'otaku-migration-for-fluent') . '</a></p>';
        /* translators: 1: a switch, such as Courses. 2: a Fluent plugin, such as FluentCommunity. */
        echo '<h1><span class="dashicons dashicons-' . esc_attr($icon) . '" aria-hidden="true"></span> ' . esc_html(sprintf(__('%1$s into %2$s', 'otaku-migration-for-fluent'), $title, $target)) . '</h1>';
        echo '<p class="otaku-migration-intro">' . esc_html($what) . '</p>';
        echo '<ol class="otaku-migration-steps">';
        foreach ([__('Check', 'otaku-migration-for-fluent'), __('Switch', 'otaku-migration-for-fluent'), __('Done (Undo if needed)', 'otaku-migration-for-fluent')] as $i => $label) {
            $n = $i + 1;
            echo '<li class="' . ($n < $step ? 'is-done' : ($n === $step ? 'is-current' : '')) . '"' . ($n === $step ? ' aria-current="step"' : '') . '>' . esc_html($n . '. ' . $label) . '</li>';
        }
        echo '</ol>';

        echo '<div class="otaku-migration-panel">';
        if ($kind === 'online') {
            echo '<p>' . esc_html($short) . '</p>';
        } else {
            echo '<p>' . ($found
                /* translators: %s: plugin names, such as "Tutor LMS". */
                ? esc_html(sprintf(__('Found on this site: %s.', 'otaku-migration-for-fluent'), implode(', ', $found)))
                : esc_html__('None of the plugins this switch reads is active on this site. Check says what it needs.', 'otaku-migration-for-fluent')) . '</p>';
        }
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '" data-no="' . esc_attr__('Not now', 'otaku-migration-for-fluent') . '">';
        wp_nonce_field(self::ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="switch" value="' . esc_attr($key) . '">';
        $this->inputs($key, (array) ($last['picked'] ?? []));
        echo '<p class="otaku-migration-actions">';
        echo '<button class="button' . ($step === 1 ? ' button-primary' : '') . '" name="act" value="check">' . esc_html__('Check (changes nothing)', 'otaku-migration-for-fluent') . '</button> ';
        /* translators: %s: a Fluent plugin, such as FluentCommunity. */
        $ask = sprintf(__('Copy this into %s now? Emails are held while it runs, and the old plugin is not changed.', 'otaku-migration-for-fluent'), $target);
        echo '<button class="button' . ($step === 2 ? ' button-primary' : '') . '" name="act" value="switch" data-ask="' . esc_attr($ask) . '" data-yes="' . esc_attr__('Copy it', 'otaku-migration-for-fluent') . '">' . esc_html__('Switch', 'otaku-migration-for-fluent') . '</button>';
        echo '</p>';
        echo '<div class="otaku-migration-undo"><p><strong>' . esc_html__('Undo', 'otaku-migration-for-fluent') . '</strong> ' . esc_html__('Takes out what this switch added to the Fluent plugin. Check the Fluent plugin afterwards if you have added to it by hand since.', 'otaku-migration-for-fluent') . '</p>';
        /* translators: %s: a Fluent plugin, such as FluentCommunity. */
        $ask = sprintf(__('Take out everything this switch added to %s? The old plugin stays as it is.', 'otaku-migration-for-fluent'), $target);
        echo '<button class="button button-link-delete" name="act" value="undo" data-ask="' . esc_attr($ask) . '" data-yes="' . esc_attr__('Take it out', 'otaku-migration-for-fluent') . '">' . esc_html__('Undo this switch', 'otaku-migration-for-fluent') . '</button></div>';
        echo '</form></div>';
        if ($last) {
            $this->result($last['act'], $last['result']);
        }
        if ($key === 'course') {
            $this->grades_form();
        }
        /* translators: %s: a WP-CLI command. */
        echo '<p class="otaku-migration-help">' . esc_html__('Take a backup before you switch.', 'otaku-migration-for-fluent') . ' ' . esc_html(sprintf(__('This switch also runs from WP-CLI as %s.', 'otaku-migration-for-fluent'), 'wp otaku-migration ' . $key . ' switch')) . '</p>';
    }

    /** The course grades download, for each course plugin found here. */
    private function grades_form(): void
    {
        $course = $this->imports['course'] ?? null;
        $sources = $course instanceof CourseImport ? $course->grades_sources() : [];
        if (!$sources) {
            return;
        }
        echo '<div class="otaku-migration-panel"><h2>' . esc_html__('Grades', 'otaku-migration-for-fluent') . '</h2>';
        echo '<p>' . esc_html__('FluentCommunity has no place for quiz scores or assignment submissions. Download them as a spreadsheet (CSV), one row per quiz attempt or submission, from the course plugin\'s data, which the switch leaves as it is.', 'otaku-migration-for-fluent') . '</p>';
        foreach ($sources as $slug => $name) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="otaku-migration-actions">';
            wp_nonce_field(self::GRADES);
            echo '<input type="hidden" name="action" value="' . esc_attr(self::GRADES) . '"><input type="hidden" name="from" value="' . esc_attr($slug) . '">';
            /* translators: %s: a course plugin, such as Tutor LMS. */
            echo '<button class="button">' . esc_html(sprintf(__('Download %s grades (CSV)', 'otaku-migration-for-fluent'), $name)) . '</button></form>';
        }
        echo '</div>';
    }

    /** The fields a switch takes besides its buttons: which plugin to move from, and any token, file or mapping. */
    private function inputs(string $key, array $picked = []): void
    {
        $choices = isset($this->imports[$key]) ? $this->imports[$key]->source_choices() : [];
        if (count($choices) > 1) {
            // Only asked when there is a choice: with one source the switch finds it by itself.
            echo '<p><label for="' . esc_attr($key . '-from') . '">' . esc_html__('Move from', 'otaku-migration-for-fluent') . '</label><br><select id="' . esc_attr($key . '-from') . '" name="from">';
            foreach ($choices as $slug => $name) {
                echo '<option value="' . esc_attr($slug) . '">' . esc_html($name) . '</option>';
            }
            echo '</select></p>';
        }
        foreach ($this->fields($key) as $name => $schema) {
            if (($schema['type'] ?? '') === 'boolean') {
                $labels = [
                    'sales' => __('Also bring past payments into FluentCart as orders, with their dates, amounts and refunds, so its reports show each membership\'s sales (FluentCart must be active).', 'otaku-migration-for-fluent'),
                    'stop_renewals' => __('Set each subscription that moves to end with its current period in SureCart (no refund), so only FluentCart charges the next renewal. Undo sets them to renew in SureCart again. Untick to cancel them in SureCart yourself.', 'otaku-migration-for-fluent'),
                ];
                $label = $labels[$name] ?? __('Also move active Stripe subscriptions to FluentCart, where they keep renewing in Stripe (FluentCart must be active). PayPal and other gateways stay in MemberPress.', 'otaku-migration-for-fluent');
                echo '<p><label><input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked(array_key_exists($name, $picked) ? !empty($picked[$name]) : !empty($schema['default']), true, false) . '> ' . esc_html($label) . '</label></p>';
                continue;
            }
            if (!empty($schema['enum'])) {
                $chosen = (string) ($picked[$name] ?? '');
                echo '<p><label for="' . esc_attr($key . '-' . $name) . '">' . esc_html($key === 'studiocart' ? __('Which StudioCart orders and subscriptions to bring across', 'otaku-migration-for-fluent') : ($key === 'form-subscriptions' ? __('Which Fluent Forms subscriptions to bring across', 'otaku-migration-for-fluent') : __('Which SureCart orders and subscriptions to bring across', 'otaku-migration-for-fluent'))) . '</label><br><select id="' . esc_attr($key . '-' . $name) . '" name="' . esc_attr($name) . '">';
                echo '<option value="live"' . selected($chosen, 'live', false) . '>' . esc_html__('Live (real orders)', 'otaku-migration-for-fluent') . '</option><option value="test"' . selected($chosen, 'test', false) . '>' . esc_html__('Test mode (to try the switch first)', 'otaku-migration-for-fluent') . '</option></select></p>';
                continue;
            }
            if ($name === 'csv') {
                echo '<p><label for="' . esc_attr($key . '-csv') . '">' . esc_html__('Members CSV (Skool: the group\'s Members tab, Export). Read for this run only, never saved.', 'otaku-migration-for-fluent') . '</label><br><input type="file" accept=".csv,text/csv" id="' . esc_attr($key . '-csv') . '" name="csv"></p>';
                continue;
            }
            if (($schema['type'] ?? '') === 'integer') {
                $this->field($key . '-' . $name, $name, __('FluentCommunity space or course id the members join. Leave empty for a new private space called "Skool members".', 'otaku-migration-for-fluent'), 'number');
                continue;
            }
            $object = ($schema['type'] ?? '') === 'object';
            $label = $object
                ? ($key === 'armember'
                    ? __('Which FluentCart variation each plan\'s members go into, as plan id:variation id pairs (3:41, 4:42). Check lists both. Leave empty for a draft product per plan.', 'otaku-migration-for-fluent')
                    : __('Which space or course each membership opens, as membership id:space id pairs (12:40, 13:41). Leave empty for a new private space per membership.', 'otaku-migration-for-fluent'))
                : ($key === 'calendly'
                    ? __('Personal access token (Calendly: profile menu, Developer, Personal access tokens). Used for this run only, never saved.', 'otaku-migration-for-fluent')
                    : __('Admin V2 API token (Circle: Settings, Developers, Tokens). Used for this run only, never saved.', 'otaku-migration-for-fluent'));
            $this->field($key . '-' . $name, $name, $label, $object ? 'text' : 'password');
        }
    }

    private function field(string $id, string $name, string $label, string $type): void
    {
        echo '<p><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label><br><input class="regular-text" type="' . esc_attr($type) . '" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" autocomplete="off"></p>';
    }

    /** @param array|WP_Error $result */
    private function result(string $act, $result): void
    {
        echo '<div class="otaku-migration-report" id="report" tabindex="-1">';
        if (is_wp_error($result)) {
            echo '<div class="otaku-migration-report-head is-error"><h2>' . esc_html__('It stopped with an error', 'otaku-migration-for-fluent') . '</h2><p>' . esc_html($result->get_error_message()) . '</p></div></div>';
            return;
        }
        $result = (array) $result;
        $blockers = (array) ($result['preflight']['blockers'] ?? $result['blockers'] ?? []);
        $heading = ['check' => __('Check: nothing was changed', 'otaku-migration-for-fluent'), 'switch' => __('Switched', 'otaku-migration-for-fluent'), 'undo' => __('Undone', 'otaku-migration-for-fluent')][$act];
        echo '<div class="otaku-migration-report-head ' . ($blockers ? 'is-warning' : 'is-' . esc_attr($act)) . '"><h2>' . esc_html($heading) . '</h2>';
        if ($act === 'check' && !$blockers) {
            echo '<p>' . esc_html__('Nothing in the way. The table says what Switch would bring across.', 'otaku-migration-for-fluent') . '</p>';
        }
        echo '</div><div class="otaku-migration-report-body">';
        self::items(__('In the way', 'otaku-migration-for-fluent'), $blockers);
        self::items(__('Good to know', 'otaku-migration-for-fluent'), (array) ($result['preflight']['warnings'] ?? $result['warnings'] ?? []));
        self::items('', (array) ($result['notes'] ?? []));
        self::items(__('What the switch did', 'otaku-migration-for-fluent'), array_filter((array) ($result['fixed'] ?? []), 'is_string'));
        $compare = array_values(array_filter((array) ($result['compare'] ?? []), 'is_array'));
        if ($compare) {
            $columns = array_keys((array) $compare[0]);
            echo '<div class="otaku-migration-table"><table class="widefat striped"><thead><tr>';
            foreach ($columns as $column) {
                echo '<th scope="col"' . ($column === 'item' ? '' : ' class="num"') . '>' . esc_html(self::columns()[$column] ?? self::words((string) $column)) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($compare as $row) {
                echo '<tr>';
                foreach ($columns as $column) {
                    $cell = $row[$column] ?? '';
                    $text = $column === 'item' ? self::words((string) $cell) : (is_scalar($cell) ? (string) $cell : (string) wp_json_encode($cell));
                    echo '<td' . ($column === 'item' ? '' : ' class="num"') . '>' . esc_html($text) . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        self::items(__('Can\'t come across', 'otaku-migration-for-fluent'), array_filter((array) ($result['lost'] ?? []), 'is_string'));
        echo '<details><summary>' . esc_html__('Full report', 'otaku-migration-for-fluent') . '</summary><pre>' . esc_html((string) wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre></details></div></div>';
    }

    /** The report table's columns, in plain words. */
    private static function columns(): array
    {
        return [
            'item' => __('What', 'otaku-migration-for-fluent'),
            'source' => __('In the old plugin', 'otaku-migration-for-fluent'),
            'before' => __('In the Fluent plugin before', 'otaku-migration-for-fluent'),
            'after' => __('In the Fluent plugin now', 'otaku-migration-for-fluent'),
            'added' => __('Added', 'otaku-migration-for-fluent'),
            'missing' => __('Missing', 'otaku-migration-for-fluent'),
        ];
    }

    /** "completed_lessons" as "Completed lessons", for the report table. */
    private static function words(string $key): string
    {
        return ucfirst(str_replace('_', ' ', $key));
    }

    private static function items(string $label, array $items): void
    {
        $items = array_filter($items, 'is_string');
        if (!$items) {
            return;
        }
        if ($label !== '') {
            echo '<h3>' . esc_html($label) . '</h3>';
        }
        echo '<ul>';
        foreach ($items as $item) {
            echo '<li>' . esc_html($item) . '</li>';
        }
        echo '</ul>';
    }
}
