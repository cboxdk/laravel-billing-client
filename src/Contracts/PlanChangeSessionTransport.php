<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\PortalSession;
use InvalidArgumentException;

/**
 * A portal session that opens the plan change already filled in, added in 0.7.3. A separate
 * contract, like {@see SeatTransport}, so a transport written against an earlier release keeps
 * compiling. {@see HttpManagementTransport} and {@see FakeManagementTransport} implement it;
 * {@see BillingManagement::openPlanChange()} throws an UnsupportedOperation for a transport that does not.
 */
interface PlanChangeSessionTransport
{
    /**
     * `POST /v1/portal-sessions` {org, return_url, section: subscriptions, plan, seats?, coupon?}:
     * the portal opens on the organization's subscription with the change to `plan` chosen, the
     * users (`seats`, for a plan sold by the user) and the promo code filled in, priced; the
     * customer confirms there, and a card is taken there when the subscription has none.
     *
     * @throws InvalidArgumentException seats below 1, or an empty plan
     * @throws TransportException a BillingRefused (422, `code` in the body: plan_not_selectable, seats_out_of_range, seats_not_per_user, coupon_invalid); a BillingUnavailable when billing cannot answer
     */
    public function openPlanChange(string $org, string $plan, string $returnUrl, ?int $seats = null, ?string $coupon = null, ?string $idempotencyKey = null): PortalSession;
}
