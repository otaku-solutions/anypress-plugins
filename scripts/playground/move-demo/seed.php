<?php
/**
 * Sample Tutor LMS school for the Otaku Migration for Fluent demo: one course with two topics, five lessons and
 * three students at different points, made with Tutor LMS's own functions. Runs once, from the wordpress.org Preview
 * blueprint (packages/otaku-migration-for-fluent/.wordpress-org/blueprints/blueprint.json), which fetches this file from main.
 */
require_once '/wordpress/wp-load.php';

if (get_option('otaku_migration_demo_seeded')) {
    return;
}

$para = static fn ($text) => "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
$make = static fn ($type, $title, $parent = 0, $content = '', $order = 0) => wp_insert_post([
    'post_type'    => $type,
    'post_title'   => $title,
    'post_parent'  => $parent,
    'post_content' => $content,
    'post_status'  => 'publish',
    'menu_order'   => $order,
    'post_author'  => 1,
], true);

$course = $make('courses', 'Sourdough From Scratch', 0, $para('Make a starter, then bake a loaf you are proud of, in five short lessons.'));
update_post_meta($course, '_tutor_course_price_type', 'free');
update_post_meta($course, '_tutor_course_level', 'beginner');

$starter = $make('topics', 'Your Starter', $course, '', 1);
$l1 = $make('lesson', 'What a Starter Is', $starter, $para('Flour, water and time: the wild yeast does the rest.'), 1);
$l2 = $make('lesson', 'Feeding Your Starter', $starter, $para('Feed it twice a day and keep it somewhere warm.'), 2);
$l3 = $make('lesson', 'When It Is Ready', $starter, $para('It doubles in four to six hours and smells sweet and sour.'), 3);

$loaf = $make('topics', 'Your First Loaf', $course, '', 2);
$l4 = $make('lesson', 'Mixing and Folding', $loaf, $para('Mix, rest, then fold every half hour for two hours.'), 1);
$l5 = $make('lesson', 'Shaping and Baking', $loaf, $para('Shape it tight, proof it overnight, bake it hot in a lidded pot.'), 2);

$students = [
    ['maya', 'Maya Chen', [$l1, $l2, $l3, $l4, $l5]],
    ['leo', 'Leo Rivera', [$l1, $l2, $l3]],
    ['sam', 'Sam Okafor', [$l1]],
];
foreach ($students as [$login, $name, $done]) {
    [$first, $last] = explode(' ', $name);
    $user = wp_insert_user([
        'user_login'   => $login,
        'user_email'   => $login . '@anypress.example',
        'user_pass'    => wp_generate_password(),
        'first_name'   => $first,
        'last_name'    => $last,
        'display_name' => $name,
        'role'         => 'subscriber',
    ]);
    $enrolment = \Tutor\Models\EnrollmentModel::do_enroll($course, 0, $user);
    wp_update_post(['ID' => $enrolment, 'post_status' => 'completed']);
    foreach ($done as $lesson) {
        \Tutor\Models\LessonModel::mark_lesson_complete($lesson, $user);
    }
}

update_option('otaku_migration_demo_seeded', 1);
