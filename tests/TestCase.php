<?php

declare(strict_types=1);

namespace FakeEveryPay\Tests;

use FakeEveryPay\App;
use FakeEveryPay\Config;
use FakeEveryPay\Request;
use FakeEveryPay\Response;
use FakeEveryPay\Store;

/**
 * Runs the fake in the test's own process: an in-memory database, a clock that stands still and a sender that records
 * the callbacks. Requests are built directly and answered by App::handle().
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected const USER = 'fake-everypay-01';
    protected const SECRET = 'fake-everypay-api-secret-1234567';
    protected const CALLBACK = 'https://shop.example.com/everypay/callback';
    protected const RETURN = 'https://shop.example.com/return';

    protected App $app;
    protected FixedClock $clock;
    protected RecordingSender $sender;

    protected function setUp(): void
    {
        $this->boot();
    }

    /**
     * Starts the fake again with settings of the test's own over the defaults (a callback address is set).
     *
     * @param array<string, mixed> $settings Config's named arguments
     * @return void
     */
    protected function boot(array $settings = []): void
    {
        $this->clock = new FixedClock();
        $this->sender = new RecordingSender();
        $config = new Config(...($settings + ['callbackUrl' => self::CALLBACK]));
        $this->app = new App($config, Store::connect(':memory:'), $this->clock, $this->sender);
    }

    /**
     * A request to the fake, as the shop or the browser at http://fake.test sends it.
     *
     * @param string $method
     * @param string $path with or without a query
     * @param array<string, mixed>|null $json a JSON body
     * @param array<string, mixed> $form form fields
     * @param array{0: string, 1: string}|null $auth Basic auth user and password
     * @return Response
     */
    protected function request(string $method, string $path, ?array $json = null, array $form = [], ?array $auth = null): Response
    {
        $parts = parse_url($path);
        parse_str($parts['query'] ?? '', $query);

        return $this->app->handle(new Request(
            $method,
            $parts['path'] ?? '/',
            $query,
            $form,
            $json !== null ? (string)json_encode($json) : '',
            ['host' => 'fake.test'] + ($json !== null ? ['content-type' => 'application/json'] : []),
            $auth[0] ?? null,
            $auth[1] ?? null,
        ));
    }

    /**
     * A GET to the API with the right credentials and api_username.
     *
     * @param string $path after /api
     * @return Response
     */
    protected function apiGet(string $path): Response
    {
        return $this->request('GET', '/api' . $path . (str_contains($path, '?') ? '&' : '?') . 'api_username=' . self::USER, null, [], [self::USER, self::SECRET]);
    }

    /**
     * A POST to the API with the right credentials, api_username, a fresh nonce and the clock's timestamp.
     *
     * @param string $path after /api
     * @param array<string, mixed> $body
     * @return Response
     */
    protected function apiPost(string $path, array $body): Response
    {
        $body += ['api_username' => self::USER, 'nonce' => bin2hex(random_bytes(8)), 'timestamp' => $this->clock->now()->format('Y-m-d\TH:i:s\Z')];

        return $this->request('POST', '/api' . $path, $body, [], [self::USER, self::SECRET]);
    }

    /**
     * Creates a payment of 12.50 and returns the answer's data.
     *
     * @param array<string, mixed> $fields over the defaults
     * @return array<string, mixed>
     */
    protected function createPayment(array $fields = []): array
    {
        $response = $this->apiPost('/v4/payments/oneoff', $fields + [
            'account_name' => 'EUR3D1',
            'amount' => 12.5,
            'order_reference' => 'order-' . bin2hex(random_bytes(4)),
            'customer_url' => self::RETURN,
            'email' => 'buyer@example.com',
            'locale' => 'et',
        ]);
        self::assertSame(201, $response->status, $response->body);

        return $response->data();
    }

    /**
     * The payment's state as the API answers it.
     *
     * @param string $reference
     * @return array<string, mixed>
     */
    protected function paymentStatus(string $reference): array
    {
        $response = $this->apiGet('/v4/payments/' . $reference);
        self::assertSame(200, $response->status, $response->body);

        return $response->data();
    }

    /**
     * The path of a link the fake gave out (http://fake.test/lp/...).
     *
     * @param string $url
     * @return string
     */
    protected static function local(string $url): string
    {
        self::assertStringStartsWith('http://fake.test/', $url);

        return substr($url, strlen('http://fake.test'));
    }

    /**
     * Opens a method's page and presses one of its buttons; returns the redirect.
     *
     * @param array<string, mixed> $payment the oneoff answer
     * @param string $source
     * @param string $outcome
     * @return Response
     */
    protected function pay(array $payment, string $source, string $outcome): Response
    {
        $page = $this->request('GET', self::local((string)$payment['payment_link']) . '?method_source=' . $source);
        self::assertSame(200, $page->status, $page->body);

        return $this->request('POST', self::local((string)$payment['payment_link']), null, ['method_source' => $source, 'outcome' => $outcome]);
    }
}
