<?php

namespace Tests\Unit;

use HeadlessFluentCart\Webhooks;
use PHPUnit\Framework\TestCase;

final class WebhooksTest extends TestCase
{
    public function testTheSignatureIsTheHmacOfTimeAndBody(): void
    {
        $body = '{"type":"order.paid"}';
        $expected = 't=1767000000,v1=' . hash_hmac('sha256', '1767000000.' . $body, 'secret');
        self::assertSame($expected, Webhooks::signature($body, 'secret', 1767000000));
        self::assertNotSame($expected, Webhooks::signature($body, 'other', 1767000000));
        self::assertNotSame($expected, Webhooks::signature($body, 'secret', 1767000001));
    }

    public function testFailedWebhooksAreTriedFiveMoreTimesThenGivenUp(): void
    {
        self::assertSame(60, Webhooks::retryDelay(1));
        self::assertSame(21600, Webhooks::retryDelay(5));
        self::assertNull(Webhooks::retryDelay(6));
    }
}
