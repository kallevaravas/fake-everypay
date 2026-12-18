<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The checks EveryPay makes on API requests, so a shop's mistakes show up on the fake as they would on EveryPay:
 * credentials, the timestamp's window, the nonce, and the one-off payment's fields with EveryPay's limits.
 */
final class Validate
{
    /** The payment page languages EveryPay accepts */
    public const LOCALES = ['en', 'cz', 'da', 'nl', 'et', 'fi', 'fr', 'de', 'hu', 'it', 'lv', 'lt', 'no', 'pl', 'pt', 'ru', 'sk', 'es', 'sv', 'uk'];

    /** The preferred_country values EveryPay accepts */
    public const COUNTRIES = ['EE', 'LV', 'LT'];

    /** The characters EveryPay allows in an order reference: letters, digits and / - ? : ( ) . , ' + */
    private const ORDER_REFERENCE = "~^[a-zA-Z0-9/\\-?:().,'+]{1,255}$~";

    /** The same characters and a space, for the payment description */
    private const DESCRIPTION = "~^[a-zA-Z0-9/\\-?:().,'+ ]{1,255}$~";

    /**
     * The Basic auth credentials, and the api_username of the body or query, which must be the same user.
     *
     * @param Request $request
     * @param Config $config
     * @param mixed $apiUsername
     * @return void
     */
    public static function credentials(Request $request, Config $config, mixed $apiUsername): void
    {
        if ($request->user === null || !hash_equals($config->apiUsername, $request->user) || !hash_equals($config->apiSecret, (string)$request->password)) {
            throw ApiError::unauthorized();
        }
        if (!is_string($apiUsername) || $apiUsername === '') {
            throw ApiError::invalid('Validation failed: api_username is missing');
        }
        if (!hash_equals($request->user, $apiUsername)) {
            throw ApiError::invalid('Validation failed: api_username does not match the user of the Authorization header');
        }
    }

    /**
     * The request's ISO 8601 timestamp, within the window around now (EveryPay: ±5 minutes).
     *
     * @param mixed $value
     * @param \DateTimeImmutable $now
     * @param int $window seconds, 0 for no check of the window
     * @return void
     */
    public static function timestamp(mixed $value, \DateTimeImmutable $now, int $window): void
    {
        $time = is_string($value) ? Time::parse($value) : null;
        if ($time === null || ($window > 0 && abs($time->getTimestamp() - $now->getTimestamp()) > $window)) {
            throw ApiError::invalid('The timestamp is not valid');
        }
    }

    /**
     * The request's nonce, a random string the merchant never sends twice.
     *
     * @param mixed $value
     * @return string
     */
    public static function nonce(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw ApiError::invalid('Validation failed: nonce is missing');
        }
        $nonce = trim((string)$value);
        if ($nonce === '' || strlen($nonce) > 255) {
            throw ApiError::invalid('Validation failed: nonce is missing');
        }

        return $nonce;
    }

    /**
     * An amount above zero with at most 2 decimals, in cents.
     *
     * @param mixed $value
     * @return int
     */
    public static function amount(mixed $value): int
    {
        $cents = Money::cents($value);
        if ($cents === null || $cents === 0) {
            throw ApiError::invalid('Validation failed: amount is invalid');
        }

        return $cents;
    }

    /**
     * The fields of a one-off payment (POST /v4/payments/oneoff), beyond the credentials, timestamp and nonce.
     *
     * @param array<string, mixed> $body
     * @param Config $config
     * @return array{account_name: string, amount: int, order_reference: string, customer_url: string, email: string|null, customer_ip: string|null, locale: string, preferred_country: string|null, mobile_payment: bool}
     */
    public static function oneoff(array $body, Config $config): array
    {
        foreach (['account_name', 'amount', 'order_reference', 'customer_url'] as $field) {
            if (!isset($body[$field]) || $body[$field] === '') {
                throw ApiError::invalid("Validation failed: {$field} is missing");
            }
        }

        $account = $body['account_name'];
        if (!is_string($account) || !in_array($account, $config->accounts, true)) {
            throw ApiError::invalid('Validation failed: account_name is invalid');
        }
        $amount = self::amount($body['amount']);
        $reference = $body['order_reference'];
        if (is_int($reference)) {
            $reference = (string)$reference;
        }
        if (!is_string($reference) || preg_match(self::ORDER_REFERENCE, $reference) !== 1) {
            throw ApiError::invalid('Validation failed: order_reference is invalid');
        }
        if (!self::customerUrl($body['customer_url'], $config->allowLocalCustomerUrl)) {
            throw new ApiError(400, 4097, 'Validation failed: customer_url is invalid');
        }

        $email = $body['email'] ?? null;
        if ($email !== null && (!is_string($email) || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw ApiError::invalid('Validation failed: email is invalid');
        }
        $ip = $body['customer_ip'] ?? null;
        if ($ip !== null && (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false)) {
            throw ApiError::invalid('Validation failed: customer_ip is invalid');
        }
        $locale = $body['locale'] ?? 'en';
        if (!is_string($locale) || !in_array($locale, self::LOCALES, true)) {
            throw ApiError::invalid('Validation failed: locale does not have a valid value');
        }
        $country = $body['preferred_country'] ?? null;
        if ($country !== null && !in_array($country, self::COUNTRIES, true)) {
            throw new ApiError(400, 4097, 'Validation failed: preferred_country does not have a valid value');
        }
        if (isset($body['phone_number']) && !self::phone($body['phone_number'])) {
            throw ApiError::invalid('Validation failed: phone_number is invalid');
        }
        $description = $body['payment_description'] ?? null;
        if ($description !== null && (!is_string($description) || preg_match(self::DESCRIPTION, $description) !== 1)) {
            throw ApiError::invalid('Validation failed: payment_description is invalid');
        }
        // Saved cards and recurring payments are not in the fake: it answers as a shop without token payments does
        if (($body['request_token'] ?? false) === true) {
            throw new ApiError(400, 4025, 'Token payments are disabled for the current shop');
        }

        return [
            'account_name' => $account,
            'amount' => $amount,
            'order_reference' => $reference,
            'customer_url' => (string)$body['customer_url'],
            'email' => $email,
            'customer_ip' => $ip,
            'locale' => $locale,
            'preferred_country' => is_string($country) ? $country : null,
            'mobile_payment' => ($body['mobile_payment'] ?? false) === true,
        ];
    }

    /**
     * A customer_url EveryPay accepts: http or https with a fully qualified domain name, never localhost or an IP
     * address (unless the fake is told to allow them).
     *
     * @param mixed $value
     * @param bool $allowLocal
     * @return bool
     */
    public static function customerUrl(mixed $value, bool $allowLocal): bool
    {
        if (!is_string($value) || strlen($value) > 2048) {
            return false;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return false;
        }
        if ($allowLocal) {
            return true;
        }
        $host = strtolower(trim($parts['host'], '[]'));

        return $host !== 'localhost' && !str_ends_with($host, '.localhost') && str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /**
     * A phone_number object: country_code of 1 to 4 digits and number of 4 to 14 digits (strings or numbers).
     *
     * @param mixed $phone
     * @return bool
     */
    private static function phone(mixed $phone): bool
    {
        if (!is_array($phone)) {
            return false;
        }
        $code = $phone['country_code'] ?? null;
        $number = $phone['number'] ?? null;

        return (is_string($code) || is_int($code)) && preg_match('/^\d{1,4}$/', (string)$code) === 1
            && (is_string($number) || is_int($number)) && preg_match('/^\d{4,14}$/', (string)$number) === 1;
    }
}
