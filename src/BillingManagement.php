<?php

declare(strict_types=1);

namespace Cbox\Billing\Client;

use Cbox\Billing\Client\Contracts\AppListTransport;
use Cbox\Billing\Client\Contracts\BundleTransport;
use Cbox\Billing\Client\Contracts\CouponCheckoutTransport;
use Cbox\Billing\Client\Contracts\EnrollmentTransport;
use Cbox\Billing\Client\Contracts\HostedSessionTransport;
use Cbox\Billing\Client\Contracts\IdempotentSessionTransport;
use Cbox\Billing\Client\Contracts\IdempotentSubscriptionTransport;
use Cbox\Billing\Client\Contracts\IntervalTransport;
use Cbox\Billing\Client\Contracts\InvoiceTransport;
use Cbox\Billing\Client\Contracts\ManagementTransport;
use Cbox\Billing\Client\Contracts\MarketplaceTransport;
use Cbox\Billing\Client\Contracts\OneOffCheckoutTransport;
use Cbox\Billing\Client\Contracts\OneOffQuoteTransport;
use Cbox\Billing\Client\Contracts\OrganizationProfileTransport;
use Cbox\Billing\Client\Contracts\OrganizationReadTransport;
use Cbox\Billing\Client\Contracts\PlanChangeSessionTransport;
use Cbox\Billing\Client\Contracts\PortalSectionTransport;
use Cbox\Billing\Client\Contracts\ReferencedSubscriptionTransport;
use Cbox\Billing\Client\Contracts\ResourceLimitTransport;
use Cbox\Billing\Client\Contracts\SeatTransport;
use Cbox\Billing\Client\Contracts\SubscribeOptionsTransport;
use Cbox\Billing\Client\Contracts\SubscriptionTransport;
use Cbox\Billing\Client\Contracts\TaxedPlanTransport;
use Cbox\Billing\Client\Contracts\UsageEventTransport;
use Cbox\Billing\Client\Enums\PortalSection;
use Cbox\Billing\Client\Exceptions\BillingRefused;
use Cbox\Billing\Client\Exceptions\BillingUnavailable;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Exceptions\UnsupportedOperation;
use Cbox\Billing\Client\ValueObjects\CancelPreview;
use Cbox\Billing\Client\ValueObjects\ChangePreview;
use Cbox\Billing\Client\ValueObjects\CheckoutSession;
use Cbox\Billing\Client\ValueObjects\Enrollment;
use Cbox\Billing\Client\ValueObjects\Invoice;
use Cbox\Billing\Client\ValueObjects\InvoiceRefundResult;
use Cbox\Billing\Client\ValueObjects\IssuedInvoice;
use Cbox\Billing\Client\ValueObjects\LimitIncrease;
use Cbox\Billing\Client\ValueObjects\LimitIncreaseInput;
use Cbox\Billing\Client\ValueObjects\LimitIncreasePage;
use Cbox\Billing\Client\ValueObjects\MarketplaceApp;
use Cbox\Billing\Client\ValueObjects\MarketplacePayee;
use Cbox\Billing\Client\ValueObjects\NewInvoice;
use Cbox\Billing\Client\ValueObjects\OneOffCheckoutItem;
use Cbox\Billing\Client\ValueObjects\OneOffCheckoutSession;
use Cbox\Billing\Client\ValueObjects\OneOffQuote;
use Cbox\Billing\Client\ValueObjects\OrganizationApps;
use Cbox\Billing\Client\ValueObjects\OrganizationBundles;
use Cbox\Billing\Client\ValueObjects\OrganizationProfile;
use Cbox\Billing\Client\ValueObjects\PayeeOnboardingLink;
use Cbox\Billing\Client\ValueObjects\PayeeStatement;
use Cbox\Billing\Client\ValueObjects\PaymentIntent;
use Cbox\Billing\Client\ValueObjects\PaymentMethod;
use Cbox\Billing\Client\ValueObjects\Plan;
use Cbox\Billing\Client\ValueObjects\PortalSession;
use Cbox\Billing\Client\ValueObjects\PurchasedSeats;
use Cbox\Billing\Client\ValueObjects\ResourceLimit;
use Cbox\Billing\Client\ValueObjects\SetupIntent;
use Cbox\Billing\Client\ValueObjects\Subscription;
use Cbox\Billing\Client\ValueObjects\SubscriptionChange;
use Cbox\Billing\Client\ValueObjects\SubscriptionInvoiceItem;
use Cbox\Billing\Client\ValueObjects\SubscriptionPage;
use Cbox\Billing\Client\ValueObjects\SubscriptionResult;
use Cbox\Billing\Client\ValueObjects\UsageEvent;
use Cbox\Billing\Client\ValueObjects\UsageEventReceipt;
use Cbox\Billing\Client\ValueObjects\UsageSummary;
use DateTimeInterface;
use Generator;
use InvalidArgumentException;

/**
 * The app-facing self-service billing client — what a product app calls to let ITS
 * users manage their own subscription: browse plans, subscribe, preview/apply a plan
 * change, cancel, and read usage and invoices. It is the management-API analogue of
 * the enforcement {@see BillingClient}: a thin, typed seam over the swappable
 * {@see ManagementTransport} that returns immutable value objects and, being
 * deny-by-default, surfaces a {@see TransportException} on any outage rather than a
 * fabricated result — a caller can never mistake an unreachable service for an answer.
 */
class BillingManagement
{
    public function __construct(
        private readonly ManagementTransport $transport,
    ) {}

    /**
     * List the subscribable plans, each with the tax its buyer pays ({@see Plan::$tax}).
     *
     * Since 0.4.6 name the buyer: `$org` (a billing account; its country, business or consumer
     * status and a VAT number billing validated decide the tax), or `$country` (an anonymous
     * visitor, priced as a consumer there). With neither, billing prices for a consumer in the
     * seller's own country.
     *
     * @return list<Plan>
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when a buyer is named and the transport does not implement {@see TaxedPlanTransport}
     */
    public function plans(?string $currency = null, ?string $org = null, ?string $country = null): array
    {
        if (($org === null || $org === '') && ($country === null || $country === '')) {
            return $this->transport->plans($currency);
        }

        if (! $this->transport instanceof TaxedPlanTransport) {
            throw UnsupportedOperation::missingContract($this->transport, TaxedPlanTransport::class, __FUNCTION__);
        }

        return $this->transport->plansFor($currency, $org, $country);
    }

    /**
     * Idempotently provision the organization this platform bills for. Safe to call
     * before every subscribe/checkout; currency is only applied on create.
     *
     * Optional since 0.4.3: `purchaser_type` (who the customer buys as, where that can exempt
     * the sale: the tax engine's PurchaserType values, such as `state_or_local_government`,
     * `diplomatic_or_consular` or `public_body`; it never exempts by itself), `ean_number` (the
     * 13-digit GLN a Danish public body is invoiced to) and `order_reference` (the purchase
     * order or contact person printed on every invoice). An older server ignores them.
     *
     * @param  array{name: string, billing_email?: string|null, billing_country?: string|null, billing_currency?: string|null, purchaser_type?: string|null, ean_number?: string|null, order_reference?: string|null}  $attributes
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function ensureOrganization(string $org, array $attributes): void
    {
        $this->transport->ensureOrganization($org, $attributes);
    }

    /**
     * {@see ensureOrganization()} with billing's answer: what it stores for the organization
     * (billing email, address, VAT number and its verdict), and whether the account is shared
     * with the product that owns it. Since 0.4.6. `tax_id` needs a server that takes it.
     *
     * @param  array<string, mixed>  $attributes  billing's field names; `name` is required
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function upsertOrganization(string $org, array $attributes): OrganizationProfile
    {
        if (! $this->transport instanceof OrganizationProfileTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OrganizationProfileTransport::class, 'upsertOrganization');
        }

        return $this->transport->upsertOrganization($org, $attributes);
    }

    /**
     * What billing stores for the organization, read-only: the name, billing email and phone, the
     * address (ISO country and subdivision), the VAT number with its verdict, the purchaser type,
     * EAN, order reference and currency. For an app that shows the details next to a link to the
     * hosted portal. It never creates the organization. Since 0.6.3; needs a Billing server with
     * `GET /v1/organizations/{org}` and a token holding `organizations:read`.
     *
     * @throws TransportException a BillingRefused when billing says no (404 for an unknown organization), a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see OrganizationReadTransport}
     */
    public function organizationProfile(string $org): OrganizationProfile
    {
        if (! $this->transport instanceof OrganizationReadTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OrganizationReadTransport::class, __FUNCTION__);
        }

        return $this->transport->organizationProfile($org);
    }

    /**
     * The organization's current subscription, or null when it has none. With `reference`, the
     * subscription for that reference (a Sites website, a marketplace app installation).
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when `reference` is given and the transport does not implement {@see ReferencedSubscriptionTransport}
     */
    public function subscription(string $org, ?string $reference = null): ?Subscription
    {
        if ($reference !== null) {
            return $this->referencedTransport(__FUNCTION__)->referencedSubscription($org, $reference);
        }

        return $this->transport->subscription($org);
    }

    /**
     * Subscribe `org` to `plan`, returning the subscription and any payment intent to
     * confirm.
     *
     * `reference` names what inside the organization the subscription is for (a Sites website):
     * one live subscription per product and reference. `billingAnchorDate` is the UTC day it is
     * first invoiced and renews on: it serves from now and nothing is invoiced when it opens. Billing
     * takes a day after today and less than one period of the plan away, and refuses it beside a
     * trial (a BillingRefused with `billing_anchor_date_out_of_range` or
     * `billing_anchor_date_with_trial`). Either needs a Billing server from 2026-11-25 on.
     *
     * A marketplace app plan (`app-{app key}-{plan key}`) needs the reference
     * `{organization}:{app key}`. Billing refuses it otherwise with a 422 whose
     * {@see BillingRefused::errorCode()} is `app_reference_required`, and a one-time or retired app
     * plan with `app_plan_unavailable`.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     *                            `interval` (since 0.8.1) buys the plan at another of its intervals, such as `year` for a plan
     *                            sold by the month and by the year ({@see Plan::$prices}); Billing refuses one it does not sell
     *                            with a 422. Left out, the plan's own interval, as before.
     * @throws UnsupportedOperation when `reference` or `billingAnchorDate` is given and the transport does not implement {@see SubscribeOptionsTransport}
     * @throws UnsupportedOperation when `interval` is given and the transport does not implement {@see IntervalTransport}
     */
    public function subscribe(string $org, string $plan, ?string $idempotencyKey = null, ?string $reference = null, ?DateTimeInterface $billingAnchorDate = null, ?string $interval = null): SubscriptionResult
    {
        if ($interval !== null) {
            return $this->intervalTransport(__FUNCTION__)->subscribeAtInterval($org, $plan, $interval, $reference, $billingAnchorDate, $idempotencyKey);
        }

        if ($reference !== null || $billingAnchorDate !== null) {
            if (! $this->transport instanceof SubscribeOptionsTransport) {
                throw UnsupportedOperation::missingContract($this->transport, SubscribeOptionsTransport::class, __FUNCTION__);
            }

            return $this->transport->subscribeWith($org, $plan, $reference, $billingAnchorDate, $idempotencyKey);
        }

        if ($idempotencyKey !== null) {
            if (! $this->transport instanceof IdempotentSubscriptionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, IdempotentSubscriptionTransport::class, __FUNCTION__);
            }

            return $this->transport->subscribeIdempotently($org, $plan, $idempotencyKey);
        }

        return $this->transport->subscribe($org, $plan);
    }

    /**
     * Enroll `$org` in `$service` for the person whose act it is (cbox-billing ADR 0006): call it
     * when a person creates the stable, family or household, or presses Start. Under an open policy
     * the organization is enrolled and Billing creates the customer when it has none; otherwise
     * `enrolled` is false and `reason` names the mode. Asking again is harmless. A product in
     * Billing's `enrollment_required` can subscribe only enrolled organizations.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see EnrollmentTransport}
     */
    public function enroll(string $service, string $org, string $subject, string $name, string $email): Enrollment
    {
        return $this->enrollmentTransport(__FUNCTION__)->enroll($service, $org, $subject, $name, $email);
    }

    /**
     * Take `$org` out of `$service` when the person deletes it (ADR 0006). Billing refuses while a
     * subscription to the product still serves: cancel it first. False when it was not enrolled.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see EnrollmentTransport}
     */
    public function leave(string $service, string $org, string $subject): bool
    {
        return $this->enrollmentTransport(__FUNCTION__)->leave($service, $org, $subject);
    }

    /**
     * Preview switching `org` to `plan` without applying it — the due-now, credit, new
     * recurring amount, and itemized lines to show the user before they commit.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function previewChange(string $org, string $plan): ChangePreview
    {
        return $this->transport->previewChange($org, $plan);
    }

    /**
     * Apply a plan change for `org`, returning the resulting change preview.
     *
     * Returns a {@see ChangePreview}, NOT a subscription: `/change` answers with the same
     * envelope as `/preview` — what is due now, what was credited, the new recurring amount and
     * the proration lines. This signature previously claimed a Subscription that the endpoint has
     * never returned, so the method threw on every call.
     *
     * With `reference`, the change applies to the subscription for that reference. An app
     * subscription changes only to another plan of the same app; anything else is a 422 with
     * {@see BillingRefused::errorCode()} `app_plan_unavailable`.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     *                            `interval` (since 0.8.1) moves it to the plan at that interval, such as from paying by the
     *                            month to paying by the year; Billing refuses one the plan is not sold at with a 422. It cannot
     *                            be combined with `reference`.
     * @throws UnsupportedOperation when `reference` is given and the transport does not implement {@see ReferencedSubscriptionTransport}
     * @throws UnsupportedOperation when `interval` is given and the transport does not implement {@see IntervalTransport}
     */
    public function changePlan(string $org, string $plan, ?string $idempotencyKey = null, ?string $reference = null, ?string $interval = null): ChangePreview
    {
        if ($interval !== null) {
            if ($reference !== null) {
                throw new InvalidArgumentException('A referenced subscription changes plan without an interval.');
            }

            return $this->intervalTransport(__FUNCTION__)->changePlanAtInterval($org, $plan, $interval, $idempotencyKey);
        }

        if ($reference !== null) {
            return $this->referencedTransport(__FUNCTION__)->changeReferencedPlan($org, $reference, $plan, $idempotencyKey);
        }

        if ($idempotencyKey !== null) {
            if (! $this->transport instanceof IdempotentSubscriptionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, IdempotentSubscriptionTransport::class, __FUNCTION__);
            }

            return $this->transport->changePlanIdempotently($org, $plan, $idempotencyKey);
        }

        return $this->transport->changePlan($org, $plan);
    }

    /**
     * Set how many seats `org`'s subscription buys (since 0.7.2). Seats added are prorated and
     * charged now; seats released stay until the period ends ({@see PurchasedSeats::$pendingSeats});
     * the current count calls off a waiting reduction. Billing holds the count to the plan's
     * `min_seats`–`max_seats` and refuses anything else with a 409 ({@see BillingRefused}).
     *
     * @throws UnsupportedOperation for a transport without {@see SeatTransport}
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function setSeats(string $org, int $seats, string $idempotencyKey): PurchasedSeats
    {
        if (! $this->transport instanceof SeatTransport) {
            throw UnsupportedOperation::missingContract($this->transport, SeatTransport::class, __FUNCTION__);
        }

        return $this->transport->setSeats($org, $seats, $idempotencyKey);
    }

    /**
     * Open the portal on `org`'s subscription with the change to `plan` filled in: the users
     * (`seats`, for a plan sold by the user) and a promo code, priced, for the customer to
     * confirm. For an organization that already subscribes, where a checkout is refused (409),
     * and where the change needs what only the portal takes, such as a first card. Since 0.7.3.
     *
     * @throws InvalidArgumentException seats below 1, or an empty plan
     * @throws UnsupportedOperation for a transport that does not implement PlanChangeSessionTransport
     * @throws TransportException a BillingRefused (422, `code` in the body: plan_not_selectable, seats_out_of_range, seats_not_per_user, coupon_invalid); a BillingUnavailable when billing cannot answer
     */
    public function openPlanChange(string $org, string $plan, string $returnUrl, ?int $seats = null, ?string $coupon = null, ?string $idempotencyKey = null): PortalSession
    {
        if (! $this->transport instanceof PlanChangeSessionTransport) {
            throw UnsupportedOperation::missingContract($this->transport, PlanChangeSessionTransport::class, __FUNCTION__);
        }

        return $this->transport->openPlanChange($org, $plan, $returnUrl, $seats, $coupon, $idempotencyKey);
    }

    /**
     * Cancel `org`'s subscription. By default it runs to the end of the paid period, the
     * same default the server applies; pass `atPeriodEnd: false` to end it now.
     *
     * Before 0.4.0 the default was immediate, which cut a paying customer off mid-period.
     *
     * With `reference`, it cancels the subscription for that reference (a marketplace app
     * installation `{organization}:{app key}`) and leaves the organization's others alone. An app
     * subscription only cancels at period end: `atPeriodEnd: false` is a 422 with
     * {@see BillingRefused::errorCode()} `app_cancels_at_period_end`.
     *
     * @throws BillingRefused when billing refuses (no subscription → 404)
     * @throws BillingUnavailable when billing cannot answer
     * @throws UnsupportedOperation when `reference` is given and the transport does not implement {@see ReferencedSubscriptionTransport}
     */
    public function cancel(string $org, bool $atPeriodEnd = true, ?string $idempotencyKey = null, ?string $reference = null): Subscription
    {
        if ($reference !== null) {
            return $this->referencedTransport(__FUNCTION__)->cancelReferenced($org, $reference, $atPeriodEnd, $idempotencyKey);
        }

        if ($idempotencyKey !== null) {
            if (! $this->transport instanceof IdempotentSubscriptionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, IdempotentSubscriptionTransport::class, __FUNCTION__);
            }

            return $this->transport->cancelIdempotently($org, $atPeriodEnd, $idempotencyKey);
        }

        return $this->transport->cancel($org, $atPeriodEnd);
    }

    /**
     * Reactivate `org`'s subscription: resume a pause, undo a scheduled period-end cancel, or
     * bring back one canceled within the win-back window.
     *
     * @throws BillingRefused when billing refuses (no subscription → 404, not reactivatable → 409)
     * @throws BillingUnavailable when billing cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see SubscriptionTransport}
     */
    public function reactivate(string $org, ?string $idempotencyKey = null): Subscription
    {
        if ($idempotencyKey !== null) {
            if (! $this->transport instanceof IdempotentSubscriptionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, IdempotentSubscriptionTransport::class, __FUNCTION__);
            }

            return $this->transport->reactivateIdempotently($org, $idempotencyKey);
        }

        return $this->subscriptionTransport(__FUNCTION__)->reactivate($org);
    }

    /**
     * The cross-product bundle benefits on `org`'s subscriptions and the offers to show it
     * ("Included with your Cbox Billing", "Add Cbox Tax, free with your Billing plan"), with copy
     * in `$locale` (the customer's own when null), narrowed to `$product` (a product-bound token
     * is narrowed to its own).
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see BundleTransport}
     */
    /**
     * The app switcher's list for `org`: the services it has first, then the ones it can sign up
     * for. Billing owns the list; Cbox ID still decides who may open an app. The purpose lines are
     * in `$locale` where Billing has them, in English otherwise.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see AppListTransport}
     */
    public function apps(string $org, ?string $locale = null): OrganizationApps
    {
        if (! $this->transport instanceof AppListTransport) {
            throw UnsupportedOperation::missingContract($this->transport, AppListTransport::class, __FUNCTION__);
        }

        return $this->transport->apps($org, $locale);
    }

    public function bundles(string $org, ?string $product = null, ?string $locale = null): OrganizationBundles
    {
        return $this->bundleTransport(__FUNCTION__)->bundles($org, $product, $locale);
    }

    /**
     * What cancelling `org`'s subscription would do, before the customer confirms: when it ends,
     * and the bundle benefits the organization's other subscriptions lose (from when, at what new
     * price). Show {@see CancelPreview::$consequences} before the cancel button. Changes nothing.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see BundleTransport}
     */
    public function previewCancel(string $org, bool $atPeriodEnd = true, ?string $locale = null): CancelPreview
    {
        return $this->bundleTransport(__FUNCTION__)->previewCancel($org, $atPeriodEnd, $locale);
    }

    /**
     * One page of the subscription change feed, oldest change first: every subscription changed
     * at or after `$updatedSince` (all when null), continued from `$cursor`. Use it to mirror
     * subscriber plans and statuses in a few calls instead of one `subscription()` per
     * organization. Key your records on {@see SubscriptionChange::$organizationRef}.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see SubscriptionTransport}
     */
    public function subscriptions(?DateTimeInterface $updatedSince = null, ?string $cursor = null, ?int $limit = null): SubscriptionPage
    {
        return $this->subscriptionTransport(__FUNCTION__)->subscriptions($updatedSince, $cursor, $limit);
    }

    /**
     * Every subscription changed at or after `$updatedSince`, reading page after page as the
     * caller iterates. Pages are fetched lazily, so breaking out early stops the requests; a
     * failure on a later page throws from inside the loop.
     *
     * @return Generator<int, SubscriptionChange, mixed, void>
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see SubscriptionTransport}
     */
    public function allSubscriptions(?DateTimeInterface $updatedSince = null, ?int $pageSize = null): Generator
    {
        // Checked here, not inside the generator, so a missing contract throws at the call
        // rather than on the first iteration.
        return $this->drain($this->subscriptionTransport(__FUNCTION__), $updatedSince, $pageSize);
    }

    /**
     * @return Generator<int, SubscriptionChange, mixed, void>
     */
    private function drain(SubscriptionTransport $transport, ?DateTimeInterface $updatedSince, ?int $pageSize): Generator
    {
        $cursor = null;

        do {
            $page = $transport->subscriptions($updatedSince, $cursor, $pageSize);

            // Plain `yield`, not `yield from`: each page's list keys restart at 0, and repeated
            // keys would collapse rows in iterator_to_array().
            foreach ($page->data as $row) {
                yield $row;
            }

            $cursor = $page->nextCursor;
        } while ($page->hasMore && $cursor !== null);
    }

    /**
     * The organization's current-period usage per meter.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    /**
     * Report usage events for `org`. With `reference`, Billing counts them under that reference's
     * subscription (`{org}#{reference}`), such as a marketplace app installation's meter.
     *
     * @param  list<UsageEvent>  $events
     *
     * @throws UnsupportedOperation when the transport does not implement {@see UsageEventTransport}, or {@see ReferencedSubscriptionTransport} with `reference`
     */
    public function ingestUsageEvents(string $org, array $events, ?string $reference = null): UsageEventReceipt
    {
        if ($reference !== null) {
            return $this->referencedTransport(__FUNCTION__)->ingestReferencedUsageEvents($org, $reference, $events);
        }

        if (! $this->transport instanceof UsageEventTransport) {
            throw UnsupportedOperation::missingContract($this->transport, UsageEventTransport::class, __FUNCTION__);
        }

        return $this->transport->ingestUsageEvents($org, $events);
    }

    /** @return array<string, ResourceLimit> */
    public function resourceLimits(string $org, ?string $product = null): array
    {
        if (! $this->transport instanceof ResourceLimitTransport) {
            throw UnsupportedOperation::missingContract($this->transport, ResourceLimitTransport::class, __FUNCTION__);
        }

        return $this->transport->resourceLimits($org, $product);
    }

    public function limitIncreaseRequests(string $org, int $page = 1, ?string $product = null): LimitIncreasePage
    {
        if (! $this->transport instanceof ResourceLimitTransport) {
            throw UnsupportedOperation::missingContract($this->transport, ResourceLimitTransport::class, __FUNCTION__);
        }

        return $this->transport->limitIncreaseRequests($org, $page, $product);
    }

    public function requestLimitIncrease(string $org, LimitIncreaseInput $request, ?string $product = null): LimitIncrease
    {
        if (! $this->transport instanceof ResourceLimitTransport) {
            throw UnsupportedOperation::missingContract($this->transport, ResourceLimitTransport::class, __FUNCTION__);
        }

        return $this->transport->requestLimitIncrease($org, $request, $product);
    }

    public function cancelLimitIncrease(string $org, string $requestId, ?string $product = null): LimitIncrease
    {
        if (! $this->transport instanceof ResourceLimitTransport) {
            throw UnsupportedOperation::missingContract($this->transport, ResourceLimitTransport::class, __FUNCTION__);
        }

        return $this->transport->cancelLimitIncrease($org, $requestId, $product);
    }

    public function usage(string $org): UsageSummary
    {
        return $this->transport->usage($org);
    }

    /**
     * The organization's invoice history.
     *
     * @return list<Invoice>
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function invoices(string $org): array
    {
        return $this->transport->invoices($org);
    }

    /**
     * Open a hosted-checkout session (ADR-0009 path A) for `org` to take up `plan`,
     * returning the `url` to redirect to and when it expires. Optionally price it in
     * `$currency`.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function createOneOffQuote(string $org, string $reference, string $product, string $idempotencyKey, ?string $currency = null, int $quantity = 1): OneOffQuote
    {
        if (! $this->transport instanceof OneOffQuoteTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffQuoteTransport::class, __FUNCTION__);
        }

        return $this->transport->createOneOffQuote($org, $reference, $product, $idempotencyKey, $currency, $quantity);
    }

    public function oneOffQuote(string $org, string $id): OneOffQuote
    {
        if (! $this->transport instanceof OneOffQuoteTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffQuoteTransport::class, __FUNCTION__);
        }

        return $this->transport->oneOffQuote($org, $id);
    }

    public function oneOffQuoteByReference(string $org, string $reference): OneOffQuote
    {
        if (! $this->transport instanceof OneOffQuoteTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffQuoteTransport::class, __FUNCTION__);
        }

        return $this->transport->oneOffQuoteByReference($org, $reference);
    }

    public function acceptOneOffQuote(string $org, string $id, string $idempotencyKey): OneOffQuote
    {
        if (! $this->transport instanceof OneOffQuoteTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffQuoteTransport::class, __FUNCTION__);
        }

        return $this->transport->acceptOneOffQuote($org, $id, $idempotencyKey);
    }

    public function reconcileOneOffQuote(string $org, string $id): OneOffQuote
    {
        if (! $this->transport instanceof OneOffQuoteTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffQuoteTransport::class, __FUNCTION__);
        }

        return $this->transport->reconcileOneOffQuote($org, $id);
    }

    public function cancelOneOffQuote(string $org, string $id, string $idempotencyKey): OneOffQuote
    {
        if (! $this->transport instanceof OneOffQuoteTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffQuoteTransport::class, __FUNCTION__);
        }

        return $this->transport->cancelOneOffQuote($org, $id, $idempotencyKey);
    }

    public function createOneOffQuotePaymentIntent(string $org, string $id): PaymentIntent
    {
        if (! $this->transport instanceof OneOffQuoteTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffQuoteTransport::class, __FUNCTION__);
        }

        return $this->transport->createOneOffQuotePaymentIntent($org, $id);
    }

    public function refundInvoice(string $org, string $number, string $idempotencyKey, string $reason = 'requested', ?int $amountMinor = null): InvoiceRefundResult
    {
        if (! $this->transport instanceof OneOffQuoteTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffQuoteTransport::class, __FUNCTION__);
        }

        return $this->transport->refundInvoice($org, $number, $idempotencyKey, $reason, $amountMinor);
    }

    /** @param list<OneOffCheckoutItem> $items */
    public function createOneOffCheckoutSession(string $org, array $items, string $returnUrl, string $reference, string $idempotencyKey, ?string $currency = null): OneOffCheckoutSession
    {
        if (! $this->transport instanceof OneOffCheckoutTransport) {
            throw UnsupportedOperation::missingContract($this->transport, OneOffCheckoutTransport::class, __FUNCTION__);
        }

        return $this->transport->createOneOffCheckoutSession($org, $items, $returnUrl, $reference, $idempotencyKey, $currency);
    }

    /**
     * Open a hosted checkout (ADR-0009 path A) for `org` on `plan`, returning the `url` to
     * redirect the user to.
     *
     * `coupon` (since 0.6.3) is a promo code the checkout applies. Billing checks it against the
     * plan, the currency and the organization before it opens the session, and refuses a code it
     * will not apply with a 422 ({@see BillingRefused}), so the URL is only minted for a code that
     * discounts. A blank code counts as none. A call without it is exactly the call before 0.6.3.
     *
     * `seats` (since 0.7.1) is how many base seats to buy, within the plan's `min_seats` and
     * `max_seats`; Billing starts at `min_seats` without it and refuses a count outside the range
     * with a 422 (`code: seats_out_of_range`). `cancelUrl` gives the hosted page a "Back to
     * {product}" link for a customer who leaves without paying. Left out, neither is sent.
     *
     * `interval` (since 0.8.1) checks the plan out at that interval, such as `year`.
     *
     * @throws UnsupportedOperation an idempotency key, coupon or interval asked of a transport without the contract for it
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function createCheckoutSession(string $org, string $plan, string $returnUrl, ?string $currency = null, ?string $idempotencyKey = null, ?string $coupon = null, ?int $seats = null, ?string $cancelUrl = null, ?string $interval = null): CheckoutSession
    {
        if ($interval !== null) {
            $code = $coupon !== null && trim($coupon) !== '' ? trim($coupon) : null;

            return $this->intervalTransport(__FUNCTION__)->createCheckoutSessionAtInterval($org, $plan, $interval, $returnUrl, $currency, $idempotencyKey, $code, $seats, $cancelUrl);
        }

        if ($seats !== null || $cancelUrl !== null) {
            if (! $this->transport instanceof HostedSessionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, HostedSessionTransport::class, __FUNCTION__);
            }

            $code = $coupon !== null && trim($coupon) !== '' ? trim($coupon) : null;

            return $this->transport->createCheckoutSession($org, $plan, $returnUrl, $currency, $idempotencyKey, $code, $seats, $cancelUrl);
        }

        if ($coupon !== null && trim($coupon) !== '') {
            if (! $this->transport instanceof CouponCheckoutTransport) {
                throw UnsupportedOperation::missingContract($this->transport, CouponCheckoutTransport::class, __FUNCTION__);
            }

            return $this->transport->createCheckoutSession($org, $plan, $returnUrl, $currency, $idempotencyKey, trim($coupon));
        }

        if ($idempotencyKey !== null) {
            if (! $this->transport instanceof IdempotentSessionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, IdempotentSessionTransport::class, __FUNCTION__);
            }

            return $this->transport->createCheckoutSession($org, $plan, $returnUrl, $currency, $idempotencyKey);
        }

        return $this->transport->createCheckoutSession($org, $plan, $returnUrl, $currency);
    }

    /**
     * Open a billing-portal session (ADR-0009 path A) for `org`, returning the `url` to
     * redirect the user to.
     *
     * `section` (since 0.6.1) opens a page or a Settings section instead of the overview: send
     * the customer to `PaymentMethods` or `BillingDetails` rather than keeping a form in the app.
     * `PendingPayment` opens the pay page of the `invoice` (`inv_…` or its number), or of the
     * newest unpaid invoice of the `subscription` (`sub_…`), where the customer completes 3-D
     * Secure; Billing then returns to `returnUrl` with `billing_payment=paid|open` and
     * `billing_invoice={number}` added. Only the fields given are sent, and a call without them
     * is exactly the call before 0.6.1.
     *
     * Billing shows only the product the session is opened for (a product-bound token's own) and
     * links to the rest. `allProducts` (since 0.7.1) opens on every product's subscriptions.
     *
     * @throws InvalidArgumentException an unknown section, `PendingPayment` without an invoice or subscription, or either without `PendingPayment`
     * @throws UnsupportedOperation a section asked of a transport that does not implement PortalSectionTransport
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function createPortalSession(string $org, string $returnUrl, ?string $idempotencyKey = null, PortalSection|string|null $section = null, ?string $invoice = null, ?string $subscription = null, bool $allProducts = false): PortalSession
    {
        if ($allProducts) {
            if (! $this->transport instanceof HostedSessionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, HostedSessionTransport::class, __FUNCTION__);
            }

            if (is_string($section)) {
                $section = PortalSection::tryFrom($section)
                    ?? throw new InvalidArgumentException("Unknown portal section [{$section}].");
            }

            return $this->transport->createPortalSession($org, $returnUrl, $idempotencyKey, $section, $invoice, $subscription, true);
        }

        if ($section !== null || $invoice !== null || $subscription !== null) {
            if (! $this->transport instanceof PortalSectionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, PortalSectionTransport::class, __FUNCTION__);
            }

            if (is_string($section)) {
                $section = PortalSection::tryFrom($section)
                    ?? throw new InvalidArgumentException("Unknown portal section [{$section}].");
            }

            return $this->transport->createPortalSession($org, $returnUrl, $idempotencyKey, $section, $invoice, $subscription);
        }

        if ($idempotencyKey !== null) {
            if (! $this->transport instanceof IdempotentSessionTransport) {
                throw UnsupportedOperation::missingContract($this->transport, IdempotentSessionTransport::class, __FUNCTION__);
            }

            return $this->transport->createPortalSession($org, $returnUrl, $idempotencyKey);
        }

        return $this->transport->createPortalSession($org, $returnUrl);
    }

    /**
     * Create a gateway setup intent (ADR-0009 path B) so `org` can store a payment method
     * with no immediate charge. Returns the `{gateway, publishableKey, clientSecret}` the
     * front-end mounts the gateway element with.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function createSetupIntent(string $org): SetupIntent
    {
        return $this->transport->createSetupIntent($org);
    }

    /**
     * Create a gateway payment intent (ADR-0009 path B) charging `org` — for either an
     * existing `$reference` (e.g. an open invoice) or an ad-hoc `$amountMinor` in
     * `$currency`; at least one must be given.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function createPaymentIntent(string $org, ?string $reference = null, ?int $amountMinor = null, ?string $currency = null): PaymentIntent
    {
        return $this->transport->createPaymentIntent($org, $reference, $amountMinor, $currency);
    }

    /**
     * The organization's stored payment methods.
     *
     * @return list<PaymentMethod>
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function paymentMethods(string $org): array
    {
        return $this->transport->paymentMethods($org);
    }

    /**
     * Make payment method `$id` the default for `org`.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function setDefaultPaymentMethod(string $org, string $id): void
    {
        $this->transport->setDefaultPaymentMethod($org, $id);
    }

    /**
     * Remove payment method `$id` from `org`.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function removePaymentMethod(string $org, string $id): void
    {
        $this->transport->removePaymentMethod($org, $id);
    }

    /**
     * Issue a manual invoice to `org` as the console's "new invoice" does (0.4.7). Pass a stable
     * `$idempotencyKey` (your own record's id): a retry with the same key and body returns the
     * same invoice instead of issuing a second one. A 422 `billing_address_required` or a 409
     * `tax_pending` arrives as a {@see BillingRefused} whose `body` carries the server's reason.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see InvoiceTransport}
     */
    public function createInvoice(string $org, NewInvoice $invoice, string $idempotencyKey): IssuedInvoice
    {
        return $this->invoiceTransport(__FUNCTION__)->createInvoice($org, $invoice, $idempotencyKey);
    }

    /**
     * One invoice by number with its lines, appendix, metadata and a signed `pdfUrl` (0.4.7).
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see InvoiceTransport}
     */
    public function invoice(string $org, string $number): IssuedInvoice
    {
        return $this->invoiceTransport(__FUNCTION__)->invoice($org, $number);
    }

    /**
     * Add `$amountMinor` (minor units of the account currency, excluding VAT; negative for a
     * credit) to the next invoice of `org`'s subscription for `reference` (its own with null).
     * Needs an operator token (one without an organization). Billing may hold a large credit for
     * an approval: {@see SubscriptionInvoiceItem::isPendingApproval()}. A marketplace app's one-time
     * charge is {@see chargeAppPlan()}.
     *
     * @throws TransportException a BillingRefused when billing says no (404 with no subscription for the reference, 409 `no_next_invoice`, 403 for a token bound to an organization), a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see ReferencedSubscriptionTransport}
     */
    public function addInvoiceItem(string $org, string $description, int $amountMinor, string $reason, string $idempotencyKey, ?string $reference = null): SubscriptionInvoiceItem
    {
        return $this->referencedTransport(__FUNCTION__)->addInvoiceItem($org, $description, $amountMinor, $reason, $idempotencyKey, $reference);
    }

    /**
     * Charge `org` the one-time plan `$planKey` of marketplace app `$appKey` (`setup` of `labels`):
     * a line on the next invoice of its subscription for `reference` (its own with null), with the
     * plan's name and price in the account's currency, attributed to the app's payee. Needs an
     * operator token bound to the app's product. Billing refuses a plan that is not one-time or
     * no longer sold with a 422 whose {@see BillingRefused::errorCode()} is `app_plan_unavailable`,
     * and a plan without a price in the account's currency with `plan_currency_unavailable`.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see MarketplaceTransport}
     */
    public function chargeAppPlan(string $org, string $appKey, string $planKey, string $idempotencyKey, ?string $reference = null): SubscriptionInvoiceItem
    {
        return $this->marketplaceTransport(__FUNCTION__)->chargeAppPlan($org, $appKey, $planKey, $idempotencyKey, $reference);
    }

    /**
     * Create or replace the marketplace app `$appKey` with its plans. Each plan comes back with the
     * Billing plan key to subscribe an installation to ({@see MarketplaceApp::plan()}). The answer
     * says whether the app was `created` and, per plan whose terms changed, how many subscribers
     * moved now and how many got notice ({@see MarketplaceApp::$priceChanges}). A plan left out is no
     * longer sold; whoever holds it keeps it. `platform_fee_bp` defaults to 2000 and `tax_class` to
     * `digital_service`. A usage plan needs a `meter`, a `unit_price` and a `cap` of `{units}` or
     * `{amount, currency}`. Billing refuses a spec it cannot sell with a 422 and a sentence in
     * `error`. Needs an operator token bound to the product the app is sold under.
     *
     * @param  array{name: string, payee: string, platform_fee_bp?: int, tax_class?: string, plans: list<array{key: string, name?: string, model: string, prices?: array<string, int>, interval?: string, trial_days?: int, meter?: string, unit_price?: array<string, int>, cap?: array{units: int}|array{amount: int, currency: string}, base?: array<string, int>}>}  $app
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see MarketplaceTransport}
     */
    public function putMarketplaceApp(string $appKey, array $app): MarketplaceApp
    {
        return $this->marketplaceTransport(__FUNCTION__)->putMarketplaceApp($appKey, $app);
    }

    /**
     * The marketplace app `$appKey` with its plans.
     *
     * @throws TransportException a BillingRefused when billing says no (404 for an unknown app), a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see MarketplaceTransport}
     */
    public function marketplaceApp(string $appKey): MarketplaceApp
    {
        return $this->marketplaceTransport(__FUNCTION__)->marketplaceApp($appKey);
    }

    /**
     * Create or update the payee for developer organization `$org`: who Billing pays for its apps.
     *
     * @param  array{business_name: string, country: string, vat_id: string}  $attributes
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see MarketplaceTransport}
     */
    public function putPayee(string $org, array $attributes): MarketplacePayee
    {
        return $this->marketplaceTransport(__FUNCTION__)->putPayee($org, $attributes);
    }

    /**
     * The payee for `$org`, or null when Billing has none yet.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see MarketplaceTransport}
     */
    public function payee(string $org): ?MarketplacePayee
    {
        return $this->marketplaceTransport(__FUNCTION__)->payee($org);
    }

    /**
     * A Stripe Connect onboarding link to send `$org`'s owner to. Stripe returns them to
     * `$returnUrl`, or to `$refreshUrl` when the link expired (mint a new one there).
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see MarketplaceTransport}
     */
    public function payeeOnboardingLink(string $org, string $returnUrl, string $refreshUrl): PayeeOnboardingLink
    {
        return $this->marketplaceTransport(__FUNCTION__)->payeeOnboardingLink($org, $returnUrl, $refreshUrl);
    }

    /**
     * `$org`'s payout statement for `$period` (`YYYY-MM`).
     *
     * @throws InvalidArgumentException a period that is not `YYYY-MM`
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see MarketplaceTransport}
     */
    public function payeeStatement(string $org, string $period): PayeeStatement
    {
        return $this->marketplaceTransport(__FUNCTION__)->payeeStatement($org, self::period($period));
    }

    /**
     * `$org`'s payout statement for `$period` (`YYYY-MM`) as PDF bytes.
     *
     * @throws InvalidArgumentException a period that is not `YYYY-MM`
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     * @throws UnsupportedOperation when the transport does not implement {@see MarketplaceTransport}
     */
    public function payeeStatementPdf(string $org, string $period): string
    {
        return $this->marketplaceTransport(__FUNCTION__)->payeeStatementPdf($org, self::period($period));
    }

    private static function period(string $period): string
    {
        if (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $period) !== 1) {
            throw new InvalidArgumentException("A statement period is YYYY-MM, not [{$period}].");
        }

        return $period;
    }

    private function marketplaceTransport(string $method): MarketplaceTransport
    {
        if (! $this->transport instanceof MarketplaceTransport) {
            throw UnsupportedOperation::missingContract($this->transport, MarketplaceTransport::class, $method);
        }

        return $this->transport;
    }

    private function referencedTransport(string $method): ReferencedSubscriptionTransport
    {
        if (! $this->transport instanceof ReferencedSubscriptionTransport) {
            throw UnsupportedOperation::missingContract($this->transport, ReferencedSubscriptionTransport::class, $method);
        }

        return $this->transport;
    }

    /**
     * The transport as a {@see SubscriptionTransport}. A custom {@see ManagementTransport}
     * written against 0.4.1 does not have the 0.4.2 subscription endpoints; that is a clear
     * error, not a silent no-op.
     */
    private function subscriptionTransport(string $method): SubscriptionTransport
    {
        if (! $this->transport instanceof SubscriptionTransport) {
            throw UnsupportedOperation::missingContract($this->transport, SubscriptionTransport::class, $method);
        }

        return $this->transport;
    }

    private function bundleTransport(string $method): BundleTransport
    {
        if (! $this->transport instanceof BundleTransport) {
            throw UnsupportedOperation::missingContract($this->transport, BundleTransport::class, $method);
        }

        return $this->transport;
    }

    private function invoiceTransport(string $method): InvoiceTransport
    {
        if (! $this->transport instanceof InvoiceTransport) {
            throw UnsupportedOperation::missingContract($this->transport, InvoiceTransport::class, $method);
        }

        return $this->transport;
    }

    private function intervalTransport(string $method): IntervalTransport
    {
        if (! $this->transport instanceof IntervalTransport) {
            throw UnsupportedOperation::missingContract($this->transport, IntervalTransport::class, $method);
        }

        return $this->transport;
    }

    private function enrollmentTransport(string $method): EnrollmentTransport
    {
        if (! $this->transport instanceof EnrollmentTransport) {
            throw UnsupportedOperation::missingContract($this->transport, EnrollmentTransport::class, $method);
        }

        return $this->transport;
    }
}
