<?php

declare(strict_types=1);

namespace FakeEveryPay\Tests;

use FakeEveryPay\Config;
use FakeEveryPay\Logo;
use FakeEveryPay\Methods;
use FakeEveryPay\Money;
use FakeEveryPay\Request;
use FakeEveryPay\Time;
use FakeEveryPay\Url;
use FakeEveryPay\Validate;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The pure parts: amounts, addresses, times, the customer_url rule, the methods file and the request's own address.
 */
final class UnitTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: int|null}>
     */
    public static function amounts(): array
    {
        return [
            'integer' => [12, 1200],
            'float' => [12.3, 1230],
            'float with cents' => [0.05, 5],
            'string' => ['12.30', 1230],
            'string without decimals' => ['7', 700],
            'zero' => [0, 0],
            'three decimals' => [12.345, null],
            'float error' => [0.1 + 0.2, null],
            'negative' => [-1, null],
            'exponent' => ['1e3', null],
            'boolean' => [true, null],
            'comma' => ['12,30', null],
        ];
    }

    #[DataProvider('amounts')]
    public function testReadsAmountsInCents(mixed $amount, ?int $cents): void
    {
        self::assertSame($cents, Money::cents($amount));
    }

    public function testWritesAmounts(): void
    {
        self::assertSame(12.3, Money::amount(1230));
        self::assertSame('12.30', Money::text(1230));
    }

    public function testAddsQueryParameters(): void
    {
        self::assertSame('https://a.ee/r?x=1', Url::withQuery('https://a.ee/r', ['x' => '1']));
        self::assertSame('https://a.ee/r?a=b&x=1', Url::withQuery('https://a.ee/r?a=b', ['x' => '1']));
        self::assertSame('https://a.ee/r?x=1#top', Url::withQuery('https://a.ee/r#top', ['x' => '1']));
        self::assertSame('https://a.ee/r?x=a%20b', Url::withQuery('https://a.ee/r?', ['x' => 'a b']));
    }

    public function testReadsTimes(): void
    {
        self::assertSame('2026-12-18T08:00:00Z', Time::iso((Time::parse('2026-12-18T10:00:00+02:00') ?? throw new \LogicException())));
        self::assertNotNull(Time::parse('2026-12-18T10:00:00.123Z'));
        self::assertNull(Time::parse('2026-12-18 10:00:00'));
        self::assertNull(Time::parse('yesterday'));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function customerUrls(): array
    {
        return [
            'https' => ['https://shop.example.com/return', true],
            'http with a port' => ['http://shop.loc:8080/return', true],
            'localhost' => ['http://localhost/return', false],
            'a localhost name' => ['http://shop.localhost/return', false],
            'IPv4' => ['http://192.168.1.10/return', false],
            'IPv6' => ['http://[::1]/return', false],
            'single label' => ['http://shop/return', false],
            'no scheme' => ['shop.example.com/return', false],
        ];
    }

    #[DataProvider('customerUrls')]
    public function testChecksTheCustomerUrl(string $url, bool $valid): void
    {
        self::assertSame($valid, Validate::customerUrl($url, false));
    }

    public function testReadsAMethodsFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'methods');
        file_put_contents($file, json_encode([
            ['source' => 'card', 'display_name' => 'Card', 'country_code' => null, 'kind' => 'card'],
            ['source' => 'nordea_ob_fi', 'display_name' => 'Nordea', 'country_code' => 'FI', 'kind' => 'bank'],
        ]));
        try {
            $methods = Methods::load(new Config(methodsFile: $file));
            self::assertSame(['card', 'nordea_ob_fi'], array_column($methods, 'source'));

            file_put_contents($file, json_encode([['source' => 'x y', 'display_name' => 'X', 'kind' => 'bank']]));
            $this->expectException(\RuntimeException::class);
            Methods::load(new Config(methodsFile: $file));
        } finally {
            unlink($file);
        }
    }

    public function testReadsItsOwnAddressBehindAProxy(): void
    {
        self::assertSame('https://pay.shop.loc', (new Request('GET', '/', headers: ['host' => 'fake:80', 'x-forwarded-proto' => 'https', 'x-forwarded-host' => 'pay.shop.loc']))->baseUrl());
        self::assertSame('http://localhost:8080', (new Request('GET', '/', headers: ['host' => 'localhost:8080']))->baseUrl());
        self::assertSame('http://localhost', (new Request('GET', '/', headers: ['host' => 'evil.com/"><script>']))->baseUrl());
        self::assertSame('https://everypay.shop.loc', (new Config(publicUrl: 'https://everypay.shop.loc'))->baseUrl(new Request('GET', '/', headers: ['host' => 'fake'])));
    }

    public function testBadgesKeepOneSizeAndBreakALongName(): void
    {
        $short = Logo::svg('Coop Pank');
        $long = Logo::svg('VISA/MasterCard');

        self::assertSame(1, substr_count($short, '<text '));
        self::assertStringContainsString('>VISA/</text>', $long);
        self::assertStringContainsString('>MasterCard</text>', $long);
        self::assertStringContainsString('font-size="15"', $short);
        self::assertStringContainsString('font-size="15"', $long);
        self::assertStringContainsString('&lt;b&gt;', Logo::svg('<b>'));
    }

    public function testRefusesAnUnknownCallbackMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Config(callbackMode: 'later');
    }
}
