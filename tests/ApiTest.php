<?php

declare(strict_types=1);

namespace FakeEveryPay\Tests;

use FakeEveryPay\Methods;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The API under /api as a shop calls it.
 */
final class ApiTest extends TestCase
{
    public function testCreatesAPaymentWithEveryPaysFields(): void
    {
        $payment = $this->createPayment(['order_reference' => 'T-4150', 'amount' => '12.30', 'customer_ip' => '203.0.113.7']);

        self::assertSame('initial', $payment['payment_state']);
        self::assertSame('T-4150', $payment['order_reference']);
        self::assertSame(12.3, $payment['initial_amount']);
        self::assertSame(12.3, $payment['standing_amount']);
        self::assertSame('EUR', $payment['currency']);
        self::assertSame('EUR3D1', $payment['account_name']);
        self::assertSame(self::USER, $payment['api_username']);
        self::assertSame('203.0.113.7', $payment['customer_ip']);
        self::assertSame('2026-12-18T10:00:00Z', $payment['payment_created_at']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string)$payment['payment_reference']);
        self::assertMatchesRegularExpression('~^http://fake\.test/lp/[a-f0-9]{16}$~', (string)$payment['payment_link']);
        self::assertArrayNotHasKey('mobile_access_token', $payment);

        $methods = (array)$payment['payment_methods'];
        self::assertCount(count(Methods::defaults()), $methods);
        self::assertSame('card', $methods[0]['source']);
        self::assertSame($payment['payment_link'] . '?method_source=card', $methods[0]['payment_link']);
        self::assertSame('http://fake.test/assets/methods/card.svg', $methods[0]['logo_url']);
        self::assertFalse($methods[0]['applepay_available']);
    }

    public function testAnswersAmountsAsNumbersWithAFraction(): void
    {
        $response = $this->apiPost('/v4/payments/oneoff', ['account_name' => 'EUR3D1', 'amount' => 12, 'order_reference' => 'a1', 'customer_url' => self::RETURN]);

        self::assertStringContainsString('"initial_amount":12.0', $response->body);
    }

    public function testGivesAMobileAccessTokenForMobilePayments(): void
    {
        $payment = $this->createPayment(['mobile_payment' => true]);

        self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/', (string)$payment['mobile_access_token']);
    }

    public function testRefusesAWrongSecret(): void
    {
        $response = $this->request('POST', '/api/v4/payments/oneoff', ['api_username' => self::USER], [], [self::USER, 'wrong']);

        self::assertSame(401, $response->status);
        self::assertSame(['error' => ['code' => 4999, 'message' => '401 Unauthorized']], $response->data());
    }

    public function testRefusesARequestWithoutCredentials(): void
    {
        self::assertSame(401, $this->request('GET', '/api/v4/payments/abc?api_username=' . self::USER)->status);
        self::assertSame(401, $this->request('POST', '/api/v4/payments/oneoff', ['api_username' => self::USER])->status);
    }

    public function testRefusesAnApiUsernameOtherThanTheAuthorizedOne(): void
    {
        $response = $this->apiPost('/v4/payments/oneoff', ['api_username' => 'someone-else-000']);

        self::assertSame(400, $response->status);
        self::assertSame(4997, $response->data()['error']['code']);
    }

    public function testRefusesAGetWithoutApiUsername(): void
    {
        $response = $this->request('GET', '/api/v4/processing_accounts/EUR3D1', null, [], [self::USER, self::SECRET]);

        self::assertSame(400, $response->status);
        self::assertSame('Validation failed: api_username is missing', $response->data()['error']['message']);
    }

    public function testRefusesATimestampOutsideFiveMinutes(): void
    {
        $response = $this->apiPost('/v4/payments/oneoff', ['timestamp' => '2026-12-18T09:54:59Z']);

        self::assertSame(400, $response->status);
        self::assertSame(['code' => 4997, 'message' => 'The timestamp is not valid'], $response->data()['error']);
    }

    public function testAcceptsATimestampWithAnOffset(): void
    {
        $this->createPayment(['timestamp' => '2026-12-18T12:03:00+02:00']);
        $this->addToAssertionCount(1);
    }

    public function testRefusesANonceSentTwice(): void
    {
        $this->createPayment(['nonce' => 'same-nonce']);
        $response = $this->apiPost('/v4/payments/oneoff', ['nonce' => 'same-nonce', 'account_name' => 'EUR3D1', 'amount' => 1, 'order_reference' => 'b2', 'customer_url' => self::RETURN]);

        self::assertSame(400, $response->status);
        self::assertSame('Validation failed: nonce has already been used', $response->data()['error']['message']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: int, 2: string}>
     */
    public static function invalidPayments(): array
    {
        return [
            'no customer_url' => [['customer_url' => ''], 4997, 'Validation failed: customer_url is missing'],
            'three decimals' => [['amount' => 12.345], 4997, 'Validation failed: amount is invalid'],
            'zero amount' => [['amount' => 0], 4997, 'Validation failed: amount is invalid'],
            'negative amount' => [['amount' => -5], 4997, 'Validation failed: amount is invalid'],
            'unknown account' => [['account_name' => 'USD3D1'], 4997, 'Validation failed: account_name is invalid'],
            'space in order reference' => [['order_reference' => 'order 1'], 4997, 'Validation failed: order_reference is invalid'],
            'order reference too long' => [['order_reference' => str_repeat('a', 256)], 4997, 'Validation failed: order_reference is invalid'],
            'localhost customer_url' => [['customer_url' => 'http://localhost:8000/return'], 4097, 'Validation failed: customer_url is invalid'],
            'IP customer_url' => [['customer_url' => 'https://127.0.0.1/return'], 4097, 'Validation failed: customer_url is invalid'],
            'ftp customer_url' => [['customer_url' => 'ftp://shop.example.com/'], 4097, 'Validation failed: customer_url is invalid'],
            'Finland as preferred_country' => [['preferred_country' => 'FI'], 4097, 'Validation failed: preferred_country does not have a valid value'],
            'unknown locale' => [['locale' => 'xx'], 4997, 'Validation failed: locale does not have a valid value'],
            'bad email' => [['email' => 'not an email'], 4997, 'Validation failed: email is invalid'],
            'bad phone' => [['phone_number' => ['country_code' => '372', 'number' => '12']], 4997, 'Validation failed: phone_number is invalid'],
            'token payment' => [['request_token' => true, 'token_agreement' => 'unscheduled'], 4025, 'Token payments are disabled for the current shop'],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @param int $code
     * @param string $message
     */
    #[DataProvider('invalidPayments')]
    public function testRefusesAnInvalidPayment(array $fields, int $code, string $message): void
    {
        $response = $this->apiPost('/v4/payments/oneoff', $fields + ['account_name' => 'EUR3D1', 'amount' => 10, 'order_reference' => 'c3', 'customer_url' => self::RETURN]);

        self::assertSame(400, $response->status, $response->body);
        self::assertSame(['code' => $code, 'message' => $message], $response->data()['error']);
    }

    public function testAcceptsTheFieldsOfEveryPaysExample(): void
    {
        $payment = $this->createPayment([
            'order_reference' => "84005a6c/x-1?:().,'+",
            'phone_number' => ['country_code' => 372, 'number' => 7878419],
            'preferred_country' => 'EE',
            'payment_description' => 'example.com 84005a6c',
            'structured_reference' => '5705872',
            'billing_city' => 'Tallinn',
            'integration_details' => ['integration' => 'Custom', 'software' => 'eCommerce', 'version' => '2.1'],
        ]);

        self::assertSame("84005a6c/x-1?:().,'+", $payment['order_reference']);
    }

    public function testAllowsALocalCustomerUrlWhenTold(): void
    {
        $this->boot(['allowLocalCustomerUrl' => true]);
        $payment = $this->createPayment(['customer_url' => 'http://localhost:8000/return']);

        self::assertSame('http://localhost:8000/return', $payment['customer_url']);
    }

    public function testRefusesAnOrderReferenceThatWasPaid(): void
    {
        $first = $this->createPayment(['order_reference' => 'T-1']);
        $this->createPayment(['order_reference' => 'T-1']);
        $this->pay($first, 'card', 'pay');
        $response = $this->apiPost('/v4/payments/oneoff', ['account_name' => 'EUR3D1', 'amount' => 10, 'order_reference' => 'T-1', 'customer_url' => self::RETURN]);

        self::assertSame(400, $response->status);
        self::assertSame(['code' => 4024, 'message' => "The order reference 'T-1' has already been successfully paid"], $response->data()['error']);
    }

    public function testRefusesAnyReuseOfAnOrderReferenceWhenTold(): void
    {
        $this->boot(['orderReferenceCheck' => 'any']);
        $this->createPayment(['order_reference' => 'T-2']);
        $response = $this->apiPost('/v4/payments/oneoff', ['account_name' => 'EUR3D1', 'amount' => 10, 'order_reference' => 'T-2', 'customer_url' => self::RETURN]);

        self::assertSame(['code' => 2050, 'message' => 'The order reference has already been used'], $response->data()['error']);
    }

    public function testAnswersTheStateOfAPayment(): void
    {
        $payment = $this->createPayment();
        $status = $this->paymentStatus((string)$payment['payment_reference']);

        self::assertSame('initial', $status['payment_state']);
        self::assertNull($status['payment_method']);
        self::assertSame($payment['payment_link'], $status['payment_link']);
        self::assertSame('buyer@example.com', $status['email']);
        self::assertMatchesRegularExpression('/^\d{6}$/', (string)$status['stan']);
        self::assertArrayNotHasKey('processing_error', $status);
    }

    public function testAnswersAnUnknownPaymentWith422(): void
    {
        $response = $this->apiGet('/v4/payments/' . str_repeat('0', 64));

        self::assertSame(422, $response->status);
        self::assertSame(4997, $response->data()['error']['code']);
    }

    public function testListsTheProcessingAccountsMethods(): void
    {
        $response = $this->apiGet('/v4/processing_accounts/EUR3D1?amount=12.50');
        $data = $response->data();

        self::assertSame(200, $response->status);
        self::assertSame('EUR3D1', $data['account_name']);
        self::assertSame('EUR', $data['currency']);
        self::assertFalse($data['pre_authorisation']);
        self::assertNull($data['payment_methods'][0]['payment_link']);
        $lhv = array_values(array_filter($data['payment_methods'], static fn (array $method): bool => $method['source'] === 'lhv_ob_ee'))[0];
        self::assertSame(['source' => 'lhv_ob_ee', 'display_name' => 'LHV', 'country_code' => 'EE', 'payment_link' => null, 'logo_url' => 'http://fake.test/assets/methods/lhv_ob_ee.svg', 'tokenization_supported' => false, 'agreements_supported' => false], $lhv);
    }

    public function testNarrowsTheMethodsToTheConfiguredOnes(): void
    {
        $this->boot(['methods' => ['card', 'swedbank_ob_ee']]);
        $data = $this->apiGet('/v4/processing_accounts/EUR3D1')->data();

        self::assertSame(['card', 'swedbank_ob_ee'], array_column($data['payment_methods'], 'source'));
    }

    public function testRefusesAnUnknownProcessingAccount(): void
    {
        self::assertSame(400, $this->apiGet('/v4/processing_accounts/USD3D1')->status);
    }

    public function testListsTheAccountsAndTheShop(): void
    {
        $this->boot(['accounts' => ['EUR3D1', 'USD3D1']]);

        self::assertSame(['EUR', 'USD'], array_column($this->apiGet('/v4/processing_accounts')->data()['processing_accounts'], 'currency'));
        self::assertSame(1, $this->apiGet('/v4/shops')->data()['shops'][0]['id']);
        self::assertCount(2, $this->apiGet('/v4/shops/1')->data()['processing_accounts']);
    }

    public function testRefundsInPartsAndRefusesMoreThanIsLeft(): void
    {
        $payment = $this->createPayment();
        $reference = (string)$payment['payment_reference'];
        $this->pay($payment, 'card', 'pay');

        $response = $this->apiPost('/v4/payments/refund', ['payment_reference' => $reference, 'amount' => 5]);
        self::assertSame(201, $response->status, $response->body);
        self::assertSame('refunded', $response->data()['payment_state']);
        self::assertSame(7.5, $response->data()['standing_amount']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string)$response->data()['transaction_reference']);

        $response = $this->apiPost('/v4/payments/refund', ['payment_reference' => $reference, 'amount' => 8]);
        self::assertSame(['code' => 4033, 'message' => 'Can not be refunded'], $response->data()['error']);

        $response = $this->apiPost('/v4/payments/refund', ['payment_reference' => $reference, 'amount' => 7.5]);
        self::assertSame(0.0, $response->data()['standing_amount']);
    }

    public function testRefundSendsARefundedCallbackWithTheWorker(): void
    {
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');
        $this->apiPost('/v4/payments/refund', ['payment_reference' => $payment['payment_reference'], 'amount' => 12.5]);

        self::assertCount(1, $this->sender->urls);
        $this->app->tick();
        self::assertCount(2, $this->sender->urls);
        self::assertSame('refunded', $this->sender->lastQuery()['event_name']);
    }

    public function testRefusesARefundOfAnUnpaidPayment(): void
    {
        $payment = $this->createPayment();
        $response = $this->apiPost('/v4/payments/refund', ['payment_reference' => $payment['payment_reference'], 'amount' => 1]);

        self::assertSame(4033, $response->data()['error']['code']);
    }

    public function testCapturesAndVoidsWithPreAuthorisation(): void
    {
        $this->boot(['preAuthorisation' => true]);
        $first = $this->createPayment();
        $this->pay($first, 'card', 'pay');
        self::assertSame('authorised', $this->paymentStatus((string)$first['payment_reference'])['payment_state']);

        $response = $this->apiPost('/v4/payments/capture', ['payment_reference' => $first['payment_reference'], 'amount' => 10]);
        self::assertSame(201, $response->status, $response->body);
        self::assertSame('settled', $response->data()['payment_state']);
        self::assertSame(10.0, $response->data()['standing_amount']);

        $second = $this->createPayment();
        $this->pay($second, 'card', 'pay');
        $response = $this->apiPost('/v4/payments/void', ['payment_reference' => $second['payment_reference'], 'reason' => 'Fraud']);
        self::assertSame(['api_username', 'payment_reference', 'transaction_time', 'payment_state'], array_keys($response->data()));
        self::assertSame('voided', $response->data()['payment_state']);

        $response = $this->apiPost('/v4/payments/void', ['payment_reference' => $first['payment_reference']]);
        self::assertSame(['code' => 4016, 'message' => 'Can not void non-authorized payment'], $response->data()['error']);
    }

    public function testRefusesACaptureOfASettledPayment(): void
    {
        $payment = $this->createPayment();
        $this->pay($payment, 'card', 'pay');
        $response = $this->apiPost('/v4/payments/capture', ['payment_reference' => $payment['payment_reference'], 'amount' => 1]);

        self::assertSame(4005, $response->data()['error']['code']);
    }

    public function testAnswersTheEndpointsItDoesNotImplementWith501(): void
    {
        $response = $this->apiPost('/v4/payments/cit', []);

        self::assertSame(501, $response->status);
        self::assertStringContainsString('does not implement POST /api/v4/payments/cit', $response->data()['error']['message']);
        self::assertSame(404, $this->apiGet('/v4/nothing')->status);
    }
}
