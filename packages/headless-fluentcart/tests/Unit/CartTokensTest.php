<?php

namespace Tests\Unit;

use HeadlessFluentCart\Cart\CartTokens;
use PHPUnit\Framework\TestCase;

final class CartTokensTest extends TestCase
{
    public function testNewTokensAreLongRandomAndWellFormed(): void
    {
        $first = CartTokens::newToken();
        $second = CartTokens::newToken();

        $this->assertSame(64, strlen($first));
        $this->assertTrue(CartTokens::isWellFormed($first));
        $this->assertNotSame($first, $second);
    }

    public function testRejectsTokensOfAnyOtherShape(): void
    {
        $this->assertFalse(CartTokens::isWellFormed(''));
        $this->assertFalse(CartTokens::isWellFormed(md5('cart')));
        $this->assertFalse(CartTokens::isWellFormed(str_repeat('A', 64)));
        $this->assertFalse(CartTokens::isWellFormed(str_repeat('a', 64) . "\n"));
    }

    public function testAddsTheHeadlessGroupOnce(): void
    {
        $this->assertSame(['instant', 'headless'], CartTokens::addGroup(['instant']));
        $this->assertSame(['instant', 'headless'], CartTokens::addGroup(['instant', 'headless']));
        $this->assertSame(['headless'], CartTokens::addGroup(null));
    }
}
