<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\ChangePreview;
use Cbox\Billing\Client\ValueObjects\Subscription;
use Cbox\Billing\Client\ValueObjects\SubscriptionInvoiceItem;
use Cbox\Billing\Client\ValueObjects\UsageEvent;
use Cbox\Billing\Client\ValueObjects\UsageEventReceipt;

/**
 * The calls on one of an organization's subscriptions named by its `reference` (what inside the
 * organization it is for: a Sites website, a marketplace app installation `{organization}:{app key}`).
 * Subscribe with a reference is {@see SubscribeOptionsTransport}. A separate contract so a
 * transport written against an earlier release keeps compiling. {@see HttpManagementTransport}
 * and {@see FakeManagementTransport} implement it; {@see BillingManagement} throws an
 * UnsupportedOperation when its transport does not.
 *
 * Billing reads `reference` from the request: the query of a read, the body of a write.
 */
interface ReferencedSubscriptionTransport
{
    /**
     * `GET /v1/subscriptions/{org}?reference=`: the subscription for `$reference`, or null when
     * there is none (the server's 404).
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function referencedSubscription(string $org, string $reference): ?Subscription;

    /**
     * `POST /v1/subscriptions/{org}/change` with `reference`.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function changeReferencedPlan(string $org, string $reference, string $plan, ?string $idempotencyKey = null): ChangePreview;

    /**
     * `POST /v1/subscriptions/{org}/cancel` with `reference`.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function cancelReferenced(string $org, string $reference, bool $atPeriodEnd, ?string $idempotencyKey = null): Subscription;

    /**
     * `POST /v1/events` with `reference`: usage counted under `{org}#{reference}`.
     *
     * @param  list<UsageEvent>  $events
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function ingestReferencedUsageEvents(string $org, string $reference, array $events): UsageEventReceipt;

    /**
     * `POST /v1/subscriptions/{org}/invoice-items`: add `$amountMinor` (negative for a credit) to
     * the next invoice of the subscription for `$reference` (the organization's own with null).
     * Needs an operator token. A marketplace app's one-time charge is
     * {@see MarketplaceTransport::chargeAppPlan()}.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function addInvoiceItem(string $org, string $description, int $amountMinor, string $reason, string $idempotencyKey, ?string $reference = null): SubscriptionInvoiceItem;
}
