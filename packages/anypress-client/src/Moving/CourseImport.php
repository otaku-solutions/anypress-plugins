<?php

namespace AnyPressClient\Moving;

use WP_REST_Request;

/**
 * Courses from LearnDash, Tutor LMS or LifterLMS into FluentCommunity courses: each course with its outline, its
 * students and how far each student got.
 *
 * FluentCommunity has no importer of its own for these, so this builds the courses through FluentCommunity's own
 * course admin routes (the ones behind its course editor): a course, its sections, its lessons, then its students.
 * Lesson progress comes across as FluentCommunity records it (its Reaction and Activity models), without the
 * "lesson completed" hooks, so old progress doesn't start automations or award anything again.
 *
 * The course plugin doesn't need to be active: a store of the community site type turns it off, and each source (see
 * CourseSource) reads what its plugin leaves in WordPress directly. Courses already in FluentCommunity are left
 * alone, and undo removes only the courses this added.
 *
 * Where the course plugin sold its courses through a checkout of its own and FluentCart is active, its paid orders
 * come into FluentCart too (CourseSales), so FluentCart's reports carry on from the move.
 */
class CourseImport extends NativeImport
{
    private const ROUTE = '/fluent-community/v2/admin/courses';
    /** Each source's plain name, for order notes and warnings (its name() also says when it is switched off). */
    private const LABELS = ['learndash' => 'LearnDash', 'tutor' => 'Tutor LMS', 'lifterlms' => 'LifterLMS'];

    /** @var CourseSource[] slug => source. */
    private array $readers;

    public function __construct()
    {
        $this->readers = ['learndash' => new LearnDashCourses(), 'tutor' => new TutorCourses(), 'lifterlms' => new LifterCourses()];
    }

    public function key(): string
    {
        return 'course';
    }

    public function target_name(): string
    {
        return 'FluentCommunity';
    }

    protected function target_file(): string
    {
        return 'fluent-community/fluent-community.php';
    }

    protected function target_version(): string
    {
        return defined('FLUENT_COMMUNITY_PLUGIN_VERSION') && class_exists('\FluentCommunity\Modules\Course\Model\Course') ? (string) FLUENT_COMMUNITY_PLUGIN_VERSION : '';
    }

    public function source_choices(): array
    {
        $choices = [];
        foreach ($this->readers as $slug => $reader) {
            if ($reader->found()) {
                $choices[$slug] = $reader->name();
            }
        }

        return $choices;
    }

    protected function sources(): array
    {
        $out = [];
        foreach ($this->readers as $slug => $reader) {
            $found = $reader->found();
            $counts = [];
            if ($found) {
                $counts = array_fill_keys(['courses', 'sections', 'lessons', 'students', 'completed_lessons', 'completed_courses'], 0);
                foreach ($reader->courses() as $course) {
                    $counts['courses']++;
                    $counts['sections'] += count($course['sections']);
                    foreach ($course['sections'] as $section) {
                        $counts['lessons'] += count($section['lessons']);
                    }
                    $counts['students'] += count($course['students']);
                    $counts['completed_lessons'] += array_sum(array_map('count', $course['completed']));
                    $counts['completed_courses'] += count($course['finished']);
                }
                $counts += $reader->extra_counts();
                $sales = $reader->sales();
                if ($sales['orders'] || $sales['left']) {
                    $counts += CourseSales::counts($sales);
                }
            }
            $out[$slug] = ['name' => $reader->name(), 'found' => $found, 'counts' => $counts];
        }

        return $out;
    }

    protected function target_counts(): array
    {
        $courses = self::rows('fcom_spaces', "type = 'course'");

        return CourseSales::target_counts() + [
            'courses' => self::count('fcom_spaces', "type = 'course'"),
            'sections' => self::count('fcom_posts', "type = 'course_section'"),
            'lessons' => self::count('fcom_posts', "type = 'course_lesson'"),
            'students' => $courses ? (int) self::rows('fcom_space_user', "role = 'student'")->whereIn('space_id', $courses->pluck('id')->all() ?: [0])->count() : 0,
            'completed_lessons' => self::count('fcom_post_reactions', "object_type = 'lesson_completed' AND type = 'completed'"),
            'completed_courses' => self::count('fcom_user_activities', "action_name = 'course_completed'"),
        ];
    }

    protected function target_blocker(array $counts): string
    {
        if (class_exists('\FluentCommunity\App\Services\Helper') && !\FluentCommunity\App\Services\Helper::isFeatureEnabled('course_module')) {
            return __('Courses are turned off in FluentCommunity. Turn on Courses in FluentCommunity\'s settings (Features), then run this again.', 'anypress-client');
        }

        return '';
    }

    protected function target_warnings(): array
    {
        $sales = [];
        foreach ($this->readers as $slug => $reader) {
            if ($reader->found()) {
                $sales = array_merge($sales, CourseSales::warnings($reader->sales(), self::LABELS[$slug]), CourseBuyers::warnings($reader->sales(), $reader->courses()));
            }
        }

        return array_merge($sales, [
            __('Students are enrolled the way FluentCommunity enrols them, so an automation set to start when someone joins a course (in FluentCRM or AutomatorWP) starts for each of them. Pause such automations first if they shouldn\'t.', 'anypress-client'),
        ]);
    }

    protected function compare_keys(): array
    {
        $keys = ['courses', 'sections', 'lessons', 'students', 'completed_lessons', 'completed_courses'];
        if (CourseSales::fluentcart_active()) {
            // Orders and revenue (paid less refunded, in cents) as FluentCart counts them.
            array_push($keys, 'orders', 'revenue_cents');
        }

        return array_combine($keys, $keys);
    }

    protected function import(string $source, array $before): array
    {
        $state = array_merge($this->state(), ['courses' => [], 'profiles_before' => self::profile_ids(), 'skipped' => 0]);
        update_option($this->option(), $state, false);
        $skipped = 0;
        $moved = [];
        foreach ($this->readers[$source]->courses() as $source_id => $course) {
            $made = self::call('POST', '', [
                'title' => $course['title'],
                'description' => $course['description'],
                'privacy' => $course['privacy'],
                'course_type' => 'self_paced',
                'status' => $course['status'],
                'settings' => ['course_details' => $course['details']],
            ]);
            $course_id = (int) ($made['course']['id'] ?? 0);
            if (!$course_id) {
                throw new \RuntimeException(sprintf('FluentCommunity made no course for "%s".', esc_html($course['title'])));
            }
            // Recorded at once, so undo finds the course even if a later step stops the run.
            $state['courses'][$source_id] = $course_id;
            update_option($this->option(), $state, false);
            $moved[$source_id] = ['id' => $course_id, 'price' => $this->readers[$source]->price((int) $source_id)] + array_intersect_key($course, array_flip(['title', 'description', 'privacy', 'status']));

            $lessons = self::build_outline($course_id, $course['sections']);
            // Students after the lessons, so publishing a lesson notifies nobody.
            foreach ($course['students'] as $user_id) {
                if (!self::call('POST', "/{$course_id}/students", ['user_id' => $user_id], false)) {
                    $skipped++;
                }
            }
            $dates = (array) ($course['dates'] ?? []);
            self::date_enrolments($course_id, (array) ($dates['enrolled'] ?? []));
            self::restore_progress($course_id, $lessons, $course['completed'], $course['finished'], $dates);
        }
        $state['skipped'] = $skipped;
        $sales = $this->readers[$source]->sales();
        $save = function () use (&$state) {
            update_option($this->option(), $state, false);
        };
        if ($sales['orders'] && CourseSales::fluentcart_active()) {
            CourseSales::carry($sales, $moved, self::LABELS[$source], $state, $save);
            /* translators: 1: a number of orders, 2: a number of products. */
            $state['fixed'][] = sprintf(__('%1$d past orders are in FluentCart, with %2$d course products linked to their courses.', 'anypress-client'), count($state['sales']['orders']), count(array_filter($state['sales']['products'], fn ($product) => !empty($product['paywall']))));
            if ($state['sales']['no_buyer']) {
                /* translators: %d: a number of orders. */
                $state['fixed'][] = sprintf(_n('%d paid order stayed behind because its buyer\'s account no longer exists.', '%d paid orders stayed behind because their buyers\' accounts no longer exist.', (int) $state['sales']['no_buyer'], 'anypress-client'), (int) $state['sales']['no_buyer']);
            }
        }

        $buyers = CourseBuyers::buyers($sales, $moved);
        if ($buyers && CourseBuyers::fluentcrm_active()) {
            $tagged = CourseBuyers::tag($buyers, array_map(fn ($course) => (string) $course['title'], $moved), $state, $save);
            /* translators: %d: a number of buyers. */
            $state['fixed'][] = sprintf(_n('%d buyer is tagged with the course they bought in FluentCRM.', '%d buyers are tagged with the courses they bought in FluentCRM.', count($tagged), 'anypress-client'), count($tagged));
            $skipped = array_diff(array_map('intval', array_keys($buyers)), $tagged);
            if ($skipped) {
                /* translators: %s: a list of user ids. */
                $state['fixed'][] = sprintf(__('These buyers weren\'t tagged because FluentCRM couldn\'t make a contact for them (their account has no email address, or it no longer exists): user %s.', 'anypress-client'), implode(', ', $skipped));
            }
        }

        return $state;
    }

    /**
     * Makes the course's sections and lessons, in order.
     *
     * @return array Source lesson id => FluentCommunity lesson id.
     */
    public static function build_outline(int $course_id, array $sections): array
    {
        $lessons = [];
        foreach ($sections as $section) {
            $made = self::call('POST', "/{$course_id}/sections", ['title' => $section['title']]);
            $section_id = (int) ($made['section']['id'] ?? 0);
            foreach ($section['lessons'] as $step) {
                $made = self::call('POST', "/{$course_id}/lessons", ['title' => $step['title'], 'section_id' => $section_id]);
                $lesson_id = (int) ($made['lesson']['id'] ?? 0);
                $meta = ['enable_comments' => 'yes'];
                if ($step['image']) {
                    $meta['featured_image_id'] = $step['image'];
                }
                self::call('PUT', "/{$course_id}/lessons/{$lesson_id}", ['lesson' => [
                    'title' => $step['title'],
                    'parent_id' => $section_id,
                    'status' => $step['status'],
                    'message' => $step['body'],
                    'meta' => $meta,
                ]]);
                $lessons[$step['post']] = $lesson_id;
            }
        }

        return $lessons;
    }

    /**
     * Each student's enrolment dated when they enrolled in the source, as FluentCommunity's own LearnDash migration
     * dates it (created_at, site time), so its student list, Insights and drip schedule count from then.
     *
     * @param array $enrolled User id => site time.
     */
    private static function date_enrolments(int $course_id, array $enrolled): void
    {
        foreach ($enrolled as $user_id => $when) {
            if (self::is_time($when)) {
                \FluentCommunity\App\Models\SpaceUserPivot::where('space_id', $course_id)->where('user_id', (int) $user_id)->update(['created_at' => $when]);
            }
        }
    }

    /**
     * Lessons each student finished, and courses they completed, recorded as FluentCommunity records them, dated when
     * the source says they happened (the time of the move where it kept no date).
     *
     * @param array $lessons   Source lesson id => FluentCommunity lesson id.
     * @param array $completed User id => source lesson ids they finished.
     * @param array $finished  User ids who completed the course.
     * @param array $dates     The source's 'dates' (see CourseSource).
     */
    private static function restore_progress(int $course_id, array $lessons, array $completed, array $finished, array $dates = []): void
    {
        foreach ($completed as $user_id => $steps) {
            foreach ($steps as $step) {
                if (isset($lessons[$step])) {
                    $reaction = new \FluentCommunity\App\Models\Reaction();
                    $reaction->fill([
                        'user_id' => $user_id,
                        'object_id' => $lessons[$step],
                        'object_type' => 'lesson_completed',
                        'parent_id' => $course_id,
                        'type' => 'completed',
                    ]);
                    $when = $dates['lessons'][$user_id][$step] ?? '';
                    if (self::is_time($when)) {
                        $reaction->created_at = $when;
                        $reaction->updated_at = $when;
                    }
                    $reaction->save();
                }
            }
        }
        foreach ($finished as $user_id) {
            $activity = new \FluentCommunity\App\Models\Activity();
            $activity->fill(['feed_id' => $course_id, 'user_id' => $user_id, 'action_name' => 'course_completed']);
            $when = $dates['finished'][$user_id] ?? '';
            if (self::is_time($when)) {
                $activity->created_at = $when;
                $activity->updated_at = $when;
            }
            $activity->save();
        }
    }

    /** Whether this is a site time a source gave ('Y-m-d H:i:s', not a zero date). */
    public static function is_time($when): bool
    {
        return is_string($when) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $when) === 1 && !str_starts_with($when, '0000');
    }

    /**
     * Calls one of FluentCommunity's course admin routes as the signed-in administrator.
     *
     * @param bool $must Throw when the route refuses; otherwise return [] for it.
     */
    public static function call(string $method, string $path, array $body = [], bool $must = true): array
    {
        $request = new WP_REST_Request($method, self::ROUTE . $path);
        if ($body) {
            $request->set_body_params($body);
        }
        $response = rest_do_request($request);
        $data = (array) rest_get_server()->response_to_data($response, false);
        if ($response->is_error()) {
            if (!$must) {
                return [];
            }
            throw new \RuntimeException(sprintf('FluentCommunity refused %s %s: %s', esc_html($method), esc_html($path !== '' ? $path : '/'), esc_html((string) wp_json_encode($data))));
        }

        return json_decode((string) wp_json_encode($data), true) ?: ['ok' => true];
    }

    protected function remove(array $state, bool $dry_run): array
    {
        $removed = array_fill_keys(['courses', 'sections', 'lessons', 'students', 'completed_lessons', 'completed_courses'], 0);
        if (isset($state['crm'])) {
            // Refuses (before anything changes) when FluentCRM is off and something was added there.
            CourseBuyers::remove((array) $state['crm'], true);
        }
        if (isset($state['sales'])) {
            $removed += CourseSales::remove((array) $state['sales'], $dry_run);
        }
        if (isset($state['crm'])) {
            $removed += CourseBuyers::remove((array) $state['crm'], $dry_run);
        }
        foreach (array_map('intval', (array) ($state['courses'] ?? [])) as $course_id) {
            if (!self::count('fcom_spaces', "id = %d AND type = 'course'", [$course_id])) {
                continue;
            }
            $removed['courses']++;
            $removed['sections'] += self::count('fcom_posts', "space_id = %d AND type = 'course_section'", [$course_id]);
            $removed['lessons'] += self::count('fcom_posts', "space_id = %d AND type = 'course_lesson'", [$course_id]);
            $removed['students'] += self::count('fcom_space_user', "space_id = %d AND role = 'student'", [$course_id]);
            $removed['completed_lessons'] += self::count('fcom_post_reactions', "parent_id = %d AND object_type = 'lesson_completed'", [$course_id]);
            $removed['completed_courses'] += self::count('fcom_user_activities', "feed_id = %d AND action_name = 'course_completed'", [$course_id]);
            if ($dry_run) {
                continue;
            }
            // Progress first (FluentCommunity's course delete leaves it), then the course with its outline and students.
            self::rows('fcom_post_reactions', "parent_id = %d AND object_type = 'lesson_completed'", [$course_id])->delete();
            self::rows('fcom_user_activities', "feed_id = %d AND action_name = 'course_completed'", [$course_id])->delete();
            self::call('DELETE', "/{$course_id}");
        }
        // Profiles FluentCommunity made for the enrolled students; ones that were there before stay.
        if (isset($state['profiles_before'])) {
            $made = array_diff(self::profile_ids(), array_map('intval', (array) $state['profiles_before']));
            $removed['profiles'] = self::delete_in('fcom_xprofile', 'user_id', $made, $dry_run);
        }

        return $removed;
    }

    /** Course plugins on this website with their names: slug => name. */
    public function found_sources(): array
    {
        return array_map(fn ($reader) => self::LABELS[array_search($reader, $this->readers, true)], array_filter($this->readers, fn ($reader) => $reader->found()));
    }

    /** Course plugins here whose grades can be read (Tutor LMS and LifterLMS; LearnDash's aren't read yet). */
    public function grades_sources(): array
    {
        return array_diff_key($this->found_sources(), ['learndash' => true]);
    }

    /**
     * The grades CSV (see CourseGrades) from one course plugin: the one named, or the only one here.
     *
     * @return array{source: string, rows: int, csv: string}|\WP_Error
     */
    public function grades(string $from = '')
    {
        $found = array_keys($this->grades_sources());
        if ($from === '' && count($found) === 1) {
            $from = $found[0];
        }
        if (!in_array($from, $found, true)) {
            /* translators: %s: the list of sources. */
            return new \WP_Error('anypress_grades_source', sprintf(__('Pick one course plugin with "from": %s.', 'anypress-client'), $found ? implode(', ', $found) : __('none is on this website', 'anypress-client')), ['status' => 400]);
        }
        $rows = $this->readers[$from]->grades();

        return ['source' => $from, 'rows' => count($rows), 'csv' => CourseGrades::csv($rows)];
    }

    protected function lost(string $source): array
    {
        return isset($this->readers[$source]) ? $this->readers[$source]->lost() : [];
    }
}
