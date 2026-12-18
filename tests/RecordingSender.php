<?php

declare(strict_types=1);

namespace FakeEveryPay\Tests;

use FakeEveryPay\Sender;

/**
 * Records the callback calls instead of sending them, and answers with the status a test sets.
 */
final class RecordingSender implements Sender
{
    /** @var list<string> */
    public array $urls = [];

    /** The status every call gets; 0 for no answer */
    public int $status = 200;

    /**
     * Records the call.
     *
     * @param string $url
     * @param int $timeout
     * @param bool $verifyTls
     * @return array{status: int, error: string}
     */
    public function get(string $url, int $timeout, bool $verifyTls): array
    {
        $this->urls[] = $url;

        return ['status' => $this->status, 'error' => $this->status === 0 ? 'Connection refused' : ''];
    }

    /**
     * The query parameters of the last call.
     *
     * @return array<string, mixed>
     */
    public function lastQuery(): array
    {
        $url = end($this->urls);
        parse_str((string)parse_url((string)$url, PHP_URL_QUERY), $query);

        return $query;
    }
}
