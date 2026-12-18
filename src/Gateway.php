<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The payments and their states, as EveryPay runs them: a payment starts initial; the customer picks a method
 * (waiting_for_3ds_response for a card, waiting_for_sca at a bank) and finishes it on the payment page as settled,
 * failed or abandoned, or a bank keeps it in sent_for_processing and answers later. The merchant refunds, captures
 * and voids through the API. Every change of state queues a callback.
 */
final class Gateway
{
    /** Every state EveryPay names */
    public const STATES = [
        'initial', 'waiting_for_3ds_response', 'waiting_for_sca', 'sent_for_processing', 'confirmed_3ds', 'authorised',
        'settled', 'failed', 'abandoned', 'voided', 'refunded', 'chargebacked',
    ];

    /** The states in which the customer can still act on the payment page */
    public const OPEN = ['initial', 'waiting_for_3ds_response', 'waiting_for_sca'];

    /** The states in which the order counts as paid, so its order reference cannot be paid again */
    public const PAID = ['settled', 'authorised', 'refunded', 'chargebacked'];

    /** The payment page's buttons: pay, a bank that confirms or rejects later, decline, cancel */
    public const OUTCOMES = ['pay', 'processing', 'processing_fail', 'decline', 'cancel'];

    /** The processing_error of a failed or abandoned payment, with EveryPay's codes and messages */
    private const ERRORS = [
        'card' => [3001, 'Payment rejected, refer to Card Issuer; Do not honor'],
        'bank' => [3501, 'Payment rejected by bank'],
        'paypal' => [4999, 'Failed to process a transaction because of technical errors'],
        'abandoned' => [6000, 'Abandoned'],
    ];

    /** The callback event of each state a payment can be put in; the others send status_updated */
    private const EVENTS = ['abandoned' => 'abandoned', 'refunded' => 'refunded', 'voided' => 'voided', 'chargebacked' => 'chargebacked'];

    /**
     * @param Store $store
     * @param Callbacks $callbacks
     * @param Clock $clock
     * @param Config $config
     * @param list<array{source: string, display_name: string, country_code: string|null, kind: string}> $methods
     */
    public function __construct(
        private readonly Store $store,
        private readonly Callbacks $callbacks,
        private readonly Clock $clock,
        private readonly Config $config,
        private readonly array $methods,
    ) {
    }

    /**
     * The payment methods on offer.
     *
     * @return list<array{source: string, display_name: string, country_code: string|null, kind: string}>
     */
    public function methods(): array
    {
        return $this->methods;
    }

    /**
     * Creates a one-off payment. An order reference that was paid already is refused (EveryPay's default), or one
     * used at all with FAKE_EVERYPAY_ORDER_REFERENCE_CHECK=any.
     *
     * @param array{account_name: string, amount: int, order_reference: string, customer_url: string, email: string|null, customer_ip: string|null, locale: string, preferred_country: string|null, mobile_payment: bool} $values from Validate::oneoff()
     * @param string $apiUsername
     * @param string $baseUrl the fake's address for the payment's links
     * @param array<string, mixed> $request the request as received
     * @return array<string, mixed> the payment
     */
    public function create(array $values, string $apiUsername, string $baseUrl, array $request): array
    {
        $check = $this->config->orderReferenceCheck;
        if ($check !== 'off' && $this->store->orderReferenceUsed($apiUsername, $values['order_reference'], $check === 'paid' ? self::PAID : null)) {
            throw $check === 'paid'
                ? new ApiError(400, 4024, "The order reference '{$values['order_reference']}' has already been successfully paid")
                : new ApiError(400, 2050, 'The order reference has already been used');
        }

        $now = Time::iso($this->clock->now());
        $reference = bin2hex(random_bytes(32));
        $this->store->insertPayment([
            'payment_reference' => $reference,
            'link_id' => bin2hex(random_bytes(8)),
            'api_username' => $apiUsername,
            'account_name' => $values['account_name'],
            'currency' => $this->config->currency($values['account_name']),
            'order_reference' => $values['order_reference'],
            'amount' => $values['amount'],
            'standing_amount' => $values['amount'],
            'state' => 'initial',
            'email' => $values['email'],
            'customer_ip' => $values['customer_ip'],
            'customer_url' => $values['customer_url'],
            'locale' => $values['locale'],
            'preferred_country' => $values['preferred_country'],
            'mobile_access_token' => $values['mobile_payment'] ? bin2hex(random_bytes(20)) : null,
            'base_url' => rtrim($baseUrl, '/'),
            'request' => json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (array)$this->store->payment($reference);
    }

    /**
     * The customer opened a method's page: the payment takes the method and waits for the customer, as at the bank
     * (waiting_for_sca) or in 3-D Secure (waiting_for_3ds_response). PayPal stays initial.
     *
     * @param array<string, mixed> $payment
     * @param array{source: string, display_name: string, country_code: string|null, kind: string} $method
     * @return array<string, mixed> the payment
     */
    public function choose(array $payment, array $method): array
    {
        $state = ['card' => 'waiting_for_3ds_response', 'bank' => 'waiting_for_sca'][$method['kind']] ?? 'initial';
        $this->store->updatePayment((string)$payment['payment_reference'], [
            'method_source' => $method['source'],
            'state' => $state,
            'updated_at' => Time::iso($this->clock->now()),
        ], self::OPEN);

        return (array)$this->store->payment((string)$payment['payment_reference']);
    }

    /**
     * The customer's button on the payment page. A payment finished already (a second click) is left as it is and
     * gets no second callback.
     *
     * @param array<string, mixed> $payment
     * @param array{source: string, display_name: string, country_code: string|null, kind: string}|null $method null
     *                                                                                                          only for cancel
     * @param string $outcome one of OUTCOMES
     * @return array{payment: array<string, mixed>, deliver: int|null} deliver: the callback to send before the
     *                                                                   customer goes back (sync mode)
     */
    public function outcome(array $payment, ?array $method, string $outcome): array
    {
        $kind = $method['kind'] ?? null;
        if (!in_array($outcome, self::OUTCOMES, true) || ($method === null && $outcome !== 'cancel')
            || (in_array($outcome, ['processing', 'processing_fail'], true) && $kind !== 'bank')) {
            throw new \InvalidArgumentException("Gateway::outcome: {$outcome} is not possible with this method");
        }
        $reference = (string)$payment['payment_reference'];
        $now = $this->clock->now();
        $changes = ['updated_at' => Time::iso($now), 'transaction_time' => Time::iso($now)];
        if ($method !== null) {
            $changes['method_source'] = $method['source'];
        }
        $event = 'status_updated';

        switch ($outcome) {
            case 'pay':
                // A card on a pre-authorisation account is only reserved; the merchant captures it later
                $changes['state'] = $kind === 'card' && $this->config->preAuthorisation ? 'authorised' : 'settled';
                $changes['details'] = $this->details((string)$kind, 'settled', null);
                break;
            case 'processing':
            case 'processing_fail':
                // The bank took the payment but answers later; advance() settles or fails it when the time is up
                $changes['state'] = 'sent_for_processing';
                $changes['next_state'] = $outcome === 'processing' ? 'settled' : 'failed';
                $changes['next_at'] = Time::iso($now->modify('+' . $this->config->processingSeconds . ' seconds'));
                $changes['details'] = $this->details('bank', 'sent_for_processing', null);
                break;
            case 'decline':
                [$changes['error_code'], $changes['error_message']] = self::ERRORS[$kind];
                $changes['state'] = 'failed';
                $changes['details'] = $kind === 'bank' ? $this->details('bank', 'failed', null) : null;
                break;
            default:
                [$changes['error_code'], $changes['error_message']] = self::ERRORS['abandoned'];
                $changes['state'] = 'abandoned';
                $event = 'abandoned';
        }

        if (!$this->store->updatePayment($reference, $changes, self::OPEN)) {
            return ['payment' => (array)$this->store->payment($reference), 'deliver' => null];
        }
        $payment = (array)$this->store->payment($reference);
        $sync = $this->config->callbackMode === 'sync';
        $id = $this->callbacks->queue($payment, $event, $sync);

        return ['payment' => $payment, 'deliver' => $sync ? $id : null];
    }

    /**
     * Gives the bank's later answer to every payment in sent_for_processing whose time is up (settled or failed),
     * each with its callback for the worker.
     *
     * @return int how many payments changed
     */
    public function advance(): int
    {
        $now = Time::iso($this->clock->now());
        $count = 0;
        foreach ($this->store->duePayments($now) as $payment) {
            $state = (string)$payment['next_state'];
            $changes = [
                'state' => $state,
                'next_state' => null,
                'next_at' => null,
                'details' => $this->details('bank', $state, is_string($payment['details']) ? $payment['details'] : null),
                'updated_at' => $now,
                'transaction_time' => $now,
            ];
            if ($state === 'failed') {
                [$changes['error_code'], $changes['error_message']] = self::ERRORS['bank'];
            }
            if ($this->store->updatePayment((string)$payment['payment_reference'], $changes, ['sent_for_processing'])) {
                $this->callbacks->queue((array)$this->store->payment((string)$payment['payment_reference']), 'status_updated', false);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Refunds a settled payment in full or in part. The state becomes refunded and standing_amount shows what is left.
     *
     * @param array<string, mixed> $payment
     * @param int $cents
     * @return array{payment: array<string, mixed>, transaction_reference: string}
     */
    public function refund(array $payment, int $cents): array
    {
        $standing = (int)$payment['standing_amount'];
        if (!in_array($payment['state'], ['settled', 'refunded'], true) || $cents > $standing) {
            throw new ApiError(400, 4033, 'Can not be refunded');
        }
        $now = Time::iso($this->clock->now());
        $reference = (string)$payment['payment_reference'];
        if (!$this->store->updatePayment($reference, ['standing_amount' => $standing - $cents, 'state' => 'refunded', 'updated_at' => $now, 'transaction_time' => $now], ['settled', 'refunded'])) {
            throw new ApiError(400, 4033, 'Can not be refunded');
        }
        $transaction = $this->store->addTransaction($reference, 'refund', $cents, $now);
        $payment = (array)$this->store->payment($reference);
        $this->callbacks->queue($payment, 'refunded', false);

        return ['payment' => $payment, 'transaction_reference' => $transaction];
    }

    /**
     * Captures an authorised card payment (pre-authorisation), all of it or less.
     *
     * @param array<string, mixed> $payment
     * @param int $cents
     * @return array<string, mixed> the payment
     */
    public function capture(array $payment, int $cents): array
    {
        if ($payment['state'] !== 'authorised') {
            throw new ApiError(400, 4005, "Can not capture a payment that is '{$payment['state']}'");
        }
        if ($cents > (int)$payment['amount']) {
            throw new ApiError(400, 4013, 'Amount exceeds current payment amount');
        }

        return $this->finish($payment, ['state' => 'settled', 'standing_amount' => $cents], 'capture', $cents, 'status_updated');
    }

    /**
     * Voids an authorised card payment that is not captured yet.
     *
     * @param array<string, mixed> $payment
     * @return array<string, mixed> the payment
     */
    public function void(array $payment): array
    {
        if ($payment['state'] !== 'authorised') {
            throw new ApiError(400, 4016, 'Can not void non-authorized payment');
        }

        return $this->finish($payment, ['state' => 'voided', 'standing_amount' => 0], 'void', null, 'voided');
    }

    /**
     * Puts a payment in any state (the test control API), with the processing_error EveryPay gives a failed or
     * abandoned payment unless one is given. Refunded and voided leave nothing standing.
     *
     * @param array<string, mixed> $payment
     * @param string $state one of STATES
     * @param array{0: int, 1: string}|null $error code and message
     * @param bool $callback whether to send a callback
     * @param string|null $event the callback's event_name instead of the state's own
     * @return array{payment: array<string, mixed>, callback: int|null}
     */
    public function force(array $payment, string $state, ?array $error, bool $callback, ?string $event): array
    {
        if (!in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException("Gateway::force: unknown state {$state}");
        }
        $kind = $this->kindOf($payment) ?? 'card';
        if ($error === null && $state === 'failed') {
            $error = self::ERRORS[$kind];
        } elseif ($error === null && $state === 'abandoned') {
            $error = self::ERRORS['abandoned'];
        }
        $now = Time::iso($this->clock->now());
        $changes = [
            'state' => $state,
            'next_state' => null,
            'next_at' => null,
            'error_code' => $error[0] ?? null,
            'error_message' => $error[1] ?? null,
            'updated_at' => $now,
            'transaction_time' => $now,
        ];
        if (in_array($state, ['refunded', 'voided'], true)) {
            $changes['standing_amount'] = 0;
        }
        if (in_array($state, ['settled', 'authorised', 'sent_for_processing', 'failed'], true) && $kind !== 'paypal') {
            $changes['details'] = $this->details($kind, $state, is_string($payment['details'] ?? null) ? $payment['details'] : null);
        }
        $reference = (string)$payment['payment_reference'];
        $this->store->updatePayment($reference, $changes);
        $payment = (array)$this->store->payment($reference);

        return ['payment' => $payment, 'callback' => $callback ? $this->callbacks->queue($payment, $event ?? (self::EVENTS[$state] ?? 'status_updated'), true) : null];
    }

    /**
     * A payment as EveryPay's GET /v4/payments/{payment_reference} answers it.
     *
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    public function present(array $payment): array
    {
        $link = $this->link($payment);
        $data = [
            'account_name' => $payment['account_name'],
            'order_reference' => $payment['order_reference'],
            'email' => $payment['email'],
            'customer_ip' => $payment['customer_ip'],
            'customer_url' => $payment['customer_url'],
            'payment_created_at' => $payment['created_at'],
            'initial_amount' => Money::amount((int)$payment['amount']),
            'standing_amount' => Money::amount((int)$payment['standing_amount']),
            'payment_reference' => $payment['payment_reference'],
            'payment_link' => $link,
            'payment_methods' => $this->methodList((string)$payment['base_url'], $link),
            'api_username' => $payment['api_username'],
            'warnings' => new \stdClass(),
            'stan' => sprintf('%06d', hexdec(substr((string)$payment['payment_reference'], 0, 6)) % 1000000),
            'fraud_score' => 0,
            'payment_state' => $payment['state'],
            'payment_method' => $payment['method_source'],
            'transaction_time' => $payment['transaction_time'],
        ];
        if ($payment['error_code'] !== null) {
            $data['processing_error'] = ['code' => (int)$payment['error_code'], 'message' => (string)$payment['error_message']];
        }
        $details = is_string($payment['details']) ? json_decode($payment['details'], true) : null;
        $kind = $this->kindOf($payment);
        if (is_array($details) && $kind === 'card') {
            $data['cc_details'] = $details;
        } elseif (is_array($details) && $kind === 'bank') {
            $data['ob_details'] = $details;
        }

        return $data;
    }

    /**
     * A new payment as POST /v4/payments/oneoff answers it.
     *
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    public function presentCreated(array $payment): array
    {
        $link = $this->link($payment);
        $data = [
            'account_name' => $payment['account_name'],
            'order_reference' => $payment['order_reference'],
            'email' => $payment['email'],
            'customer_ip' => $payment['customer_ip'],
            'customer_url' => $payment['customer_url'],
            'payment_created_at' => $payment['created_at'],
            'initial_amount' => Money::amount((int)$payment['amount']),
            'standing_amount' => Money::amount((int)$payment['standing_amount']),
            'payment_reference' => $payment['payment_reference'],
            'payment_link' => $link,
            'payment_methods' => $this->methodList((string)$payment['base_url'], $link),
            'api_username' => $payment['api_username'],
            'payment_state' => $payment['state'],
            'currency' => $payment['currency'],
            'descriptor_country' => 'EE',
        ];
        if ($payment['mobile_access_token'] !== null) {
            $data['mobile_access_token'] = $payment['mobile_access_token'];
        }

        return $data;
    }

    /**
     * The methods as EveryPay lists them: with each method's own payment link for a payment, without (null) for a
     * processing account.
     *
     * @param string $baseUrl
     * @param string|null $link the payment's link
     * @return list<array<string, mixed>>
     */
    public function methodList(string $baseUrl, ?string $link): array
    {
        return array_map(static function (array $method) use ($baseUrl, $link): array {
            $data = [
                'source' => $method['source'],
                'display_name' => $method['display_name'],
                'country_code' => $method['country_code'],
                'payment_link' => $link !== null ? Url::withQuery($link, ['method_source' => $method['source']]) : null,
                'logo_url' => $baseUrl . '/assets/methods/' . rawurlencode($method['source']) . '.svg',
                'tokenization_supported' => false,
                'agreements_supported' => false,
            ];
            if ($method['kind'] === 'card') {
                // The fake has no Apple Pay or Google Pay, so it tells the shop they are off
                $data += ['applepay_available' => false, 'googlepay_available' => false, 'applepay_custom_available' => false, 'googlepay_custom_available' => false, 'wallet_display_name' => 'fake-everypay'];
            }

            return $data;
        }, $this->methods);
    }

    /**
     * The payment's own payment page.
     *
     * @param array<string, mixed> $payment
     * @return string
     */
    public function link(array $payment): string
    {
        return $payment['base_url'] . '/lp/' . $payment['link_id'];
    }

    /**
     * Where the customer goes back to: customer_url with payment_reference and order_reference added, as EveryPay
     * sends them.
     *
     * @param array<string, mixed> $payment
     * @return string
     */
    public function returnUrl(array $payment): string
    {
        return Url::withQuery((string)$payment['customer_url'], [
            'payment_reference' => (string)$payment['payment_reference'],
            'order_reference' => (string)$payment['order_reference'],
        ]);
    }

    /**
     * The kind of the payment's method (card, bank, paypal), null when no method was chosen.
     *
     * @param array<string, mixed> $payment
     * @return string|null
     */
    public function kindOf(array $payment): ?string
    {
        return is_string($payment['method_source']) ? (Methods::find($this->methods, $payment['method_source'])['kind'] ?? null) : null;
    }

    /**
     * Finishes a capture or void: the change, its transaction and its callback.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $changes
     * @param string $type capture or void
     * @param int|null $cents
     * @param string $event
     * @return array<string, mixed> the payment
     */
    private function finish(array $payment, array $changes, string $type, ?int $cents, string $event): array
    {
        $now = Time::iso($this->clock->now());
        $reference = (string)$payment['payment_reference'];
        if (!$this->store->updatePayment($reference, $changes + ['updated_at' => $now, 'transaction_time' => $now], ['authorised'])) {
            throw new ApiError(400, 4999, 'Failed to process a transaction because of technical errors');
        }
        $this->store->addTransaction($reference, $type, $cents, $now);
        $payment = (array)$this->store->payment($reference);
        $this->callbacks->queue($payment, $event, false);

        return $payment;
    }

    /**
     * The payment's card details (cc_details) or bank details (ob_details), as JSON. The card is the well-known
     * Mastercard test number 5555 5555 5555 4444; the IBANs are zeros. A bank payment keeps its bank reference
     * from one state to the next.
     *
     * @param string $kind card, bank or paypal
     * @param string $state
     * @param string|null $previous the details so far
     * @return string|null
     */
    private function details(string $kind, string $state, ?string $previous): ?string
    {
        if ($kind === 'card') {
            return (string)json_encode([
                'bin' => '555555',
                'last_four_digits' => '4444',
                'month' => '12',
                'year' => (string)((int)$this->clock->now()->format('Y') + 3),
                'holder_name' => 'Test Customer',
                'type' => 'master_card',
                'issuer_country' => 'EE',
                'issuer' => 'fake-everypay test issuer',
                'funding_source' => 'Debit',
                'product' => 'Debit MasterCard',
                'state_3ds' => '3ds',
                'authorisation_code' => sprintf('%06d', random_int(0, 999999)),
            ]);
        }
        if ($kind !== 'bank') {
            return null;
        }
        $old = $previous !== null ? json_decode($previous, true) : null;

        return (string)json_encode([
            'debtor_iban' => 'EE000000000000000000',
            'creditor_iban' => 'EE000000000000000001',
            'ob_payment_reference' => is_array($old) && is_string($old['ob_payment_reference'] ?? null) ? $old['ob_payment_reference'] : self::uuid(),
            'ob_payment_state' => ['settled' => 'ACSC', 'sent_for_processing' => 'ACSP', 'failed' => 'RJCT'][$state] ?? 'PDNG',
        ]);
    }

    /**
     * A random UUID (version 4), the shape of a bank's payment reference.
     *
     * @return string
     */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
