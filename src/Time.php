<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * Times as EveryPay writes and reads them: ISO 8601, in UTC with a Z (2026-12-18T10:27:32Z).
 */
final class Time
{
    /**
     * A time as EveryPay writes it. The stored times use the same form, so they compare as text.
     *
     * @param \DateTimeImmutable $time
     * @return string
     */
    public static function iso(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Reads an ISO 8601 time with a Z or an offset, with or without fractions of a second; null when it is not one.
     *
     * @param string $value
     * @return \DateTimeImmutable|null
     */
    public static function parse(string $value): ?\DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $value) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
