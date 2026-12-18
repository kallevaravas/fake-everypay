<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The time the fake works with. The tests swap in a clock they can move forward.
 */
interface Clock
{
    /**
     * The current time.
     *
     * @return \DateTimeImmutable
     */
    public function now(): \DateTimeImmutable;
}
