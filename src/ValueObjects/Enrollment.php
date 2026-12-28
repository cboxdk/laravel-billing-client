<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

/**
 * Billing's answer to enrolling an organization in a product (cbox-billing ADR 0006,
 * `POST /v1/access/services/{service}/enroll`): `enrolled`, and when it is not, the `reason`
 * names the mode the person must pass instead, such as `waitlist` or `invite_only`.
 */
readonly class Enrollment
{
    public function __construct(
        public bool $enrolled,
        public string $reason,
    ) {}
}
