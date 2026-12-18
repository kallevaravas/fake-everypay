<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * Calls a shop's callback address. The tests swap in one that only records the calls.
 */
interface Sender
{
    /**
     * Sends a GET and reports the answer's status, 0 when there was no answer.
     *
     * @param string $url
     * @param int $timeout seconds
     * @param bool $verifyTls whether https checks the certificate
     * @return array{status: int, error: string}
     */
    public function get(string $url, int $timeout, bool $verifyTls): array;
}
