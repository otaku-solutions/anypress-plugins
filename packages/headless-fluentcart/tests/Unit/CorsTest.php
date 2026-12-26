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
        self::assertTrue(Cors::isOurRoute('/Fluent-Cart/Store/V1/about'));
    }

    public function testTokenHeadersAreAllowedAndCartTokenReadableOnce(): void
    {
        $ours = new \WP_REST_Request('GET', '/fluent-cart/store/v1/cart');
        self::assertSame(['X-WP-Nonce', 'Cart-Token', 'Customer-Token'], Cors::allowHeaders(['X-WP-Nonce', 'Cart-Token'], $ours));
        self::assertSame(['X-WP-Total', 'Cart-Token'], Cors::exposeHeaders(['X-WP-Total'], $ours));
    }

    public function testOtherRoutesKeepWordPressHeaders(): void
    {
        $other = new \WP_REST_Request('GET', '/wp/v2/posts');
        self::assertSame(['X-WP-Nonce'], Cors::allowHeaders(['X-WP-Nonce'], $other));
        self::assertSame(['X-WP-Total'], Cors::exposeHeaders(['X-WP-Total'], $other));
        self::assertSame(['X-WP-Total'], Cors::exposeHeaders(['X-WP-Total']));
    }
}
