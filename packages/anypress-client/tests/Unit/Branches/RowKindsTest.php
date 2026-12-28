<?php

namespace Tests\Unit\Branches;

use AnyPressClient\Branches\RowKinds;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\TestCase;

class RowKindsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('apply_filters')->returnArg(2);
    }

    public function test_every_table_in_the_store_template_has_a_rule(): void
    {
        $lines = file(__DIR__ . '/../../fixtures/template-tables.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $tables = array_filter($lines, fn ($line) => !str_starts_with($line, '#'));
        $this->assertGreaterThan(100, count($tables));
        $missing = array_values(array_filter($tables, fn ($table) => !RowKinds::known($table)));
        $this->assertSame([], $missing, 'Add these template tables to RowKinds::TABLES');
    }

    public function test_every_rule_names_a_kind_or_row_by_row(): void
    {
        foreach (RowKinds::TABLES as $table => $rule) {
            $this->assertContains($rule, [...RowKinds::KINDS, 'by-row'], $table);
        }
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function rows(): array
    {
        return [
            'an order follows live' => ['fct_orders', ['id' => 1], RowKinds::CONTENT],
            'a FluentCRM contact follows live' => ['fc_subscribers', ['email' => 'a@anypress.example'], RowKinds::CONTENT],
            'a booking follows live' => ['fcal_bookings', ['id' => 9], RowKinds::CONTENT],
            'a form entry follows live' => ['fluentform_submissions', ['id' => 3], RowKinds::CONTENT],
            'a form is set up' => ['fluentform_forms', ['id' => 3], RowKinds::STRUCTURE],
            'a coupon is set up' => ['fct_coupons', ['id' => 2], RowKinds::STRUCTURE],
            'an email automation is set up' => ['fc_funnels', ['id' => 2], RowKinds::STRUCTURE],
            'a product variation is edited by hand' => ['fct_product_variations', ['id' => 2], RowKinds::EDITORIAL],
            'the queue is bookkeeping' => ['actionscheduler_actions', ['action_id' => 1], RowKinds::BOOKKEEPING],
            'the mail log is bookkeeping' => ['fsmpt_email_logs', ['id' => 1], RowKinds::BOOKKEEPING],
            'an unknown plugin table follows live' => ['acme_things', ['id' => 1], RowKinds::CONTENT],
            'a setting is set up' => ['options', ['option_name' => 'blogname'], RowKinds::STRUCTURE],
            'a transient is bookkeeping' => ['options', ['option_name' => '_transient_feed_abc'], RowKinds::BOOKKEEPING],
            'cron is bookkeeping' => ['options', ['option_name' => 'cron'], RowKinds::BOOKKEEPING],
            'a page is editorial' => ['posts', ['post_type' => 'page', 'post_status' => 'publish'], RowKinds::EDITORIAL],
            'a product is editorial' => ['posts', ['post_type' => 'fluent-products', 'post_status' => 'publish'], RowKinds::EDITORIAL],
            'a blog post is edited by hand' => ['posts', ['post_type' => 'post', 'post_status' => 'publish'], RowKinds::EDITORIAL],
            'a revision follows live' => ['posts', ['post_type' => 'revision', 'post_status' => 'inherit'], RowKinds::CONTENT],
            'a template is set up' => ['posts', ['post_type' => 'wp_template', 'post_status' => 'publish'], RowKinds::STRUCTURE],
            'global styles are set up' => ['posts', ['post_type' => 'wp_global_styles', 'post_status' => 'publish'], RowKinds::STRUCTURE],
            'a menu item is set up' => ['posts', ['post_type' => 'nav_menu_item', 'post_status' => 'publish'], RowKinds::STRUCTURE],
            'an auto-draft is bookkeeping' => ['posts', ['post_type' => 'page', 'post_status' => 'auto-draft'], RowKinds::BOOKKEEPING],
            'a Customizer changeset is bookkeeping' => ['posts', ['post_type' => 'customize_changeset', 'post_status' => 'publish'], RowKinds::BOOKKEEPING],
            'a menu taxonomy is set up' => ['term_taxonomy', ['taxonomy' => 'nav_menu'], RowKinds::STRUCTURE],
            'a category follows live' => ['term_taxonomy', ['taxonomy' => 'category'], RowKinds::CONTENT],
            'an edit lock is bookkeeping' => ['postmeta', ['post_id' => 5, 'meta_key' => '_edit_lock'], RowKinds::BOOKKEEPING],
            'login sessions are bookkeeping' => ['usermeta', ['meta_key' => 'session_tokens'], RowKinds::BOOKKEEPING],
            'wp-admin user settings are bookkeeping' => ['usermeta', ['meta_key' => 'wp_user-settings-time'], RowKinds::BOOKKEEPING],
            'a user field follows live' => ['usermeta', ['meta_key' => 'first_name'], RowKinds::CONTENT],
        ];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('rows')]
    public function test_kind_of_a_row(string $table, array $row, string $kind): void
    {
        $this->assertSame($kind, RowKinds::of($table, $row));
    }

    public function test_post_meta_takes_the_kind_of_its_post(): void
    {
        $find = function (string $table, array $where) {
            $this->assertSame('posts', $table);
            return match ($where['ID']) {
                7 => ['post_type' => 'page', 'post_status' => 'publish'],
                8 => ['post_type' => 'wp_navigation', 'post_status' => 'publish'],
                default => null,
            };
        };
        $this->assertSame(RowKinds::EDITORIAL, RowKinds::of('postmeta', ['post_id' => 7, 'meta_key' => 'rank_math_title'], $find));
        $this->assertSame(RowKinds::STRUCTURE, RowKinds::of('postmeta', ['post_id' => 8, 'meta_key' => 'x'], $find));
        $this->assertSame(RowKinds::CONTENT, RowKinds::of('postmeta', ['post_id' => 99, 'meta_key' => 'x'], $find), 'a post that is gone follows live');
    }

    public function test_terms_and_relationships_take_the_kind_of_their_taxonomy(): void
    {
        $find = fn (string $table, array $where) => ($where['term_id'] ?? $where['term_taxonomy_id'] ?? 0) === 4 ? ['taxonomy' => 'nav_menu'] : ['taxonomy' => 'category'];
        $this->assertSame(RowKinds::STRUCTURE, RowKinds::of('terms', ['term_id' => 4, 'name' => 'Main'], $find));
        $this->assertSame(RowKinds::CONTENT, RowKinds::of('terms', ['term_id' => 5, 'name' => 'News'], $find));
        $this->assertSame(RowKinds::STRUCTURE, RowKinds::of('term_relationships', ['object_id' => 10, 'term_taxonomy_id' => 4], $find));
        $this->assertSame(RowKinds::CONTENT, RowKinds::of('termmeta', ['term_id' => 5, 'meta_key' => 'x'], $find));
    }

    public function test_a_filter_can_change_a_rows_kind(): void
    {
        $seen = [];
        Functions\when('apply_filters')->alias(function ($hook, $value, ...$args) use (&$seen) {
            if ($hook !== 'anypress_branches_row_kind') {
                return $value;
            }
            $seen = [$value, ...$args];
            return RowKinds::EDITORIAL;
        });
        $this->assertSame(RowKinds::EDITORIAL, RowKinds::of('acme_landing_pages', ['id' => 1]));
        $this->assertSame([RowKinds::CONTENT, 'acme_landing_pages', ['id' => 1]], $seen);
    }

    public function test_a_filter_can_make_a_whole_table_bookkeeping(): void
    {
        Functions\when('apply_filters')->alias(fn ($hook, $value) => $hook === 'anypress_branches_bookkeeping_tables' ? ['acme_cache'] : $value);
        $this->assertSame(RowKinds::BOOKKEEPING, RowKinds::of('acme_cache', ['id' => 1]));
        $this->assertTrue(RowKinds::known('acme_cache'));
    }

    public function test_a_filter_can_add_editorial_post_types(): void
    {
        Functions\when('apply_filters')->alias(fn ($hook, $value) => $hook === 'anypress_branches_editorial_post_types' ? [...$value, 'landing_page'] : $value);
        $this->assertSame(RowKinds::EDITORIAL, RowKinds::of('posts', ['post_type' => 'landing_page', 'post_status' => 'publish']));
    }

    public function test_an_unknown_kind_from_a_filter_falls_back_to_content(): void
    {
        Functions\when('apply_filters')->alias(fn ($hook, $value) => $hook === 'anypress_branches_row_kind' ? 'whatever' : $value);
        $this->assertSame(RowKinds::CONTENT, RowKinds::of('fct_coupons', ['id' => 1]));
    }

    public function test_unprefixed(): void
    {
        $this->assertSame('fct_orders', RowKinds::unprefixed('wp_fct_orders', 'wp_'));
        $this->assertSame('posts', RowKinds::unprefixed('posts', 'wp_'));
    }
}
