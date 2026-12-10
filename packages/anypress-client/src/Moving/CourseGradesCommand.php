<?php

namespace AnyPressClient\Moving;

use WP_CLI;

/**
 * `wp anypress course grades`: the course grades CSV (see CourseGrades).
 */
class CourseGradesCommand
{
    private CourseImport $import;

    public function __construct(CourseImport $import)
    {
        $this->import = $import;
    }

    /**
     * Prints quiz scores and assignment submissions from a course plugin's own data as CSV, one row per quiz attempt
     * or submission. FluentCommunity has no place for them; the course switch leaves this data as it is.
     *
     * ## OPTIONS
     *
     * [--from=<plugin>]
     * : tutor, lifterlms or learndash, when more than one is here.
     *
     * ## EXAMPLES
     *
     *     wp anypress course grades --from=tutor > grades.csv
     *
     * @param array $args       Positional arguments (none).
     * @param array $assoc_args --from.
     */
    public function __invoke(array $args, array $assoc_args): void
    {
        $grades = $this->import->grades(sanitize_key((string) ($assoc_args['from'] ?? '')));
        if (is_wp_error($grades)) {
            WP_CLI::error($grades->get_error_message());
        }
        WP_CLI::line(rtrim($grades['csv'], "\r\n"));
    }
}
