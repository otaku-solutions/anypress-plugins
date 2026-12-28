<?php

namespace AnyPressClient\Branches;

/**
 * What a row of a store's database means, for publishing a preview into live and for bringing live changes into a preview.
 *
 * - Structure: what a preview changes on purpose (settings, menus, templates, global styles, forms, booking types, email
 *   automations, coupons, shipping and tax). The preview's version wins.
 * - Content: what live gathers while a preview is open (orders, customers, contacts, bookings, entries, comments,
 *   users). Live's version wins, whichever way the merge runs, and what a preview gathers (a test order) stays there.
 * - Editorial: pages, posts, media and products, edited by hand on both sides. Merged field by field; only the same
 *   field changed on both sides goes to a person.
 * - Bookkeeping: caches, queues, logs, locks, transients, sessions. Never shown, never counted; each side keeps its own.
 *
 * A table no rule names is content, so live's data is never overwritten by a table we don't know.
 * Plugins and sites can change any of this with the anypress_branches_* filters.
 */
final class RowKinds
{
    public const STRUCTURE = 'structure';
    public const CONTENT = 'content';
    public const EDITORIAL = 'editorial';
    public const BOOKKEEPING = 'bookkeeping';

    public const KINDS = [self::STRUCTURE, self::CONTENT, self::EDITORIAL, self::BOOKKEEPING];

    /** Rows of these tables take the kind of the row they belong to, or of their own type column. */
    private const BY_ROW = 'by-row';

    /**
     * Every table in the store template, without the table prefix. Tables with BY_ROW are decided row by row in of().
     *
     * @var array<string, string>
     */
    public const TABLES = [
        // WordPress
        'options' => self::BY_ROW,
        'posts' => self::BY_ROW,
        'postmeta' => self::BY_ROW,
        'terms' => self::BY_ROW,
        'term_taxonomy' => self::BY_ROW,
        'term_relationships' => self::BY_ROW,
        'termmeta' => self::BY_ROW,
        'usermeta' => self::BY_ROW,
        'users' => self::CONTENT,
        'comments' => self::CONTENT,
        'commentmeta' => self::CONTENT,
        'links' => self::STRUCTURE,
        // Action Scheduler, the queue several plugins share
        'actionscheduler_actions' => self::BOOKKEEPING,
        'actionscheduler_claims' => self::BOOKKEEPING,
        'actionscheduler_groups' => self::BOOKKEEPING,
        'actionscheduler_logs' => self::BOOKKEEPING,
        // AutomatorWP: automations are set up, logs are what ran
        'automatorwp_automations' => self::STRUCTURE,
        'automatorwp_automations_meta' => self::STRUCTURE,
        'automatorwp_triggers' => self::STRUCTURE,
        'automatorwp_triggers_meta' => self::STRUCTURE,
        'automatorwp_actions' => self::STRUCTURE,
        'automatorwp_actions_meta' => self::STRUCTURE,
        'automatorwp_logs' => self::CONTENT,
        'automatorwp_logs_meta' => self::CONTENT,
        // FluentAffiliate
        'fa_affiliates' => self::CONTENT,
        'fa_customers' => self::CONTENT,
        'fa_meta' => self::CONTENT,
        'fa_payout_transactions' => self::CONTENT,
        'fa_payouts' => self::CONTENT,
        'fa_referrals' => self::CONTENT,
        'fa_visits' => self::CONTENT,
        // FluentCRM: automations (funnels) are set up, contacts and what was sent are gathered
        'fc_funnels' => self::STRUCTURE,
        'fc_funnel_sequences' => self::STRUCTURE,
        'fc_lists' => self::CONTENT,
        'fc_tags' => self::CONTENT,
        'fc_terms' => self::CONTENT,
        'fc_term_relations' => self::CONTENT,
        'fc_meta' => self::CONTENT,
        'fc_subscribers' => self::CONTENT,
        'fc_subscriber_meta' => self::CONTENT,
        'fc_subscriber_notes' => self::CONTENT,
        'fc_subscriber_pivot' => self::CONTENT,
        'fc_campaigns' => self::CONTENT,
        'fc_campaign_emails' => self::CONTENT,
        'fc_campaign_url_metrics' => self::CONTENT,
        'fc_funnel_subscribers' => self::CONTENT,
        'fc_funnel_metrics' => self::CONTENT,
        'fc_abandoned_carts' => self::CONTENT,
        'fc_url_stores' => self::CONTENT,
        // FluentBooking: calendars and event types are set up, bookings are gathered
        'fcal_calendars' => self::STRUCTURE,
        'fcal_calendar_events' => self::STRUCTURE,
        'fcal_meta' => self::CONTENT,
        'fcal_bookings' => self::CONTENT,
        'fcal_booking_hosts' => self::CONTENT,
        'fcal_booking_meta' => self::CONTENT,
        'fcal_booking_activity' => self::CONTENT,
        // FluentCommunity: spaces and topics are set up, members' posts are gathered
        'fcom_spaces' => self::STRUCTURE,
        'fcom_terms' => self::STRUCTURE,
        'fcom_meta' => self::CONTENT,
        'fcom_posts' => self::CONTENT,
        'fcom_post_comments' => self::CONTENT,
        'fcom_post_reactions' => self::CONTENT,
        'fcom_space_user' => self::CONTENT,
        'fcom_term_feed' => self::CONTENT,
        'fcom_media_archive' => self::CONTENT,
        'fcom_notifications' => self::CONTENT,
        'fcom_notification_users' => self::CONTENT,
        'fcom_notification_prefs' => self::CONTENT,
        'fcom_xprofile' => self::CONTENT,
        'fcom_user_activities' => self::CONTENT,
        'fcom_activity_daily' => self::BOOKKEEPING,
        'fcom_insight_counters' => self::BOOKKEEPING,
        // FluentCart: products are edited by hand, shop settings are set up, orders are gathered
        'fct_product_details' => self::EDITORIAL,
        'fct_product_variations' => self::EDITORIAL,
        'fct_product_meta' => self::EDITORIAL,
        'fct_product_downloads' => self::EDITORIAL,
        'fct_atts_groups' => self::STRUCTURE,
        'fct_atts_terms' => self::STRUCTURE,
        'fct_atts_relations' => self::STRUCTURE,
        'fct_coupons' => self::STRUCTURE,
        'fct_shipping_zones' => self::STRUCTURE,
        'fct_shipping_methods' => self::STRUCTURE,
        'fct_shipping_classes' => self::STRUCTURE,
        'fct_tax_classes' => self::STRUCTURE,
        'fct_tax_rates' => self::STRUCTURE,
        'fct_label' => self::STRUCTURE,
        'fct_label_relationships' => self::CONTENT,
        'fct_meta' => self::CONTENT,
        'fct_orders' => self::CONTENT,
        'fct_order_items' => self::CONTENT,
        'fct_order_meta' => self::CONTENT,
        'fct_order_addresses' => self::CONTENT,
        'fct_order_transactions' => self::CONTENT,
        'fct_order_operations' => self::CONTENT,
        'fct_order_tax_rate' => self::CONTENT,
        'fct_order_download_permissions' => self::CONTENT,
        'fct_applied_coupons' => self::CONTENT,
        'fct_customers' => self::CONTENT,
        'fct_customer_addresses' => self::CONTENT,
        'fct_customer_meta' => self::CONTENT,
        'fct_carts' => self::CONTENT,
        'fct_subscriptions' => self::CONTENT,
        'fct_subscription_meta' => self::CONTENT,
        'fct_shipments' => self::CONTENT,
        'fct_product_reviews' => self::CONTENT,
        'fct_activity' => self::CONTENT,
        'fct_retention_snapshots' => self::BOOKKEEPING,
        'fct_scheduled_actions' => self::BOOKKEEPING,
        'fct_webhook_logger' => self::BOOKKEEPING,
        'fctcr_requests' => self::CONTENT,
        // FluentEvent: events are edited by hand, guests are gathered
        'fe_calendars' => self::STRUCTURE,
        'fe_ticket_types' => self::EDITORIAL,
        'fe_event_details' => self::EDITORIAL,
        'fe_meta' => self::CONTENT,
        'fe_guests' => self::CONTENT,
        'fe_notifications' => self::CONTENT,
        'fe_notification_users' => self::CONTENT,
        // Fluent Forms: forms are set up, entries are gathered
        'fluentform_forms' => self::STRUCTURE,
        'fluentform_form_meta' => self::STRUCTURE,
        'fluentform_submissions' => self::CONTENT,
        'fluentform_submission_meta' => self::CONTENT,
        'fluentform_entry_details' => self::CONTENT,
        'fluentform_form_analytics' => self::CONTENT,
        'fluentform_logs' => self::BOOKKEEPING,
        'ff_scheduled_actions' => self::BOOKKEEPING,
        // FluentPlayer, FluentAuth, FluentSMTP
        'flp_email_collections' => self::CONTENT,
        'fls_auth_logs' => self::BOOKKEEPING,
        'fls_login_hashes' => self::BOOKKEEPING,
        'fsmpt_email_logs' => self::BOOKKEEPING,
        // Fluent Support: mailboxes and products are set up, tickets are gathered
        'fs_mail_boxes' => self::STRUCTURE,
        'fs_products' => self::STRUCTURE,
        'fs_meta' => self::CONTENT,
        'fs_tickets' => self::CONTENT,
        'fs_conversations' => self::CONTENT,
        'fs_attachments' => self::CONTENT,
        'fs_persons' => self::CONTENT,
        'fs_activities' => self::CONTENT,
        'fs_tag_pivot' => self::CONTENT,
        'fs_taggables' => self::CONTENT,
        'fs_data_metrix' => self::BOOKKEEPING,
        // Ninja Tables and Ninja Charts
        'ninja_table_items' => self::EDITORIAL,
        'ninja_charts' => self::STRUCTURE,
        // Rank Math
        'rank_math_redirections' => self::STRUCTURE,
        'rank_math_redirections_cache' => self::BOOKKEEPING,
        'rank_math_404_logs' => self::BOOKKEEPING,
        'rank_math_internal_links' => self::BOOKKEEPING,
        'rank_math_internal_meta' => self::BOOKKEEPING,
        // WP Social Reviews
        'wpsr_review_forms' => self::STRUCTURE,
        'wpsr_review_categories' => self::STRUCTURE,
        'wpsr_review_category_relationships' => self::STRUCTURE,
        'wpsr_reviews' => self::CONTENT,
        'wpsr_caches' => self::BOOKKEEPING,
        'wpsr_optimize_images' => self::BOOKKEEPING,
    ];

    /** Post types set up on purpose: templates, styles, menus, reusable blocks, fonts, email templates. */
    public const STRUCTURE_POST_TYPES = ['wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_block', 'wp_font_face', 'wp_font_family', 'nav_menu_item', 'custom_css', 'fc_template'];

    /** Post types edited by hand on both sides: merged field by field. */
    public const EDITORIAL_POST_TYPES = ['page', 'post', 'attachment', 'fluent-products'];

    /** Post types that are WordPress's or a plugin's own working data. */
    public const BOOKKEEPING_POST_TYPES = ['customize_changeset', 'oembed_cache', 'scheduled-action'];

    /** Taxonomies set up on purpose. */
    public const STRUCTURE_TAXONOMIES = ['nav_menu', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category'];

    /** Option names that are bookkeeping. */
    public const BOOKKEEPING_OPTIONS = ['cron', 'rewrite_rules', 'recently_edited', 'recently_activated', 'can_compress_scripts', 'db_upgraded', 'auto_updater.lock', 'core_updater.lock', 'recovery_mode_email_last_sent', 'recovery_keys', 'finished_splitting_shared_terms', 'fresh_site', 'admin_email_lifespan', 'wp_force_deactivated_plugins', 'theme_switched', 'rank_math_internal_links_processed', 'anypress_history_defaults'];

    /** Option name starts that are bookkeeping. */
    public const BOOKKEEPING_OPTION_PREFIXES = ['_transient_', '_site_transient_', 'action_scheduler_lock_', 'action_scheduler_migration_', '_elementor_', 'elementor_css_', 'wp_rest_api_', 'fluentcrm_scheduled_', 'fluent_cart_cache_'];

    /** Meta keys of posts and users that are bookkeeping. */
    public const BOOKKEEPING_META_KEYS = ['_edit_lock', '_edit_last', '_encloseme', '_pingme', '_wp_trash_meta_time', '_wp_trash_meta_status', '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_elementor_controls_usage', '_elementor_screenshot', 'session_tokens', 'community-events-location', 'dashboard_quick_press_last_post_id', 'wp_persisted_preferences', 'nav_menu_recently_edited'];

    /** Meta key starts that are bookkeeping (screen layouts and hidden boxes, per user). */
    public const BOOKKEEPING_META_PREFIXES = ['closedpostboxes_', 'metaboxhidden_', 'meta-box-order_', 'screen_layout_', 'manageedit-'];

    /** Meta key ends that are bookkeeping (user settings saved by wp-admin, with the table prefix in front). */
    public const BOOKKEEPING_META_SUFFIXES = ['user-settings', 'user-settings-time', 'dashboard_quick_press_last_post_id'];

    /**
     * The kind of one row.
     *
     * @param string $table The table name without its prefix (see unprefixed()).
     * @param array<string, mixed> $row The row, column => value, from whichever side has it.
     * @param ?callable(string, array<string, mixed>): ?array<string, mixed> $find Looks up the row a row belongs to:
     *        called with a table (without prefix) and a where of column => value; returns that row or null.
     */
    public static function of(string $table, array $row, ?callable $find = null): string
    {
        $rule = self::table_rule($table);
        $kind = $rule === self::BY_ROW ? self::by_row($table, $row, $find) : $rule;

        $kind = (string) apply_filters('anypress_branches_row_kind', $kind, $table, $row);
        return in_array($kind, self::KINDS, true) ? $kind : self::CONTENT;
    }

    /** The kind every row of a table has, or null when its rows each have their own (options, posts, terms...). */
    public static function table_kind(string $table): ?string
    {
        $rule = self::table_rule($table);
        return $rule === self::BY_ROW ? null : $rule;
    }

    /** Whether a table has a rule of its own, rather than falling to content because no rule names it. */
    public static function known(string $table): bool
    {
        return isset(self::TABLES[$table]) || in_array($table, self::bookkeeping_tables(), true);
    }

    /** A table name without the site's table prefix: `wp_fct_orders` with prefix `wp_` is `fct_orders`. */
    public static function unprefixed(string $table, string $prefix): string
    {
        return $prefix !== '' && str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;
    }

    private static function table_rule(string $table): string
    {
        if (in_array($table, self::bookkeeping_tables(), true)) {
            return self::BOOKKEEPING;
        }
        return self::TABLES[$table] ?? self::CONTENT;
    }

    /** @return string[] */
    private static function bookkeeping_tables(): array
    {
        return (array) apply_filters('anypress_branches_bookkeeping_tables', []);
    }

    /**
     * @param array<string, mixed> $row
     * @param ?callable(string, array<string, mixed>): ?array<string, mixed> $find
     */
    private static function by_row(string $table, array $row, ?callable $find): string
    {
        switch ($table) {
            case 'options':
                return self::option((string) ($row['option_name'] ?? ''));
            case 'posts':
                return self::post($row);
            case 'postmeta':
                if (self::bookkeeping_meta((string) ($row['meta_key'] ?? ''))) {
                    return self::BOOKKEEPING;
                }
                return self::parent($find, 'posts', ['ID' => $row['post_id'] ?? 0], [self::class, 'post']);
            case 'usermeta':
                return self::bookkeeping_meta((string) ($row['meta_key'] ?? '')) ? self::BOOKKEEPING : self::CONTENT;
            case 'term_taxonomy':
                return self::taxonomy((string) ($row['taxonomy'] ?? ''));
            case 'terms':
            case 'termmeta':
                return self::parent($find, 'term_taxonomy', ['term_id' => $row['term_id'] ?? 0], fn (array $tt) => self::taxonomy((string) ($tt['taxonomy'] ?? '')));
            case 'term_relationships':
                return self::parent($find, 'term_taxonomy', ['term_taxonomy_id' => $row['term_taxonomy_id'] ?? 0], fn (array $tt) => self::taxonomy((string) ($tt['taxonomy'] ?? '')));
        }
        return self::CONTENT;
    }

    /**
     * The kind of the row this one belongs to; content when it can't be found.
     *
     * @param ?callable(string, array<string, mixed>): ?array<string, mixed> $find
     * @param array<string, mixed> $where
     */
    private static function parent(?callable $find, string $table, array $where, callable $kind_of): string
    {
        $parent = $find ? $find($table, $where) : null;
        return is_array($parent) ? $kind_of($parent) : self::CONTENT;
    }

    private static function option(string $name): string
    {
        if (in_array($name, self::BOOKKEEPING_OPTIONS, true)) {
            return self::BOOKKEEPING;
        }
        $prefixes = (array) apply_filters('anypress_branches_bookkeeping_option_prefixes', self::BOOKKEEPING_OPTION_PREFIXES);
        foreach ($prefixes as $prefix) {
            if (str_starts_with($name, (string) $prefix)) {
                return self::BOOKKEEPING;
            }
        }
        return self::STRUCTURE;
    }

    /** @param array<string, mixed> $post */
    private static function post(array $post): string
    {
        $type = (string) ($post['post_type'] ?? '');
        if (($post['post_status'] ?? '') === 'auto-draft' || in_array($type, self::BOOKKEEPING_POST_TYPES, true)) {
            return self::BOOKKEEPING;
        }
        if (in_array($type, self::STRUCTURE_POST_TYPES, true)) {
            return self::STRUCTURE;
        }
        $editorial = (array) apply_filters('anypress_branches_editorial_post_types', self::EDITORIAL_POST_TYPES);
        return in_array($type, $editorial, true) ? self::EDITORIAL : self::CONTENT;
    }

    private static function taxonomy(string $taxonomy): string
    {
        return in_array($taxonomy, self::STRUCTURE_TAXONOMIES, true) ? self::STRUCTURE : self::CONTENT;
    }

    private static function bookkeeping_meta(string $key): bool
    {
        if (in_array($key, self::BOOKKEEPING_META_KEYS, true)) {
            return true;
        }
        foreach (self::BOOKKEEPING_META_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        foreach (self::BOOKKEEPING_META_SUFFIXES as $suffix) {
            if (str_ends_with($key, $suffix)) {
                return true;
            }
        }
        return false;
    }
}
