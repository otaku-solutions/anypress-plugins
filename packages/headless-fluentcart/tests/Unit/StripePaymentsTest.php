<?php

namespace Tests\Unit;

use HeadlessFluentCart\Checkout\OrderKeys;
use HeadlessFluentCart\Checkout\StripePayments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StripePaymentsTest extends TestCase
{
    public function testIntentIdComesFromTheClientSecret(): void
    {
        self::assertSame('pi_3Abc', StripePayments::intentIdOf('pi_3Abc_secret_XyZ'));
        self::assertSame('seti_9Q', StripePayments::intentIdOf('seti_9Q_secret_1'));
        self::assertSame('', StripePayments::intentIdOf(''));
    }

    public function testASucceededIntentForTheTotalPays(): void
    {
        self::assertSame('', StripePayments::intentProblem(self::intent(), 2550, 'USD'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function refusedIntents(): array
    {
        return [
            'not succeeded'    => [self::intent(['status' => 'requires_payment_method'])],
            'other currency'   => [self::intent(['currency' => 'eur'])],
            'less money'       => [self::intent(['amount' => 2549, 'amount_received' => 2549])],
            'nothing received' => [self::intent(['amount_received' => 0])],
            'not an intent'    => [self::intent(['object' => 'charge'])],
        ];
    }

    /**
     * @param array<string, mixed> $intent
     */
    #[DataProvider('refusedIntents')]
    public function testOtherIntentsAreRefused(array $intent): void
    {
        self::assertNotSame('', StripePayments::intentProblem($intent, 2550, 'usd'));
    }

    public function testOrderKeysAreChecked(): void
    {
        self::assertTrue(OrderKeys::isWellFormed('3f1c8a52-1b9e-4d7f-9a43-0c6f1e2d4b5a'));
        self::assertTrue(OrderKeys::isWellFormed('ZTLN4URK37BN'));
        self::assertFalse(OrderKeys::isWellFormed('short'));
        self::assertFalse(OrderKeys::isWellFormed("3f1c8a52-1b9e-4d7f'; DROP"));
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function intent(array $changes = []): array
    {
        return array_merge([
            'object'          => 'payment_intent',
            'id'              => 'pi_123',
            'status'          => 'succeeded',
            'currency'        => 'usd',
            'amount'          => 2550,
            'amount_received' => 2550,
        ], $changes);
    }
}
