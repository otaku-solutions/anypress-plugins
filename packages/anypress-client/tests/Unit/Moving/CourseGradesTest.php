<?php

namespace Tests\Unit\Moving;

use AnyPressClient\Moving\CourseGrades;
use Brain\Monkey;
use Tests\Unit\TestCase;

class CourseGradesTest extends TestCase
{
    public function test_rows_become_quoted_csv_with_the_student_and_no_formulas(): void
    {
        Monkey\Functions\when('get_userdata')->alias(fn ($id) => $id === 2 ? (object) ['display_name' => 'Ana "A"', 'user_email' => 'ana@example.com'] : false);
        $csv = CourseGrades::csv([
            ['course' => 'Bread', 'user_id' => 2, 'type' => 'assignment', 'item' => 'Log', 'date' => '2026-03-05 11:00:00', 'score' => '', 'result' => 'submitted', 'answer' => "=HYPERLINK(\"x\")\nline two"],
            ['course' => 'Bread', 'user_id' => 9, 'type' => 'quiz', 'item' => '-Quiz', 'date' => '2026-03-06 10:00:00', 'score' => '8 / 10', 'result' => 'pass', 'answer' => ''],
        ]);
        $this->assertSame(
            '"Course","Student","Email","Type","Item","Date","Score","Result","Submission"' . "\r\n"
            . '"Bread","Ana ""A""","ana@example.com","assignment","Log","2026-03-05 11:00:00","","submitted","\'=HYPERLINK(""x"")' . "\nline two\"\r\n"
            . '"Bread","#9","","quiz","\'-Quiz","2026-03-06 10:00:00","8 / 10","pass",""' . "\r\n",
            $csv
        );
    }

    public function test_no_rows_is_just_the_header(): void
    {
        $this->assertSame('"Course","Student","Email","Type","Item","Date","Score","Result","Submission"' . "\r\n", CourseGrades::csv([]));
    }
}
