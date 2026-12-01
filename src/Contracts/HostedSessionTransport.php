<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Enums\PortalSection;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\CheckoutSession;
use Cbox\Billing\Client\ValueObjects\PortalSession;
use InvalidArgumentException;

/**
 * Hosted sessions with the seats to buy, a way back to the app, and the portal's product scope,
 * added in 0.7.1. A separate contract, like {@see CouponCheckoutTransport} and
 * {@see PortalSectionTransport}, so a transport written against an earlier release keeps
 * compiling. {@see HttpManagementTransport} and {@see FakeManagementTransport} implement it;
 * {@see BillingManagement} throws an UnsupportedOperation when one of these is asked of a
 * transport that does not.
 */
interface HostedSessionTransport
{
    /**
     * `POST /v1/checkout-sessions` with `seats` (the base seats to buy, within the plan's
     * `min_seats`–`max_seats`; Billing starts at `min_seats` without it) and `cancel_url` (the
     * page's "Back to {product}" link) when given.
     *
     * @throws InvalidArgumentException seats below 1
     * @throws TransportException a BillingRefused (422, `code: seats_out_of_range`) when the plan is not bought for that many, a BillingUnavailable when billing cannot answer
     */
    public function createCheckoutSession(string $org, string $plan, string $returnUrl, ?string $currency = null, ?string $idempotencyKey = null, ?string $coupon = null, ?int $seats = null, ?string $cancelUrl = null): CheckoutSession;

    /**
     * `POST /v1/portal-sessions` with `all_products: true` when asked: the portal lists every
     * product's subscriptions instead of only the product the session is opened for.
     *
     * @throws InvalidArgumentException as {@see PortalSectionTransport::createPortalSession()}
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function createPortalSession(string $org, string $returnUrl, ?string $idempotencyKey = null, ?PortalSection $section = null, ?string $invoice = null, ?string $subscription = null, bool $allProducts = false): PortalSession;
}
