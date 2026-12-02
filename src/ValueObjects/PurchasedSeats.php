<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use Cbox\Billing\Client\BillingManagement;
use DateTimeImmutable;

/**
 * A subscription's seats after a change ({@see BillingManagement::setSeats()}):
 * the seats `purchased` now, and when a reduction waits for the period end, the count the next
 * period opens at (`pendingSeats`) and when (`pendingEffectiveAt`).
 */
readonly class PurchasedSeats
{
    public function __construct(
        public int $purchased,
        public ?int $pendingSeats = null,
        public ?DateTimeImmutable $pendingEffectiveAt = null,
    ) {}
}
