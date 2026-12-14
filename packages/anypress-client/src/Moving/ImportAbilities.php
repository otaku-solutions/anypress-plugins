<?php

namespace AnyPressClient\Moving;

use AnyPressClient\Api\SiteAbilities;

/**
 * The support, affiliate, community, course, Circle, Skool, Calendly, SureCart and MemberPress switches as WordPress abilities, next to the site-editing ones (same
 * category, so the AnyPress website MCP server offers them too): check-<key> says what a switch would do and changes
 * nothing; switch-<key> does it, or with undo takes it back out. Both need an administrator (manage_options), and run
 * as the signed-in user.
 */
class ImportAbilities
{
    /** @var NativeImport[] */
    private array $imports;

    public function __construct(NativeImport ...$imports)
    {
        $this->imports = $imports;
        add_action('wp_abilities_api_init', [$this, 'register']);
    }

    public function register(): void
    {
        foreach ($this->imports as $import) {
            $this->register_one($import);
        }
        foreach ($this->imports as $import) {
            if ($import instanceof CourseImport) {
                $this->register_grades($import);
            }
        }
    }

    private function register_one(NativeImport $import): void
    {
        $permission = fn () => current_user_can('manage_options');
        $from = ['type' => 'string', 'default' => '', 'description' => 'The source plugin, when more than one is active (check-' . $import->key() . ' lists them).'];
        $what = [
            'support' => __('help desk tickets from Awesome Support, SupportCandy or JS Help Desk into Fluent Support (replies, attachments, customers and agents)', 'anypress-client'),
            'affiliate' => __('affiliates from AffiliateWP, Affiliates Manager, Solid Affiliate, SliceWP or Ultimate Affiliate Pro into an empty FluentAffiliate (groups, referrals, customers, payouts and visits)', 'anypress-client'),
            'community' => __('a BuddyPress or BuddyBoss community into an empty FluentCommunity (groups as spaces with their members, posts, comments and reactions)', 'anypress-client'),
            'course' => __('LearnDash, Tutor LMS or LifterLMS courses into FluentCommunity courses (their outline as sections and lessons, students, the lessons each student finished and the courses they completed)', 'anypress-client'),
            'bbpress' => __('bbPress forums into FluentCommunity, read from what bbPress keeps in WordPress so it works with bbPress switched off (categories as space groups, forums as spaces with their privacy, moderators, subscribers and everyone who posted, topics as posts keeping sticky and closed, replies as comments, topic tags as topics, favourites as bookmarks; everyone keeps their WordPress user, so posts keep their author and date)', 'anypress-client'),
            'circle' => __('a Circle community into an empty FluentCommunity, through Circle\'s Admin API with the community\'s Admin V2 token (discussion spaces with their members and moderators, space groups, topics, posts, comments and replies, and course spaces as courses with their sections, lessons and students; members become WordPress users)', 'anypress-client'),
            'skool' => __('a Skool group\'s members into FluentCommunity, from the members CSV its admin exports from Skool\'s Members tab (pass the file\'s contents as csv): members become WordPress users (no email is sent) and join one space or course, are tagged "Skool member" in FluentCRM, and their answers to the membership questions go into FluentCRM custom fields; rows without an email are reported and skipped. The classroom and posts have no export and are rebuilt', 'anypress-client'),
            'calendly' => __('a Calendly account into FluentBooking, through Calendly\'s API with a personal access token (availability schedules, event types as booking types on the administrator\'s calendar, and upcoming bookings with each invitee\'s details and meeting link; no booking email is sent)', 'anypress-client'),
            'surecart' => __('a SureCart store into FluentCart, read through SureCart\'s own plugin and its saved connection (products and prices as draft products, customers, paid orders with their items, payments and refunds, and active subscriptions due on their SureCart renewal date; a subscription whose card SureCart saved in Stripe keeps charging that card when FluentCart\'s Stripe is connected to the same Stripe account, others are paid by invoice); mode picks live or test data, nothing is charged or emailed', 'anypress-client'),
            'studiocart' => __('a StudioCart shop into FluentCart, read from StudioCart\'s own posts so it works with StudioCart switched off (products and payment plans as draft products, customers, paid orders with their payment and refunds, and active Stripe subscriptions with the same Stripe subscription id, so Stripe keeps charging them and FluentCart records each renewal once its Stripe is connected to the same account; PayPal ones stay in StudioCart); mode picks live or test orders, nothing is charged or emailed', 'anypress-client'),
            'armember' => __('ARMember memberships into FluentCart, read from ARMember\'s own tables so it works with ARMember switched off (paid plans as draft products with a variation per payment cycle, members as customers, paid payments as orders on their own dates, and running recurring plans as subscriptions that keep their start date, next due date and renewals paid: Stripe ones keep their Stripe subscription id so Stripe keeps charging them, ones members pay each period are billed by FluentCart from their next due date, and PayPal auto-debit ones stay in ARMember); nothing is charged or emailed', 'anypress-client'),
            'form-subscriptions' => __('Fluent Forms\' payment subscriptions into FluentCart, read through Fluent Forms\' own models (active Stripe subscriptions on a draft product per form with a variation per plan, their subscribers as customers, the first payment as the subscription\'s order and later payments as renewals, with the same Stripe subscription id, so Stripe keeps charging them and FluentCart records each renewal once its Stripe is connected to the same account; one-time payments and PayPal subscriptions stay in Fluent Forms); mode picks live or test payments, nothing is charged or emailed', 'anypress-client'),
            'memberpress' => __('MemberPress memberships into FluentCommunity access: everyone with an active membership joins the space or course it is mapped to (or a new private space named after it), with a FluentCRM tag and end date; with billing, active Stripe subscriptions move to FluentCart and keep renewing in Stripe; with sales, past payments come into FluentCart as orders for its reports', 'anypress-client'),
        ][$import->key()] ?? '';
        $labels = [
            'support' => [__('Check the support switch', 'anypress-client'), __('Bring help desk tickets into Fluent Support', 'anypress-client')],
            'affiliate' => [__('Check the affiliate switch', 'anypress-client'), __('Bring affiliates into FluentAffiliate', 'anypress-client')],
            'community' => [__('Check the community switch', 'anypress-client'), __('Bring a BuddyPress community into FluentCommunity', 'anypress-client')],
            'course' => [__('Check the course switch', 'anypress-client'), __('Bring LearnDash, Tutor LMS or LifterLMS courses into FluentCommunity', 'anypress-client')],
            'bbpress' => [__('Check the bbPress switch', 'anypress-client'), __('Bring bbPress forums into FluentCommunity', 'anypress-client')],
            'circle' => [__('Check the Circle switch', 'anypress-client'), __('Bring a Circle community into FluentCommunity', 'anypress-client')],
            'skool' => [__('Check the Skool switch', 'anypress-client'), __('Bring Skool members into FluentCommunity', 'anypress-client')],
            'calendly' => [__('Check the Calendly switch', 'anypress-client'), __('Bring Calendly event types and bookings into FluentBooking', 'anypress-client')],
            'surecart' => [__('Check the SureCart switch', 'anypress-client'), __('Bring a SureCart store into FluentCart', 'anypress-client')],
            'studiocart' => [__('Check the StudioCart switch', 'anypress-client'), __('Bring a StudioCart shop into FluentCart', 'anypress-client')],
            'armember' => [__('Check the ARMember switch', 'anypress-client'), __('Bring ARMember members and subscriptions into FluentCart', 'anypress-client')],
            'form-subscriptions' => [__('Check the Fluent Forms subscriptions switch', 'anypress-client'), __('Bring Fluent Forms subscriptions into FluentCart', 'anypress-client')],
            'memberpress' => [__('Check the MemberPress switch', 'anypress-client'), __('Give MemberPress members their FluentCommunity spaces', 'anypress-client')],
        ][$import->key()];

        wp_register_ability(SiteAbilities::CATEGORY . '/check-' . $import->key(), [
            'label' => $labels[0],
            /* translators: %s: what the switch brings across. */
            'description' => sprintf(__('Checks whether this website can bring %s, with the Fluent plugin\'s own importer, and reports what the source holds, what the Fluent plugin holds now, anything blocking it and what can\'t come across. Changes nothing.', 'anypress-client'), $what),
            'category' => SiteAbilities::CATEGORY,
            'input_schema' => [
                'type' => 'object',
                'properties' => ['from' => $from] + $import->inputs(),
                'additionalProperties' => false,
                'default' => [],
            ],
            'output_schema' => ['type' => 'object'],
            'execute_callback' => fn ($input = null) => self::configured($import, $input)->run(true, self::from($input)),
            'permission_callback' => $permission,
            'meta' => [
                'show_in_rest' => true,
                'mcp' => ['public' => true, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);

        wp_register_ability(SiteAbilities::CATEGORY . '/switch-' . $import->key(), [
            'label' => $labels[1],
            /* translators: %s: what the switch brings across. */
            'description' => sprintf(__('Brings %s with the Fluent plugin\'s own importer, holds back email while it runs, and reports what the source holds next to what came across. The source plugin is never changed. It runs once; with undo, removes only what it added. Run the check first.', 'anypress-client'), $what),
            'category' => SiteAbilities::CATEGORY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'from' => $from,
                    'undo' => ['type' => 'boolean', 'default' => false, 'description' => 'Take the switch back out instead.'],
                ] + $import->inputs(),
                'additionalProperties' => false,
                'default' => [],
            ],
            'output_schema' => ['type' => 'object'],
            'execute_callback' => fn ($input = null) => is_array($input) && !empty($input['undo']) ? $import->undo() : self::configured($import, $input)->run(false, self::from($input)),
            'permission_callback' => $permission,
            'meta' => [
                'show_in_rest' => true,
                'mcp' => ['public' => true, 'type' => 'tool'],
                // Not destructive: the switch only adds, and undo deletes only what the switch itself added (as the
                // shop and CRM switches do). The REST run route takes POST for it.
                'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    /** anypress/course-grades: the course grades CSV (see CourseGrades). Reads only. */
    private function register_grades(CourseImport $import): void
    {
        wp_register_ability(SiteAbilities::CATEGORY . '/course-grades', [
            'label' => __('Get course grades', 'anypress-client'),
            'description' => __('Returns quiz scores and assignment submissions from Tutor LMS or LifterLMS data on this website as CSV text (columns: Course, Student, Email, Type, Item, Date, Score, Result, Submission), one row per quiz attempt or submission. FluentCommunity has no place for them, so the course switch leaves them in the course plugin\'s data. Changes nothing.', 'anypress-client'),
            'category' => SiteAbilities::CATEGORY,
            'input_schema' => [
                'type' => 'object',
                'properties' => ['from' => ['type' => 'string', 'default' => '', 'description' => 'The course plugin (tutor or lifterlms), when both are here.']],
                'additionalProperties' => false,
                'default' => [],
            ],
            'output_schema' => ['type' => 'object'],
            'execute_callback' => fn ($input = null) => $import->grades(self::from($input)),
            'permission_callback' => fn () => current_user_can('manage_options'),
            'meta' => [
                'show_in_rest' => true,
                'mcp' => ['public' => true, 'type' => 'tool'],
                'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            ],
        ]);
    }

    /** Hands the switch its own input (such as a token) for this call. */
    private static function configured(NativeImport $import, $input): NativeImport
    {
        $import->configure(is_array($input) ? array_intersect_key($input, $import->inputs()) : []);

        return $import;
    }

    private static function from($input): string
    {
        return is_array($input) ? sanitize_key((string) ($input['from'] ?? '')) : '';
    }
}
