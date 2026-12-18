<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The callbacks to the shop, as EveryPay sends them: a GET to the e-shop's Callback Notification URL with
 * payment_reference, order_reference and event_name, without a signature; the shop is expected to ask the payment's
 * state with GET /v4/payments/{payment_reference}. A callback without a 2xx answer is tried again after each of
 * FAKE_EVERYPAY_CALLBACK_RETRY_SECONDS, then marked failed (EveryPay: after 1 s, 5 min, 1 h, 24 h, 48 h and 72 h).
 */
final class Callbacks
{
    /**
     * @param Store $store
     * @param Sender $sender
     * @param Clock $clock
     * @param Config $config
     */
    public function __construct(
        private readonly Store $store,
        private readonly Sender $sender,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * Queues a callback for a payment's event; null when no callback address is set. A claimed callback is kept for
     * the caller to deliver() right away (the payment page in sync mode); the others go out with the worker.
     *
     * @param array<string, mixed> $payment
     * @param string $event status_updated, abandoned, refunded, voided and so on
     * @param bool $claim
     * @return int|null the callback's id
     */
    public function queue(array $payment, string $event, bool $claim): ?int
    {
        if ($this->config->callbackUrl === '') {
            return null;
        }
        $now = Time::iso($this->clock->now());

        return $this->store->insertCallback([
            'payment_reference' => $payment['payment_reference'],
            'order_reference' => $payment['order_reference'],
            'event_name' => $event,
            'url' => Url::withQuery($this->config->callbackUrl, [
                'payment_reference' => (string)$payment['payment_reference'],
                'order_reference' => (string)$payment['order_reference'],
                'event_name' => $event,
            ]),
            'status' => $claim ? 'sending' : 'pending',
            'attempts' => 0,
            'next_attempt_at' => $claim ? null : $now,
            'created_at' => $now,
        ]);
    }

    /**
     * One try of a callback now: sent on a 2xx answer, otherwise waiting for its next try, or failed when the tries
     * are used up.
     *
     * @param int $id
     * @return array<string, mixed> the callback after the try
     */
    public function deliver(int $id): array
    {
        $callback = $this->store->callback($id);
        if ($callback === null) {
            throw new \RuntimeException("Callbacks::deliver: no callback {$id}");
        }
        $result = $this->sender->get((string)$callback['url'], $this->config->callbackTimeout, $this->config->callbackVerifyTls);
        $attempts = (int)$callback['attempts'] + 1;
        $now = $this->clock->now();
        $retry = $this->config->callbackRetries[$attempts - 1] ?? null;
        $changes = [
            'attempts' => $attempts,
            'last_status' => $result['status'] > 0 ? $result['status'] : null,
            'last_error' => $result['error'] !== '' ? $result['error'] : null,
        ];
        if ($result['status'] >= 200 && $result['status'] < 300) {
            $changes += ['status' => 'sent', 'sent_at' => Time::iso($now), 'next_attempt_at' => null];
        } elseif ($retry !== null) {
            $changes += ['status' => 'pending', 'next_attempt_at' => Time::iso($now->modify('+' . max(0, $retry) . ' seconds'))];
        } else {
            $changes += ['status' => 'failed', 'next_attempt_at' => null];
        }
        $this->store->updateCallback($id, $changes);

        return (array)$this->store->callback($id);
    }

    /**
     * Sends every callback whose try is due (new ones in async mode, and retries).
     *
     * @return int how many were tried
     */
    public function deliverDue(): int
    {
        $count = 0;
        foreach ($this->store->dueCallbacks(Time::iso($this->clock->now())) as $callback) {
            if ($this->store->claimCallback((int)$callback['id'])) {
                $this->deliver((int)$callback['id']);
                $count++;
            }
        }

        return $count;
    }
}
