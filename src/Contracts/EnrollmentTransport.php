<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Exceptions\UnsupportedOperation;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\Enrollment;

/**
 * One enrollment per organization and product (since 0.9.0, cbox-billing ADR 0006):
 * `POST /v1/access/services/{service}/enroll` and `/leave`, called with the product's runtime
 * token (`organizations:write`, bound to the product) when a person starts or stops using it.
 *
 * {@see BillingManagement} uses it; {@see HttpManagementTransport} and {@see FakeManagementTransport}
 * implement it, and a transport of your own without it gets an {@see UnsupportedOperation}.
 */
interface EnrollmentTransport
{
    /**
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function enroll(string $service, string $org, string $subject, string $name, string $email): Enrollment;

    /**
     * Whether the organization was enrolled and now is not.
     *
     * @throws TransportException a BillingRefused when billing says no (a subscription still serves), a BillingUnavailable when it cannot answer
     */
    public function leave(string $service, string $org, string $subject): bool;
}
