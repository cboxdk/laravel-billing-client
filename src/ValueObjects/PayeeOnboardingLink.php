<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use DateTimeImmutable;

/**
 * Where to send a developer organization's owner to connect a payout account (Stripe Connect
 * Express onboarding), and when the link stops working. Mint a new one for every visit.
 */
readonly class PayeeOnboardingLink
{
    public function __construct(
        public string $url,
        public ?DateTimeImmutable $expiresAt = null,
    ) {}
}
