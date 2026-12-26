<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use HeadlessFluentCart\Origins;

final class OriginsTest extends TestCase
{
    /**
     * @return array<string, array{string, ?string}>
     */
    public static function addresses(): array
    {
        return [
            'https site'             => ['https://Shop.Example.com', 'https://shop.example.com'],
            'path and query dropped' => ['https://shop.example.com/cart?x=1', 'https://shop.example.com'],
            'https default port'     => ['https://shop.example.com:443', 'https://shop.example.com'],
            'http default port'      => ['http://localhost:80', 'http://localhost'],
            'port kept'              => ['https://shop.example.com:8443/', 'https://shop.example.com:8443'],
            'localhost on http'      => ['http://localhost:3000', 'http://localhost:3000'],
            '127.0.0.1 on http'      => ['http://127.0.0.1:5173', 'http://127.0.0.1:5173'],
            'plain http refused'     => ['http://shop.example.com', null],
            'no scheme'              => ['shop.example.com', null],
            'other scheme'           => ['ftp://shop.example.com', null],
            'empty'                  => ['   ', null],
            'user info refused'      => ['https://user@sh*p.example.com', null],
        ];
    }

    #[DataProvider('addresses')]
    public function testNormalize(string $address, ?string $expected): void
    {
        self::assertSame($expected, Origins::normalize($address));
    }

    public function testParseTakesLinesAndCommasAndDropsRepeats(): void
    {
        $typed = "https://a.example.com\nhttps://b.example.com, https://a.example.com/\nnot a site\n";
        self::assertSame(['https://a.example.com', 'https://b.example.com'], Origins::parse($typed));
    }

    public function testServerCallsWithoutAnOriginPass(): void
    {
        self::assertTrue(Origins::allows('', [], 'https://wp.example.com'));
    }

    public function testTheSiteItselfPasses(): void
    {
        self::assertTrue(Origins::allows('https://wp.example.com', [], 'https://wp.example.com'));
    }

    public function testAnAllowedSitePasses(): void
    {
        self::assertTrue(Origins::allows('https://shop.example.com', ['https://shop.example.com'], 'https://wp.example.com'));
    }

    public function testOtherSitesAreTurnedAway(): void
    {
        self::assertFalse(Origins::allows('https://evil.example.net', ['https://shop.example.com'], 'https://wp.example.com'));
        self::assertFalse(Origins::allows('https://shop.example.com.evil.net', ['https://shop.example.com'], 'https://wp.example.com'));
        self::assertFalse(Origins::allows('null', ['https://shop.example.com'], 'https://wp.example.com'));
    }
}
