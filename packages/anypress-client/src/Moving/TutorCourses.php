<?php

namespace AnyPressClient\Moving;

/**
 * Tutor LMS courses, read from what Tutor LMS keeps in WordPress: courses, topics, lessons, quizzes and assignments as
 * posts (a topic's parent is its course, a lesson's parent its topic), enrolments as tutor_enrolled posts (author the
 * student, parent the course), finished lessons as user meta and completed courses as comments.
 *
 * The outline maps one to one: each topic becomes a section, and its lessons and assignments that section's lessons, in
 * Tutor LMS's order. An assignment comes across as a lesson with its instructions, done for each student who submitted
 * it (as Tutor LMS counts it towards the course); submissions and quiz scores are in grades().
 *
 * Sales made through Tutor LMS's own checkout are in its order tables (tutor_orders, tutor_order_items and, for
 * refunds, tutor_ordermeta), which stay after Tutor LMS is switched off. Its order classes only load while it is on,
 * so they are read directly: read-only, prepared, once in an admin's run.
 */
class TutorCourses extends CourseSource
{
    public function name(): string
    {
        return defined('TUTOR_VERSION') ? 'Tutor LMS' : __('Tutor LMS (switched off, its courses are still here)', 'anypress-client');
    }

    public function found(): bool
    {
        // "courses" is Tutor LMS's post type; its settings or topics tell it apart from another plugin's.
        return self::count_posts('courses') > 0 && (defined('TUTOR_VERSION') || get_option('tutor_option') !== false || self::count_posts('topics') > 0);
    }

    public function extra_counts(): array
    {
        return ['quizzes' => self::count_posts('tutor_quiz'), 'assignments' => self::count_posts('tutor_assignments')];
    }

    public function lost(): array
    {
        return [
            __('Quizzes and certificates: the lessons around them come across, and they have to be made again. Assignments come across as lessons with their instructions. Quiz scores and assignment submissions stay in Tutor LMS\'s data and can be downloaded as a CSV (course grades); assignment grades are Tutor LMS Pro\'s and aren\'t in it.', 'anypress-client'),
            __('Sales made through WooCommerce or EDD: move those with the shop switch. Paid orders from Tutor LMS\'s own checkout come into FluentCart when it is active.', 'anypress-client'),
            __('Content drip, prerequisites, course announcements, Q&A and reviews.', 'anypress-client'),
            __('Lessons\' attachments list and Tutor LMS shortcodes inside lessons: check the lessons that used them.', 'anypress-client'),
        ];
    }

    /** A topic's lessons and assignments, in Tutor LMS's order. */
    private static function topic_items(int $topic): array
    {
        return array_map('intval', self::posts(['post_type' => ['lesson', 'tutor_assignments'], 'post_parent' => $topic, 'fields' => 'ids']));
    }

    /**
     * Submitted assignments among these posts (Tutor LMS::is_assignment_submitted()), oldest first.
     *
     * @return \WP_Comment[]
     */
    private static function submissions(array $posts): array
    {
        $assignments = array_values(array_filter($posts, fn ($post) => get_post_type($post) === 'tutor_assignments'));

        return $assignments ? get_comments(['post__in' => $assignments, 'type' => 'tutor_assignment', 'status' => 'submitted', 'orderby' => 'comment_date', 'order' => 'ASC']) : [];
    }

    public function grades(): array
    {
        $rows = [];
        foreach ($this->courses() as $id => $course) {
            $items = self::lesson_ids($course['sections']);
            foreach (self::submissions($items) as $submission) {
                $rows[] = [
                    'course' => $course['title'], 'user_id' => (int) $submission->user_id, 'type' => 'assignment',
                    'item' => (string) get_the_title((int) $submission->comment_post_ID), 'date' => (string) $submission->comment_date,
                    'score' => '', 'result' => 'submitted', 'answer' => wp_strip_all_tags((string) $submission->comment_content),
                ];
            }
            if (!self::has_table('tutor_quiz_attempts')) {
                continue;
            }
            global $wpdb;
            $attempts = $wpdb->get_results($wpdb->prepare('SELECT quiz_id, user_id, total_marks, earned_marks, attempt_status, attempt_ended_at, result FROM %i WHERE course_id = %d AND attempt_status != %s ORDER BY attempt_ended_at, attempt_id', $wpdb->prefix . 'tutor_quiz_attempts', (int) $id, 'attempt_started')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tutor LMS's own table, read with Tutor LMS off (see CourseSource::has_table()).
            foreach ((array) $attempts as $attempt) {
                $rows[] = [
                    'course' => $course['title'], 'user_id' => (int) $attempt->user_id, 'type' => 'quiz',
                    'item' => (string) get_the_title((int) $attempt->quiz_id), 'date' => (string) $attempt->attempt_ended_at,
                    'score' => (0 + (float) $attempt->earned_marks) . ' / ' . (0 + (float) $attempt->total_marks), 'result' => (string) ($attempt->result ?: $attempt->attempt_status), 'answer' => '',
                ];
            }
        }

        return $rows;
    }

    public function price(int $course): int
    {
        $sale = (float) get_post_meta($course, 'tutor_course_sale_price', true);
        $regular = (float) get_post_meta($course, 'tutor_course_price', true);

        return self::cents($sale > 0 ? $sale : $regular);
    }

    public function sales(): array
    {
        $out = ['currency' => '', 'left' => 0, 'orders' => []];
        if (!self::has_table('tutor_orders') || !self::has_table('tutor_order_items')) {
            return $out;
        }
        $options = (array) maybe_unserialize(get_option('tutor_option'));
        $out['currency'] = strtoupper((string) ($options['currency_code'] ?? 'USD'));
        $courses = array_flip(array_map(fn ($post) => (int) $post->ID, self::course_posts('courses')));
        global $wpdb;
        $orders = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE payment_status IN (%s, %s, %s) ORDER BY created_at_gmt, id', $wpdb->prefix . 'tutor_orders', 'paid', 'refunded', 'partially-refunded')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see the class comment.
        foreach ($orders as $order) {
            $items = [];
            if ((string) $order->order_type === 'single_order') {
                $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE order_id = %d ORDER BY id', $wpdb->prefix . 'tutor_order_items', (int) $order->id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see the class comment.
                foreach ($rows as $row) {
                    if (!isset($courses[(int) $row->item_id])) {
                        // A line for a course that's gone (or not a course): the order's totals can't be split, so it stays.
                        $items = [];
                        break;
                    }
                    $paid = array_values(array_filter([(string) $row->discount_price, (string) $row->sale_price], fn ($value) => $value !== '' && is_numeric($value)));
                    $items[] = [
                        'course' => (int) $row->item_id,
                        'title' => (string) get_the_title((int) $row->item_id),
                        'price' => self::cents($row->regular_price),
                        'total' => self::cents($paid ? $paid[0] : $row->regular_price),
                    ];
                }
            }
            if (!$items) {
                $out['left']++;
                continue;
            }
            $refunds = [];
            if (self::has_table('tutor_ordermeta')) {
                $metas = (array) $wpdb->get_results($wpdb->prepare('SELECT meta_value, created_at_gmt FROM %i WHERE order_id = %d AND meta_key IN (%s, %s) ORDER BY created_at_gmt, id', $wpdb->prefix . 'tutor_ordermeta', (int) $order->id, 'refund', 'partially-refund')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see the class comment.
                foreach ($metas as $meta) {
                    $value = (array) json_decode((string) $meta->meta_value, true);
                    if ((float) ($value['amount'] ?? 0) > 0) {
                        $refunds[] = ['amount' => self::cents($value['amount']), 'date' => (string) $meta->created_at_gmt, 'reason' => sanitize_text_field((string) ($value['reason'] ?? ''))];
                    }
                }
            }
            $method = sanitize_key((string) $order->payment_method);
            $out['orders'][] = [
                'id' => (int) $order->id,
                'user_id' => (int) $order->user_id,
                'date' => (string) $order->created_at_gmt,
                'method' => in_array($method, ['stripe', 'paypal'], true) ? $method : 'offline_payment',
                'method_title' => $method !== '' ? ucwords(str_replace(['-', '_'], ' ', $method)) : __('Offline payment', 'anypress-client'),
                'transaction' => (string) $order->transaction_id,
                'subtotal' => self::cents($order->subtotal_price),
                'discount' => max(0, self::cents($order->subtotal_price) - self::cents($order->pre_tax_price)),
                'tax' => self::cents($order->tax_amount),
                'total' => self::cents($order->total_price),
                'refunded' => $refunds ? array_sum(array_column($refunds, 'amount')) : self::cents($order->refund_amount),
                'refunds' => $refunds,
                'items' => $items,
            ];
        }

        return $out;
    }

    protected function read(): array
    {
        $plan = [];
        foreach (self::course_posts('courses') as $course) {
            $id = (int) $course->ID;
            $sections = [];
            foreach (self::children('topics', $id) as $topic) {
                $lessons = array_map(fn ($lesson) => self::lesson($lesson, self::video($lesson)), self::topic_items($topic));
                if ($lessons) {
                    $sections[] = ['title' => (string) get_the_title($topic), 'lessons' => $lessons];
                }
            }
            // Active enrolments only: a pending one waits on payment, a cancelled one was taken back.
            // Tutor LMS's "completed" status isn't registered with WordPress while Tutor LMS is off, so WordPress can't
            // filter on it: take every enrolment that isn't in the bin and keep the completed ones.
            $enrolments = get_posts(['post_type' => 'tutor_enrolled', 'post_parent' => $id, 'post_status' => 'any', 'numberposts' => -1, 'no_found_rows' => true, 'orderby' => 'date', 'order' => 'ASC']);
            $active = array_filter($enrolments, fn ($post) => $post->post_status === 'completed');
            $students = self::real_users(array_map(fn ($post) => (int) $post->post_author, $active));
            $dates = ['enrolled' => [], 'lessons' => [], 'finished' => []];
            foreach ($active as $post) {
                // The newest active enrolment counts, as in Tutor LMS's own student list.
                $dates['enrolled'][(int) $post->post_author] = (string) $post->post_date;
            }
            $completed = [];
            $lesson_ids = self::lesson_ids($sections);
            if ($students && $lesson_ids) {
                // Tutor LMS marks a finished lesson with a user meta key per lesson, holding when in site time as a
                // timestamp (tutor_time()).
                foreach ($students as $student) {
                    foreach ($lesson_ids as $lesson) {
                        $key = '_tutor_completed_lesson_id_' . (int) $lesson;
                        if (metadata_exists('user', $student, $key)) {
                            $completed[$student][] = $lesson;
                            $when = (int) get_user_meta($student, $key, true);
                            if ($when > 0) {
                                $dates['lessons'][$student][$lesson] = gmdate('Y-m-d H:i:s', $when);
                            }
                        }
                    }
                }
                // A submitted assignment is a comment of Tutor LMS's own type on it, dated when.
                foreach (self::submissions($lesson_ids) as $submission) {
                    $student = (int) $submission->user_id;
                    $assignment = (int) $submission->comment_post_ID;
                    if (in_array($student, $students, true) && !in_array($assignment, $completed[$student] ?? [], true)) {
                        $completed[$student][] = $assignment;
                        $dates['lessons'][$student][$assignment] = (string) $submission->comment_date;
                    }
                }
                ksort($completed);
            }
            // A finished course is a comment of Tutor LMS's own type on it, dated when.
            $finished = [];
            foreach (get_comments(['post_id' => $id, 'type' => 'course_completed', 'status' => 'any', 'orderby' => 'comment_date', 'order' => 'ASC']) as $comment) {
                $finished[(int) $comment->user_id] = (string) $comment->comment_date;
            }
            $finished = array_intersect_key($finished, array_flip($students));
            $dates['finished'] = $finished;
            $plan[$id] = self::course_fields($course) + [
                'privacy' => self::open($id) ? 'public' : 'private',
                'sections' => $sections,
                'students' => $students,
                'completed' => $completed,
                'finished' => array_values(array_intersect($students, array_keys($finished))),
                'dates' => $dates,
            ];
        }

        return $plan;
    }

    /** A free or public course: anyone may take it. */
    private static function open(int $course): bool
    {
        return get_post_meta($course, '_tutor_course_price_type', true) !== 'paid' || get_post_meta($course, '_tutor_is_public_course', true) === 'yes';
    }

    /** The lesson's video URL: YouTube, Vimeo, an external file or an uploaded one ('' for none or an embed code). */
    private static function video(int $lesson): string
    {
        $video = maybe_unserialize(get_post_meta($lesson, '_video', true));
        if (!is_array($video)) {
            return '';
        }
        switch ((string) ($video['source'] ?? '')) {
            case 'youtube':
                return (string) ($video['source_youtube'] ?? '');
            case 'vimeo':
                return (string) ($video['source_vimeo'] ?? '');
            case 'external_url':
                return (string) ($video['source_external_url'] ?? '');
            case 'html5':
                return (string) wp_get_attachment_url((int) ($video['source_video_id'] ?? 0));
            default:
                return '';
        }
    }
}
