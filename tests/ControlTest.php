<?php

declare(strict_types=1);

namespace FakeEveryPay\Tests;

/**
 * The test control API under /_fake.
 */
final class ControlTest extends TestCase
{
    public function testAnswersItsHealth(): void
    {
        self::assertSame(['ok' => true, 'version' => \FakeEveryPay\App::VERSION], $this->request('GET', '/_fake/health')->data());
    }

    public function testFindsPaymentsByOrderReference(): void
    {
        $this->createPayment(['order_reference' => 'T-1']);
        $payment = $this->createPayment(['order_reference' => 'T-2']);
        $found = $this->request('GET', '/_fake/payments?order_reference=T-2')->data()['payments'];

        self::assertCount(1, $found);
        self::assertSame($payment['payment_reference'], $found[0]['payment_reference']);
        self::assertSame('T-2', $found[0]['fake']['request']['order_reference']);
    }

    public function testPutsAPaymentInAStateAndSendsTheCallback(): void
    {
        $payment = $this->createPayment();
        $response = $this->request('POST', '/_fake/payments/' . $payment['payment_reference'] . '/state', ['state' => 'chargebacked']);

        self::assertSame(200, $response->status, $response->body);
        self::assertSame('chargebacked', $response->data()['payment']['payment_state']);
        self::assertSame('sent', $response->data()['callback']['status']);
        self::assertSame('chargebacked', $this->sender->lastQuery()['event_name']);
    }

    public function testAForcedFailureGetsTheMethodsErrorOrTheOneGiven(): void
    {
        $payment = $this->createPayment();
        $this->request('GET', self::local((string)$payment['payment_link']) . '?method_source=luminor_ob_lt');
        $failed = $this->request('POST', '/_fake/payments/' . $payment['payment_reference'] . '/state', ['state' => 'failed', 'callback' => false])->data()['payment'];
        self::assertSame(3501, $failed['processing_error']['code']);
        self::assertSame([], $this->sender->urls);

        $failed = $this->request('POST', '/_fake/payments/' . $payment['payment_reference'] . '/state', ['state' => 'failed', 'error_code' => 3598, 'error_message' => 'Authentication failed/cancelled'])->data()['payment'];
        self::assertSame(['code' => 3598, 'message' => 'Authentication failed/cancelled'], $failed['processing_error']);
    }

    public function testAcceptsFormFieldsToo(): void
    {
        $payment = $this->createPayment();
        $response = $this->request('POST', '/_fake/payments/' . $payment['payment_reference'] . '/state', null, ['state' => 'settled', 'callback' => '0']);

        self::assertSame('settled', $response->data()['payment']['payment_state']);
        self::assertNull($response->data()['callback']);
    }

    public function testRefusesAnUnknownState(): void
    {
        $payment = $this->createPayment();

        self::assertSame(400, $this->request('POST', '/_fake/payments/' . $payment['payment_reference'] . '/state', ['state' => 'paid'])->status);
        self::assertSame(404, $this->request('POST', '/_fake/payments/' . str_repeat('a', 64) . '/state', ['state' => 'settled'])->status);
    }

    public function testSendsACallbackAgain(): void
    {
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');
        $response = $this->request('POST', '/_fake/payments/' . $payment['payment_reference'] . '/callback', []);

        self::assertSame('sent', $response->data()['callback']['status']);
        self::assertCount(2, $this->sender->urls);
        self::assertSame($this->sender->urls[0], $this->sender->urls[1]);
    }

    public function testRefusesToSendACallbackWithoutAnAddress(): void
    {
        $this->boot(['callbackUrl' => '']);
        $payment = $this->createPayment();

        self::assertSame(409, $this->request('POST', '/_fake/payments/' . $payment['payment_reference'] . '/callback', [])->status);
    }

    public function testShowsAPaymentWithItsCallbacksAndTransactions(): void
    {
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');
        $this->apiPost('/v4/payments/refund', ['payment_reference' => $payment['payment_reference'], 'amount' => 2]);
        $view = $this->request('GET', '/_fake/payments/' . $payment['payment_reference'])->data()['payment'];

        self::assertSame('refunded', $view['payment_state']);
        self::assertSame('refund', $view['fake']['transactions'][0]['type']);
        self::assertSame(200, $view['fake']['transactions'][0]['amount']);
        self::assertCount(2, $view['fake']['callbacks']);
    }

    public function testResetForgetsEverything(): void
    {
        $this->createPayment();
        self::assertSame(['ok' => true], $this->request('POST', '/_fake/reset')->data());
        self::assertSame([], $this->request('GET', '/_fake/payments')->data()['payments']);
    }

    public function testAnswersAnUnknownPathWith404(): void
    {
        self::assertSame(404, $this->request('GET', '/_fake/nothing')->status);
    }
}
