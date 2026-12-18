<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * EveryPay's payment API v4 under /api, as a shop calls it: one-off payments, the payment's state, refunds, captures
 * and voids, the processing accounts with their methods, and the shops. Every request needs Basic auth with the API
 * username and secret; every POST a timestamp within the window and a nonce not used before.
 */
final class Api
{
    /** The API's other endpoints: answered 501, so a shop sees at once what the fake does not do */
    private const NOT_IMPLEMENTED = '~^/v4/(payments/(cit|mit|charge|increment)|agreements|tokens|mobile_payments)(/|$)~';

    /**
     * @param Gateway $gateway
     * @param Store $store
     * @param Config $config
     * @param Clock $clock
     */
    public function __construct(
        private readonly Gateway $gateway,
        private readonly Store $store,
        private readonly Config $config,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Answers a request to the API.
     *
     * @param Request $request
     * @param string $path the path after /api (/v4/payments/oneoff)
     * @return Response
     */
    public function handle(Request $request, string $path): Response
    {
        $method = $request->method;
        if ($method === 'POST' && $path === '/v4/payments/oneoff') {
            return $this->oneoff($request);
        }
        if ($method === 'POST' && in_array($path, ['/v4/payments/refund', '/v4/payments/capture', '/v4/payments/void'], true)) {
            return $this->change($request, substr($path, strlen('/v4/payments/')));
        }
        if ($method === 'GET' && preg_match('~^/v4/payments/([A-Za-z0-9]+)$~', $path, $match) === 1) {
            return $this->status($request, $match[1]);
        }
        if ($method === 'GET' && $path === '/v4/processing_accounts') {
            return $this->accounts($request);
        }
        if ($method === 'GET' && preg_match('~^/v4/processing_accounts/([^/]+)$~', $path, $match) === 1) {
            return $this->account($request, rawurldecode($match[1]));
        }
        if ($method === 'GET' && $path === '/v4/shops') {
            return $this->shops($request);
        }
        if ($method === 'GET' && preg_match('~^/v4/shops/([^/]+)$~', $path, $match) === 1) {
            return $this->shop($request, $match[1]);
        }
        if (preg_match(self::NOT_IMPLEMENTED, $path) === 1) {
            return Response::json(['error' => ['code' => 4999, 'message' => "fake-everypay does not implement {$method} /api{$path}"]], 501);
        }

        return Response::json(['error' => ['code' => 4999, 'message' => "Not found: {$method} /api{$path}"]], 404);
    }

    /**
     * POST /v4/payments/oneoff: creates a payment and answers with its links.
     *
     * @param Request $request
     * @return Response
     */
    private function oneoff(Request $request): Response
    {
        $body = $this->signed($request);
        $values = Validate::oneoff($body, $this->config);
        $this->useNonce($body);
        $payment = $this->gateway->create($values, (string)$request->user, $this->config->baseUrl($request), $body);

        return Response::json($this->gateway->presentCreated($payment), 201);
    }

    /**
     * GET /v4/payments/{payment_reference}: the payment's state. A bank answer that is due is given first, so the
     * state is right even without the worker.
     *
     * @param Request $request
     * @param string $reference
     * @return Response
     */
    private function status(Request $request, string $reference): Response
    {
        Validate::credentials($request, $this->config, $request->query['api_username'] ?? null);
        $this->gateway->advance();
        $data = $this->gateway->present($this->payment($reference, (string)$request->user, 422));
        if (($request->query['detailed'] ?? '') === 'true') {
            $data['detailed_fraud_check_results'] = new \stdClass();
        }

        return Response::json($data);
    }

    /**
     * POST /v4/payments/refund, capture and void.
     *
     * @param Request $request
     * @param string $action refund, capture or void
     * @return Response
     */
    private function change(Request $request, string $action): Response
    {
        $body = $this->signed($request);
        $reference = $body['payment_reference'] ?? null;
        if (!is_string($reference) || $reference === '') {
            throw ApiError::invalid('Validation failed: payment_reference is missing');
        }
        $cents = $action === 'void' ? 0 : Validate::amount($body['amount'] ?? null);
        $this->useNonce($body);
        $this->gateway->advance();
        $payment = $this->payment($reference, (string)$request->user, 400);

        if ($action === 'refund') {
            $result = $this->gateway->refund($payment, $cents);

            return Response::json($this->changed($result['payment']) + ['transaction_reference' => $result['transaction_reference']], 201);
        }
        if ($action === 'capture') {
            return Response::json($this->changed($this->gateway->capture($payment, $cents)), 201);
        }
        $data = $this->changed($this->gateway->void($payment));
        unset($data['initial_amount'], $data['standing_amount']);

        return Response::json($data, 201);
    }

    /**
     * GET /v4/processing_accounts: the merchant's processing accounts.
     *
     * @param Request $request
     * @return Response
     */
    private function accounts(Request $request): Response
    {
        Validate::credentials($request, $this->config, $request->query['api_username'] ?? null);

        return Response::json([
            'api_username' => $request->user,
            'processing_accounts' => array_map(fn (string $account): array => $this->accountData($account), $this->config->accounts),
        ]);
    }

    /**
     * GET /v4/processing_accounts/{account_name}: one account with the payment methods it offers. The fake has no
     * limits per method, so an amount (when given) is only checked for its form.
     *
     * @param Request $request
     * @param string $account
     * @return Response
     */
    private function account(Request $request, string $account): Response
    {
        Validate::credentials($request, $this->config, $request->query['api_username'] ?? null);
        if (!in_array($account, $this->config->accounts, true)) {
            throw ApiError::invalid('Validation failed: account_name is invalid');
        }
        if (isset($request->query['amount'])) {
            Validate::amount($request->query['amount']);
        }

        return Response::json($this->accountData($account) + [
            'api_username' => $request->user,
            'payment_methods' => $this->gateway->methodList($this->config->baseUrl($request), null),
        ]);
    }

    /**
     * GET /v4/shops: the merchant's one e-shop.
     *
     * @param Request $request
     * @return Response
     */
    private function shops(Request $request): Response
    {
        Validate::credentials($request, $this->config, $request->query['api_username'] ?? null);

        return Response::json(['api_username' => $request->user, 'shops' => [$this->shopData($request)]]);
    }

    /**
     * GET /v4/shops/{id}: the e-shop (id 1) with its processing accounts.
     *
     * @param Request $request
     * @param string $id
     * @return Response
     */
    private function shop(Request $request, string $id): Response
    {
        Validate::credentials($request, $this->config, $request->query['api_username'] ?? null);
        if ($id !== '1') {
            throw ApiError::invalid('Validation failed: id is invalid');
        }

        return Response::json($this->shopData($request) + [
            'api_username' => $request->user,
            'processing_accounts' => array_map(fn (string $account): array => $this->accountData($account), $this->config->accounts),
        ]);
    }

    /**
     * The checks of every POST: a JSON body, the credentials, the timestamp's window and a nonce. The nonce is
     * recorded by useNonce() once the request's own fields pass.
     *
     * @param Request $request
     * @return array<string, mixed> the body
     */
    private function signed(Request $request): array
    {
        if ($request->user === null) {
            throw ApiError::unauthorized();
        }
        $body = $request->json();
        if ($body === null) {
            throw ApiError::invalid('Validation failed: the request body is not a JSON object');
        }
        Validate::credentials($request, $this->config, $body['api_username'] ?? null);
        Validate::timestamp($body['timestamp'] ?? null, $this->clock->now(), $this->config->timestampWindow);
        Validate::nonce($body['nonce'] ?? null);

        return $body;
    }

    /**
     * Records the request's nonce; a nonce sent before is refused (a replayed request).
     *
     * @param array<string, mixed> $body
     * @return void
     */
    private function useNonce(array $body): void
    {
        $now = $this->clock->now();
        if (!$this->store->useNonce(Validate::nonce($body['nonce'] ?? null), Time::iso($now), Time::iso($now->modify('-1 day')))) {
            throw ApiError::invalid('Validation failed: nonce has already been used');
        }
    }

    /**
     * The merchant's payment by its reference; a payment of another merchant does not exist for this one.
     *
     * @param string $reference
     * @param string $apiUsername
     * @param int $status the HTTP status when there is none (GET answers 422, the POSTs 400)
     * @return array<string, mixed>
     */
    private function payment(string $reference, string $apiUsername, int $status): array
    {
        $payment = $this->store->payment($reference);
        if ($payment === null || $payment['api_username'] !== $apiUsername) {
            throw new ApiError($status, 4997, 'Validation failed: payment_reference is invalid');
        }

        return $payment;
    }

    /**
     * The answer to a refund, capture or void.
     *
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    private function changed(array $payment): array
    {
        return [
            'api_username' => $payment['api_username'],
            'initial_amount' => Money::amount((int)$payment['amount']),
            'standing_amount' => Money::amount((int)$payment['standing_amount']),
            'payment_reference' => $payment['payment_reference'],
            'transaction_time' => $payment['transaction_time'],
            'payment_state' => $payment['state'],
        ];
    }

    /**
     * A processing account as EveryPay describes one.
     *
     * @param string $account
     * @return array<string, mixed>
     */
    private function accountData(string $account): array
    {
        return [
            'account_name' => $account,
            'pre_authorisation' => $this->config->preAuthorisation,
            'currency' => $this->config->currency($account),
            'support_3ds' => true,
            'capture_delay_days' => 0,
        ];
    }

    /**
     * The e-shop as EveryPay describes one.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    private function shopData(Request $request): array
    {
        return ['id' => 1, 'url' => $this->config->baseUrl($request), 'descriptor' => 'fake-everypay', 'mcc' => '5999'];
    }
}
