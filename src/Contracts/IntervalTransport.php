<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Exceptions\UnsupportedOperation;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\ChangePreview;
use Cbox\Billing\Client\ValueObjects\CheckoutSession;
use Cbox\Billing\Client\ValueObjects\Plan;
use Cbox\Billing\Client\ValueObjects\SubscriptionResult;
use DateTimeInterface;

/**
 * Subscribe, change and check out at a plan's interval (since 0.8.1): `interval` on
 * `POST /v1/subscriptions`, `POST /v1/subscriptions/{org}/change` and `POST /v1/checkout-sessions`,
 * such as `year` for a plan sold by the month and by the year ({@see Plan::$prices}).
 * Billing refuses an interval the plan is not sold at with a 422.
 *
 * {@see BillingManagement} uses it when `interval` is given; {@see HttpManagementTransport} and
 * {@see FakeManagementTransport} implement it, and a transport of your own without it gets an
 * {@see UnsupportedOperation}.
 */
interface IntervalTransport
{
    /**
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function subscribeAtInterval(string $org, string $plan, string $interval, ?string $reference = null, ?DateTimeInterface $billingAnchorDate = null, ?string $idempotencyKey = null): SubscriptionResult;

    /**
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function changePlanAtInterval(string $org, string $plan, string $interval, ?string $idempotencyKey = null): ChangePreview;

    /**
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function createCheckoutSessionAtInterval(string $org, string $plan, string $interval, string $returnUrl, ?string $currency = null, ?string $idempotencyKey = null, ?string $coupon = null, ?int $seats = null, ?string $cancelUrl = null): CheckoutSession;
}
