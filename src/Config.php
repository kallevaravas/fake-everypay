<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The fake's settings. fromEnvironment() reads the FAKE_EVERYPAY_* variables (README.md lists them); every setting
 * has a default, so the fake runs with no configuration at all.
 */
final class Config
{
    /**
     * @param string $apiUsername the merchant's API username (EveryPay's are 16 characters)
     * @param string $apiSecret the merchant's API secret (EveryPay's are 32 characters)
     * @param list<string> $accounts processing account names; the currency is a name's first three letters (EUR3D1)
     * @param string $callbackUrl the e-shop's Callback Notification URL, empty for no callbacks
     * @param string $callbackMode sync: the payment page calls the callback before it sends the customer back;
     *                             async: the worker calls it within a second, so the customer may be back first
     * @param list<int> $callbackRetries seconds before each new try of a callback that got no 2xx answer
     * @param int $callbackTimeout seconds a callback may take
     * @param bool $callbackVerifyTls whether a callback to https checks the shop's certificate
     * @param string $publicUrl the fake's address as the customer's browser reaches it; empty: the address the shop
     *                          called it by
     * @param int $processingSeconds how long a bank that "confirms later" keeps a payment in sent_for_processing
     * @param int $timestampWindow seconds a request's timestamp may be off, 0 for no check
     * @param string $orderReferenceCheck paid: an order reference cannot be used again once a payment of it is paid
     *                                    (EveryPay's default); any: it cannot be used twice at all; off: no check
     * @param bool $preAuthorisation card payments are authorised and wait for a capture, instead of settling
     * @param bool $allowLocalCustomerUrl accept localhost and IP addresses as customer_url (EveryPay refuses them)
     * @param list<string> $methods the method sources to offer, empty for all
     * @param string $methodsFile a JSON file with the whole method list, empty for the built-in one
     * @param string $database the SQLite file
     */
    public function __construct(
        public readonly string $apiUsername = 'fake-everypay-01',
        public readonly string $apiSecret = 'fake-everypay-api-secret-1234567',
        public readonly array $accounts = ['EUR3D1'],
        public readonly string $callbackUrl = '',
        public readonly string $callbackMode = 'sync',
        public readonly array $callbackRetries = [5, 30, 120],
        public readonly int $callbackTimeout = 10,
        public readonly bool $callbackVerifyTls = true,
        public readonly string $publicUrl = '',
        public readonly int $processingSeconds = 10,
        public readonly int $timestampWindow = 300,
        public readonly string $orderReferenceCheck = 'paid',
        public readonly bool $preAuthorisation = false,
        public readonly bool $allowLocalCustomerUrl = false,
        public readonly array $methods = [],
        public readonly string $methodsFile = '',
        public readonly string $database = ':memory:',
    ) {
        if (!in_array($callbackMode, ['sync', 'async'], true)) {
            throw new \InvalidArgumentException("Config: FAKE_EVERYPAY_CALLBACK_MODE must be sync or async, not {$callbackMode}");
        }
        if (!in_array($orderReferenceCheck, ['paid', 'any', 'off'], true)) {
            throw new \InvalidArgumentException("Config: FAKE_EVERYPAY_ORDER_REFERENCE_CHECK must be paid, any or off, not {$orderReferenceCheck}");
        }
        if ($accounts === []) {
            throw new \InvalidArgumentException('Config: FAKE_EVERYPAY_ACCOUNTS needs at least one processing account');
        }
    }

    /**
     * The settings from the FAKE_EVERYPAY_* environment variables; an empty variable takes the default.
     *
     * @return self
     */
    public static function fromEnvironment(): self
    {
        $text = static function (string $name, string $default): string {
            $value = getenv('FAKE_EVERYPAY_' . $name);

            return is_string($value) && trim($value) !== '' ? trim($value) : $default;
        };
        $list = static fn (string $value): array => array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '' && $item !== 'none'));
        $flag = static fn (string $name, bool $default): bool => in_array(strtolower($text($name, $default ? '1' : '0')), ['1', 'true', 'yes', 'on'], true);

        return new self(
            apiUsername: $text('API_USERNAME', 'fake-everypay-01'),
            apiSecret: $text('API_SECRET', 'fake-everypay-api-secret-1234567'),
            accounts: $list($text('ACCOUNTS', 'EUR3D1')),
            callbackUrl: $text('CALLBACK_URL', ''),
            callbackMode: strtolower($text('CALLBACK_MODE', 'sync')),
            callbackRetries: array_map('intval', $list($text('CALLBACK_RETRY_SECONDS', '5,30,120'))),
            callbackTimeout: max(1, (int)$text('CALLBACK_TIMEOUT', '10')),
            callbackVerifyTls: $flag('CALLBACK_VERIFY_TLS', true),
            publicUrl: rtrim($text('PUBLIC_URL', ''), '/'),
            processingSeconds: max(0, (int)$text('PROCESSING_SECONDS', '10')),
            timestampWindow: max(0, (int)$text('TIMESTAMP_WINDOW', '300')),
            orderReferenceCheck: strtolower($text('ORDER_REFERENCE_CHECK', 'paid')),
            preAuthorisation: $flag('PRE_AUTHORISATION', false),
            allowLocalCustomerUrl: $flag('ALLOW_LOCAL_CUSTOMER_URL', false),
            methods: $list($text('METHODS', '')),
            methodsFile: $text('METHODS_FILE', ''),
            database: $text('DATABASE', sys_get_temp_dir() . '/fake-everypay.sqlite'),
        );
    }

    /**
     * The currency of a processing account: the first three letters of its name (EUR3D1 is EUR).
     *
     * @param string $account
     * @return string
     */
    public function currency(string $account): string
    {
        return preg_match('/^[A-Za-z]{3}/', $account) === 1 ? strtoupper(substr($account, 0, 3)) : 'EUR';
    }

    /**
     * The fake's address for the links it gives out: the configured public address, or the one the request came to.
     *
     * @param Request $request
     * @return string
     */
    public function baseUrl(Request $request): string
    {
        return $this->publicUrl !== '' ? $this->publicUrl : $request->baseUrl();
    }
}
