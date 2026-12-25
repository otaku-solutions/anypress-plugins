<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use HeadlessFluentCart\Cors;

final class CorsTest extends TestCase
{
    public function testOnlyOurRoutesAreChecked(): void
    {
        self::assertTrue(Cors::isOurRoute('/fluent-cart/store/v1'));
        self::assertTrue(Cors::isOurRoute('/fluent-cart/store/v1/cart'));
        self::assertFalse(Cors::isOurRoute('/fluent-cart/v2/products'));
        self::assertFalse(Cors::isOurRoute('/fluent-cart/store/v10/cart'));
        self::assertFalse(Cors::isOurRoute('/wp/v2/posts'));
    }

    public function testCartTokenHeaderIsAllowedAndReadableOnce(): void
    {
        self::assertSame(['X-WP-Nonce', 'Cart-Token'], Cors::allowHeaders(['X-WP-Nonce', 'Cart-Token']));
        self::assertSame(['X-WP-Total', 'Cart-Token'], Cors::exposeHeaders(['X-WP-Total']));
    }
}
