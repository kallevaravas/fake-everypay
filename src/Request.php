<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * One HTTP request, read from PHP's globals by fromGlobals() or built directly by the tests.
 */
final class Request
{
    /**
     * @param string $method GET, POST and so on
     * @param string $path the path without the query (/api/v4/payments/oneoff)
     * @param array<string, mixed> $query
     * @param array<string, mixed> $form posted form fields
     * @param string $body the raw body
     * @param array<string, string> $headers by lower-case name
     * @param string|null $user Basic auth user
     * @param string|null $password Basic auth password
     * @param bool $https whether the request came over https to this server
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $form = [],
        public readonly string $body = '',
        public readonly array $headers = [],
        public readonly ?string $user = null,
        public readonly ?string $password = null,
        public readonly bool $https = false,
    ) {
    }

    /**
     * The request PHP is serving. Basic auth comes from PHP_AUTH_USER (Apache) or the Authorization header.
     *
     * @return self
     */
    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($value) && str_starts_with((string)$name, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string)$name, 5)))] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $user = isset($_SERVER['PHP_AUTH_USER']) ? (string)$_SERVER['PHP_AUTH_USER'] : null;
        $password = isset($_SERVER['PHP_AUTH_PW']) ? (string)$_SERVER['PHP_AUTH_PW'] : null;
        if ($user === null && preg_match('/^Basic\s+(\S+)$/i', $headers['authorization'] ?? '', $match) === 1) {
            $pair = explode(':', (string)base64_decode($match[1], true), 2);
            $user = $pair[0];
            $password = $pair[1] ?? '';
        }
        $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        return new self(
            strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            is_string($path) && $path !== '' ? $path : '/',
            $_GET,
            $_POST,
            (string)file_get_contents('php://input'),
            $headers,
            $user,
            $password,
            !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        );
    }

    /**
     * The body as a JSON object, null when it is not one.
     *
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        $data = json_decode($this->body, true);

        return is_array($data) && ($data === [] || !array_is_list($data)) ? $data : null;
    }

    /**
     * The JSON body, or the form fields when there is none.
     *
     * @return array<string, mixed>
     */
    public function input(): array
    {
        return trim($this->body) !== '' ? ($this->json() ?? []) : $this->form;
    }

    /**
     * A header's value, '' when it is missing.
     *
     * @param string $name
     * @return string
     */
    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * The address the client used to reach the fake (scheme and host); behind a proxy, from its X-Forwarded headers.
     *
     * @return string
     */
    public function baseUrl(): string
    {
        $proto = strtolower(trim(explode(',', $this->header('x-forwarded-proto'))[0]));
        $scheme = in_array($proto, ['http', 'https'], true) ? $proto : ($this->https ? 'https' : 'http');
        $host = trim(explode(',', $this->header('x-forwarded-host'))[0]);
        if ($host === '') {
            $host = $this->header('host');
        }
        // A host header with anything but a name, an address and a port is not used in the links
        if (preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$|^\[[0-9a-fA-F:.]+\](:\d{1,5})?$/', $host) !== 1) {
            $host = 'localhost';
        }

        return $scheme . '://' . $host;
    }
}
