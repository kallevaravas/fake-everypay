<?php

declare(strict_types=1);

namespace FakeEveryPay\Tests;

/**
 * Callback delivery: retries, giving up, async mode, no callback address.
 */
final class CallbackTest extends TestCase
{
    public function testACallbackWithoutA2xxAnswerIsTriedAgain(): void
    {
        $this->sender->status = 503;
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');

        $callback = $this->callbacks((string)$payment['payment_reference'])[0];
        self::assertSame('pending', $callback['status']);
        self::assertSame(1, $callback['attempts']);
        self::assertSame(503, $callback['last_status']);
        self::assertSame('2026-12-18T10:00:05Z', $callback['next_attempt_at']);

        $this->clock->advance(4);
        $this->app->tick();
        self::assertCount(1, $this->sender->urls);

        $this->clock->advance(1);
        $this->sender->status = 200;
        $this->app->tick();
        $callback = $this->callbacks((string)$payment['payment_reference'])[0];
        self::assertCount(2, $this->sender->urls);
        self::assertSame('sent', $callback['status']);
        self::assertSame('2026-12-18T10:00:05Z', $callback['sent_at']);
    }

    public function testACallbackIsMarkedFailedWhenTheTriesAreUsedUp(): void
    {
        $this->boot(['callbackRetries' => [5]]);
        $this->sender->status = 0;
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');
        $this->clock->advance(5);
        $this->app->tick();
        $this->clock->advance(600);
        $this->app->tick();

        $callback = $this->callbacks((string)$payment['payment_reference'])[0];
        self::assertSame('failed', $callback['status']);
        self::assertSame(2, $callback['attempts']);
        self::assertSame('Connection refused', $callback['last_error']);
        self::assertCount(2, $this->sender->urls);
    }

    public function testAsyncModeSendsTheCallbackWithTheWorker(): void
    {
        $this->boot(['callbackMode' => 'async']);
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');

        self::assertSame([], $this->sender->urls);
        $this->app->tick();
        self::assertCount(1, $this->sender->urls);
    }

    public function testNoCallbackAddressMeansNoCallbacks(): void
    {
        $this->boot(['callbackUrl' => '']);
        $payment = $this->createPayment();
        $response = $this->pay($payment, 'card', 'pay');

        self::assertSame(303, $response->status);
        self::assertSame([], $this->sender->urls);
        self::assertSame([], $this->callbacks((string)$payment['payment_reference']));
    }

    public function testKeepsTheCallbackAddressesOwnQuery(): void
    {
        $this->boot(['callbackUrl' => 'https://shop.example.com/cb?shop=2']);
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');

        self::assertStringStartsWith('https://shop.example.com/cb?shop=2&payment_reference=', $this->sender->urls[0]);
    }

    /**
     * The payment's callbacks from the control API, newest first.
     *
     * @param string $reference
     * @return list<array<string, mixed>>
     */
    private function callbacks(string $reference): array
    {
        return $this->request('GET', '/_fake/callbacks?payment_reference=' . $reference)->data()['callbacks'];
    }
}
