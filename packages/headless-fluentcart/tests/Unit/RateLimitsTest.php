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
        yield 'placing an order' => ['POST', '/headless-fluentcart/v1/checkout', 'place_order'];
        yield 'confirming a payment' => ['POST', '/headless-fluentcart/v1/checkout/confirm', 'confirm'];
        yield 'the thank-you page' => ['GET', '/headless-fluentcart/v1/order', 'order_lookup'];
        yield 'a lost checkout answer' => ['GET', '/headless-fluentcart/v1/checkout/order', 'order_lookup'];
        yield 'adding to the cart' => ['POST', '/headless-fluentcart/v1/cart/items', 'cart_write'];
        yield 'taking an item out of the cart' => ['DELETE', '/headless-fluentcart/v1/cart/items/12', 'cart_write'];
        yield 'changing the cart\'s customer' => ['PATCH', '/headless-fluentcart/v1/cart/customer', 'cart_write'];
        yield 'other letter case' => ['post', '/Headless-FluentCart/V1/Checkout', 'place_order'];
        yield 'signing in' => ['POST', '/headless-fluentcart/v1/customer/sign-in', 'sign_in'];
        yield 'the customer\'s orders' => ['GET', '/headless-fluentcart/v1/customer/orders', 'account'];
        yield 'the customer\'s orders, HEAD' => ['HEAD', '/headless-fluentcart/v1/customer/orders', 'account'];
        yield 'the customer' => ['GET', '/headless-fluentcart/v1/customer', 'account'];
        yield 'signing out' => ['POST', '/headless-fluentcart/v1/customer/sign-out', ''];
        yield 'cancelling a subscription' => ['POST', '/headless-fluentcart/v1/customer/subscriptions/abc/cancel', 'account_write'];
        yield 'adding an address' => ['POST', '/headless-fluentcart/v1/customer/addresses', 'account_write'];
        yield 'deleting an address' => ['DELETE', '/headless-fluentcart/v1/customer/addresses/3', 'account_write'];
        yield 'changing an address' => ['PUT', '/headless-fluentcart/v1/customer/addresses/3', 'account_write'];
        yield 'changing the profile' => ['POST', '/headless-fluentcart/v1/customer', 'account_write'];
        yield 'pausing a subscription' => ['POST', '/headless-fluentcart/v1/customer/subscriptions/abc/pause', 'account_write'];
        yield 'the customer\'s downloads' => ['GET', '/headless-fluentcart/v1/customer/downloads', 'account'];
        yield 'writing a review' => ['POST', '/headless-fluentcart/v1/products/42/reviews', 'account_write'];
        yield 'reading reviews' => ['GET', '/headless-fluentcart/v1/products/42/reviews', ''];
        yield 'reading the cart' => ['GET', '/headless-fluentcart/v1/cart', ''];
        yield 'reading products' => ['GET', '/headless-fluentcart/v1/products', ''];
        yield 'the checkout page' => ['GET', '/headless-fluentcart/v1/checkout', ''];
        yield 'another plugin' => ['POST', '/fluent-cart/v2/checkout', ''];
    }

    #[DataProvider('routes')]
    public function testBucketOf(string $method, string $route, string $bucket): void
    {
        $this->assertSame($bucket, RateLimits::bucketOf($method, $route));
    }
}
