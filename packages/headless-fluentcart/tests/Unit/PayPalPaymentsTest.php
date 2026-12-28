<?php

namespace Tests\Unit;

use HeadlessFluentCart\Checkout\PayPalPayments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PayPalPaymentsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function ids(): array
    {
        return [
            'an order id'        => ['5O190127TN364715T', true],
            'a subscription id'  => ['I-BW452GLLEP1G', true],
            'a setup token'      => ['5C991763VB2781612', true],
            'empty'              => ['', false],
            'too short'          => ['ABC', false],
            'markup'             => ['<script>', false],
            'a path'             => ['../orders/1', false],
            'too long'           => [str_repeat('A', 65), false],
        ];
    }

    #[DataProvider('ids')]
    public function testOnlyPayPalShapedIdsAreSentOn(string $id, bool $ok): void
    {
        self::assertSame($ok, PayPalPayments::isPayPalId($id));
    }
}
