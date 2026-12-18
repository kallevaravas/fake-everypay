<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The machine's own clock, in UTC.
 */
final class SystemClock implements Clock
{
    /**
     * The current time in UTC.
     *
     * @return \DateTimeImmutable
     */
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
