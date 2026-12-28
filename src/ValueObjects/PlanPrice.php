<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use Cbox\Billing\Client\Contracts\IntervalTransport;

/**
 * One interval a plan is sold at (`GET /v1/plans` `prices[]`): `interval` (`month`, `year`), the
 * net price in minor units and its currency. A plan sold by the month and by the year lists both;
 * subscribe, change or check out at one with `interval` ({@see IntervalTransport}).
 */
readonly class PlanPrice
{
    public function __construct(
        public string $interval,
        public int $minor,
        public string $currency,
    ) {}

    /** @return array{interval: string, minor: int, currency: string} */
    public function toArray(): array
    {
        return ['interval' => $this->interval, 'minor' => $this->minor, 'currency' => $this->currency];
    }
}
