<?php

namespace Tests\Unit;

use HeadlessFluentCart\Updates;
use PHPUnit\Framework\TestCase;

final class UpdatesTest extends TestCase
{
    private const DOWNLOADS = 'https://github.com/otaku-solutions/anypress-plugins/releases/download/';

    /**
     * @param string[] $files
     * @return array<string, mixed>
     */
    private static function release(string $tag, array $files = ['headless-fluentcart.zip', 'SHA256SUMS', 'headless-fluentcart.zip.sig'], bool $prerelease = false): array
    {
        return [
            'tag_name'   => $tag,
            'draft'      => false,
            'prerelease' => $prerelease,
            'html_url'   => 'https://github.com/otaku-solutions/anypress-plugins/releases/tag/' . $tag,
            'body'       => 'Notes for ' . $tag,
            'assets'     => array_map(static fn ($name) => ['name' => $name, 'browser_download_url' => self::DOWNLOADS . $tag . '/' . $name], $files),
        ];
    }

    public function testPicksTheNewestSignedHeadlessRelease(): void
    {
        $picked = Updates::pick([
            self::release('anypress-client-v9.0.0'),
            self::release('headless-fluentcart-v0.9.0', ['headless-fluentcart.zip', 'SHA256SUMS']),
            self::release('headless-fluentcart-v0.10.0-beta.1', prerelease: true),
            self::release('headless-fluentcart-v0.8.0'),
            self::release('headless-fluentcart-v0.7.0'),
        ]);
        self::assertNotNull($picked);
        self::assertSame('0.8.0', $picked['version']);
        self::assertSame(self::DOWNLOADS . 'headless-fluentcart-v0.8.0/headless-fluentcart.zip', $picked['zip']);
        self::assertSame(self::DOWNLOADS . 'headless-fluentcart-v0.8.0/headless-fluentcart.zip.sig', $picked['sig']);
    }

    public function testIgnoresDownloadsFromAnywhereElse(): void
    {
        $release = self::release('headless-fluentcart-v1.0.0');
        $release['assets'][0]['browser_download_url'] = 'https://evil.example/headless-fluentcart.zip';
        self::assertNull(Updates::pick([$release]));
    }

    public function testChecksumMustBeListedForTheZip(): void
    {
        $sum = str_repeat('a', 64);
        self::assertTrue(Updates::listedSum($sum . "  headless-fluentcart.zip\n", $sum));
        self::assertFalse(Updates::listedSum($sum . "  other.zip\n", $sum));
        self::assertFalse(Updates::listedSum(str_repeat('b', 64) . "  headless-fluentcart.zip\n", $sum));
    }

    public function testSignatureMustMatchTheReleaseAndKey(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $key = base64_encode(sodium_crypto_sign_publickey($pair));
        $sum = hash('sha256', 'zip');
        $signature = base64_encode(sodium_crypto_sign_detached("anypress-release-v1\nheadless-fluentcart\n0.8.0\n" . $sum, sodium_crypto_sign_secretkey($pair)));

        self::assertTrue(Updates::signatureValid('0.8.0', $sum, $signature, [$key]));
        self::assertFalse(Updates::signatureValid('0.8.1', $sum, $signature, [$key]), 'another version');
        self::assertFalse(Updates::signatureValid('0.8.0', hash('sha256', 'other'), $signature, [$key]), 'another file');
        self::assertFalse(Updates::signatureValid('0.8.0', $sum, $signature, Updates::PUBLIC_KEYS), 'another key');
        self::assertFalse(Updates::signatureValid('0.8.0', $sum, 'not base64!', [$key]));
    }

    public function testKnowsItsOwnZipOnly(): void
    {
        self::assertTrue(Updates::isOwnZip(self::DOWNLOADS . 'headless-fluentcart-v0.9.0/headless-fluentcart.zip'));
        self::assertFalse(Updates::isOwnZip(self::DOWNLOADS . 'anypress-client-v2.0.0/anypress-client.zip'));
        self::assertFalse(Updates::isOwnZip('https://downloads.wordpress.org/plugin/fluent-cart.zip'));
        self::assertFalse(Updates::isOwnZip('https://example.com/releases/download/headless-fluentcart-v0.9.0/headless-fluentcart.zip'));
    }
}
