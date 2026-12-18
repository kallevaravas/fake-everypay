<?php

declare(strict_types=1);

namespace FakeEveryPay\Tests;

use FakeEveryPay\Clock;

/**
 * A clock that stands still until a test moves it.
 */
final class FixedClock implements Clock
{
    private \DateTimeImmutable $now;

    /**
     * @param string $time ISO 8601
     */
    public function __construct(string $time = '2026-12-18T10:00:00Z')
    {
        $this->now = new \DateTimeImmutable($time);
    }

    /**
     * The clock's time.
     *
     * @return \DateTimeImmutable
     */
    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    /**
     * Moves the clock forward.
     *
     * @param int $seconds
     * @return void
     */
    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify("+{$seconds} seconds");
    }
}
