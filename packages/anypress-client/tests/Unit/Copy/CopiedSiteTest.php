<?php

namespace Tests\Unit\Copy;

use AnyPressClient\Copy\CopiedBlocks;
use AnyPressClient\Copy\CopiedSite;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\TestCase;

/**
 * Copied website pages: only pages on the copied page template change, the copied site's classes are kept only when
 * they are real class names, and blocks get their own tags back as the copied site had them.
 */
class CopiedSiteTest extends TestCase
{
    #[Test]
    public function keeps_only_real_class_names(): void
    {
        $this->assertSame(['font-sans', 'md:flex', 'w-[42px]', 'w-1/2', '-mt-4'], CopiedSite::classes(" font-sans  md:flex w-[42px] w-1/2 -mt-4 \"><script> 9bad "));
        $this->assertSame([], CopiedSite::classes(''));
    }

    #[Test]
    public function only_the_copied_template_counts_as_a_copied_page(): void
    {
        Functions\when('get_page_template_slug')->alias(fn ($post) => 7 === $post ? 'copied-page' : '');
        $this->assertTrue(CopiedSite::is_copied(7));
        $this->assertFalse(CopiedSite::is_copied(8));
        $this->assertFalse(CopiedSite::is_copied(null));
    }

    #[Test]
    public function the_template_comes_first_only_for_a_copied_page(): void
    {
        Functions\when('get_queried_object_id')->justReturn(7);
        Functions\when('get_page_template_slug')->alias(fn ($post) => 7 === $post ? 'copied-page' : '');
        $site = (new \ReflectionClass(CopiedSite::class))->newInstanceWithoutConstructor();
        $this->assertSame(['copied-page', 'page', 'index'], $site->template_first(['page', 'index']));

        Functions\when('get_queried_object_id')->justReturn(8);
        $this->assertSame(['page', 'index'], $site->template_first(['page', 'index']));
    }

    #[Test]
    public function the_copy_blocks_take_the_copied_attributes_and_others_do_not(): void
    {
        $site = (new \ReflectionClass(CopiedSite::class))->newInstanceWithoutConstructor();
        $this->assertSame(['type' => 'object'], $site->block_args(['attributes' => []], 'core/group')['attributes']['anypressAttrs']);
        $this->assertArrayNotHasKey('anypressAttrs', $site->block_args(['attributes' => []], 'core/cover')['attributes']);
    }

    #[Test]
    public function a_group_gets_its_own_tag_back_without_the_block_class(): void
    {
        $out = CopiedBlocks::retag("<div class=\"wp-block-group hero grid\"><p>Hi</p></div>\n", 'core/group', 'section');
        $this->assertSame("<section class=\"hero grid\"><p>Hi</p></section>\n", $out);
    }

    #[Test]
    public function a_paragraph_can_be_a_span_or_bare_words(): void
    {
        $this->assertSame('<span class="eyebrow">New</span>', CopiedBlocks::retag('<p class="eyebrow">New</p>', 'core/paragraph', 'span'));
        $this->assertSame('New <strong>course</strong>', CopiedBlocks::retag('<p>New <strong>course</strong></p>', 'core/paragraph', ''));
    }

    #[Test]
    public function unsafe_tags_are_never_written(): void
    {
        foreach (['script', 'iframe', 'style', 'x onload=1'] as $tag) { // a frame without a secure address too
            $this->assertSame('<p>Hi</p>', CopiedBlocks::retag('<p>Hi</p>', 'core/paragraph', $tag));
        }
        // Blocks the copy doesn't retag stay as they are.
        $this->assertSame('<h2>Hi</h2>', CopiedBlocks::retag('<h2>Hi</h2>', 'core/heading', 'div'));
    }

    #[Test]
    public function only_page_tags_are_written(): void
    {
        foreach (['svg', 'math', 'template', 'object', 'embed', 'base', 'meta', 'link', 'noscript', 'frameset', 'img'] as $tag) {
            $this->assertSame('<p>Hi</p>', CopiedBlocks::retag('<p>Hi</p>', 'core/paragraph', $tag), $tag);
        }
        $this->assertSame('<dialog class="x">Hi</dialog>', CopiedBlocks::retag('<div class="wp-block-group x">Hi</div>', 'core/group', 'dialog'));
    }

    #[Test]
    public function the_plugins_own_directives_are_never_carried_from_a_copy(): void
    {
        foreach (['data-wp-bind--srcdoc', 'data-wp-context', 'data-wp-interactive', 'DATA-WP-ON--CLICK', 'data-anypress-open'] as $name) {
            $this->assertFalse(CopiedBlocks::carried($name), $name);
        }
        foreach (['data-story', 'aria-label', 'role', 'style', 'datetime'] as $name) {
            $this->assertTrue(CopiedBlocks::carried($name), $name);
        }
        $this->assertFalse(CopiedBlocks::carried('onclick'));
        $this->assertFalse(CopiedBlocks::carried('srcdoc'));
    }

    #[Test]
    public function a_group_without_its_own_tag_only_loses_the_block_class(): void
    {
        $this->assertSame('<div class="row">x</div>', CopiedBlocks::drop_group_class('<div class="wp-block-group row">x</div>'));
        $this->assertSame('<div>x</div>', CopiedBlocks::drop_group_class('<div class="wp-block-group">x</div>'));
    }

    #[Test]
    public function blocks_on_other_pages_are_left_alone(): void
    {
        Functions\when('is_admin')->justReturn(false);
        Functions\when('is_singular')->justReturn(true);
        Functions\when('get_queried_object_id')->justReturn(8);
        Functions\when('get_page_template_slug')->justReturn('');
        $blocks = (new \ReflectionClass(CopiedBlocks::class))->newInstanceWithoutConstructor();
        $html = '<div class="wp-block-group">x</div>';
        $this->assertSame($html, $blocks->render($html, ['blockName' => 'core/group', 'attrs' => []]));
        $this->assertSame('<p>x</p>', $blocks->render('<p>x</p>', ['blockName' => 'core/paragraph', 'attrs' => []]));
    }

    #[Test]
    public function a_frame_shows_only_a_secure_address(): void
    {
        $frame = ['anypressAttrs' => ['tag' => 'iframe', 'src' => 'https://example.com/?calendar=1']];
        $this->assertSame('<iframe class="cal"></iframe>', CopiedBlocks::retag('<p class="cal"></p>', 'core/paragraph', 'iframe', $frame));
        $this->assertSame('https://example.com/?calendar=1', CopiedBlocks::frame_source($frame));
        $this->assertSame('', CopiedBlocks::frame_source(['anypressAttrs' => ['src' => 'javascript:alert(1)']]));
        $this->assertSame('<p></p>', CopiedBlocks::retag('<p></p>', 'core/paragraph', 'iframe', ['anypressAttrs' => ['src' => 'http://example.com/']]));
    }

    #[Test]
    public function a_page_moved_to_another_template_draws_its_blocks_as_they_are(): void
    {
        Functions\when('is_admin')->justReturn(false);
        Functions\when('is_singular')->justReturn(true);
        Functions\when('get_queried_object_id')->justReturn(8);
        Functions\when('get_the_ID')->justReturn(8);
        Functions\when('wp_is_serving_rest_request')->justReturn(false);
        Functions\when('get_page_template_slug')->justReturn('');
        $blocks = (new \ReflectionClass(CopiedBlocks::class))->newInstanceWithoutConstructor();
        $attrs = ['anypressAttrs' => ['tag' => '', 'expand' => ['open' => true], 'data-x' => '1']];
        $this->assertSame('<p>words</p>', $blocks->render('<p>words</p>', ['blockName' => 'core/paragraph', 'attrs' => $attrs]));
        $this->assertSame('<div class="wp-block-group">x</div>', $blocks->render('<div class="wp-block-group">x</div>', ['blockName' => 'core/group', 'attrs' => ['anypressAttrs' => ['tag' => 'section']]]));
        $this->assertFalse(CopiedBlocks::in_copy());
    }

    #[Test]
    public function a_copied_page_drawn_through_the_rest_api_is_a_copy(): void
    {
        Functions\when('is_admin')->justReturn(false);
        Functions\when('is_singular')->justReturn(false);
        Functions\when('get_queried_object_id')->justReturn(0);
        Functions\when('wp_is_serving_rest_request')->justReturn(true);
        Functions\when('get_the_ID')->justReturn(7);
        Functions\when('get_page_template_slug')->alias(fn ($post) => 7 === $post ? 'copied-page' : '');
        $this->assertTrue(CopiedBlocks::in_copy());
        $blocks = (new \ReflectionClass(CopiedBlocks::class))->newInstanceWithoutConstructor();
        $this->assertSame('words', $blocks->render('<p>words</p>', ['blockName' => 'core/paragraph', 'attrs' => ['anypressAttrs' => ['tag' => '']]]));
    }
}
