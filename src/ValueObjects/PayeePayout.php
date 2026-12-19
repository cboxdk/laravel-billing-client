<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use DateTimeImmutable;

/** The payout of one statement: Billing's `status` for it, the `amount` in minor units, and when it was paid. */
readonly class PayeePayout
{
    public function __construct(
        public string $status,
        public int $amount,
        public ?DateTimeImmutable $paidAt = null,
    ) {}
}
