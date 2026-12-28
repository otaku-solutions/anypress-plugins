<?php

namespace AnyPressClient\Moving;

/**
 * LifterLMS courses, read from what LifterLMS keeps in WordPress: courses, sections, lessons and quizzes as posts (a
 * section points at its course and a lesson at its section through post meta, each with its place in _llms_order), and
 * enrolments and progress in its own lifterlms_user_postmeta table, where the newest row for a user and a post counts.
 *
 * The outline maps one to one: each LifterLMS section becomes a section and its lessons that section's lessons.
 *
 * Sales: each order is an llms_order post (the course in _llms_product_id) and each payment an llms_transaction post
 * pointing at it through _llms_order_id, with its refunds in _llms_refund_data. One-time orders for a course come
 * across; payment plans and membership orders stay in LifterLMS.
 */
class LifterCourses extends CourseSource
{
    public function name(): string
    {
        return defined('LLMS_VERSION') ? 'LifterLMS' : __('LifterLMS (switched off, its courses are still here)', 'anypress-client');
    }

    public function found(): bool
    {
        // "course" is also another plugin's post type; LifterLMS's own table tells them apart.
        return self::has_table('lifterlms_user_postmeta') && self::count_posts('course') > 0;
    }

    public function extra_counts(): array
    {
        // Assignments are the LifterLMS Assignments add-on's llms_assignment posts.
        return ['quizzes' => self::count_posts('llms_quiz'), 'assignments' => self::count_posts('llms_assignment'), 'memberships' => self::count_posts('llms_membership')];
    }

    public function lost(): array
    {
        return [
            __('Quizzes, assignments (the LifterLMS Assignments add-on), certificates and achievements: the lessons around them come across, and they have to be made again. Quiz scores stay in LifterLMS\'s data and can be downloaded as a CSV (course grades).', 'anypress-client'),
            __('Payment plans and memberships. Students enrolled through a membership come across only where LifterLMS enrolled them in the course itself. One-time course orders come into FluentCart when it is active; payment plan and membership orders stay in LifterLMS.', 'anypress-client'),
            __('Drip schedules, prerequisites and course tracks.', 'anypress-client'),
            __('LifterLMS shortcodes and blocks inside lessons: check the lessons that used them.', 'anypress-client'),
        ];
    }

    public function grades(): array
    {
        $rows = [];
        if (!self::has_table('lifterlms_quiz_attempts')) {
            return $rows;
        }
        $courses = $this->courses();
        global $wpdb;
        // Finished attempts only; LifterLMS keeps the grade as a percentage.
        $attempts = $wpdb->get_results($wpdb->prepare('SELECT student_id, quiz_id, lesson_id, end_date, status, grade FROM %i WHERE end_date IS NOT NULL ORDER BY end_date, id', $wpdb->prefix . 'lifterlms_quiz_attempts')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LifterLMS's own table, read with LifterLMS off (see CourseSource::has_table()).
        foreach ((array) $attempts as $attempt) {
            $course = (int) get_post_meta((int) $attempt->lesson_id, '_llms_parent_course', true);
            if (!isset($courses[$course])) {
                continue;
            }
            $rows[] = [
                'course' => $courses[$course]['title'], 'user_id' => (int) $attempt->student_id, 'type' => 'quiz',
                'item' => (string) get_the_title((int) $attempt->quiz_id), 'date' => (string) $attempt->end_date,
                'score' => $attempt->grade === null ? '' : round((float) $attempt->grade, 2) . '%', 'result' => (string) $attempt->status, 'answer' => '',
            ];
        }

        return $rows;
    }

    public function price(int $course): int
    {
        $prices = [];
        foreach (self::plans($course) as $plan) {
            if (get_post_meta($plan, '_llms_is_free', true) === 'yes' || (int) get_post_meta($plan, '_llms_frequency', true) > 0) {
                continue;
            }
            $sale = self::on_sale($plan) ? (float) get_post_meta($plan, '_llms_sale_price', true) : 0.0;
            $prices[] = self::cents($sale > 0 ? $sale : get_post_meta($plan, '_llms_price', true));
        }

        return $prices ? min($prices) : 0;
    }

    public function sales(): array
    {
        $out = ['currency' => strtoupper((string) get_option('lifterlms_currency', 'USD')), 'left' => 0, 'orders' => []];
        $courses = array_flip(array_map(fn ($post) => (int) $post->ID, self::course_posts('course')));
        $orders = self::with_status('llms_order', ['llms-completed', 'llms-refunded', 'llms-active', 'llms-on-hold', 'llms-expired', 'llms-pending-cancel', 'llms-cancelled'], []);
        foreach ($orders as $order) {
            $id = (int) $order->ID;
            $txns = self::transactions($id);
            if (!$txns) {
                continue;
            }
            $course = (int) get_post_meta($id, '_llms_product_id', true);
            if (!isset($courses[$course]) || get_post_meta($id, '_llms_order_type', true) !== 'single') {
                $out['left']++;
                continue;
            }
            $total = array_sum(array_map(fn ($txn) => self::cents(get_post_meta($txn->ID, '_llms_amount', true)), $txns));
            $refunds = [];
            foreach ($txns as $txn) {
                foreach ((array) maybe_unserialize(get_post_meta($txn->ID, '_llms_refund_data', true)) as $refund) {
                    $refund = (array) $refund;
                    if ((float) ($refund['amount'] ?? 0) > 0) {
                        $date = (string) ($refund['date'] ?? '');
                        $refunds[] = ['amount' => self::cents($refund['amount']), 'date' => $date !== '' ? get_gmt_from_date($date) : $txn->post_date_gmt, 'reason' => ''];
                    }
                }
            }
            $original = self::cents(get_post_meta($id, '_llms_original_total', true));
            $method = sanitize_key((string) get_post_meta($id, '_llms_payment_gateway', true));
            $out['orders'][] = [
                'id' => $id,
                'currency' => strtoupper((string) get_post_meta($id, '_llms_currency', true)),
                'user_id' => (int) get_post_meta($id, '_llms_user_id', true),
                'date' => (string) $txns[0]->post_date_gmt,
                'method' => in_array($method, ['stripe', 'paypal'], true) ? $method : 'offline_payment',
                'method_title' => $method !== '' ? ucwords(str_replace(['-', '_'], ' ', $method)) : __('Offline payment', 'anypress-client'),
                'transaction' => (string) get_post_meta($txns[0]->ID, '_llms_gateway_transaction_id', true),
                'subtotal' => max($original, $total),
                'discount' => max(0, $original - $total),
                'tax' => 0,
                'total' => $total,
                'refunded' => min($total, array_sum(array_column($refunds, 'amount'))),
                'refunds' => $refunds,
                'items' => [['course' => $course, 'title' => (string) get_the_title($course), 'price' => max($original, $total), 'total' => $total]],
            ];
        }

        return $out;
    }

    /** Whether the plan's sale is on now: switched on, and inside its start and end dates when it has them. */
    private static function on_sale(int $plan): bool
    {
        if (get_post_meta($plan, '_llms_on_sale', true) !== 'yes') {
            return false;
        }
        // LifterLMS's own rule (LLMS_Access_Plan::is_on_sale()): from midnight on the start day to the end of the end
        // day, in the site's time; a start it can't read counts as none, an end it can't read means no sale.
        $now = (int) current_time('timestamp');
        $start = (string) get_post_meta($plan, '_llms_sale_start', true);
        $end = (string) get_post_meta($plan, '_llms_sale_end', true);
        $start = $start !== '' ? strtotime($start) : false;
        $end = $end !== '' ? strtotime($end) : null;
        if ($end === false) {
            return false;
        }
        $start = $start ? strtotime('midnight', $start) : 0;
        $end = $end ? strtotime('tomorrow', $end) : 0;

        return (!$start || $now > $start) && (!$end || $now < $end);
    }

    /** The order's payments that went through (paid or later refunded), oldest first. */
    private static function transactions(int $order): array
    {
        return self::with_status('llms_transaction', ['llms-txn-succeeded', 'llms-txn-refunded'], [['key' => '_llms_order_id', 'value' => $order]]);
    }

    /**
     * Posts of this type in one of these statuses, oldest first. With LifterLMS off its statuses aren't registered and
     * WordPress's post query skips the status filter, so the statuses are checked here.
     *
     * @return \WP_Post[]
     */
    private static function with_status(string $type, array $statuses, array $meta): array
    {
        $posts = get_posts([
            'post_type' => $type,
            'post_status' => $statuses,
            'meta_query' => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery -- one admin run.
            'orderby' => ['date' => 'ASC', 'ID' => 'ASC'],
            'numberposts' => -1,
        ]);

        return array_values(array_filter($posts, fn ($post) => in_array($post->post_status, $statuses, true)));
    }

    /** The course's access plans, not in the bin. */
    private static function plans(int $course): array
    {
        return get_posts([
            'post_type' => 'llms_access_plan',
            'post_status' => 'publish',
            'meta_query' => [['key' => '_llms_product_id', 'value' => $course]], // phpcs:ignore WordPress.DB.SlowDBQuery -- one admin run.
            'fields' => 'ids',
            'numberposts' => -1,
        ]);
    }

    protected function read(): array
    {
        $plan = [];
        $courses = self::course_posts('course');
        if (!$courses) {
            return $plan;
        }
        $enrolled = self::latest('_status', 'enrolled');
        $complete = self::latest('_is_complete', 'yes');
        // LifterLMS dates an enrolment by its newest _start_date row (LLMS_Student::get_enrollment_date()).
        $started = self::latest('_start_date');
        foreach ($courses as $course) {
            $id = (int) $course->ID;
            $sections = [];
            foreach (self::ordered('section', '_llms_parent_course', $id) as $section) {
                $lessons = array_map(fn ($lesson) => self::lesson($lesson, (string) get_post_meta($lesson, '_llms_video_embed', true)), self::ordered('lesson', '_llms_parent_section', $section));
                if ($lessons) {
                    $sections[] = ['title' => (string) get_the_title($section), 'lessons' => $lessons];
                }
            }
            $students = self::real_users(array_keys($enrolled[$id] ?? []));
            $completed = [];
            $dates = ['enrolled' => [], 'lessons' => [], 'finished' => []];
            foreach (self::lesson_ids($sections) as $lesson) {
                foreach (array_intersect_key($complete[$lesson] ?? [], array_flip($students)) as $user_id => $when) {
                    $completed[$user_id][] = $lesson;
                    $dates['lessons'][$user_id][$lesson] = $when;
                }
            }
            ksort($completed);
            ksort($dates['lessons']);
            foreach ($students as $user_id) {
                $dates['enrolled'][$user_id] = $started[$id][$user_id] ?? $enrolled[$id][$user_id];
            }
            $finished = array_intersect_key($complete[$id] ?? [], array_flip($students));
            $dates['finished'] = $finished;
            $plan[$id] = self::course_fields($course) + [
                'privacy' => self::free($id) ? 'public' : 'private',
                'sections' => $sections,
                'students' => $students,
                'completed' => $completed,
                'finished' => array_values(array_intersect($students, array_keys($finished))),
                'dates' => $dates,
            ];
        }

        return $plan;
    }

    /** Posts of this type pointing at $parent through $key, not in the bin, by their _llms_order. */
    private static function ordered(string $type, string $key, int $parent): array
    {
        $ids = array_map('intval', self::posts(['post_type' => $type, 'meta_key' => $key, 'meta_value' => $parent, 'fields' => 'ids'])); // phpcs:ignore WordPress.DB.SlowDBQuery -- one admin run.
        // Already in menu order; a stable sort puts them in LifterLMS's own order on top of that.
        usort($ids, fn ($a, $b) => (int) get_post_meta($a, '_llms_order', true) <=> (int) get_post_meta($b, '_llms_order', true));

        return $ids;
    }

    /**
     * Users whose newest $key row for a post holds $value (any value when $value is null), with that row's date, in
     * site time as LifterLMS writes it.
     *
     * @return array<int, array<int, string>> post id => user id => date.
     */
    private static function latest(string $key, ?string $value = null): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT user_id, post_id, meta_value, updated_date FROM %i WHERE meta_key = %s ORDER BY updated_date, meta_id', $wpdb->prefix . 'lifterlms_user_postmeta', $key)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LifterLMS's own table, read with LifterLMS off (see CourseSource::has_table()).
        $last = [];
        foreach ((array) $rows as $row) {
            $last[(int) $row->post_id][(int) $row->user_id] = [(string) $row->meta_value, (string) $row->updated_date];
        }
        $out = [];
        foreach ($last as $post => $users) {
            foreach ($users as $user => [$held, $when]) {
                if ($value === null || $held === $value) {
                    $out[$post][$user] = $when;
                }
            }
        }

        return $out;
    }

    /** Whether the course has a free access plan that's on sale: anyone may take it. */
    private static function free(int $course): bool
    {
        return (bool) get_posts([
            'post_type' => 'llms_access_plan',
            'post_status' => 'publish',
            'meta_query' => [['key' => '_llms_product_id', 'value' => $course], ['key' => '_llms_is_free', 'value' => 'yes']], // phpcs:ignore WordPress.DB.SlowDBQuery -- one admin run.
            'fields' => 'ids',
            'numberposts' => 1,
        ]);
    }
}
