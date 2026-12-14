<?php

namespace Tests\Unit\Moving;

use AnyPressClient\Moving\CourseBuyers;
use AnyPressClient\Moving\CourseImport;
use Brain\Monkey;
use Tests\Unit\TestCase;

class CourseBuyersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\Functions\when('__')->returnArg();
        Monkey\Functions\when('_n')->alias(fn ($one, $many, $n) => $n === 1 ? $one : $many);
        Monkey\Functions\when('esc_html__')->returnArg();
        // Users 1 to 3 exist; user 9's account is gone.
        Monkey\Functions\when('get_userdata')->alias(fn ($id) => $id < 9 ? (object) ['ID' => $id] : false);
    }

    private static function order(int $user, int $total, int $refunded, array $courses): array
    {
        return ['user_id' => $user, 'total' => $total, 'refunded' => $refunded, 'items' => array_map(fn ($course) => ['course' => $course], $courses)];
    }

    public function test_buyers_are_those_who_kept_a_course_that_came_across(): void
    {
        $sales = ['orders' => [
            self::order(1, 4900, 0, [10]),
            self::order(2, 3900, 1000, [10, 11]),
            self::order(3, 4900, 4900, [10]),
            self::order(9, 4900, 0, [10]),
            self::order(1, 4900, 0, [10, 12]),
        ]];
        // Course 12 didn't come across; user 3 got everything back; user 9 is gone; user 1's two orders count once.
        $this->assertSame([1 => [10], 2 => [10, 11]], CourseBuyers::buyers($sales, [10 => [], 11 => []]));
    }

    public function test_the_check_says_to_turn_fluentcrm_on_when_it_is_off(): void
    {
        $warnings = CourseBuyers::warnings(['orders' => [self::order(1, 100, 0, [10])]], [10 => []]);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Turn FluentCRM on', $warnings[0]);
        $this->assertSame([], CourseBuyers::warnings(['orders' => [self::order(1, 100, 100, [10])]], [10 => []]));
    }

    public function test_undo_with_fluentcrm_off_refuses_when_it_added_something(): void
    {
        $this->assertFalse(CourseBuyers::fluentcrm_active());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Turn FluentCRM on');
        CourseBuyers::remove(['tags' => [], 'contacts' => [], 'tagged' => [5 => [3]]], true);
    }

    public function test_undo_with_fluentcrm_off_and_nothing_added_removes_nothing(): void
    {
        $this->assertSame(['contacts' => 0, 'tags' => 0], CourseBuyers::remove(['tags' => [], 'contacts' => [], 'tagged' => []], false));
    }

    public function test_only_real_site_times_are_written(): void
    {
        $this->assertTrue(CourseImport::is_time('2026-03-01 10:05:00'));
        foreach (['', '0000-00-00 00:00:00', '2026-03-01', '1709287500', null, 1709287500] as $bad) {
            $this->assertFalse(CourseImport::is_time($bad), var_export($bad, true));
        }
    }
}
