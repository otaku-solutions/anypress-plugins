<?php

namespace Tests\Unit\Branches;

use AnyPressClient\Branches\Merge;
use Tests\Unit\TestCase;

class MergeTest extends TestCase
{
    public function test_a_conflict_row_splits_into_base_ours_and_theirs(): void
    {
        [$base, $ours, $theirs] = Merge::sides([
            'from_root_ish' => 'abc', 'dolt_conflict_id' => 'x1',
            'base_ID' => 7, 'base_post_title' => 'About',
            'our_ID' => 7, 'our_post_title' => 'About Us', 'our_diff_type' => 'modified',
            'their_ID' => 7, 'their_post_title' => 'Our Story', 'their_diff_type' => 'modified',
        ]);
        $this->assertSame(['ID' => 7, 'post_title' => 'About'], $base);
        $this->assertSame(['ID' => 7, 'post_title' => 'About Us'], $ours);
        $this->assertSame(['ID' => 7, 'post_title' => 'Our Story'], $theirs);
    }

    public function test_a_side_that_removed_the_row_has_none(): void
    {
        [$base, $ours, $theirs] = Merge::sides([
            'base_ID' => 7, 'base_post_title' => 'About',
            'our_ID' => null, 'our_post_title' => null, 'our_diff_type' => 'removed',
            'their_ID' => 7, 'their_post_title' => 'Our Story', 'their_diff_type' => 'modified',
        ]);
        $this->assertNotNull($base);
        $this->assertNull($ours);
        $this->assertSame('Our Story', $theirs['post_title']);
    }

    public function test_a_row_both_sides_added_has_no_base(): void
    {
        [$base] = Merge::sides(['base_ID' => null, 'base_name' => null, 'our_ID' => 3, 'our_name' => 'a', 'their_ID' => 3, 'their_name' => 'b', 'our_diff_type' => 'added', 'their_diff_type' => 'added']);
        $this->assertNull($base);
    }

    public function test_branch_names_are_checked_before_anything_runs(): void
    {
        $merge = new Merge(function () {
            $this->fail('no connection is opened for a bad name');
        });
        \Brain\Monkey\Functions\stubEscapeFunctions();
        $this->expectException(\InvalidArgumentException::class);
        $merge->review('main', "x'); DROP TABLE wp_posts; --");
    }
}
