<?php

declare(strict_types=1);

namespace FakeEveryPay\Tests;

/**
 * The payment page as a customer uses it: the method choice, the method's buttons, the way back to the shop and the
 * callback.
 */
final class PaymentPageTest extends TestCase
{
    public function testListsTheMethodsWithThePreferredCountryFirst(): void
    {
        $payment = $this->createPayment(['preferred_country' => 'LT']);
        $page = $this->request('GET', self::local((string)$payment['payment_link']));

        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-source="card"', $page->body);
        self::assertStringContainsString('data-source="lhv_ob_ee"', $page->body);
        self::assertStringContainsString('data-source="paypal"', $page->body);
        self::assertLessThan(strpos($page->body, 'Banks in Estonia'), strpos($page->body, 'Banks in Lithuania'));
        self::assertStringContainsString('12.50 EUR', $page->body);
    }

    public function testCardPaymentSettlesSendsTheCallbackAndReturnsTheCustomer(): void
    {
        $payment = $this->createPayment(['order_reference' => 'T-4150']);
        $reference = (string)$payment['payment_reference'];

        $this->request('GET', self::local((string)$payment['payment_link']) . '?method_source=card');
        self::assertSame('waiting_for_3ds_response', $this->paymentStatus($reference)['payment_state']);
        self::assertCount(0, $this->sender->urls);

        $response = $this->request('POST', self::local((string)$payment['payment_link']), null, ['method_source' => 'card', 'outcome' => 'pay']);
        self::assertSame(303, $response->status);
        self::assertSame(self::RETURN . '?payment_reference=' . $reference . '&order_reference=T-4150', $response->headers['Location']);

        $status = $this->paymentStatus($reference);
        self::assertSame('settled', $status['payment_state']);
        self::assertSame('card', $status['payment_method']);
        self::assertSame('4444', $status['cc_details']['last_four_digits']);
        self::assertSame('2026-12-18T10:00:00Z', $status['transaction_time']);

        self::assertCount(1, $this->sender->urls);
        self::assertStringStartsWith(self::CALLBACK . '?', $this->sender->urls[0]);
        self::assertSame(['payment_reference' => $reference, 'order_reference' => 'T-4150', 'event_name' => 'status_updated'], $this->sender->lastQuery());
    }

    public function testKeepsTheCustomerUrlsOwnQueryAndFragment(): void
    {
        $payment = $this->createPayment(['order_reference' => 'o1', 'customer_url' => 'https://shop.example.com/return?lang=en#top']);
        $response = $this->pay($payment, 'card', 'pay');

        self::assertSame('https://shop.example.com/return?lang=en&payment_reference=' . $payment['payment_reference'] . '&order_reference=o1#top', $response->headers['Location']);
    }

    public function testBankDeclineFailsWithTheBanksError(): void
    {
        $payment = $this->createPayment();
        $this->request('GET', self::local((string)$payment['payment_link']) . '?method_source=swedbank_ob_ee');
        self::assertSame('waiting_for_sca', $this->paymentStatus((string)$payment['payment_reference'])['payment_state']);

        $this->request('POST', self::local((string)$payment['payment_link']), null, ['method_source' => 'swedbank_ob_ee', 'outcome' => 'decline']);
        $status = $this->paymentStatus((string)$payment['payment_reference']);

        self::assertSame('failed', $status['payment_state']);
        self::assertSame(['code' => 3501, 'message' => 'Payment rejected by bank'], $status['processing_error']);
        self::assertSame('RJCT', $status['ob_details']['ob_payment_state']);
    }

    public function testCardDeclineFailsWithTheIssuersError(): void
    {
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'decline');

        self::assertSame(3001, $this->paymentStatus((string)$payment['payment_reference'])['processing_error']['code']);
    }

    public function testCancelOnTheChoicePageAbandonsThePayment(): void
    {
        $payment = $this->createPayment();
        $response = $this->request('POST', self::local((string)$payment['payment_link']), null, ['outcome' => 'cancel']);
        $status = $this->paymentStatus((string)$payment['payment_reference']);

        self::assertSame(303, $response->status);
        self::assertSame('abandoned', $status['payment_state']);
        self::assertSame(['code' => 6000, 'message' => 'Abandoned'], $status['processing_error']);
        self::assertSame('abandoned', $this->sender->lastQuery()['event_name']);
    }

    public function testABankThatConfirmsLaterSettlesWhenTheTimeIsUp(): void
    {
        $payment = $this->createPayment();
        $reference = (string)$payment['payment_reference'];
        $this->pay($payment, 'lhv_ob_ee', 'processing');

        $status = $this->paymentStatus($reference);
        self::assertSame('sent_for_processing', $status['payment_state']);
        self::assertSame('ACSP', $status['ob_details']['ob_payment_state']);
        self::assertCount(1, $this->sender->urls);

        $this->clock->advance(9);
        self::assertSame(['advanced' => 0, 'delivered' => 0], $this->app->tick());
        $this->clock->advance(1);
        self::assertSame(['advanced' => 1, 'delivered' => 1], $this->app->tick());

        $status = $this->paymentStatus($reference);
        self::assertSame('settled', $status['payment_state']);
        self::assertSame('ACSC', $status['ob_details']['ob_payment_state']);
        self::assertCount(2, $this->sender->urls);
    }

    public function testTheStateIsRightOnReadEvenWithoutTheWorker(): void
    {
        $payment = $this->createPayment();
        $this->pay($payment, 'seb_ob_lv', 'processing_fail');
        $this->clock->advance(10);
        $status = $this->paymentStatus((string)$payment['payment_reference']);

        self::assertSame('failed', $status['payment_state']);
        self::assertSame(3501, $status['processing_error']['code']);
    }

    public function testOnlyABankCanAnswerLater(): void
    {
        $payment = $this->createPayment();
        $response = $this->pay($payment, 'card', 'processing');

        self::assertSame(400, $response->status);
        self::assertSame('waiting_for_3ds_response', $this->paymentStatus((string)$payment['payment_reference'])['payment_state']);
    }

    public function testASecondClickChangesNothingAndSendsNoSecondCallback(): void
    {
        $payment = $this->createPayment();
        $this->pay($payment, 'paypal', 'pay');
        $response = $this->request('POST', self::local((string)$payment['payment_link']), null, ['method_source' => 'paypal', 'outcome' => 'decline']);

        self::assertSame(303, $response->status);
        self::assertSame('settled', $this->paymentStatus((string)$payment['payment_reference'])['payment_state']);
        self::assertCount(1, $this->sender->urls);
    }

    public function testAFinishedPaymentShowsItsStateAndTheWayBack(): void
    {
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');
        $page = $this->request('GET', self::local((string)$payment['payment_link']) . '?method_source=card');

        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-state="settled"', $page->body);
        self::assertStringContainsString('data-return', $page->body);
    }

    public function testEscapesTheOrderReference(): void
    {
        $payment = $this->createPayment(['order_reference' => "it's(1)"]);
        $page = $this->request('GET', self::local((string)$payment['payment_link']));

        self::assertStringContainsString('it&#039;s(1)', $page->body);
        self::assertStringNotContainsString("it's(1)", $page->body);
    }

    public function testRefusesAnUnknownMethodOrOutcome(): void
    {
        $payment = $this->createPayment();
        $path = self::local((string)$payment['payment_link']);

        self::assertSame(404, $this->request('GET', $path . '?method_source=nope')->status);
        self::assertSame(400, $this->request('POST', $path, null, ['method_source' => 'card', 'outcome' => 'steal'])->status);
        self::assertSame(400, $this->request('POST', $path, null, ['outcome' => 'pay'])->status);
        self::assertSame(404, $this->request('GET', '/lp/0000000000000000')->status);
    }

    public function testDrawsAMethodsLogo(): void
    {
        $response = $this->request('GET', '/assets/methods/coop_ob_ee.svg');

        self::assertSame(200, $response->status);
        self::assertSame('image/svg+xml', $response->headers['Content-Type']);
        self::assertStringContainsString('Coop Pank', $response->body);
        self::assertSame(404, $this->request('GET', '/assets/methods/nope.svg')->status);
    }

    public function testDashboardListsThePayments(): void
    {
        $this->createPayment(['order_reference' => 'T-9']);
        $page = $this->request('GET', '/');

        self::assertSame(200, $page->status);
        self::assertStringContainsString('http://fake.test/api', $page->body);
        self::assertStringContainsString('T-9', $page->body);
    }
}
