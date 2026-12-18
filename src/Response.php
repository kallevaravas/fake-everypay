<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * One HTTP answer: status, headers and body.
 */
final class Response
{
    /**
     * @param int $status
     * @param string $body
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    /**
     * A JSON answer. Amounts stay numbers with a fraction (12.0), as EveryPay sends them.
     *
     * @param mixed $data
     * @param int $status
     * @return self
     */
    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        return new self($status, $body, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    /**
     * An HTML page, kept out of search engines.
     *
     * @param string $html
     * @param int $status
     * @return self
     */
    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    /**
     * A redirect; 303, so the browser follows a posted form with a GET.
     *
     * @param string $url
     * @param int $status
     * @return self
     */
    public static function redirect(string $url, int $status = 303): self
    {
        return new self($status, '', ['Location' => $url, 'Cache-Control' => 'no-store']);
    }

    /**
     * The decoded JSON body (the tests read answers with it).
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Sends the answer to the client.
     *
     * @return void
     */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $this->body;
    }
}
