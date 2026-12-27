<?php

namespace Tests\Unit;

use HeadlessFluentCart\Checkout\ManagedPayments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManagedPaymentsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function urls(): array
    {
        return [
            'Stripe checkout'   => ['https://checkout.stripe.com/c/pay/cs_test_a1B2', true],
            'plain http'        => ['http://checkout.stripe.com/c/pay/cs_test_a1B2', false],
            'another host'      => ['https://checkout.stripe.com.example/c/pay/cs_1', false],
            'a lookalike'       => ['https://evil.example/?u=https://checkout.stripe.com', false],
            'empty'             => ['', false],
        ];
    }

    #[DataProvider('urls')]
    public function testOnlyStripesCheckoutPageIsHandedOn(string $url, bool $ok): void
    {
        self::assertSame($ok, ManagedPayments::isStripeUrl($url));
    }
}
