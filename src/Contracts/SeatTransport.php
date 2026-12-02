<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\PurchasedSeats;
use InvalidArgumentException;

/**
 * Buying and releasing a subscription's seats, added in 0.7.2. A separate contract, like
 * {@see HostedSessionTransport}, so a transport written against an earlier release keeps
 * compiling. {@see HttpManagementTransport} and {@see FakeManagementTransport} implement it;
 * {@see BillingManagement::setSeats()} throws an UnsupportedOperation for a transport that does not.
 */
interface SeatTransport
{
    /**
     * `POST /v1/subscriptions/{org}/seats` {seats}: sets the purchased seats. Seats added are
     * prorated and charged now; seats released stay until the period ends (`pendingSeats`).
     * Posting the current count calls off a waiting reduction.
     *
     * @throws InvalidArgumentException seats below 1, or an empty idempotency key
     * @throws TransportException a BillingRefused (409) outside the plan's `min_seats`–`max_seats` or below the assigned seats, (404) without a serving subscription; a BillingUnavailable when billing cannot answer
     */
    public function setSeats(string $org, int $seats, string $idempotencyKey): PurchasedSeats;
}
