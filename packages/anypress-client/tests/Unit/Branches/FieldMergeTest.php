<?php

namespace Tests\Unit\Branches;

use AnyPressClient\Branches\FieldMerge;
use Tests\Unit\TestCase;

class FieldMergeTest extends TestCase
{
    public function test_columns_each_side_changed_are_combined(): void
    {
        $base = ['ID' => 7, 'post_title' => 'About', 'post_excerpt' => '', 'post_modified' => '2026-12-01 10:00:00'];
        $live = ['post_title' => 'About Us', 'post_modified' => '2026-12-03 09:00:00'] + $base;
        $preview = ['post_excerpt' => 'Who we are', 'post_modified' => '2026-12-02 15:00:00'] + $base;

        $merged = FieldMerge::row($base, $live, $preview);

        $this->assertSame([], $merged['clashes']);
        $this->assertSame('About Us', $merged['row']['post_title']);
        $this->assertSame('Who we are', $merged['row']['post_excerpt']);
        $this->assertSame('2026-12-03 09:00:00', $merged['row']['post_modified'], 'the newest modified date wins');
    }

    public function test_counters_take_the_larger(): void
    {
        $merged = FieldMerge::row(['comment_count' => 2], ['comment_count' => 5], ['comment_count' => 3]);
        $this->assertSame(5, $merged['row']['comment_count']);
        $this->assertSame([], $merged['clashes']);
    }

    public function test_the_same_column_changed_both_sides_is_a_clash(): void
    {
        $merged = FieldMerge::row(['post_title' => 'About'], ['post_title' => 'About Us'], ['post_title' => 'Our Story']);
        $this->assertSame(['post_title'], $merged['clashes']);
        $this->assertSame('About Us', $merged['row']['post_title'], 'a clash keeps our value until the kind rule decides');
    }

    public function test_serialized_setting_different_keys_both_kept(): void
    {
        $base = serialize(['currency' => 'USD', 'tax' => ['on' => false, 'rate' => 0], 'pages' => [1, 2]]);
        $live = serialize(['currency' => 'USD', 'tax' => ['on' => true, 'rate' => 0], 'pages' => [1, 2]]);
        $preview = serialize(['currency' => 'EUR', 'tax' => ['on' => false, 'rate' => 0], 'pages' => [1, 2], 'logo' => 9]);

        $merged = FieldMerge::row(['option_value' => $base], ['option_value' => $live], ['option_value' => $preview]);

        $this->assertSame([], $merged['clashes']);
        $this->assertSame(['currency' => 'EUR', 'tax' => ['on' => true, 'rate' => 0], 'pages' => [1, 2], 'logo' => 9], unserialize($merged['row']['option_value']));
    }

    public function test_serialized_same_key_both_sides_is_a_clash(): void
    {
        $this->assertNull(FieldMerge::value(serialize(['a' => 1]), serialize(['a' => 2]), serialize(['a' => 3])));
    }

    public function test_a_key_removed_on_one_side_and_changed_on_the_other_is_a_clash(): void
    {
        $this->assertNull(FieldMerge::value(serialize(['a' => 1, 'b' => 1]), serialize(['b' => 1]), serialize(['a' => 2, 'b' => 1])));
    }

    public function test_a_key_removed_on_one_side_and_untouched_on_the_other_is_removed(): void
    {
        $merged = FieldMerge::value(serialize(['a' => 1, 'b' => 1]), serialize(['b' => 1]), serialize(['a' => 1, 'b' => 2]));
        $this->assertSame(['b' => 2], unserialize((string) $merged));
    }

    public function test_serialized_objects_are_never_built_or_merged(): void
    {
        $object = 'O:8:"stdClass":1:{s:1:"a";i:1;}';
        $this->assertNull(FieldMerge::value($object, 'O:8:"stdClass":1:{s:1:"a";i:2;}', 'O:8:"stdClass":1:{s:1:"a";i:3;}'));
        $this->assertNull(FieldMerge::value(serialize(['x' => 1]), 'a:1:{s:1:"x";' . $object . '}', serialize(['x' => 2])));
    }

    public function test_json_different_keys_both_kept(): void
    {
        $merged = FieldMerge::value('{"color":"red","size":"m","tags":["a"]}', '{"color":"blue","size":"m","tags":["a"]}', '{"color":"red","size":"l","tags":["a"]}');
        $this->assertSame(['color' => 'blue', 'size' => 'l', 'tags' => ['a']], json_decode((string) $merged, true));
    }

    public function test_json_that_would_not_write_back_the_same_is_left_alone(): void
    {
        $this->assertNull(FieldMerge::value('{"a":{},"b":1}', '{"a":{},"b":2}', '{"a":{},"b":1,"c":3}'));
    }

    public function test_plain_text_is_not_merged(): void
    {
        $this->assertNull(FieldMerge::value('Hello', 'Hello there', 'Hi'));
        $this->assertNull(FieldMerge::value('12', '13', '14'));
    }

    public function test_items_with_ids_reordered_on_one_side_and_edited_on_the_other_keep_both(): void
    {
        $a = ['id' => 'a1', 'settings' => ['title' => 'Welcome']];
        $b = ['id' => 'b2', 'settings' => ['title' => 'Prices']];
        $c = ['id' => 'c3', 'settings' => ['title' => 'Contact']];
        $base = json_encode([$a, $b, $c]);
        // Live fixed a heading; the preview moved Contact to the top.
        $live = json_encode([$a, ['id' => 'b2', 'settings' => ['title' => 'Our Prices']], $c]);
        $preview = json_encode([$c, $a, $b]);

        $merged = json_decode((string) FieldMerge::value($base, $preview, $live), true);

        $this->assertSame(['c3', 'a1', 'b2'], array_column($merged, 'id'), 'the order of the side receiving the merge');
        $this->assertSame('Our Prices', $merged[2]['settings']['title'], 'the edit made on the other side');
    }

    public function test_items_added_on_the_other_side_land_after_the_item_they_follow(): void
    {
        $base = json_encode([['id' => 1, 'v' => 'x'], ['id' => 2, 'v' => 'y']]);
        $ours = json_encode([['id' => 1, 'v' => 'x'], ['id' => 2, 'v' => 'y'], ['id' => 3, 'v' => 'ours']]);
        $theirs = json_encode([['id' => 1, 'v' => 'x'], ['id' => 4, 'v' => 'theirs'], ['id' => 2, 'v' => 'y']]);

        $merged = json_decode((string) FieldMerge::value($base, $ours, $theirs), true);

        $this->assertSame([1, 4, 2, 3], array_column($merged, 'id'));
    }

    public function test_an_item_deleted_on_one_side_and_edited_on_the_other_is_a_clash(): void
    {
        $base = json_encode([['id' => 1, 'v' => 'x'], ['id' => 2, 'v' => 'y']]);
        $this->assertNull(FieldMerge::value($base, json_encode([['id' => 1, 'v' => 'x']]), json_encode([['id' => 1, 'v' => 'x'], ['id' => 2, 'v' => 'z']])));
    }

    public function test_the_same_item_edited_differently_is_a_clash(): void
    {
        $base = json_encode([['id' => 1, 'v' => 'x']]);
        $this->assertNull(FieldMerge::value($base, json_encode([['id' => 1, 'v' => 'a']]), json_encode([['id' => 1, 'v' => 'b']])));
    }

    public function test_lists_without_ids_merge_by_position(): void
    {
        $merged = FieldMerge::value(serialize(['a', 'b']), serialize(['a', 'B']), serialize(['A', 'b']));
        $this->assertSame(['A', 'B'], unserialize((string) $merged));
    }

    public function test_a_row_added_on_both_sides_merges_without_a_base(): void
    {
        $merged = FieldMerge::row(null, ['name' => 'x', 'value' => serialize(['a' => 1])], ['name' => 'x', 'value' => serialize(['b' => 2])]);
        $this->assertSame([], $merged['clashes']);
        $this->assertSame(['a' => 1, 'b' => 2], unserialize($merged['row']['value']));
    }

    public function test_numbers_from_the_database_compare_as_text(): void
    {
        $merged = FieldMerge::row(['menu_order' => '1', 'post_status' => 'draft'], ['menu_order' => 1, 'post_status' => 'draft'], ['menu_order' => '1', 'post_status' => 'publish']);
        $this->assertSame([], $merged['clashes']);
        $this->assertSame('publish', $merged['row']['post_status']);
    }

    public function test_items_reordered_only_on_the_side_coming_in_keep_that_order(): void
    {
        $a = ['id' => 'a1', 'text' => 'One'];
        $b = ['id' => 'b2', 'text' => 'Two'];
        // Live (ours) edited an item; the preview coming in moved Two to the top.
        $merged = json_decode((string) FieldMerge::value(json_encode([$a, $b]), json_encode([['id' => 'a1', 'text' => 'First'], $b]), json_encode([$b, $a])), true);

        $this->assertSame(['b2', 'a1'], array_column($merged, 'id'));
        $this->assertSame('First', $merged[1]['text']);
    }

    public function test_items_reordered_differently_on_both_sides_is_a_clash(): void
    {
        $items = [['id' => 'a'], ['id' => 'b'], ['id' => 'c']];
        $this->assertNull(FieldMerge::value(json_encode($items), json_encode([$items[2], $items[0], $items[1]]), json_encode([$items[1], $items[0], $items[2]])));
    }

    public function test_a_key_both_sides_added_differently_is_a_clash_even_when_one_is_null(): void
    {
        $this->assertNull(FieldMerge::value('{"x":0}', '{"x":0,"a":null}', '{"x":0,"a":1}'));
        $this->assertSame('{"x":0,"a":1}', FieldMerge::value('{"x":0,"a":null}', '{"x":0,"a":null}', '{"x":0,"a":1}'), 'a key that was null before');
    }

    public function test_inside_a_value_a_string_and_a_number_are_different(): void
    {
        $this->assertNull(FieldMerge::value('{"code":1}', '{"code":"1"}', '{"code":2}'));
    }

    public function test_json_with_a_number_too_big_for_php_is_left_alone(): void
    {
        $this->assertNull(FieldMerge::value('{"id":9223372036854775809,"a":1}', '{"id":9223372036854775809,"a":2}', '{"id":9223372036854775809,"a":1,"b":3}'));
        $this->assertSame('{"id":42,"a":2,"b":3}', FieldMerge::value('{"id":42,"a":1}', '{"id":42,"a":2}', '{"id":42,"a":1,"b":3}'));
    }

    public function test_json_with_a_decimal_php_would_round_is_left_alone(): void
    {
        foreach (['9223372036854775809.0', '1.234567890123456789', '1e400', '1e-400', '1e-320'] as $n) {
            $this->assertNull(FieldMerge::value('{"n":' . $n . ',"a":1}', '{"n":' . $n . ',"a":2}', '{"n":' . $n . ',"a":1,"b":3}'), $n);
        }
        $this->assertSame('{"n":0,"a":2,"b":3}', FieldMerge::value('{"n":0.0,"a":1}', '{"n":0.0,"a":2}', '{"n":0.0,"a":1,"b":3}'));
        $this->assertSame('{"n":19.99,"a":2,"b":3}', FieldMerge::value('{"n":19.99,"a":1}', '{"n":19.99,"a":2}', '{"n":19.99,"a":1,"b":3}'));
        $this->assertSame('{"n":"1.234567890123456789","a":2,"b":3}', FieldMerge::value('{"n":"1.234567890123456789","a":1}', '{"n":"1.234567890123456789","a":2}', '{"n":"1.234567890123456789","a":1,"b":3}'));
    }
}
