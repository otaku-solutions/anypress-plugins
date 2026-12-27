<?php

namespace Tests\Unit;

use HeadlessFluentCart\RateLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RateLimitsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function routes(): iterable
    {
        yield 'placing an order' => ['POST', '/fluent-cart/store/v1/checkout', 'place_order'];
        yield 'confirming a payment' => ['POST', '/fluent-cart/store/v1/checkout/confirm', 'confirm'];
        yield 'the thank-you page' => ['GET', '/fluent-cart/store/v1/order', 'order_lookup'];
        yield 'a lost checkout answer' => ['GET', '/fluent-cart/store/v1/checkout/order', 'order_lookup'];
        yield 'adding to the cart' => ['POST', '/fluent-cart/store/v1/cart/add-item', 'cart_write'];
        yield 'other letter case' => ['post', '/Fluent-Cart/Store/V1/Checkout', 'place_order'];
        yield 'signing in' => ['POST', '/fluent-cart/store/v1/customer/sign-in', 'sign_in'];
        yield 'the customer\'s orders' => ['GET', '/fluent-cart/store/v1/customer/orders', 'account'];
        yield 'the customer\'s orders, HEAD' => ['HEAD', '/fluent-cart/store/v1/customer/orders', 'account'];
        yield 'the customer' => ['GET', '/fluent-cart/store/v1/customer', 'account'];
        yield 'signing out' => ['POST', '/fluent-cart/store/v1/customer/sign-out', ''];
        yield 'cancelling a subscription' => ['POST', '/fluent-cart/store/v1/customer/subscriptions/abc/cancel', 'account_write'];
        yield 'adding an address' => ['POST', '/fluent-cart/store/v1/customer/addresses', 'account_write'];
        yield 'changing the profile' => ['POST', '/fluent-cart/store/v1/customer', 'account_write'];
        yield 'pausing a subscription' => ['POST', '/fluent-cart/store/v1/customer/subscriptions/abc/pause', 'account_write'];
        yield 'the customer\'s downloads' => ['GET', '/fluent-cart/store/v1/customer/downloads', 'account'];
        yield 'writing a review' => ['POST', '/fluent-cart/store/v1/products/42/reviews', 'account_write'];
        yield 'reading reviews' => ['GET', '/fluent-cart/store/v1/products/42/reviews', ''];
        yield 'reading the cart' => ['GET', '/fluent-cart/store/v1/cart', ''];
        yield 'reading products' => ['GET', '/fluent-cart/store/v1/products', ''];
        yield 'the checkout page' => ['GET', '/fluent-cart/store/v1/checkout', ''];
        yield 'another plugin' => ['POST', '/fluent-cart/v2/checkout', ''];
    }

    #[DataProvider('routes')]
    public function testBucketOf(string $method, string $route, string $bucket): void
    {
        $this->assertSame($bucket, RateLimits::bucketOf($method, $route));
    }
}
