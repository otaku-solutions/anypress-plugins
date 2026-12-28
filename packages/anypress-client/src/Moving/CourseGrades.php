<?php

namespace AnyPressClient\Moving;

/**
 * The course switch's grades CSV: quiz scores and assignment submissions from the course plugin's own data, which
 * FluentCommunity has no place for (quiz results are FluentCommunity Pro's; it has no assignments). It is built from
 * the source's data each time it is asked for, so nothing holding students' answers is written to the site.
 */
class CourseGrades
{
    public const COLUMNS = ['Course', 'Student', 'Email', 'Type', 'Item', 'Date', 'Score', 'Result', 'Submission'];

    /**
     * The rows as CSV text, a header first. Cells a spreadsheet would read as a formula start with an apostrophe.
     *
     * @param array $rows CourseSource::grades() rows.
     */
    public static function csv(array $rows): string
    {
        $lines = [self::line(self::COLUMNS)];
        foreach ($rows as $row) {
            $user = get_userdata((int) $row['user_id']);
            $lines[] = self::line([
                $row['course'],
                $user ? $user->display_name : '#' . (int) $row['user_id'],
                $user ? $user->user_email : '',
                $row['type'],
                $row['item'],
                $row['date'],
                $row['score'],
                $row['result'],
                $row['answer'],
            ]);
        }

        return implode("\r\n", $lines) . "\r\n";
    }

    private static function line(array $cells): string
    {
        return implode(',', array_map(function ($cell) {
            $cell = (string) $cell;
            if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $cell = "'" . $cell;
            }

            return '"' . str_replace('"', '""', $cell) . '"';
        }, $cells));
    }
}
