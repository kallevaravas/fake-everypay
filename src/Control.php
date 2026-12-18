<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The test control API under /_fake, which EveryPay does not have: find payments, put a payment in any state, send a
 * callback again, run the worker's round now, forget everything. Answers are JSON; errors are {"error": "..."}.
 */
final class Control
{
    /**
     * @param Gateway $gateway
     * @param Store $store
     * @param Callbacks $callbacks
     * @param Config $config
     */
    public function __construct(
        private readonly Gateway $gateway,
        private readonly Store $store,
        private readonly Callbacks $callbacks,
        private readonly Config $config,
    ) {
    }

    /**
     * Answers a request to the control API.
     *
     * @param Request $request
     * @param string $path the path after /_fake
     * @return Response
     */
    public function handle(Request $request, string $path): Response
    {
        $method = $request->method;
        if ($method === 'GET' && $path === '/health') {
            return Response::json(['ok' => true, 'version' => App::VERSION]);
        }
        if ($method === 'GET' && $path === '/payments') {
            return $this->payments($request);
        }
        if (preg_match('~^/payments/([a-f0-9]{64})(/state|/callback)?$~', $path, $match) === 1) {
            $payment = $this->store->payment($match[1]);
            if ($payment === null) {
                return self::fail(404, 'No payment ' . $match[1]);
            }
            $action = $match[2] ?? '';
            if ($method === 'GET' && $action === '') {
                return Response::json(['payment' => $this->view($payment)]);
            }
            if ($method === 'POST' && $action === '/state') {
                return $this->state($request, $payment);
            }
            if ($method === 'POST' && $action === '/callback') {
                return $this->callback($request, $payment);
            }
        }
        if ($method === 'GET' && $path === '/callbacks') {
            $reference = $request->query['payment_reference'] ?? null;

            return Response::json(['callbacks' => $this->store->callbacks(is_string($reference) ? $reference : null, self::limit($request))]);
        }
        if ($method === 'POST' && $path === '/tick') {
            return Response::json(['advanced' => $this->gateway->advance(), 'delivered' => $this->callbacks->deliverDue()]);
        }
        if ($method === 'POST' && $path === '/reset') {
            $this->store->reset();

            return Response::json(['ok' => true]);
        }

        return self::fail(404, "Not found: {$method} /_fake{$path}");
    }

    /**
     * GET /_fake/payments?order_reference=&state=&limit=: the newest payments first, as GET /v4/payments answers each.
     *
     * @param Request $request
     * @return Response
     */
    private function payments(Request $request): Response
    {
        $order = $request->query['order_reference'] ?? null;
        $state = $request->query['state'] ?? null;
        $payments = $this->store->payments(is_string($order) ? $order : null, is_string($state) ? $state : null, self::limit($request));

        return Response::json(['payments' => array_map(fn (array $payment): array => $this->view($payment), $payments)]);
    }

    /**
     * POST /_fake/payments/{reference}/state {"state", "error_code", "error_message", "callback", "event_name"}: puts the
     * payment in a state and sends its callback (unless "callback" is false).
     *
     * @param Request $request
     * @param array<string, mixed> $payment
     * @return Response
     */
    private function state(Request $request, array $payment): Response
    {
        $input = $request->input();
        $state = $input['state'] ?? null;
        if (!is_string($state) || !in_array($state, Gateway::STATES, true)) {
            return self::fail(400, 'state must be one of ' . implode(', ', Gateway::STATES));
        }
        $code = $input['error_code'] ?? null;
        $error = is_numeric($code) ? [(int)$code, is_string($input['error_message'] ?? null) ? (string)$input['error_message'] : 'Error'] : null;
        $event = $input['event_name'] ?? null;
        $send = !in_array($input['callback'] ?? true, [false, 'false', '0', 0], true);
        if ($send && $this->config->callbackUrl === '') {
            $send = false;
        }

        $result = $this->gateway->force($payment, $state, $error, $send, is_string($event) && $event !== '' ? $event : null);
        $callback = $result['callback'] !== null ? $this->callbacks->deliver($result['callback']) : null;

        return Response::json(['payment' => $this->view($result['payment']), 'callback' => $callback]);
    }

    /**
     * POST /_fake/payments/{reference}/callback {"event_name"}: sends a callback for the payment now, as EveryPay may
     * send one more than once.
     *
     * @param Request $request
     * @param array<string, mixed> $payment
     * @return Response
     */
    private function callback(Request $request, array $payment): Response
    {
        if ($this->config->callbackUrl === '') {
            return self::fail(409, 'No callback address: FAKE_EVERYPAY_CALLBACK_URL is not set');
        }
        $event = $request->input()['event_name'] ?? 'status_updated';
        $id = $this->callbacks->queue($payment, is_string($event) && $event !== '' ? $event : 'status_updated', true);

        return Response::json(['callback' => $id !== null ? $this->callbacks->deliver($id) : null]);
    }

    /**
     * A payment as GET /v4/payments answers it, with what only the fake knows under "fake".
     *
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    private function view(array $payment): array
    {
        $reference = (string)$payment['payment_reference'];

        return $this->gateway->present($payment) + ['fake' => [
            'next_state' => $payment['next_state'],
            'next_at' => $payment['next_at'],
            'mobile_access_token' => $payment['mobile_access_token'],
            'request' => json_decode((string)$payment['request'], true),
            'transactions' => $this->store->transactions($reference),
            'callbacks' => $this->store->callbacks($reference, 100),
        ]];
    }

    /**
     * The list's length from ?limit=, 50 by default, at most 500.
     *
     * @param Request $request
     * @return int
     */
    private static function limit(Request $request): int
    {
        $limit = $request->query['limit'] ?? 50;

        return is_numeric($limit) ? max(1, min(500, (int)$limit)) : 50;
    }

    /**
     * A refused control request.
     *
     * @param int $status
     * @param string $message
     * @return Response
     */
    private static function fail(int $status, string $message): Response
    {
        return Response::json(['error' => $message], $status);
    }
}
