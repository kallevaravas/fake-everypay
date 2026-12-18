<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The pages a person sees: the payment page (/lp/{id}) with the method choice and a page per method whose buttons
 * decide what happens to the payment, the methods' logos, and the dashboard (/) with the latest payments and
 * callbacks. The buttons carry data-source and data-outcome attributes for end-to-end tests.
 */
final class Pages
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
     * Answers a request for a page.
     *
     * @param Request $request
     * @return Response
     */
    public function handle(Request $request): Response
    {
        $path = $request->path;
        if ($request->method === 'GET' && $path === '/') {
            return $this->dashboard($request);
        }
        if (preg_match('~^/lp/([a-f0-9]{16})/?$~', $path, $match) === 1) {
            if ($request->method === 'POST') {
                return $this->act($request, $match[1]);
            }
            if ($request->method === 'GET') {
                return $this->show($request, $match[1]);
            }
        }
        if ($request->method === 'GET' && preg_match('~^/assets/methods/([A-Za-z0-9_\-]{1,64})\.svg$~', $path, $match) === 1) {
            $method = Methods::find($this->gateway->methods(), $match[1]);
            if ($method !== null) {
                return new Response(200, Logo::svg($method['display_name']), ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'public, max-age=3600']);
            }
        }

        return $this->error($this->config->baseUrl($request), 404, 'Not found', 'There is no page at this address.');
    }

    /**
     * GET /lp/{id}: the method choice, a method's page (?method_source=), or the result of a payment that is done.
     *
     * @param Request $request
     * @param string $id
     * @return Response
     */
    private function show(Request $request, string $id): Response
    {
        $payment = $this->store->paymentByLink($id);
        if ($payment === null) {
            return $this->error($this->config->baseUrl($request), 404, 'Payment not found', 'There is no payment at this address.');
        }
        if (!in_array($payment['state'], Gateway::OPEN, true)) {
            return $this->finished($payment);
        }
        $source = $request->query['method_source'] ?? '';
        if (is_string($source) && $source !== '') {
            $method = Methods::find($this->gateway->methods(), $source);
            if ($method === null) {
                return $this->error((string)$payment['base_url'], 404, 'Unknown payment method', 'This shop offers no payment method ' . $source . '.');
            }

            return $this->method($this->gateway->choose($payment, $method), $method);
        }

        return $this->choice($payment);
    }

    /**
     * POST /lp/{id}: the customer's button. The payment takes the outcome, the callback goes out (sync mode) and the
     * customer goes back to the shop, as EveryPay sends them back.
     *
     * @param Request $request
     * @param string $id
     * @return Response
     */
    private function act(Request $request, string $id): Response
    {
        $payment = $this->store->paymentByLink($id);
        if ($payment === null) {
            return $this->error($this->config->baseUrl($request), 404, 'Payment not found', 'There is no payment at this address.');
        }
        $base = (string)$payment['base_url'];
        $outcome = $request->form['outcome'] ?? '';
        $source = $request->form['method_source'] ?? '';
        $method = is_string($source) && $source !== '' ? Methods::find($this->gateway->methods(), $source) : null;
        if (!is_string($outcome) || !in_array($outcome, Gateway::OUTCOMES, true)) {
            return $this->error($base, 400, 'Unknown outcome', 'The form sent no outcome this page knows.');
        }
        if ($method === null && ($outcome !== 'cancel' || (is_string($source) && $source !== ''))) {
            return $this->error($base, 400, 'Choose a payment method', 'This outcome needs a payment method.');
        }
        if (in_array($outcome, ['processing', 'processing_fail'], true) && $method !== null && $method['kind'] !== 'bank') {
            return $this->error($base, 400, 'Not possible', 'Only a bank can confirm or reject a payment later.');
        }
        if (in_array($payment['state'], Gateway::OPEN, true)) {
            $result = $this->gateway->outcome($payment, $method, $outcome);
            if ($result['deliver'] !== null) {
                $this->callbacks->deliver($result['deliver']);
            }
            $payment = $result['payment'];
        }

        return Response::redirect($this->gateway->returnUrl($payment));
    }

    /**
     * The method choice: card, the banks by country (the preferred country first) and the others.
     *
     * @param array<string, mixed> $payment
     * @return Response
     */
    private function choice(array $payment): Response
    {
        $base = (string)$payment['base_url'];
        $link = $this->gateway->link($payment);
        $groups = ['card' => [], 'bank' => [], 'paypal' => []];
        foreach ($this->gateway->methods() as $method) {
            $groups[$method['kind']][] = $method;
        }
        $countries = [];
        foreach ($groups['bank'] as $method) {
            $countries[$method['country_code'] ?? ''][] = $method;
        }
        $preferred = (string)$payment['preferred_country'];
        uksort($countries, static fn (string $a, string $b): int => ($b === $preferred) <=> ($a === $preferred));

        $tiles = static function (array $methods) use ($base, $link): string {
            $html = '<div class="methods">';
            foreach ($methods as $method) {
                $html .= '<a class="method" data-source="' . self::h($method['source']) . '" href="' . self::h(Url::withQuery($link, ['method_source' => $method['source']])) . '">'
                    . '<img src="' . self::h($base . '/assets/methods/' . rawurlencode($method['source']) . '.svg') . '" alt="' . self::h($method['display_name']) . '" width="120" height="48"></a>';
            }

            return $html . '</div>';
        };

        $body = $this->summary($payment);
        if ($groups['card'] !== []) {
            $body .= '<h2>Card</h2>' . $tiles($groups['card']);
        }
        foreach ($countries as $country => $methods) {
            $body .= '<h2>Banks' . ($country !== '' ? ' in ' . self::h(Methods::COUNTRIES[$country] ?? $country) : '') . '</h2>' . $tiles($methods);
        }
        if ($groups['paypal'] !== []) {
            $body .= '<h2>Other</h2>' . $tiles($groups['paypal']);
        }
        $body .= '<form method="post" action="' . self::h($link) . '" class="cancel"><input type="hidden" name="outcome" value="cancel">'
            . '<button type="submit" class="link" data-outcome="cancel">Cancel and return to the shop</button></form>';

        return $this->page($base, 'Choose a payment method', '<section class="card">' . $body . '</section>');
    }

    /**
     * A method's page: what the customer would see at the bank, in 3-D Secure or at PayPal, as buttons for each
     * outcome.
     *
     * @param array<string, mixed> $payment
     * @param array{source: string, display_name: string, country_code: string|null, kind: string} $method
     * @return Response
     */
    private function method(array $payment, array $method): Response
    {
        $base = (string)$payment['base_url'];
        $link = $this->gateway->link($payment);
        $amount = Money::text((int)$payment['amount']) . ' ' . $payment['currency'];
        $seconds = $this->config->processingSeconds;
        $button = static fn (string $outcome, string $label, string $note, string $class = ''): string => '<button type="submit" name="outcome" value="' . $outcome . '" data-outcome="' . $outcome . '"'
            . ($class !== '' ? ' class="' . $class . '"' : '') . '>' . self::h($label) . '<small>' . self::h($note) . '</small></button>';

        $paid = $method['kind'] === 'card' && $this->config->preAuthorisation ? 'authorised' : 'settled';
        $actions = $button('pay', 'Pay ' . $amount, "The payment is {$paid}.", 'primary');
        if ($method['kind'] === 'bank') {
            $actions .= $button('processing', 'Pay, the bank confirms later', "sent_for_processing now, settled in {$seconds} s.")
                . $button('processing_fail', 'Pay, the bank rejects later', "sent_for_processing now, failed in {$seconds} s.");
        }
        $actions .= $button('decline', 'Decline', 'The payment failed.', 'danger')
            . $button('cancel', 'Cancel', 'The customer gave up: abandoned.');

        $intro = [
            'card' => 'Test card 5555 5555 5555 4444. The card form and 3-D Secure are this one step: choose what the bank answers.',
            'bank' => 'This is the bank. Choose what the bank answers.',
            'paypal' => 'This is PayPal. Choose what PayPal answers.',
        ][$method['kind']];

        $body = $this->summary($payment)
            . '<h1>' . self::h($method['display_name']) . '</h1>'
            . '<p class="muted">' . self::h($intro) . '</p>'
            . '<form method="post" action="' . self::h($link) . '"><input type="hidden" name="method_source" value="' . self::h($method['source']) . '">'
            . '<div class="actions">' . $actions . '</div></form>'
            . '<p><a href="' . self::h($link) . '" data-back>Choose another payment method</a></p>';

        return $this->page($base, $method['display_name'], '<section class="card">' . $body . '</section>');
    }

    /**
     * A payment that is done: its state and the way back to the shop.
     *
     * @param array<string, mixed> $payment
     * @return Response
     */
    private function finished(array $payment): Response
    {
        $body = $this->summary($payment)
            . '<p>This payment is <b class="state" data-state="' . self::h((string)$payment['state']) . '">' . self::h((string)$payment['state']) . '</b>.</p>'
            . '<p><a class="button" href="' . self::h($this->gateway->returnUrl($payment)) . '" data-return>Return to the shop</a></p>';

        return $this->page((string)$payment['base_url'], 'Payment ' . $payment['state'], '<section class="card">' . $body . '</section>');
    }

    /**
     * GET /: the address and credentials to give a shop, the latest payments and the latest callbacks.
     *
     * @param Request $request
     * @return Response
     */
    private function dashboard(Request $request): Response
    {
        $base = $this->config->baseUrl($request);
        $settings = '<dl>'
            . '<dt>API base URL</dt><dd><code>' . self::h($base . '/api') . '</code></dd>'
            . '<dt>API username</dt><dd><code>' . self::h($this->config->apiUsername) . '</code></dd>'
            . '<dt>Processing accounts</dt><dd><code>' . self::h(implode(', ', $this->config->accounts)) . '</code></dd>'
            . '<dt>Callback URL</dt><dd>' . ($this->config->callbackUrl !== '' ? '<code>' . self::h($this->config->callbackUrl) . '</code> (' . self::h($this->config->callbackMode) . ')' : 'not set (FAKE_EVERYPAY_CALLBACK_URL)') . '</dd>'
            . '</dl>';

        $rows = '';
        // The order names the row and its payment page acts on it, so the two lead (on a phone both stay in view)
        foreach ($this->store->payments(null, null, 50) as $payment) {
            $rows .= '<tr><td>' . self::h((string)$payment['order_reference']) . '</td>'
                . '<td><a href="' . self::h($this->gateway->link($payment)) . '">payment page</a></td>'
                . '<td>' . self::h(Money::text((int)$payment['amount']) . ' ' . $payment['currency']) . '</td>'
                . '<td class="state" data-state="' . self::h((string)$payment['state']) . '">' . self::h((string)$payment['state']) . '</td><td>' . self::h((string)$payment['method_source']) . '</td>'
                . '<td>' . self::h((string)$payment['created_at']) . '</td>'
                . '<td><code>' . self::h(substr((string)$payment['payment_reference'], 0, 12)) . '</code></td></tr>';
        }
        $payments = $rows !== ''
            ? '<div class="scroll"><table><thead><tr><th>Order</th><th></th><th>Amount</th><th>State</th><th>Method</th><th>Created</th><th>Reference</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            : '<p class="muted">No payments yet.</p>';

        $rows = '';
        foreach ($this->store->callbacks(null, 50) as $callback) {
            $rows .= '<tr><td>' . self::h((string)$callback['order_reference']) . '</td>'
                . '<td>' . self::h((string)$callback['event_name']) . '</td><td class="state" data-state="' . self::h((string)$callback['status']) . '">' . self::h((string)$callback['status']) . '</td>'
                . '<td>' . (int)$callback['attempts'] . '</td><td>' . self::h($callback['last_status'] !== null ? (string)$callback['last_status'] : (string)$callback['last_error']) . '</td>'
                . '<td>' . self::h((string)$callback['created_at']) . '</td></tr>';
        }
        $callbacks = $rows !== ''
            ? '<div class="scroll"><table><thead><tr><th>Order</th><th>Event</th><th>Status</th><th>Tries</th><th>Last answer</th><th>Created</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            : '<p class="muted">No callbacks yet.</p>';

        return $this->page($base, 'Dashboard', '<section class="card"><h1>fake-everypay</h1><p class="muted">A local stand-in for EveryPay\'s payment API v4. Point a shop at the address below.</p>' . $settings . '</section>'
            . '<section class="card"><h2>Payments</h2>' . $payments . '</section><section class="card"><h2>Callbacks</h2>' . $callbacks . '</section>', true);
    }

    /**
     * The payment's amount and order reference, at the top of its pages.
     *
     * @param array<string, mixed> $payment
     * @return string
     */
    private function summary(array $payment): string
    {
        return '<div class="summary"><p class="muted">Order <span data-order-reference>' . self::h((string)$payment['order_reference']) . '</span></p>'
            . '<p class="amount">' . self::h(Money::text((int)$payment['amount']) . ' ' . $payment['currency']) . '</p></div>';
    }

    /**
     * An error page.
     *
     * @param string $base
     * @param int $status
     * @param string $title
     * @param string $message
     * @return Response
     */
    private function error(string $base, int $status, string $title, string $message): Response
    {
        return $this->page($base, $title, '<section class="card"><h1>' . self::h($title) . '</h1><p>' . self::h($message) . '</p></section>', false, $status);
    }

    /**
     * A page in the fake's layout, with the bar that says no money moves.
     *
     * @param string $base
     * @param string $title
     * @param string $main
     * @param bool $wide
     * @param int $status
     * @return Response
     */
    private function page(string $base, string $title, string $main, bool $wide = false, int $status = 200): Response
    {
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><meta name="description" content="fake-everypay, a local stand-in for EveryPay\'s payment page, for tests. No money moves.">'
            . '<title>' . self::h($title) . ' | fake-everypay</title>'
            . '<link rel="stylesheet" href="' . self::h($base . '/assets/fake-everypay.css?v=' . self::styleVersion()) . '"></head><body>'
            . '<header class="bar"><a class="brand" href="' . self::h($base . '/') . '">fake-everypay</a><span class="tag">Test payments, no money moves</span></header>'
            . '<main' . ($wide ? ' class="wide"' : '') . '>' . $main . '</main></body></html>', $status);
    }

    /**
     * The stylesheet's short hash for its address, so a browser never keeps an old copy after the file changes.
     *
     * @return string
     */
    private static function styleVersion(): string
    {
        $file = __DIR__ . '/../public/assets/fake-everypay.css';

        return is_file($file) ? (string)hash_file('crc32b', $file) : App::VERSION;
    }

    /**
     * Text escaped for HTML.
     *
     * @param string $text
     * @return string
     */
    private static function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
