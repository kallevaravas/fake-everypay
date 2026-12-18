<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The payment methods the fake offers. The built-in list has a card, PayPal and the open banking banks of Estonia,
 * Latvia and Lithuania that EveryPay lists. The sources follow the shape of EveryPay's own (lhv_ob_ee), but EveryPay
 * asks shops to treat a source as opaque, so a shop should draw its choices from display_name, country_code and
 * logo_url. FAKE_EVERYPAY_METHODS_FILE replaces the list, FAKE_EVERYPAY_METHODS narrows it.
 */
final class Methods
{
    /** card: card form and 3-D Secure; bank: open banking (bank link); paypal: PayPal */
    public const KINDS = ['card', 'bank', 'paypal'];

    /** The countries the payment page names */
    public const COUNTRIES = ['EE' => 'Estonia', 'LV' => 'Latvia', 'LT' => 'Lithuania', 'FI' => 'Finland'];

    /**
     * The built-in list.
     *
     * @return list<array{source: string, display_name: string, country_code: string|null, kind: string}>
     */
    public static function defaults(): array
    {
        $banks = [
            'EE' => ['swedbank' => 'Swedbank', 'seb' => 'SEB', 'lhv' => 'LHV', 'coop' => 'Coop Pank', 'luminor' => 'Luminor', 'citadele' => 'Citadele', 'revolut' => 'Revolut'],
            'LV' => ['swedbank' => 'Swedbank', 'seb' => 'SEB', 'luminor' => 'Luminor', 'citadele' => 'Citadele', 'revolut' => 'Revolut'],
            'LT' => ['swedbank' => 'Swedbank', 'seb' => 'SEB', 'luminor' => 'Luminor', 'citadele' => 'Citadele', 'artea' => 'Artea', 'urbo' => 'URBO', 'revolut' => 'Revolut'],
        ];
        $methods = [['source' => 'card', 'display_name' => 'VISA/MasterCard', 'country_code' => null, 'kind' => 'card']];
        foreach ($banks as $country => $list) {
            foreach ($list as $bank => $name) {
                $methods[] = ['source' => $bank . '_ob_' . strtolower($country), 'display_name' => $name, 'country_code' => $country, 'kind' => 'bank'];
            }
        }
        $methods[] = ['source' => 'paypal', 'display_name' => 'PayPal', 'country_code' => null, 'kind' => 'paypal'];

        return $methods;
    }

    /**
     * The list the fake offers with this configuration: the methods file or the built-in list, narrowed to
     * FAKE_EVERYPAY_METHODS when that is set.
     *
     * @param Config $config
     * @return list<array{source: string, display_name: string, country_code: string|null, kind: string}>
     */
    public static function load(Config $config): array
    {
        $methods = $config->methodsFile !== '' ? self::fromFile($config->methodsFile) : self::defaults();
        if ($config->methods !== []) {
            $methods = array_values(array_filter($methods, static fn (array $method): bool => in_array($method['source'], $config->methods, true)));
        }
        if ($methods === []) {
            throw new \RuntimeException('Methods::load: no payment method is left to offer; check FAKE_EVERYPAY_METHODS');
        }

        return $methods;
    }

    /**
     * A method by its source, null when the list has none.
     *
     * @param list<array{source: string, display_name: string, country_code: string|null, kind: string}> $methods
     * @param string $source
     * @return array{source: string, display_name: string, country_code: string|null, kind: string}|null
     */
    public static function find(array $methods, string $source): ?array
    {
        foreach ($methods as $method) {
            if ($method['source'] === $source) {
                return $method;
            }
        }

        return null;
    }

    /**
     * A methods file: a JSON list of {"source", "display_name", "country_code", "kind"} (country_code may be null).
     *
     * @param string $file
     * @return list<array{source: string, display_name: string, country_code: string|null, kind: string}>
     */
    private static function fromFile(string $file): array
    {
        $json = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($json) || !array_is_list($json)) {
            throw new \RuntimeException("Methods::fromFile: {$file} is not a JSON list of methods");
        }
        $methods = [];
        foreach ($json as $i => $item) {
            $source = is_array($item) ? ($item['source'] ?? null) : null;
            $name = is_array($item) ? ($item['display_name'] ?? null) : null;
            $kind = is_array($item) ? ($item['kind'] ?? null) : null;
            $country = is_array($item) ? ($item['country_code'] ?? null) : null;
            if (!is_string($source) || preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $source) !== 1 || !is_string($name) || $name === ''
                || !in_array($kind, self::KINDS, true) || ($country !== null && (!is_string($country) || preg_match('/^[A-Z]{2}$/', $country) !== 1))) {
                throw new \RuntimeException("Methods::fromFile: method {$i} in {$file} needs a source (letters, digits, _ and -), a display_name, a kind (card, bank or paypal) and a two-letter country_code or null");
            }
            $methods[] = ['source' => $source, 'display_name' => $name, 'country_code' => $country, 'kind' => $kind];
        }

        return $methods;
    }
}
