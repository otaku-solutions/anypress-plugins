<?php

namespace Tests\Unit\Moving;

use AnyPressClient\Moving\CourseSales;
use AnyPressClient\Moving\LifterCourses;
use Brain\Monkey;
use Tests\Unit\TestCase;

class CourseSalesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\Functions\when('__')->returnArg();
        Monkey\Functions\when('esc_html__')->returnArg();
        Monkey\Functions\when('esc_html')->returnArg();
    }

    public function test_undo_with_fluentcart_off_refuses_when_it_made_sales(): void
    {
        $this->assertFalse(CourseSales::fluentcart_active());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('FluentCart is off');
        CourseSales::remove(['orders' => [7], 'customers' => [], 'products' => []], false);
    }

    public function test_undo_with_fluentcart_off_and_no_sales_removes_nothing(): void
    {
        $this->assertSame(['orders' => 0, 'customers' => 0, 'products' => 0], CourseSales::remove([], false));
    }

    public function test_revenue_counts_only_sales_in_the_store_currency(): void
    {
        // With FluentCart off the store has no currency: only sales without a currency of their own add up.
        $sales = ['currency' => '', 'left' => 2, 'orders' => [
            ['total' => 4900, 'refunded' => 900],
            ['total' => 3900, 'refunded' => 0, 'currency' => 'eur'],
        ]];
        $this->assertSame(['orders' => 2, 'revenue_cents' => 4000, 'orders_left' => 2], CourseSales::counts($sales));
    }

    public function test_the_check_says_to_turn_fluentcart_on_when_it_is_off(): void
    {
        $warnings = CourseSales::warnings(['currency' => 'USD', 'left' => 0, 'orders' => [['total' => 100, 'refunded' => 0]]], 'Tutor LMS');
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Turn FluentCart on', $warnings[0]);
        $this->assertSame([], CourseSales::warnings(['currency' => '', 'left' => 0, 'orders' => []], 'Tutor LMS'));
    }

    /**
     * @param array<string, string> $meta
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sales')]
    public function test_lifterlms_price_uses_the_sale_price_only_inside_its_dates(array $meta, int $cents): void
    {
        $now = strtotime('2026-06-15 12:00:00');
        Monkey\Functions\when('current_time')->justReturn($now);
        Monkey\Functions\when('get_posts')->justReturn([10]);
        Monkey\Functions\when('get_post_meta')->alias(fn ($id, $key) => ($meta + ['_llms_price' => '49', '_llms_sale_price' => '29', '_llms_on_sale' => 'yes'])[$key] ?? '');
        $this->assertSame($cents, (new LifterCourses())->price(3));
    }

    public static function sales(): array
    {
        return [
            'on sale, no dates' => [[], 2900],
            'switched off' => [['_llms_on_sale' => 'no'], 4900],
            'inside its dates' => [['_llms_sale_start' => '2026-06-01', '_llms_sale_end' => '2026-06-30'], 2900],
            'ends today, still on' => [['_llms_sale_end' => '2026-06-15'], 2900],
            'ended' => [['_llms_sale_start' => '2026-05-01', '_llms_sale_end' => '2026-05-31'], 4900],
            'not started' => [['_llms_sale_start' => '2026-07-01'], 4900],
            'end unreadable' => [['_llms_sale_end' => 'not a date'], 4900],
            'payment plan only' => [['_llms_frequency' => '1'], 0],
            'free plan' => [['_llms_is_free' => 'yes'], 0],
        ];
    }
}
