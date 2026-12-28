<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Testing;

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
use Cbox\Billing\Client\Enums\InvoicePayment;
use Cbox\Billing\Client\Enums\PortalSection;
use Cbox\Billing\Client\Enums\TaxBasis;
use Cbox\Billing\Client\Enums\TaxStatus;
use Cbox\Billing\Client\Exceptions\BillingRefused;
use Cbox\Billing\Client\Exceptions\BillingUnavailable;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\ValueObjects\AppPriceChange;
use Cbox\Billing\Client\ValueObjects\BundleConsequence;
use Cbox\Billing\Client\ValueObjects\CancelPreview;
use Cbox\Billing\Client\ValueObjects\ChangePreview;
use Cbox\Billing\Client\ValueObjects\CheckoutSession;
use Cbox\Billing\Client\ValueObjects\Enrollment;
use Cbox\Billing\Client\ValueObjects\Entitlement;
use Cbox\Billing\Client\ValueObjects\Invoice;
use Cbox\Billing\Client\ValueObjects\IssuedInvoice;
use Cbox\Billing\Client\ValueObjects\IssuedInvoiceLine;
use Cbox\Billing\Client\ValueObjects\MarketplaceApp;
use Cbox\Billing\Client\ValueObjects\MarketplaceAppPlan;
use Cbox\Billing\Client\ValueObjects\MarketplacePayee;
use Cbox\Billing\Client\ValueObjects\MeterUsage;
use Cbox\Billing\Client\ValueObjects\NewInvoice;
use Cbox\Billing\Client\ValueObjects\OneOffCheckoutItem;
use Cbox\Billing\Client\ValueObjects\OneOffCheckoutSession;
use Cbox\Billing\Client\ValueObjects\OrganizationApps;
use Cbox\Billing\Client\ValueObjects\OrganizationBundles;
use Cbox\Billing\Client\ValueObjects\OrganizationProfile;
use Cbox\Billing\Client\ValueObjects\PayeeOnboardingLink;
use Cbox\Billing\Client\ValueObjects\PayeeStatement;
use Cbox\Billing\Client\ValueObjects\PaymentIntent;
use Cbox\Billing\Client\ValueObjects\PaymentMethod;
use Cbox\Billing\Client\ValueObjects\Plan;
use Cbox\Billing\Client\ValueObjects\PlanPrice;
use Cbox\Billing\Client\ValueObjects\PortalSession;
use Cbox\Billing\Client\ValueObjects\PriceTax;
use Cbox\Billing\Client\ValueObjects\PurchasedSeats;
use Cbox\Billing\Client\ValueObjects\SetupIntent;
use Cbox\Billing\Client\ValueObjects\Subscription;
use Cbox\Billing\Client\ValueObjects\SubscriptionDiscount;
use Cbox\Billing\Client\ValueObjects\SubscriptionInvoiceItem;
use Cbox\Billing\Client\ValueObjects\SubscriptionPage;
use Cbox\Billing\Client\ValueObjects\SubscriptionResult;
use Cbox\Billing\Client\ValueObjects\UsageCap;
use Cbox\Billing\Client\ValueObjects\UsageEvent;
use Cbox\Billing\Client\ValueObjects\UsageEventReceipt;
use Cbox\Billing\Client\ValueObjects\UsageSummary;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;

/**
 * In-memory {@see ManagementTransport} for tests. Since 0.4.0 it is an in-memory SERVER
 * behind the real {@see HttpManagementTransport}: every call goes over a faked HTTP client,
 * the fake answers with the JSON and status the Cbox Billing controllers emit, and the real
 * transport parses it. Fake and real share one parser, so they cannot drift; the server
 * shapes are pinned by the fixtures in this package's `tests/Fixtures/server` and checked
 * against a live server by the contract suite.
 *
 * It reproduces the server's invariants so a host app can drive self-service billing flows
 * offline:
 *
 *  - Status codes as the server sends them: an unknown plan, or a change/cancel/preview with
 *    no subscription, is a 404 ({@see BillingRefused}); an organization with no subscription
 *    reads as null; a provisioning call without a `name` is a 422.
 *  - Reading an organization (0.6.3) never creates it: one that was never provisioned is a 404.
 *  - A checkout promo code (0.6.3) must be seeded with {@see withCoupon()}: an unknown code, one
 *    not valid for the plan, or one on one-off products alone is a 422 ({@see BillingRefused}),
 *    as the server refuses a code it will not apply. Codes match case-insensitively. Every plan
 *    checkout is recorded with its coupon in {@see checkoutSessions()}.
 *  - Subscribe and an immediate plan change answer the `invoice` they charged (0.6.3): `paid`, or
 *    `none_due` when the amount is zero. {@see chargesPending()} leaves every such charge
 *    `pending`, as when the bank asks for 3-D Secure, so an app can test sending the customer to
 *    the portal's pending-payment page. The invoice is listed by `invoices()`, and every
 *    subscription carries an `id` (`sub_…`).
 *  - Every invoice listed carries an `id` (0.6.3): the seeded {@see Invoice::$id}, or a stable
 *    stand-in `inv_…` derived from the organization and number, since the server always sends one.
 *  - Subscribe answers `payment_intent: null`, as the server does today.
 *  - Cancel defaults to period end. An immediate cancel ends the subscription, so it no
 *    longer reads back (the server only serves a serving subscription).
 *  - Proration: a plan change credits the current plan's price and charges only the net
 *    difference now.
 *  - The change feed (0.4.2) lists every subscription the fake has seen, including ones
 *    canceled outright, ordered by when it last changed and paged by an opaque cursor. Each
 *    row's `organization_ref` is the `{org}` you called with, as on the server, and
 *    `organization_id` a stand-in Billing id. Reactivate resumes a pause, undoes a
 *    period-end cancel, or brings back a canceled subscription; on an active one it is a 409.
 *  - {@see takeDown()} makes every call fail with a connection error
 *    ({@see BillingUnavailable}); {@see refuseWith()} makes every call answer a status, for
 *    example a 401 for a revoked token.
 *  - Payments (ADR-0009): hosted sessions carry an expiry (flip it into the past with
 *    {@see expireSessions()}); setup/payment intents come back `requires_action`; stored
 *    payment methods list, re-default, and remove, and an unknown id is a 404.
 *
 *  - References: a subscribe, read, change, cancel, usage event or invoice item that names a
 *    `reference` (a marketplace app installation `{organization}:{app key}`) acts on its own
 *    subscription, kept under `{org}#{reference}` as Billing meters it; the organization's other
 *    subscriptions are untouched. An `{org}` that already holds a `#` is taken as such a key.
 *  - Marketplace: {@see putMarketplaceApp()} keeps the app (201 new, 200 after, with
 *    `price_changes`), names each plan `app-{app key}-{plan key}` and refuses a plan spec Billing
 *    refuses. An app plan subscribes only with the reference `{organization}:{app key}`
 *    (`app_reference_required`), changes only within its app and is never one-time
 *    (`app_plan_unavailable`), and cancels only at period end (`app_cancels_at_period_end`).
 *    {@see chargeAppPlan()} prices a one-time plan in the account currency. A payee starts `pending` with charges and payouts off until
 *    {@see completePayeeOnboarding()}; an onboarding link points at a stand-in Stripe address; a
 *    statement is the one seeded with {@see withPayeeStatement()}, else an empty month; the PDF is a
 *    stand-in `%PDF-` document. Invoice items are listed by {@see invoiceItems()}.
 *  - Tax (0.4.6): seed what billing answers with {@see withTax()} (for nobody in particular, an
 *    organization or a country) and the fake prices every plan, subscription and preview from
 *    that answer's rate. Without a seeded answer it sends no `tax`, as an older server does.
 *    {@see taxUnavailable()} answers `unavailable`, as billing does when Cbox Tax is down.
 *
 * Seed the world with {@see withPlan()}, {@see withSubscription()}, {@see withUsage()},
 * {@see withInvoice()}, and {@see withPaymentMethod()} before driving the client. Call
 * {@see requireProvisionedOrganizations()} to also refuse a subscribe or checkout for an
 * organization that was never provisioned, as the server does.
 */
class FakeManagementTransport implements AppListTransport, BundleTransport, CouponCheckoutTransport, EnrollmentTransport, HostedSessionTransport, IdempotentSessionTransport, IdempotentSubscriptionTransport, IntervalTransport, InvoiceTransport, ManagementTransport, MarketplaceTransport, OneOffCheckoutTransport, OrganizationProfileTransport, OrganizationReadTransport, PlanChangeSessionTransport, PortalSectionTransport, ReferencedSubscriptionTransport, ResourceLimitTransport, SeatTransport, SubscribeOptionsTransport, SubscriptionTransport, TaxedPlanTransport, UsageEventTransport
{
    use InteractsWithResourceLimits;

    /** @var array<string, array<string, string>> service => org => subject of the enrollment */
    private array $enrollments = [];

    /** @var array<string, string> service => the mode a not-yet-enrolled organization meets */
    private array $enrollmentModes = [];

    /** Answer enrollments in `$service` with `$mode` (such as `waitlist`) instead of enrolling: Billing's non-open policy. */
    public function withEnrollmentMode(string $service, string $mode): static
    {
        $this->enrollmentModes[$service] = $mode;

        return $this;
    }

    /** Seed an organization as enrolled in `$service`. */
    public function withEnrollment(string $service, string $org, string $subject = 'seed'): static
    {
        $this->enrollments[$service][$org] = $subject;

        return $this;
    }

    public function isEnrolled(string $service, string $org): bool
    {
        return isset($this->enrollments[$service][$org]);
    }

    public function enroll(string $service, string $org, string $subject, string $name, string $email): Enrollment
    {
        return $this->wire()->enroll($service, $org, $subject, $name, $email);
    }

    public function leave(string $service, string $org, string $subject): bool
    {
        return $this->wire()->leave($service, $org, $subject);
    }

    /** @param  array<array-key, mixed>  $payload */
    private function enrollment(string $service, string $action, array $payload): FakeResponse
    {
        $org = is_string($payload['organization'] ?? null) ? $payload['organization'] : '';
        $subject = is_string($payload['subject'] ?? null) ? $payload['subject'] : '';
        if ($org === '' || $subject === '') {
            return FakeResponse::error(422, 'The subject and organization fields are required.');
        }
        if ($action === 'leave') {
            $left = isset($this->enrollments[$service][$org]);
            unset($this->enrollments[$service][$org]);

            return FakeResponse::json(['enrolled' => false, 'left' => $left, 'service' => $service, 'organization' => $org]);
        }
        if (! $this->isEnrolled($service, $org) && isset($this->enrollmentModes[$service])) {
            return FakeResponse::json(['enrolled' => false, 'reason' => $this->enrollmentModes[$service], 'service' => $service, 'organization' => $org]);
        }
        $this->enrollments[$service][$org] ??= $subject;

        return FakeResponse::json(['enrolled' => true, 'reason' => 'enrolled', 'service' => $service, 'organization' => $org]);
    }

    /** @var array<string, true> */
    private array $oneOffProducts = [];

    /** @var array<string, array{hash: string, expires_at: string|null}> */
    private array $oneOffCheckouts = [];

    public function withOneOffProduct(string $key): static
    {
        $this->oneOffProducts[$key] = true;

        return $this;
    }

    /** @var array<string, string|null> Seeded event meters and an optional rejection reason. */
    private array $eventMeters = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $usageEvents = [];

    /** The fake models acknowledgement and replay, not pricing or time-window aggregation. */
    public function withUsageEventMeter(string $meter, ?string $rejection = null): static
    {
        $this->eventMeters[$meter] = $rejection;

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function recordedUsageEvents(string $org, ?string $reference = null): array
    {
        return array_values($this->usageEvents[self::subject($org, $reference)] ?? []);
    }

    private const string BASE_URL = 'https://billing.fake';

    /**
     * The `purchaser_type` values the server accepts: the tax engine's PurchaserType.
     *
     * @var list<string>
     */
    private const array PURCHASER_TYPES = [
        'federal_government', 'state_or_local_government', 'tribal_government', 'foreign_diplomat',
        'charitable_organization', 'religious_organization', 'resale', 'agricultural_production',
        'industrial_production', 'direct_pay_permit', 'direct_mail', 'educational_organization', 'other',
        'diplomatic_or_consular', 'international_body', 'armed_forces', 'public_body',
    ];

    /** @var array<string, Plan> */
    private array $plans = [];

    /** @var array<string, Subscription> */
    private array $subscriptions = [];

    /**
     * Seat reductions waiting for the period end, keyed by org, as Billing keeps `pending_seats`.
     *
     * @var array<string, int>
     */
    private array $pendingSeats = [];

    /**
     * Every subscription the change feed lists, serving or not, keyed by org.
     *
     * @var array<string, array{id: string, subscription: Subscription, canceledAt: ?DateTimeImmutable, updatedAt: DateTimeImmutable}>
     */
    private array $records = [];

    private int $subscriptionSeq = 0;

    private int $chargedSeq = 0;

    private bool $chargesPending = false;

    /** @var array<string, array<string, MeterUsage>> */
    private array $usage = [];

    /** @var array<string, list<Invoice>> */
    private array $invoices = [];

    /** @var array<string, list<IssuedInvoice>> */
    private array $issued = [];

    /** @var array<string, array{hash: string, invoice: IssuedInvoice}> */
    private array $idempotency = [];

    private int $invoiceSeq = 0;

    private ?string $idempotencyKey = null;

    /** @var array<string, list<PaymentMethod>> */
    private array $paymentMethods = [];

    /** @var array<string, array<string, mixed>> */
    private array $organizations = [];

    private bool $down = false;

    private ?int $refusal = null;

    private bool $sessionsExpired = false;

    private bool $requireProvisioned = false;

    /** @var array<string, list<string>> Seeded promo codes (upper-cased) and the plans each applies to; empty is every plan. */
    private array $coupons = [];

    /** @var list<array{org: string, plan: string, currency: string|null, coupon: string|null, url: string, interval?: string}> */
    private array $checkoutSessions = [];

    /** @var array<string, string> the interval each subscription was bought or last changed at, when one was named */
    private array $intervals = [];

    private int $intentSeq = 0;

    private int $sessionSeq = 0;

    private ?HttpManagementTransport $wire = null;

    /** @var array<string, OrganizationBundles> */
    private array $bundles = [];

    /** @var array<string, OrganizationApps> */
    private array $apps = [];

    /** @var array<string, MarketplaceApp> */
    private array $marketplaceApps = [];

    /** @var array<string, MarketplacePayee> */
    private array $payees = [];

    /** @var array<string, array<string, PayeeStatement>> by organization, then period */
    private array $statements = [];

    /** @var array<string, list<array<string, mixed>>> by `{org}` or `{org}#{reference}` */
    private array $invoiceItems = [];

    /** @var array<string, array<string, mixed>> the item each Idempotency-Key created */
    private array $invoiceItemKeys = [];

    private int $invoiceItemSeq = 0;

    private int $appPlanSeq = 0;

    /** @var array<string, list<BundleConsequence>> */
    private array $consequences = [];

    /**
     * The tax answers seeded with {@see withTax()}, keyed `org:{org}`, `country:{CC}` or `` (nobody).
     *
     * @var array<string, PriceTax>
     */
    private array $taxes = [];

    private bool $taxUnavailable = false;

    /**
     * Seed the tax billing answers with, for `$org` (an organization), a consumer in `$country`,
     * or (both null) nobody in particular. `$tax` is a template: its status, basis, country,
     * customer, treatment and rate are sent as given, and each price's `tax_minor` and
     * `total_minor` are worked out from its rate (no rate: no tax). The real amounts come from
     * Cbox Tax; this only stands in for them. A buyer resolves as billing does: the organization's
     * answer, else the country's, else nobody's.
     */
    public function withTax(PriceTax $tax, ?string $org = null, ?string $country = null): self
    {
        $this->taxes[self::taxKey($org, $country)] = $tax;

        return $this;
    }

    /** Answer every tax `unavailable` (`tax_calculation_unavailable`), as billing does while Cbox Tax is down. */
    public function taxUnavailable(bool $unavailable = true): self
    {
        $this->taxUnavailable = $unavailable;

        return $this;
    }

    /**
     * Seed what `bundles(org)` answers. Without it, an organization has no benefits and no offers.
     */
    public function withApps(string $org, OrganizationApps $apps): self
    {
        $this->apps[$org] = $apps;

        return $this;
    }

    /** Seed `$org`'s payout statement for its period. Without it, a period reads as an empty month in DKK. */
    public function withPayeeStatement(string $org, PayeeStatement $statement): self
    {
        $this->statements[$org][$statement->period] = $statement;

        return $this;
    }

    /**
     * Finish `$org`'s Stripe onboarding, as Stripe's `account.updated` does on Billing: the payee
     * turns `active` with charges and payouts enabled.
     */
    public function completePayeeOnboarding(string $org): self
    {
        $payee = $this->payees[$org] ?? new MarketplacePayee($org, 'pending');
        $this->payees[$org] = new MarketplacePayee(
            $org, 'active', $payee->country, $payee->vatId, $payee->businessName, true, true,
            $payee->stripeAccount ?? 'acct_fake_'.substr(hash('sha256', $org), 0, 12),
        );

        return $this;
    }

    /**
     * The invoice items added to `$org`'s subscription for `$reference` (the organization's own
     * with null), in the order they were added, each with its `reference` and `app_plan`.
     *
     * @return list<array<string, mixed>>
     */
    public function invoiceItems(string $org, ?string $reference = null): array
    {
        return $this->invoiceItems[self::subject($org, $reference)] ?? [];
    }

    /**
     * Seed what `bundles(org)` answers (see above).
     */
    public function withBundles(string $org, OrganizationBundles $bundles): self
    {
        $this->bundles[$org] = $bundles;

        return $this;
    }

    /**
     * Seed the bundle consequences a cancel preview, a change preview and a change of `org`'s
     * subscription report. Without it there are none.
     */
    public function withConsequences(string $org, BundleConsequence ...$consequences): self
    {
        $this->consequences[$org] = array_values($consequences);

        return $this;
    }

    public function withPlan(Plan $plan): self
    {
        $this->plans[$plan->key] = $plan;

        return $this;
    }

    /**
     * Seed `org`'s subscription. `$updatedAt` sets when the change feed reports it last
     * changed (now when null), to test an `updatedSince` sync.
     */
    public function withSubscription(string $org, Subscription $subscription, ?DateTimeInterface $updatedAt = null): self
    {
        $this->subscriptions[$org] = $subscription;
        $this->record($org, $subscription, null, $updatedAt);

        return $this;
    }

    public function withUsage(string $org, string $meter, MeterUsage $usage): self
    {
        $this->usage[$org][$meter] = $usage;

        return $this;
    }

    public function withInvoice(string $org, Invoice $invoice): self
    {
        $this->invoices[$org][] = $invoice;

        return $this;
    }

    /**
     * Seed an invoice `invoice($org, $number)` can read back (0.4.7).
     */
    public function withIssuedInvoice(string $org, IssuedInvoice $invoice): self
    {
        $this->issued[$org][] = $invoice;

        return $this;
    }

    public function withPaymentMethod(string $org, PaymentMethod $method): self
    {
        $this->paymentMethods[$org][] = $method;

        return $this;
    }

    /** Simulate an outage: every subsequent call fails to connect until {@see bringUp()}. */
    public function takeDown(): self
    {
        $this->down = true;

        return $this;
    }

    /** End a {@see takeDown()} or {@see refuseWith()}. */
    public function bringUp(): self
    {
        $this->down = false;
        $this->refusal = null;

        return $this;
    }

    /**
     * Answer every subsequent call with `$status` until {@see bringUp()}: 401 for a revoked
     * token, 403 for a token scoped to another org, 429 or 503 for load shedding.
     */
    public function refuseWith(int $status): self
    {
        $this->refusal = $status;

        return $this;
    }

    /**
     * Leave every off-session charge of a subscribe or an immediate plan change pending (0.6.3),
     * as when the bank asks for 3-D Secure or declines the card: the answered invoice is `open`
     * with `payment: pending`. A zero amount is still `none_due`.
     */
    public function chargesPending(bool $pending = true): self
    {
        $this->chargesPending = $pending;

        return $this;
    }

    /** Refuse a subscribe or checkout for an organization never passed to {@see ensureOrganization()}. */
    public function requireProvisionedOrganizations(bool $require = true): self
    {
        $this->requireProvisioned = $require;

        return $this;
    }

    /**
     * Seed a promo code a checkout may carry (0.6.3), valid for the given plans or, with none
     * named, for every plan. A code the fake was not given is refused with a 422, as the
     * server refuses a code it does not know.
     */
    public function withCoupon(string $code, string ...$plans): self
    {
        $this->coupons[strtoupper(trim($code))] = array_values($plans);

        return $this;
    }

    /**
     * Every plan checkout the fake opened, oldest first, with the coupon it carried (upper-cased,
     * as Billing stores it) — for asserting an app passed the code the customer typed — and the
     * `interval` when one was named.
     *
     * @return list<array{org: string, plan: string, currency: string|null, coupon: string|null, url: string, interval?: string}>
     */
    public function checkoutSessions(): array
    {
        return $this->checkoutSessions;
    }

    /**
     * The interval `org`'s subscription was bought or last changed at with `interval`
     * ({@see IntervalTransport}), or null when none was named: the plan's own.
     */
    public function subscriptionInterval(string $org): ?string
    {
        return $this->intervals[$org] ?? null;
    }

    /**
     * Make every checkout session the fake mints come back already expired, so a test can
     * drive {@see CheckoutSession::isExpired()} without waiting on the clock.
     */
    public function expireSessions(): self
    {
        $this->sessionsExpired = true;

        return $this;
    }

    /**
     * The organizations provisioned through {@see ensureOrganization()}, keyed by org id
     * — for asserting a consumer provisioned before subscribing.
     *
     * @return array<string, array<string, mixed>>
     */
    public function organizations(): array
    {
        return $this->organizations;
    }

    public function plans(?string $currency = null): array
    {
        return $this->wire()->plans($currency);
    }

    public function plansFor(?string $currency = null, ?string $org = null, ?string $country = null): array
    {
        return $this->wire()->plansFor($currency, $org, $country);
    }

    public function ensureOrganization(string $org, array $attributes): void
    {
        $this->wire()->ensureOrganization($org, $attributes);
    }

    public function upsertOrganization(string $org, array $attributes): OrganizationProfile
    {
        return $this->wire()->upsertOrganization($org, $attributes);
    }

    public function organizationProfile(string $org): OrganizationProfile
    {
        return $this->wire()->organizationProfile($org);
    }

    public function subscription(string $org): ?Subscription
    {
        return $this->wire()->subscription($org);
    }

    public function subscribeIdempotently(string $org, string $plan, string $idempotencyKey): SubscriptionResult
    {
        return $this->wire()->subscribeIdempotently($org, $plan, $idempotencyKey);
    }

    public function changePlanIdempotently(string $org, string $plan, string $idempotencyKey): ChangePreview
    {
        return $this->wire()->changePlanIdempotently($org, $plan, $idempotencyKey);
    }

    public function cancelIdempotently(string $org, bool $atPeriodEnd, string $idempotencyKey): Subscription
    {
        return $this->wire()->cancelIdempotently($org, $atPeriodEnd, $idempotencyKey);
    }

    public function reactivateIdempotently(string $org, string $idempotencyKey): Subscription
    {
        return $this->wire()->reactivateIdempotently($org, $idempotencyKey);
    }

    public function subscribe(string $org, string $plan): SubscriptionResult
    {
        return $this->wire()->subscribe($org, $plan);
    }

    public function subscribeWith(string $org, string $plan, ?string $reference, ?DateTimeInterface $billingAnchorDate, ?string $idempotencyKey = null): SubscriptionResult
    {
        return $this->wire()->subscribeWith($org, $plan, $reference, $billingAnchorDate, $idempotencyKey);
    }

    public function subscribeAtInterval(string $org, string $plan, string $interval, ?string $reference = null, ?DateTimeInterface $billingAnchorDate = null, ?string $idempotencyKey = null): SubscriptionResult
    {
        return $this->wire()->subscribeAtInterval($org, $plan, $interval, $reference, $billingAnchorDate, $idempotencyKey);
    }

    public function changePlanAtInterval(string $org, string $plan, string $interval, ?string $idempotencyKey = null): ChangePreview
    {
        return $this->wire()->changePlanAtInterval($org, $plan, $interval, $idempotencyKey);
    }

    public function createCheckoutSessionAtInterval(string $org, string $plan, string $interval, string $returnUrl, ?string $currency = null, ?string $idempotencyKey = null, ?string $coupon = null, ?int $seats = null, ?string $cancelUrl = null): CheckoutSession
    {
        return $this->wire()->createCheckoutSessionAtInterval($org, $plan, $interval, $returnUrl, $currency, $idempotencyKey, $coupon, $seats, $cancelUrl);
    }

    public function previewChange(string $org, string $plan): ChangePreview
    {
        return $this->wire()->previewChange($org, $plan);
    }

    public function changePlan(string $org, string $plan): ChangePreview
    {
        return $this->wire()->changePlan($org, $plan);
    }

    public function cancel(string $org, bool $atPeriodEnd): Subscription
    {
        return $this->wire()->cancel($org, $atPeriodEnd);
    }

    public function subscriptions(?DateTimeInterface $updatedSince = null, ?string $cursor = null, ?int $limit = null): SubscriptionPage
    {
        return $this->wire()->subscriptions($updatedSince, $cursor, $limit);
    }

    public function reactivate(string $org): Subscription
    {
        return $this->wire()->reactivate($org);
    }

    public function apps(string $org, ?string $locale = null): OrganizationApps
    {
        return $this->wire()->apps($org, $locale);
    }

    public function bundles(string $org, ?string $product = null, ?string $locale = null): OrganizationBundles
    {
        return $this->wire()->bundles($org, $product, $locale);
    }

    public function previewCancel(string $org, bool $atPeriodEnd = true, ?string $locale = null): CancelPreview
    {
        return $this->wire()->previewCancel($org, $atPeriodEnd, $locale);
    }

    /** @param list<UsageEvent> $events */
    public function ingestUsageEvents(string $org, array $events): UsageEventReceipt
    {
        return $this->wire()->ingestUsageEvents($org, $events);
    }

    public function usage(string $org): UsageSummary
    {
        return $this->wire()->usage($org);
    }

    public function invoices(string $org): array
    {
        return $this->wire()->invoices($org);
    }

    public function createInvoice(string $org, NewInvoice $invoice, string $idempotencyKey): IssuedInvoice
    {
        return $this->wire()->createInvoice($org, $invoice, $idempotencyKey);
    }

    public function invoice(string $org, string $number): IssuedInvoice
    {
        return $this->wire()->invoice($org, $number);
    }

    /** @param list<OneOffCheckoutItem> $items */
    public function createOneOffCheckoutSession(string $org, array $items, string $returnUrl, string $reference, string $idempotencyKey, ?string $currency = null): OneOffCheckoutSession
    {
        return $this->wire()->createOneOffCheckoutSession($org, $items, $returnUrl, $reference, $idempotencyKey, $currency);
    }

    public function createCheckoutSession(string $org, string $plan, string $returnUrl, ?string $currency = null, ?string $idempotencyKey = null, ?string $coupon = null, ?int $seats = null, ?string $cancelUrl = null): CheckoutSession
    {
        return $this->wire()->createCheckoutSession($org, $plan, $returnUrl, $currency, $idempotencyKey, $coupon, $seats, $cancelUrl);
    }

    public function createPortalSession(string $org, string $returnUrl, ?string $idempotencyKey = null, ?PortalSection $section = null, ?string $invoice = null, ?string $subscription = null, bool $allProducts = false): PortalSession
    {
        return $this->wire()->createPortalSession($org, $returnUrl, $idempotencyKey, $section, $invoice, $subscription, $allProducts);
    }

    public function createSetupIntent(string $org): SetupIntent
    {
        return $this->wire()->createSetupIntent($org);
    }

    public function createPaymentIntent(string $org, ?string $reference = null, ?int $amountMinor = null, ?string $currency = null): PaymentIntent
    {
        return $this->wire()->createPaymentIntent($org, $reference, $amountMinor, $currency);
    }

    public function paymentMethods(string $org): array
    {
        return $this->wire()->paymentMethods($org);
    }

    public function setSeats(string $org, int $seats, string $idempotencyKey): PurchasedSeats
    {
        return $this->wire()->setSeats($org, $seats, $idempotencyKey);
    }

    public function setDefaultPaymentMethod(string $org, string $id): void
    {
        $this->wire()->setDefaultPaymentMethod($org, $id);
    }

    public function removePaymentMethod(string $org, string $id): void
    {
        $this->wire()->removePaymentMethod($org, $id);
    }

    public function referencedSubscription(string $org, string $reference): ?Subscription
    {
        return $this->wire()->referencedSubscription($org, $reference);
    }

    public function changeReferencedPlan(string $org, string $reference, string $plan, ?string $idempotencyKey = null): ChangePreview
    {
        return $this->wire()->changeReferencedPlan($org, $reference, $plan, $idempotencyKey);
    }

    public function cancelReferenced(string $org, string $reference, bool $atPeriodEnd, ?string $idempotencyKey = null): Subscription
    {
        return $this->wire()->cancelReferenced($org, $reference, $atPeriodEnd, $idempotencyKey);
    }

    /** @param list<UsageEvent> $events */
    public function ingestReferencedUsageEvents(string $org, string $reference, array $events): UsageEventReceipt
    {
        return $this->wire()->ingestReferencedUsageEvents($org, $reference, $events);
    }

    public function addInvoiceItem(string $org, string $description, int $amountMinor, string $reason, string $idempotencyKey, ?string $reference = null): SubscriptionInvoiceItem
    {
        return $this->wire()->addInvoiceItem($org, $description, $amountMinor, $reason, $idempotencyKey, $reference);
    }

    public function chargeAppPlan(string $org, string $appKey, string $planKey, string $idempotencyKey, ?string $reference = null): SubscriptionInvoiceItem
    {
        return $this->wire()->chargeAppPlan($org, $appKey, $planKey, $idempotencyKey, $reference);
    }

    public function putMarketplaceApp(string $appKey, array $app): MarketplaceApp
    {
        return $this->wire()->putMarketplaceApp($appKey, $app);
    }

    public function marketplaceApp(string $appKey): MarketplaceApp
    {
        return $this->wire()->marketplaceApp($appKey);
    }

    public function putPayee(string $org, array $attributes): MarketplacePayee
    {
        return $this->wire()->putPayee($org, $attributes);
    }

    public function payee(string $org): ?MarketplacePayee
    {
        return $this->wire()->payee($org);
    }

    public function payeeOnboardingLink(string $org, string $returnUrl, string $refreshUrl): PayeeOnboardingLink
    {
        return $this->wire()->payeeOnboardingLink($org, $returnUrl, $refreshUrl);
    }

    public function payeeStatement(string $org, string $period): PayeeStatement
    {
        return $this->wire()->payeeStatement($org, $period);
    }

    public function payeeStatementPdf(string $org, string $period): string
    {
        return $this->wire()->payeeStatementPdf($org, $period);
    }

    /**
     * The server half: what the fake answers to `$method $path` with `$payload`. The client
     * methods above reach it over HTTP; the package's fixture test calls it directly to hold
     * its shapes to the recorded server responses.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  array<array-key, mixed>  $query
     */
    public function respond(string $method, string $path, array $payload = [], array $query = []): FakeResponse
    {
        if ($this->refusal !== null) {
            return FakeResponse::error($this->refusal, 'Refused by the test.');
        }

        $segments = array_map(
            rawurldecode(...),
            explode('/', trim((string) preg_replace('#^/?(?:api/)?v1/?#', '', $path), '/')),
        );
        $count = count($segments);
        $resource = $segments[0];
        $action = $segments[2] ?? null;
        $reference = self::referenceIn($method === 'GET' ? $query : $payload);
        $subject = static fn (string $org): string => self::subject($org, $reference);

        if ($resource === 'marketplace') {
            return $this->marketplace($method, array_slice($segments, 1), $payload, $query);
        }

        return match (true) {
            $method === 'POST' && $count === 4 && $resource === 'access' && $segments[1] === 'services' && in_array($segments[3], ['enroll', 'leave'], true) => $this->enrollment($segments[2], $segments[3], $payload),
            $method === 'POST' && $segments === ['events'] => $this->storeUsageEvents($payload),
            $method === 'GET' && $segments === ['plans'] => $this->listPlans($query),
            $method === 'GET' && $segments === ['subscriptions'] => $this->listSubscriptionChanges($query),
            $method === 'PUT' && $count === 2 && $resource === 'organizations' => $this->storeOrganization($segments[1], $payload),
            $method === 'GET' && $count === 2 && $resource === 'organizations' => $this->showOrganization($segments[1]),
            $method === 'GET' && $count === 2 && $resource === 'subscriptions' => $this->showSubscription($subject($segments[1])),
            $method === 'POST' && $segments === ['subscriptions'] => $this->storeSubscription($payload),
            $method === 'POST' && $count === 3 && $resource === 'subscriptions' && $action === 'preview' => $this->preview($segments[1], $payload),
            $method === 'POST' && $count === 3 && $resource === 'subscriptions' && $action === 'change' => $this->change($subject($segments[1]), $payload),
            $method === 'POST' && $count === 3 && $resource === 'subscriptions' && $action === 'cancel' => $this->cancelSubscription($subject($segments[1]), $payload),
            $method === 'POST' && $count === 3 && $resource === 'subscriptions' && $action === 'invoice-items' => $this->storeInvoiceItem($subject($segments[1]), $payload, $reference),
            $method === 'POST' && $count === 3 && $resource === 'subscriptions' && $action === 'seats' => $this->setPurchasedSeats($segments[1], $payload),
            $method === 'POST' && $count === 3 && $resource === 'subscriptions' && $action === 'reactivate' => $this->reactivateSubscription($segments[1]),
            $method === 'POST' && $count === 4 && $resource === 'subscriptions' && $action === 'cancel' && $segments[3] === 'preview' => $this->cancelPreview($segments[1], $payload),
            $method === 'GET' && $count === 3 && $resource === 'organizations' && $action === 'apps' => FakeResponse::json(($this->apps[$segments[1]] ?? new OrganizationApps)->toArray()),
            $method === 'GET' && $count === 3 && $resource === 'organizations' && $action === 'bundles' => $this->showBundles($segments[1], $query),
            $method === 'GET' && $count === 2 && $resource === 'usage' => $this->usageSummary($segments[1]),
            $method === 'GET' && $count === 2 && $resource === 'invoices' => $this->listInvoices($segments[1]),
            $method === 'POST' && $count === 2 && $resource === 'invoices' => $this->storeInvoice($segments[1], $payload),
            $method === 'GET' && $count === 3 && $resource === 'invoices' => $this->showInvoice($segments[1], $segments[2]),
            $method === 'POST' && $segments === ['checkout-sessions'] => $this->checkoutSession($payload),
            $method === 'POST' && $segments === ['portal-sessions'] => $this->portalSession($payload),
            $method === 'POST' && $segments === ['setup-intents'] => $this->setupIntent($payload),
            $method === 'POST' && $segments === ['payment-intents'] => $this->paymentIntent($payload),
            $method === 'GET' && $count === 2 && $resource === 'payment-methods' => $this->listPaymentMethods($segments[1]),
            $method === 'POST' && $count === 3 && $resource === 'payment-methods' && $action === 'default' => $this->defaultPaymentMethod($segments[1], $payload),
            $method === 'DELETE' && $count === 3 && $resource === 'payment-methods' => $this->destroyPaymentMethod($segments[1], (string) $action),
            default => FakeResponse::json(['message' => 'Not Found'], 404),
        };
    }

    public function openPlanChange(string $org, string $plan, string $returnUrl, ?int $seats = null, ?string $coupon = null, ?string $idempotencyKey = null): PortalSession
    {
        return $this->wire()->openPlanChange($org, $plan, $returnUrl, $seats, $coupon, $idempotencyKey);
    }

    /**
     * Where the fake keeps a subscription: `{org}`, or `{org}#{reference}` as Billing meters it.
     * An `{org}` that already holds a `#` is such a key (a subclass may call with one).
     */
    private static function subject(string $org, ?string $reference): string
    {
        return $reference === null || $reference === '' || str_contains($org, '#') ? $org : $org.'#'.$reference;
    }

    /** @param  array<array-key, mixed>  $input */
    private static function referenceIn(array $input): ?string
    {
        $reference = $input['reference'] ?? null;

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    /**
     * `SubscriptionInvoiceController::store`: 404 without a serving subscription. A plain item needs
     * `description`, `amount_minor` and `reason`. With `app_plan` (`{app_key}/{plan_key}`) the plan
     * prices it and `description` and `amount_minor` are refused; a plan that is not one-time and on
     * sale is a 422 `app_plan_unavailable`, one without a price in the account currency
     * `plan_currency_unavailable`. The same Idempotency-Key answers the same item.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function storeInvoiceItem(string $subject, array $payload, ?string $reference): FakeResponse
    {
        $appPlan = $this->string($payload, 'app_plan');
        $billed = null;

        if ($appPlan !== '') {
            foreach (['description', 'amount_minor'] as $field) {
                if (array_key_exists($field, $payload)) {
                    return FakeResponse::validation($field, "The {$field} field is prohibited when app plan is present.");
                }
            }

            [$appKey, $planKey] = array_pad(explode('/', $appPlan, 2), 2, '');
            $billed = $this->marketplaceApps[$appKey] ?? null;
            $billed = $billed?->plan($planKey);

            if ($billed === null || $billed->key !== $planKey || $billed->model !== 'one_time' || ! $billed->active) {
                return FakeResponse::json(['error' => 'app_plan_unavailable', 'message' => 'No one-time plan of that app is on sale under this product.'], 422);
            }
        } else {
            foreach (['description', 'reason'] as $field) {
                if ($this->string($payload, $field) === '') {
                    return FakeResponse::validation($field, "The {$field} field is required when app plan is not present.");
                }
            }

            $amount = $payload['amount_minor'] ?? null;

            if (! is_int($amount) || $amount === 0) {
                return FakeResponse::validation('amount_minor', 'The amount minor field must be a non-zero integer.');
            }
        }

        if (! isset($this->subscriptions[$subject])) {
            return FakeResponse::error(404, 'This organization has no active subscription.');
        }

        if ($this->idempotencyKey !== null && isset($this->invoiceItemKeys[$this->idempotencyKey])) {
            return FakeResponse::json(['item' => $this->invoiceItemKeys[$this->idempotencyKey]], 201);
        }

        $org = explode('#', $subject, 2)[0];
        $currency = $this->accountCurrency($org, $subject);

        if ($billed !== null && ! isset($billed->prices[$currency])) {
            return FakeResponse::json(['error' => 'plan_currency_unavailable', 'message' => 'This app plan is not sold in the account currency.', 'currency' => $currency], 422);
        }

        $item = [
            'id' => FakePublicId::make('pii', ++$this->invoiceItemSeq),
            'description' => $billed !== null ? (string) $billed->name : $this->string($payload, 'description'),
            'amount_minor' => $billed !== null ? $billed->prices[$currency] : $payload['amount_minor'],
            'currency' => $currency,
            'reason' => $this->string($payload, 'reason') !== '' ? $this->string($payload, 'reason') : 'Marketplace app '.explode('/', $appPlan)[0],
            'status' => 'pending',
            'invoice' => null,
            'created_at' => (new DateTimeImmutable)->format(DATE_ATOM),
        ];
        $this->invoiceItems[$subject][] = $item + ['reference' => $reference, 'app_plan' => $appPlan !== '' ? $appPlan : null];

        if ($this->idempotencyKey !== null) {
            $this->invoiceItemKeys[$this->idempotencyKey] = $item;
        }

        return FakeResponse::json(['item' => $item], 201);
    }

    /** The account currency: the provisioned organization's, else its subscription plan's, else DKK. */
    private function accountCurrency(string $org, string $subject): string
    {
        $provisioned = $this->organizations[$org]['billing_currency'] ?? null;

        if (is_string($provisioned) && $provisioned !== '') {
            return strtoupper($provisioned);
        }

        $plan = $this->plans[$this->subscriptions[$subject]->plan ?? ''] ?? null;

        return $plan !== null ? strtoupper($plan->currency) : 'DKK';
    }

    /**
     * The marketplace app and its plan behind Billing plan key `$billingPlan`, or null for a plan
     * that is not an app's.
     *
     * @return array{0: MarketplaceApp, 1: MarketplaceAppPlan}|null
     */
    private function appPlanOf(string $billingPlan): ?array
    {
        foreach ($this->marketplaceApps as $app) {
            foreach ($app->plans as $plan) {
                if ($plan->billingPlan === $billingPlan) {
                    return [$app, $plan];
                }
            }
        }

        return null;
    }

    /**
     * `SubscriptionController::refuseAppSubscribe`: a one-time or retired app plan is
     * `app_plan_unavailable`; an app plan needs the reference `{organization}:{app key}`.
     */
    private function refuseAppSubscribe(string $billingPlan, ?string $reference): ?FakeResponse
    {
        [$app, $plan] = $this->appPlanOf($billingPlan) ?? [null, null];

        if ($app === null) {
            return null;
        }

        if ($plan->model === 'one_time' || ! $plan->active) {
            return FakeResponse::json(['error' => 'app_plan_unavailable', 'message' => $plan->model === 'one_time'
                ? 'A one-time app plan is charged with POST /subscriptions/{org}/invoice-items and app_plan, not subscribed to.'
                : 'This app plan is no longer sold.'], 422);
        }

        if ($reference === null || preg_match('/^[^:]+:'.preg_quote($app->key, '/').'$/', $reference) !== 1) {
            return FakeResponse::json(['error' => 'app_reference_required', 'message' => sprintf('Subscribe to an app plan with the reference {organization}:%s.', $app->key)], 422);
        }

        return null;
    }

    /**
     * `/v1/marketplace/...`: apps, payees, onboarding links and statements.
     *
     * @param  list<string>  $segments  the path after `marketplace`
     * @param  array<array-key, mixed>  $payload
     * @param  array<array-key, mixed>  $query
     */
    private function marketplace(string $method, array $segments, array $payload, array $query): FakeResponse
    {
        $count = count($segments);
        $kind = $segments[0] ?? '';
        $id = $segments[1] ?? '';

        return match (true) {
            $method === 'PUT' && $count === 2 && $kind === 'apps' => $this->storeMarketplaceApp($id, $payload),
            $method === 'GET' && $count === 2 && $kind === 'apps' => isset($this->marketplaceApps[$id])
                ? FakeResponse::json($this->marketplaceApps[$id]->toArray())
                : FakeResponse::error(404, 'Unknown app.'),
            $method === 'PUT' && $count === 2 && $kind === 'payees' => $this->storePayee($id, $payload),
            $method === 'GET' && $count === 2 && $kind === 'payees' => isset($this->payees[$id])
                ? FakeResponse::json($this->payees[$id]->toArray())
                : FakeResponse::error(404, 'This organization is not a payee.'),
            $method === 'POST' && $count === 3 && $kind === 'payees' && $segments[2] === 'onboarding-link' => $this->onboardingLink($id, $payload),
            $method === 'GET' && $count === 3 && $kind === 'payees' && $segments[2] === 'statements' => $this->statement($id, is_string($query['period'] ?? null) ? $query['period'] : ''),
            $method === 'GET' && $count === 5 && $kind === 'payees' && $segments[2] === 'statements' && $segments[4] === 'pdf' => $this->statementPdf($id, $segments[3]),
            default => FakeResponse::json(['message' => 'Not Found'], 404),
        };
    }

    /**
     * `MarketplaceAppController::update` and `AppCatalog::put`: 201 for a new app, 200 otherwise,
     * with `price_changes`. A plan left out stops being sold. A plan whose terms changed gets a new
     * version, and its subscribers move now (same or lower price) or get 30 days' notice (higher).
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function storeMarketplaceApp(string $key, array $payload): FakeResponse
    {
        foreach (['name', 'payee'] as $field) {
            if ($this->string($payload, $field) === '') {
                return FakeResponse::validation($field, "The {$field} field is required.");
            }
        }

        $fee = $payload['platform_fee_bp'] ?? 2000;

        if (! is_int($fee) || $fee < 0 || $fee > 10_000) {
            return FakeResponse::validation('platform_fee_bp', 'The platform fee bp field must be between 0 and 10000.');
        }

        $rawPlans = $payload['plans'] ?? null;

        if (! is_array($rawPlans) || ! array_is_list($rawPlans) || $rawPlans === []) {
            return FakeResponse::validation('plans', 'The plans field is required.');
        }

        $existing = $this->marketplaceApps[$key] ?? null;
        $name = $this->string($payload, 'name');
        $plans = [];
        $changes = [];
        $seen = [];

        foreach ($rawPlans as $index => $spec) {
            $model = is_array($spec) ? ($spec['model'] ?? null) : null;
            $planKey = is_array($spec) ? $this->string($spec, 'key') : '';

            if (! is_array($spec) || preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $planKey) !== 1 || ! in_array($model, ['free', 'recurring', 'usage', 'one_time'], true)) {
                return FakeResponse::validation("plans.{$index}", 'Each plan needs a key and a model of free, recurring, usage or one_time.');
            }

            if (isset($seen[$planKey])) {
                return FakeResponse::error(422, 'Each plan of an app needs a key of its own.');
            }

            $seen[$planKey] = true;
            $refusal = $this->refuseAppPlanSpec($planKey, $model, $spec);

            if ($refusal !== null) {
                return FakeResponse::error(422, $refusal);
            }

            $prices = MarketplaceApp::money($spec['prices'] ?? null) ?? [];
            $base = $model === 'usage' ? (MarketplaceApp::money($spec['base'] ?? null) ?? []) : null;
            $meter = $model === 'usage' ? $this->string($spec, 'meter') : null;
            $held = $existing?->plan($planKey);
            $billingPlan = 'app-'.$key.'-'.$planKey;
            $plan = new MarketplaceAppPlan(
                key: $planKey,
                billingPlan: $billingPlan,
                model: $model,
                prices: $model === 'usage' ? [] : $prices,
                interval: $model === 'recurring' && is_string($spec['interval'] ?? null) ? $spec['interval'] : null,
                trialDays: is_int($spec['trial_days'] ?? null) ? $spec['trial_days'] : null,
                meter: $meter,
                unitPrice: $model === 'usage' ? MarketplaceApp::money($spec['unit_price'] ?? null) : null,
                cap: $model === 'usage' ? UsageCap::from($spec['cap'] ?? null) : null,
                base: $base,
                id: $held->id ?? FakePublicId::make('mapl', ++$this->appPlanSeq),
                planId: $held->planId ?? FakePublicId::make('pln', $this->appPlanSeq),
                name: $name.' · '.($this->string($spec, 'name') !== '' ? $this->string($spec, 'name') : ucfirst(str_replace('-', ' ', $planKey))),
                active: true,
                version: $held->version ?? 1,
                meterKey: $meter !== null ? 'app.'.$key.'.'.$meter : null,
            );

            if ($held !== null && self::terms($held) !== self::terms($plan)) {
                $plan = new MarketplaceAppPlan($plan->key, $plan->billingPlan, $plan->model, $plan->prices, $plan->interval, $plan->trialDays, $plan->meter, $plan->unitPrice, $plan->cap, $plan->base, $plan->id, $plan->planId, $plan->name, true, (int) $held->version + 1, $plan->meterKey);
                $change = $this->moveSubscribers($held, $plan);

                if ($change !== null) {
                    $changes[] = $change;
                }
            }

            $plans[] = $plan;
        }

        // Left out: no longer sold. Whoever holds it keeps it.
        foreach ($existing->plans ?? [] as $held) {
            if (! isset($seen[$held->key])) {
                $plans[] = new MarketplaceAppPlan($held->key, $held->billingPlan, $held->model, $held->prices, $held->interval, $held->trialDays, $held->meter, $held->unitPrice, $held->cap, $held->base, $held->id, $held->planId, $held->name, false, $held->version, $held->meterKey);
            }
        }

        $taxClass = $this->string($payload, 'tax_class');
        $this->marketplaceApps[$key] = new MarketplaceApp(
            $key, $name, $this->string($payload, 'payee'), $fee, $taxClass !== '' ? $taxClass : 'digital_service', $plans,
            $existing->id ?? FakePublicId::make('mapp', count($this->marketplaceApps) + 1), 'commerce',
        );

        // Billing's own plans, so an installation subscribes to `app-{key}-{plan}` like any plan.
        foreach ($plans as $plan) {
            $amounts = $plan->model === 'usage' ? ($plan->base ?? []) : $plan->prices;
            $currency = isset($amounts['DKK']) ? 'DKK' : (array_key_first($amounts) ?? 'DKK');
            $this->plans[$plan->billingPlan] = new Plan($plan->billingPlan, (string) $plan->name, $amounts[$currency] ?? 0, $currency, $plan->interval ?? 'month', []);
        }

        return FakeResponse::json(
            $this->marketplaceApps[$key]->toArray() + ['price_changes' => array_map(static fn (AppPriceChange $change): array => $change->toArray(), $changes)],
            $existing === null ? 201 : 200,
        );
    }

    /**
     * `AppCatalog::check`: what each model needs. The reason, as Billing words it, or null.
     *
     * @param  array<array-key, mixed>  $spec
     */
    private function refuseAppPlanSpec(string $key, string $model, array $spec): ?string
    {
        foreach (['prices', 'unit_price', 'base'] as $field) {
            foreach (array_keys(is_array($spec[$field] ?? null) ? $spec[$field] : []) as $currency) {
                if (preg_match('/\A[A-Z]{3}\z/', (string) $currency) !== 1) {
                    return sprintf('Plan %s: %s are keyed by ISO currency in capitals (DKK, EUR), not "%s".', $key, $field, $currency);
                }
            }
        }

        $prices = is_array($spec['prices'] ?? null) ? $spec['prices'] : [];
        $priced = in_array($model, ['recurring', 'one_time'], true);

        return match (true) {
            $priced && $prices === [] => sprintf('Plan %s: a %s plan needs prices.', $key, $model),
            $model === 'one_time' && min($prices) <= 0 => sprintf('Plan %s: a one-time plan charges more than nothing.', $key),
            ! $priced && $prices !== [] => sprintf('Plan %s: a %s plan has no prices; a usage plan has a base and a unit price.', $key, $model),
            $model === 'recurring' && ! in_array($spec['interval'] ?? null, ['month', 'year'], true) => sprintf('Plan %s: a recurring plan needs an interval of month or year.', $key),
            $model !== 'recurring' && ($spec['interval'] ?? null) !== null => sprintf('Plan %s: only a recurring plan has an interval; a usage plan bills monthly.', $key),
            ! in_array($model, ['recurring', 'usage'], true) && ($spec['trial_days'] ?? null) !== null => sprintf('Plan %s: only a recurring or usage plan has a trial.', $key),
            $model !== 'usage' && array_filter([$spec['meter'] ?? null, $spec['unit_price'] ?? null, $spec['cap'] ?? null, $spec['base'] ?? null], static fn (mixed $v): bool => $v !== null) !== [] => sprintf('Plan %s: only a usage plan has a meter, unit price, cap or base.', $key),
            $model === 'usage' && ($this->string($spec, 'meter') === '' || ! is_array($spec['unit_price'] ?? null) || $spec['unit_price'] === []) => sprintf('Plan %s: a usage plan needs the meter it is billed by and its unit price.', $key),
            $model === 'usage' && UsageCap::from($spec['cap'] ?? null) === null => sprintf('Plan %s: a usage plan needs a cap the merchant accepts, {units} or {amount, currency}.', $key),
            default => null,
        };
    }

    /**
     * What a plan's subscribers pay for, to tell whether an update changed it.
     *
     * @return list<mixed>
     */
    private static function terms(MarketplaceAppPlan $plan): array
    {
        return [$plan->prices, $plan->interval, $plan->trialDays, $plan->unitPrice, $plan->cap?->toArray(), $plan->base];
    }

    /**
     * `AppCatalog::moveSubscribers`, simplified: a plan's serving subscribers move now when its
     * price did not go up, and get 30 days' notice when it did. Null when it has none.
     */
    private function moveSubscribers(MarketplaceAppPlan $from, MarketplaceAppPlan $to): ?AppPriceChange
    {
        $holders = count(array_filter($this->subscriptions, static fn (Subscription $subscription): bool => $subscription->plan === $to->billingPlan));

        if ($holders === 0) {
            return null;
        }

        $amount = static fn (MarketplaceAppPlan $plan): int => max([0, ...array_values($plan->prices), ...array_values($plan->base ?? []), ...array_values($plan->unitPrice ?? [])]);
        $raised = $amount($to) > $amount($from);

        return new AppPriceChange($to->billingPlan, (int) $to->version, $raised ? 0 : $holders, $raised ? $holders : 0, 30);
    }

    /** @param  array<array-key, mixed>  $payload */
    private function storePayee(string $org, array $payload): FakeResponse
    {
        foreach (['business_name', 'country', 'vat_id'] as $field) {
            if ($this->string($payload, $field) === '') {
                return FakeResponse::validation($field, "The {$field} field is required.");
            }
        }

        if (preg_match('/\A[A-Za-z]{2}\z/', $this->string($payload, 'country')) !== 1) {
            return FakeResponse::validation('country', 'The country field must be an ISO 3166-1 alpha-2 code.');
        }

        $existing = $this->payees[$org] ?? null;
        $this->payees[$org] = new MarketplacePayee(
            $org,
            $existing->status ?? 'pending',
            strtoupper($this->string($payload, 'country')),
            $this->string($payload, 'vat_id'),
            $this->string($payload, 'business_name'),
            $existing->chargesEnabled ?? false,
            $existing->payoutsEnabled ?? false,
            $existing?->stripeAccount,
        );

        return FakeResponse::json($this->payees[$org]->toArray());
    }

    /** @param  array<array-key, mixed>  $payload */
    private function onboardingLink(string $org, array $payload): FakeResponse
    {
        $payee = $this->payees[$org] ?? null;

        if ($payee === null) {
            return FakeResponse::error(404, 'This organization is not a payee.');
        }

        foreach (['return_url', 'refresh_url'] as $field) {
            if (preg_match('#\Ahttps?://#i', $this->string($payload, $field)) !== 1) {
                return FakeResponse::validation($field, "The {$field} field must be a valid URL.");
            }
        }

        $account = $payee->stripeAccount ?? 'acct_fake_'.substr(hash('sha256', $org), 0, 12);
        $this->payees[$org] = new MarketplacePayee($org, $payee->status, $payee->country, $payee->vatId, $payee->businessName, $payee->chargesEnabled, $payee->payoutsEnabled, $account);

        return FakeResponse::json([
            'url' => 'https://connect.stripe.fake/setup/e/'.$account.'/'.(++$this->sessionSeq),
            'expires_at' => (new DateTimeImmutable('+5 minutes'))->format(DATE_ATOM),
        ]);
    }

    private function statement(string $org, string $period): FakeResponse
    {
        if (! isset($this->payees[$org])) {
            return FakeResponse::error(404, 'This organization is not a payee.');
        }

        if (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $period) !== 1) {
            return FakeResponse::validation('period', 'The period field must be YYYY-MM.');
        }

        return FakeResponse::json(($this->statements[$org][$period] ?? new PayeeStatement($period, 'DKK', 0, 0, 0, 0))->toArray());
    }

    private function statementPdf(string $org, string $period): FakeResponse
    {
        if (! isset($this->payees[$org])) {
            return FakeResponse::error(404, 'This organization is not a payee.');
        }

        return FakeResponse::bytes("%PDF-1.4\n% Cbox Billing fake statement {$org} {$period}\n%%EOF\n", 'application/pdf');
    }

    private function wire(): HttpManagementTransport
    {
        return $this->wire ??= new HttpManagementTransport(
            $this->server(),
            self::BASE_URL,
            'fake-management-token',
        );
    }

    private function server(): HttpFactory
    {
        return (new HttpFactory)->fake(function (Request $request) {
            if ($this->down) {
                throw new ConnectionException('cURL error 7: management API is down (test outage)');
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $idempotency = $request->header('Idempotency-Key');
            $this->idempotencyKey = is_string($idempotency[0] ?? null) ? $idempotency[0] : null;

            return $this->respond(
                $request->method(),
                (string) parse_url($request->url(), PHP_URL_PATH),
                $request->data(),
                $query,
            )->toPromise();
        });
    }

    /**
     * @param  array<array-key, mixed>  $query
     */
    private function listPlans(array $query): FakeResponse
    {
        $requested = is_string($query['currency'] ?? null) && $query['currency'] !== '' ? strtoupper($query['currency']) : null;
        $plans = array_values($this->plans);

        // Mirror the server: a plan not priced in the requested currency is omitted.
        if ($requested !== null) {
            $plans = array_values(array_filter(
                $plans,
                static fn (Plan $plan): bool => strcasecmp($plan->currency, $requested) === 0,
            ));
        }

        $org = is_string($query['org'] ?? null) && $query['org'] !== '' ? $query['org'] : null;
        $country = is_string($query['country'] ?? null) && $query['country'] !== '' ? strtoupper($query['country']) : null;

        return FakeResponse::json([
            'currency' => $requested ?? ($plans[0]->currency ?? 'DKK'),
        ] + $this->page(array_map(fn (Plan $plan): array => $this->presentPlan($plan) + $this->taxBlock('tax', $plan->priceMinor, $org, $country), $plans)));
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function storeOrganization(string $org, array $payload): FakeResponse
    {
        if ($this->string($payload, 'name') === '') {
            return FakeResponse::validation('name', 'The name field is required.');
        }

        $purchaser = $payload['purchaser_type'] ?? null;

        if ($purchaser !== null && (! is_string($purchaser) || ! in_array($purchaser, self::PURCHASER_TYPES, true))) {
            return FakeResponse::validation('purchaser_type', 'The selected purchaser type is invalid.');
        }

        $ean = $payload['ean_number'] ?? null;

        if ($ean !== null && $ean !== '' && (! is_string($ean) || ! self::validEan($ean))) {
            return FakeResponse::validation('ean_number', 'The ean number must be a 13-digit EAN (GLN) number with a valid check digit.');
        }

        $attributes = [];

        foreach ($payload as $key => $value) {
            $attributes[(string) $key] = $value;
        }

        $existing = $this->organizations[$org] ?? null;

        if ($existing !== null) {
            // The server only applies the currency on create (one-way lock).
            unset($attributes['billing_currency']);
            $this->organizations[$org] = array_merge($existing, $attributes);

            $profile = $this->presentOrganization($org);
            if (($payload['customer_account'] ?? false) === true) {
                $profile['billing_phone'] = $existing['billing_phone'] ?? null;
            }

            return FakeResponse::json(['organization' => $profile]);
        }

        $this->organizations[$org] = $attributes;

        return FakeResponse::json(['organization' => $this->presentOrganization($org)], 201);
    }

    /** `GET /organizations/{org}`: the customer's view, as the upsert with `customer_account`; never creates. */
    private function showOrganization(string $org): FakeResponse
    {
        if (! isset($this->organizations[$org])) {
            return FakeResponse::error(404, 'Unknown organization.');
        }

        return FakeResponse::json(['organization' => [...$this->presentOrganization($org), 'billing_phone' => $this->organizations[$org]['billing_phone'] ?? null]]);
    }

    /**
     * Like Billing's `SeatController::setPurchased()`: seats added land now, seats released wait
     * for the period end, and posting the current count calls off a waiting reduction.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function setPurchasedSeats(string $org, array $payload): FakeResponse
    {
        $current = $this->subscriptions[$org] ?? null;
        $seats = $payload['seats'] ?? null;

        if ($current === null) {
            return FakeResponse::error(404, 'This organization has no serving subscription.');
        }

        if (! is_int($seats) || $seats < 1) {
            return FakeResponse::validation('seats', 'The seats field must be at least 1.');
        }

        unset($this->pendingSeats[$org]);

        if ($seats < $current->seats) {
            $this->pendingSeats[$org] = $seats;
        } elseif ($seats > $current->seats) {
            $this->subscriptions[$org] = new Subscription(
                plan: $current->plan,
                status: $current->status,
                periodStart: $current->periodStart,
                periodEnd: $current->periodEnd,
                renewsAt: $current->renewsAt,
                discount: $current->discount,
                organizationRef: $current->organizationRef,
                pauseReason: $current->pauseReason,
                paused: $current->paused,
                trialEndsAt: $current->trialEndsAt,
                pendingChange: $current->pendingChange,
                bundle: $current->bundle,
                recurring: $current->recurring,
                id: $current->id,
                seats: $seats,
            );
            $this->record($org, $this->subscriptions[$org]);
        }

        $purchased = $this->subscriptions[$org]->seats;
        $pending = $this->pendingSeats[$org] ?? null;

        return FakeResponse::json([
            'purchased' => $purchased,
            'pending_seats' => $pending,
            'pending_effective_at' => $pending === null ? null : $this->date($current->periodEnd),
            'assigned' => 0,
            'free' => $purchased,
        ]);
    }

    private function showSubscription(string $org): FakeResponse
    {
        $subscription = $this->subscriptions[$org] ?? null;

        if ($subscription === null) {
            return FakeResponse::error(404, 'This organization has no active subscription.');
        }

        $plan = $this->plans[$subscription->plan] ?? null;
        $tax = $plan === null ? null : $this->taxFor($plan->priceMinor, $org, null);

        return FakeResponse::json($this->presentSubscription($org, $subscription) + [
            'recurring' => $plan === null ? null : ['net_minor' => $plan->priceMinor, 'currency' => $plan->currency] + ($tax === null ? [] : ['tax' => $tax]),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function storeSubscription(array $payload): FakeResponse
    {
        $org = $this->string($payload, 'org');
        $key = $this->string($payload, 'plan');

        if ($org === '' || $key === '') {
            return FakeResponse::validation($org === '' ? 'org' : 'plan', 'The field is required.');
        }

        if ($this->requireProvisioned && ! isset($this->organizations[$org])) {
            return FakeResponse::error(404, 'Unknown organization.');
        }

        if (! isset($this->plans[$key])) {
            return FakeResponse::error(404, 'Unknown plan.');
        }

        if ($refused = $this->refuseAppSubscribe($key, self::referenceIn($payload))) {
            return $refused;
        }

        if ($refused = $this->refuseInterval($this->plans[$key], $payload)) {
            return $refused;
        }

        $now = new DateTimeImmutable;
        $end = $now->modify('+1 month');
        // A billing anchor date, as the server takes it: after today and less than a month away
        // (every fake plan is monthly). It serves from now and invoices nothing until that day.
        $anchor = $this->string($payload, 'billing_anchor_date');

        if ($anchor !== '') {
            $utc = new DateTimeZone('UTC');
            $today = new DateTimeImmutable('today', $utc);
            $latest = $today->modify('+1 month -1 day');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $anchor, $utc);

            if ($date === false || $date <= $today || $date > $latest) {
                return FakeResponse::json([
                    'error' => 'billing_anchor_date_out_of_range',
                    'message' => 'The billing anchor date must be after today and less than one billing period of the plan away.',
                    'earliest' => $today->modify('+1 day')->format('Y-m-d'),
                    'latest' => $latest->format('Y-m-d'),
                ], 422);
            }

            $end = $date;
        }

        $subscription = new Subscription($key, 'active', $now, $end, $end);
        $org = self::subject($org, self::referenceIn($payload));

        $this->subscriptions[$org] = $subscription;
        $this->record($org, $subscription, fresh: true);
        $plan = $this->plans[$key];
        unset($this->intervals[$org]);

        if ($this->string($payload, 'interval') !== '') {
            $this->intervals[$org] = $this->string($payload, 'interval');
        }
        $tax = $this->taxFor($plan->priceMinor, $org, null);
        $due = is_int($tax['total_minor'] ?? null) ? $tax['total_minor'] : $plan->priceMinor;

        return FakeResponse::json([
            'subscription' => $this->presentSubscription($org, $subscription),
            'coupon' => null,
            // The opening period, invoiced and charged off-session; nothing before an anchor date.
            'invoice' => $anchor !== '' ? null : $this->charge($org, $due, $plan->currency),
            // Reserved: the server always answers null.
            'payment_intent' => null,
        ], 201);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function preview(string $org, array $payload): FakeResponse
    {
        if (! isset($this->subscriptions[$org])) {
            return FakeResponse::error(404, 'This organization has no active subscription.');
        }

        $target = $this->plans[$this->string($payload, 'plan')] ?? null;

        if ($target === null) {
            return FakeResponse::error(404, 'Unknown plan.');
        }

        $preview = $this->presentPreview($org, $target);
        $net = $this->dueNowNet($org, $target);
        $dueNow = $this->taxFor($net, $org, null);

        if ($dueNow !== null && is_int($dueNow['total_minor'])) {
            $preview['due_now_minor'] = $dueNow['total_minor'];
            $preview['due_now_tax_minor'] = $dueNow['tax_minor'];
        }

        return FakeResponse::json($preview + [
            'due_now_tax' => $net > 0 ? $dueNow : null,
            'new_recurring_tax' => $this->taxFor($target->priceMinor, $org, null),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function change(string $org, array $payload): FakeResponse
    {
        $current = $this->subscriptions[$org] ?? null;

        if ($current === null) {
            return FakeResponse::error(404, 'This organization has no active subscription.');
        }

        $target = $this->plans[$this->string($payload, 'plan')] ?? null;

        if ($target === null) {
            return FakeResponse::error(404, 'Unknown plan.');
        }

        if ($refused = $this->refuseInterval($target, $payload)) {
            return $refused;
        }

        if ($this->string($payload, 'interval') !== '') {
            $this->intervals[$org] = $this->string($payload, 'interval');
        }

        // `SubscriptionController::refuseAppChange`: into or out of an app plan only within one app.
        $from = $this->appPlanOf($current->plan);
        $into = $this->appPlanOf($target->key);

        if ($from !== null || $into !== null) {
            if ($from === null || $into === null || $from[0]->key !== $into[0]->key) {
                return FakeResponse::json(['error' => 'app_plan_unavailable', 'message' => 'An app subscription changes only to another plan of the same app.'], 422);
            }

            $parts = explode('#', $org, 2);

            if ($refused = $this->refuseAppSubscribe($target->key, $parts[1] ?? null)) {
                return $refused;
            }
        }

        // The preview is priced against the plan being LEFT, so build it before switching.
        $preview = $this->presentPreview($org, $target);

        $this->subscriptions[$org] = new Subscription(
            plan: $target->key,
            status: 'active',
            periodStart: $current->periodStart,
            periodEnd: $current->periodEnd,
            renewsAt: $current->periodEnd,
            discount: $current->discount,
            organizationRef: $current->organizationRef,
            bundle: $current->bundle,
            seats: $current->seats,
        );
        $this->record($org, $this->subscriptions[$org]);
        $due = $preview['due_now_minor'] ?? 0;

        // The prorated amount due now, invoiced and charged off-session; nothing due issues nothing.
        return FakeResponse::json([
            'scheduled' => false,
            'invoice' => is_int($due) && $due > 0 ? $this->charge($org, $due, $target->currency) : null,
        ] + $preview);
    }

    /**
     * The server reads `mode` (immediate, period_end) or, without it, `at_period_end`, which
     * defaults to TRUE.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function cancelSubscription(string $org, array $payload): FakeResponse
    {
        $current = $this->subscriptions[$org] ?? null;

        if ($current === null) {
            return FakeResponse::error(404, 'This organization has no active subscription.');
        }

        $mode = $payload['mode'] ?? null;
        $atPeriodEnd = is_string($mode)
            ? $mode !== 'immediate'
            : filter_var($payload['at_period_end'] ?? true, FILTER_VALIDATE_BOOL);

        if (! $atPeriodEnd && $this->appPlanOf($current->plan) !== null) {
            return FakeResponse::json([
                'error' => 'app_cancels_at_period_end',
                'message' => 'A marketplace app subscription is cancelled at the end of its period. Refund a charge separately if one is owed.',
            ], 422);
        }

        $now = new DateTimeImmutable;
        $updated = new Subscription(
            plan: $current->plan,
            status: $atPeriodEnd ? 'active' : 'canceled',
            periodStart: $current->periodStart,
            periodEnd: $atPeriodEnd ? $current->periodEnd : $now,
            renewsAt: null,
            discount: $current->discount,
            organizationRef: $current->organizationRef,
            pauseReason: $current->pauseReason,
            paused: $current->paused,
            trialEndsAt: $current->trialEndsAt,
            pendingChange: $current->pendingChange,
            bundle: $current->bundle,
            seats: $current->seats,
        );

        if ($atPeriodEnd) {
            $this->subscriptions[$org] = $updated;
        } else {
            // A canceled subscription is no longer serving, so the server stops returning it.
            unset($this->subscriptions[$org]);
        }

        $this->record($org, $updated, $atPeriodEnd ? null : $now);

        return FakeResponse::json($this->presentSubscription($org, $updated, $atPeriodEnd ? null : $now) + [
            'consequences' => $this->presentConsequences($org),
        ]);
    }

    /**
     * `SubscriptionController::cancelPreview`: changes nothing.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function cancelPreview(string $org, array $payload): FakeResponse
    {
        $current = $this->subscriptions[$org] ?? null;

        if ($current === null) {
            return FakeResponse::error(404, 'This organization has no active subscription.');
        }

        $mode = $payload['mode'] ?? null;
        $atPeriodEnd = is_string($mode) ? $mode === 'period_end' : filter_var($payload['at_period_end'] ?? true, FILTER_VALIDATE_BOOL);

        return FakeResponse::json([
            'subscription' => 'sub_'.$this->billingId($org),
            'mode' => $atPeriodEnd ? 'period_end' : 'immediate',
            'ends_at' => $this->date($atPeriodEnd ? $current->periodEnd : new DateTimeImmutable),
            'consequences' => $this->presentConsequences($org),
        ]);
    }

    /**
     * `BundleController`: the seeded bundles, or none.
     *
     * @param  array<array-key, mixed>  $query
     */
    private function showBundles(string $org, array $query): FakeResponse
    {
        $product = is_string($query['product'] ?? null) ? $query['product'] : null;
        $locale = is_string($query['locale'] ?? null) ? $query['locale'] : 'en';
        $bundles = $this->bundles[$org] ?? new OrganizationBundles($this->billingId($org), 'EUR', $locale, organizationRef: $org, product: $product);

        return FakeResponse::json($bundles->toArray());
    }

    /** @return list<array<string, mixed>> */
    private function presentConsequences(string $org): array
    {
        return array_map(static fn (BundleConsequence $c): array => $c->toArray(), $this->consequences[$org] ?? []);
    }

    /**
     * `SubscriptionController::reactivate`: resume a pause, undo a period-end cancel, or bring
     * back a canceled subscription for a fresh period. 404 with no subscription at all, 409 for
     * one that is already active.
     */
    private function reactivateSubscription(string $org): FakeResponse
    {
        $record = $this->records[$org] ?? null;

        if ($record === null) {
            return FakeResponse::error(404, 'This organization has no subscription.');
        }

        $current = $record['subscription'];
        $serving = isset($this->subscriptions[$org]);

        if ($serving && ! $current->isPaused() && ! $current->cancelsAtPeriodEnd()) {
            return FakeResponse::error(409, 'This subscription cannot be reactivated.');
        }

        $now = new DateTimeImmutable;
        $start = $serving ? $current->periodStart : $now;
        $end = $serving ? $current->periodEnd : $now->modify('+1 month');

        $reactivated = new Subscription(
            plan: $current->plan,
            status: 'active',
            periodStart: $start,
            periodEnd: $end,
            renewsAt: $end,
            discount: $current->discount,
            organizationRef: $current->organizationRef,
            bundle: $current->bundle,
            seats: $current->seats,
        );

        $this->subscriptions[$org] = $reactivated;
        $this->record($org, $reactivated);

        return FakeResponse::json($this->presentSubscription($org, $reactivated));
    }

    /**
     * `SubscriptionChangesController`: rows ordered by `(updated_at, id)`, filtered by
     * `updated_since`, paged by an opaque cursor that is strictly after the last row.
     *
     * @param  array<array-key, mixed>  $query
     */
    private function listSubscriptionChanges(array $query): FakeResponse
    {
        $since = is_string($query['updated_since'] ?? null) && $query['updated_since'] !== ''
            ? new DateTimeImmutable($query['updated_since'])
            : null;

        $after = null;

        if (is_string($query['cursor'] ?? null) && $query['cursor'] !== '') {
            $decoded = json_decode((string) base64_decode(strtr($query['cursor'], '-_', '+/'), true), true);

            if (! is_array($decoded) || ! is_string($decoded[0] ?? null) || ! is_string($decoded[1] ?? null)) {
                return FakeResponse::error(400, 'The cursor is invalid.');
            }

            $after = [$decoded[0], $decoded[1]];
        }

        $limit = is_numeric($query['limit'] ?? null) ? max(1, min(100, (int) $query['limit'])) : 20;

        $rows = [];

        foreach ($this->records as $org => $record) {
            $key = [$record['updatedAt']->format('U.u'), $record['id']];

            if ($since !== null && $record['updatedAt'] < $since) {
                continue;
            }

            if ($after !== null && $key <= $after) {
                continue;
            }

            $rows[] = ['org' => $org, 'key' => $key] + $record;
        }

        usort($rows, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return FakeResponse::json([
            'data' => array_map(
                fn (array $row): array => $this->presentChange($row['org'], $row['id'], $row['subscription'], $row['canceledAt'], $row['updatedAt']),
                $rows,
            ),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore && $last !== null
                ? rtrim(strtr(base64_encode((string) json_encode($last['key'])), '+/', '-_'), '=')
                : null,
        ]);
    }

    /**
     * Note a change for the feed. A subscribe starts a new subscription (a new id); every other
     * change keeps the organization's id.
     */
    private function record(string $org, Subscription $subscription, ?DateTimeImmutable $canceledAt = null, ?DateTimeInterface $at = null, bool $fresh = false): void
    {
        $existing = $this->records[$org] ?? null;

        $this->records[$org] = [
            'id' => $existing === null || $fresh ? FakePublicId::make('sub', ++$this->subscriptionSeq) : $existing['id'],
            'subscription' => $subscription,
            'canceledAt' => $canceledAt,
            'updatedAt' => $at === null ? new DateTimeImmutable : DateTimeImmutable::createFromInterface($at),
        ];
    }

    /** @param array<array-key, mixed> $payload */
    private function storeUsageEvents(array $payload): FakeResponse
    {
        $org = $payload['org'] ?? null;
        $events = $payload['events'] ?? null;
        if (! is_string($org) || $org === '' || ! is_array($events) || ! array_is_list($events)
            || count($events) < 1 || count($events) > 1000) {
            return FakeResponse::validation('events', 'An organization and 1 to 1000 events are required.');
        }
        $org = self::subject($org, self::referenceIn($payload));
        $records = [];
        foreach ($events as $event) {
            if (! is_array($event)) {
                return FakeResponse::validation('events', 'Malformed event.');
            }
            $record = [];
            foreach ($event as $key => $value) {
                if (! is_string($key)) {
                    return FakeResponse::validation('events', 'Event fields must be named.');
                }
                $record[$key] = $value;
            }
            if (! is_string($record['id'] ?? null) || ! is_string($record['meter'] ?? null)) {
                return FakeResponse::validation('events', 'Malformed event.');
            }
            $records[] = $record;
        }
        $accepted = 0;
        $duplicates = 0;
        $rejected = [];
        foreach ($records as $index => $event) {
            $reason = array_key_exists($event['meter'], $this->eventMeters) ? $this->eventMeters[$event['meter']] : 'unknown_meter';
            if ($reason !== null) {
                $rejected[] = ['index' => $index, 'id' => $event['id'], 'reason' => $reason];
            } elseif (isset($this->usageEvents[$org][$event['id']])) {
                $duplicates++;
            } else {
                $this->usageEvents[$org][$event['id']] = $event;
                $accepted++;
            }
        }

        return FakeResponse::json(['ok' => true, 'accepted' => $accepted, 'duplicates' => $duplicates, 'rejected' => $rejected]);
    }

    private function usageSummary(string $org): FakeResponse
    {
        $now = new DateTimeImmutable;
        $meters = [];

        foreach ($this->usage[$org] ?? [] as $meter => $usage) {
            $meters[$meter] = [
                'used' => $usage->used,
                'allowance' => $usage->allowance,
                'overage' => $usage->overage,
                'projected' => $usage->used,
                'projected_overage' => $usage->overage,
                ...($usage->breakdown === null ? [] : ['breakdown' => array_map(static fn ($group): array => $group->toArray(), $usage->breakdown)]),
            ];
        }

        return FakeResponse::json([
            'period' => [
                'start' => $this->date($now->modify('-15 days')),
                'end' => $this->date($now->modify('+15 days')),
                'elapsed_fraction' => 0.5,
            ],
            'meters' => $meters,
        ]);
    }

    private function listInvoices(string $org): FakeResponse
    {
        return FakeResponse::json($this->page(array_map(
            fn (Invoice $invoice): array => [
                // The server always sends the public id; a seeded invoice without one gets a stable stand-in.
                'id' => $invoice->id !== '' ? $invoice->id : 'inv_'.substr(hash('sha256', $org.'|'.$invoice->number), 0, 22),
                'number' => $invoice->number,
                'date' => $this->date($invoice->date),
                'amount_minor' => $invoice->amountMinor,
                'subtotal_minor' => $invoice->subtotalMinor ?? $invoice->amountMinor,
                'tax_minor' => $invoice->taxMinor ?? 0,
                'currency' => $invoice->currency,
                'status' => $invoice->status,
            ],
            $this->invoices[$org] ?? [],
        )));
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function storeInvoice(string $org, array $payload): FakeResponse
    {
        if ($this->idempotencyKey === null || $this->idempotencyKey === '') {
            return FakeResponse::json(['error' => 'idempotency_key_required', 'message' => 'The Idempotency-Key header is required.'], 400);
        }

        $rawLines = is_array($payload['lines'] ?? null) ? array_values($payload['lines']) : [];

        if ($rawLines === []) {
            return FakeResponse::json(['message' => 'The lines field is required.', 'errors' => ['lines' => ['The lines field is required.']]], 422);
        }

        $key = $org.'|'.$this->idempotencyKey;
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        if (isset($this->idempotency[$key])) {
            return $this->idempotency[$key]['hash'] === $hash
                ? FakeResponse::json($this->presentIssuedInvoice($this->idempotency[$key]['invoice']), 201)
                : FakeResponse::json(['error' => 'idempotency_conflict', 'message' => 'This Idempotency-Key was used with a different body.'], 409);
        }

        $lines = [];
        $net = 0;

        foreach ($rawLines as $raw) {
            $line = is_array($raw) ? $raw : [];
            $quantity = $this->string($line, 'quantity');
            $unitAmount = is_int($line['unit_amount_minor'] ?? null) ? $line['unit_amount_minor'] : 0;
            $lineNet = (int) round((float) $quantity * $unitAmount);
            $net += $lineNet;
            $unit = $this->string($line, 'unit');
            $lines[] = new IssuedInvoiceLine($this->string($line, 'description'), $quantity, $unit === '' ? null : $unit, $unitAmount, $lineNet, 0, $lineNet);
        }

        $number = 'INV-'.(++$this->invoiceSeq);
        /** @var array<string, string> $metadata */
        $metadata = is_array($payload['metadata'] ?? null) ? array_filter($payload['metadata'], is_string(...)) : [];
        /** @var array<string, mixed>|null $appendix */
        $appendix = is_array($payload['appendix'] ?? null) ? $payload['appendix'] : null;

        $invoice = new IssuedInvoice(
            $number,
            new DateTimeImmutable('now'),
            $net,
            'DKK',
            'open',
            $net,
            0,
            FakePublicId::make('inv', $this->invoiceSeq),
            $lines,
            $appendix,
            $metadata,
            self::BASE_URL.'/invoices/'.$number.'/pdf?signature=fake',
            'sandbox',
        );

        $this->idempotency[$key] = ['hash' => $hash, 'invoice' => $invoice];
        $this->issued[$org][] = $invoice;

        return FakeResponse::json($this->presentIssuedInvoice($invoice), 201);
    }

    private function showInvoice(string $org, string $number): FakeResponse
    {
        foreach ($this->issued[$org] ?? [] as $invoice) {
            if ($invoice->number === $number) {
                return FakeResponse::json($this->presentIssuedInvoice($invoice));
            }
        }

        return FakeResponse::error(404, 'Invoice not found.');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentIssuedInvoice(IssuedInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'date' => $this->date($invoice->date),
            'amount_minor' => $invoice->amountMinor,
            'credit_applied_minor' => 0,
            'amount_due_minor' => $invoice->amountMinor,
            'subtotal_minor' => $invoice->subtotalMinor ?? $invoice->amountMinor,
            'tax_minor' => $invoice->taxMinor ?? 0,
            'currency' => $invoice->currency,
            'status' => $invoice->status,
            'collection_method' => 'invoice',
            'payment_terms_days' => 14,
            'due_at' => $invoice->date === null ? null : $invoice->date->modify('+14 days')->format(DATE_ATOM),
            'paid_minor' => 0,
            'remaining_minor' => $invoice->amountMinor,
            'has_appendix' => $invoice->appendix !== null,
            'environment' => $invoice->environment,
            'lines' => array_map(static fn (IssuedInvoiceLine $line): array => [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'unit_amount_minor' => $line->unitAmountMinor,
                'net_minor' => $line->netMinor,
                'tax_minor' => $line->taxMinor,
                'amount_minor' => $line->amountMinor,
            ], $invoice->lines),
            'appendix' => $invoice->appendix,
            'metadata' => $invoice->metadata,
            'pdf_url' => $invoice->pdfUrl,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function checkoutSession(array $payload): FakeResponse
    {
        $org = $this->string($payload, 'org');

        if ($this->requireProvisioned && ! isset($this->organizations[$org])) {
            return FakeResponse::error(404, 'Unknown organization.');
        }

        $coupon = trim($this->string($payload, 'coupon'));
        $plan = $this->string($payload, 'plan');

        if (isset($payload['items']) && is_array($payload['items'])) {
            if ($coupon !== '' && $plan === '') {
                return FakeResponse::error(422, 'A promo code discounts a plan; one-off products alone take none.');
            }
            if ($payload['items'] === []) {
                return FakeResponse::error(422, 'At least one item is required.');
            }
            foreach ($payload['items'] as $item) {
                if (! is_array($item) || ! is_string($item['product'] ?? null) || ! isset($this->oneOffProducts[$item['product']])) {
                    return FakeResponse::error(422, 'Unknown one-off product.');
                }
            }
            $key = $org.'|'.$this->idempotencyKey;
            $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            if (isset($this->oneOffCheckouts[$key])) {
                $previous = $this->oneOffCheckouts[$key];

                return $previous['hash'] === $hash
                    ? FakeResponse::json(['expires_at' => $previous['expires_at']], 201)
                    : FakeResponse::json(['error' => 'idempotency_conflict'], 409);
            }
            $expires = $this->date((new DateTimeImmutable)->modify('+30 minutes'));
            $this->oneOffCheckouts[$key] = ['hash' => $hash, 'expires_at' => $expires];

            return FakeResponse::json(['url' => 'https://billing.example/checkout/'.rawurlencode($org).'/'.(++$this->sessionSeq), 'expires_at' => $expires], 201);
        }

        if (! isset($this->plans[$plan])) {
            return FakeResponse::error(404, 'Unknown plan.');
        }

        $code = null;

        if ($coupon !== '') {
            $code = strtoupper($coupon);
            $plans = $this->coupons[$code] ?? null;

            if ($plans === null) {
                return FakeResponse::error(422, sprintf('Unknown promo code [%s].', $coupon));
            }

            if ($plans !== [] && ! in_array($plan, $plans, true)) {
                return FakeResponse::error(422, sprintf('Promo code [%s] does not apply to this plan.', $code));
            }
        }

        if ($refused = $this->refuseInterval($this->plans[$plan], $payload)) {
            return $refused;
        }

        $now = new DateTimeImmutable;
        $url = 'https://billing.example/checkout/'.rawurlencode($org).'/'.(++$this->sessionSeq);
        $currency = $this->string($payload, 'currency');
        $interval = $this->string($payload, 'interval');

        $this->checkoutSessions[] = [
            'org' => $org,
            'plan' => $plan,
            'currency' => $currency === '' ? null : $currency,
            'coupon' => $code,
            'url' => $url,
        ] + ($interval === '' ? [] : ['interval' => $interval]);

        return FakeResponse::json([
            'url' => $url,
            'expires_at' => $this->date($this->sessionsExpired ? $now->modify('-1 minute') : $now->modify('+30 minutes')),
        ], 201);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function portalSession(array $payload): FakeResponse
    {
        $base = 'https://billing.example/portal/'.rawurlencode($this->string($payload, 'org')).'/'.(++$this->sessionSeq);
        $section = PortalSection::tryFrom(is_string($payload['section'] ?? null) ? $payload['section'] : '') ?? PortalSection::Overview;

        // Billing's own layout: a page, Settings at an anchor, or an invoice's pay page that
        // returns to the app once paid (`?then=return`).
        $url = match ($section) {
            PortalSection::Overview => $base,
            PortalSection::Subscriptions => $base.'/subscriptions',
            PortalSection::Invoices => $base.'/invoices',
            PortalSection::Settings => $base.'/settings',
            PortalSection::PaymentMethods => $base.'/settings#payment',
            PortalSection::BillingDetails => $base.'/settings#billing-details',
            PortalSection::PendingPayment => $base.'/invoices/'.rawurlencode($this->string($payload, 'invoice') !== '' ? $this->string($payload, 'invoice') : 'latest-'.$this->string($payload, 'subscription')).'/pay?then=return',
        };

        // The plan change, filled in (0.7.3): Billing's own query (plan, seats, coupon) and anchor.
        if (is_string($payload['plan'] ?? null)) {
            return FakeResponse::json([
                'url' => $url.'?'.http_build_query(array_filter(['plan' => $payload['plan'], 'seats' => $payload['seats'] ?? null, 'coupon' => $payload['coupon'] ?? null], static fn (mixed $value): bool => $value !== null)).'#plan',
                'expires_at' => $this->date((new DateTimeImmutable)->modify('+30 minutes')),
            ], 201);
        }

        // Billing lists every product's subscriptions on these two pages when asked (`?all=1`).
        if (($payload['all_products'] ?? false) === true && in_array($section, [PortalSection::Overview, PortalSection::Subscriptions], true)) {
            $url .= '?all=1';
        }

        return FakeResponse::json([
            'url' => $url,
            'expires_at' => $this->date((new DateTimeImmutable)->modify('+30 minutes')),
        ], 201);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function setupIntent(array $payload): FakeResponse
    {
        $org = $this->string($payload, 'org');
        $seq = ++$this->intentSeq;

        return FakeResponse::json([
            'gateway' => 'sandbox',
            'publishable_key' => 'pk_test_'.$org,
            'client_secret' => 'seti_secret_'.$org.'_'.$seq,
            'status' => 'requires_action',
            'reference' => 'seti_'.$seq,
        ], 201);
    }

    /**
     * The server validates `invoice` (a reference) or `amount` + `currency`.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function paymentIntent(array $payload): FakeResponse
    {
        $org = $this->string($payload, 'org');
        $invoice = $this->string($payload, 'invoice');

        if ($invoice === '' && ! is_int($payload['amount'] ?? null)) {
            return FakeResponse::validation('amount', 'The amount field is required when invoice is not present.');
        }

        if ($invoice === '' && $this->string($payload, 'currency') === '') {
            return FakeResponse::validation('currency', 'The currency field is required when amount is present.');
        }

        $seq = ++$this->intentSeq;

        return FakeResponse::json([
            'gateway' => 'sandbox',
            'publishable_key' => 'pk_test_'.$org,
            'client_secret' => 'pi_secret_'.$org.'_'.$seq,
            'status' => 'requires_action',
            'reference' => $invoice !== '' ? $invoice : 'pi_'.$seq,
        ], 201);
    }

    private function listPaymentMethods(string $org): FakeResponse
    {
        return FakeResponse::json($this->page(array_map(
            $this->presentPaymentMethod(...),
            $this->paymentMethods[$org] ?? [],
        )));
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function defaultPaymentMethod(string $org, array $payload): FakeResponse
    {
        $id = $this->string($payload, 'id');

        if ($id === '') {
            return FakeResponse::validation('id', 'The id field is required.');
        }

        $found = false;
        $updated = [];

        foreach ($this->paymentMethods[$org] ?? [] as $method) {
            $found = $found || $method->id === $id;
            $updated[] = new PaymentMethod($method->id, $method->brand, $method->last4, $method->expMonth, $method->expYear, $method->id === $id);
        }

        if (! $found) {
            return FakeResponse::error(404, 'Unknown payment method.');
        }

        $this->paymentMethods[$org] = $updated;

        return FakeResponse::json(['data' => array_map($this->presentPaymentMethod(...), $updated)]);
    }

    private function destroyPaymentMethod(string $org, string $id): FakeResponse
    {
        $methods = $this->paymentMethods[$org] ?? [];
        $remaining = array_values(array_filter($methods, static fn (PaymentMethod $method): bool => $method->id !== $id));

        if (count($remaining) === count($methods)) {
            return FakeResponse::error(404, 'Unknown payment method.');
        }

        $this->paymentMethods[$org] = $remaining;

        return FakeResponse::noContent();
    }

    /**
     * `SubscriptionController::present()`.
     *
     * @return array<string, mixed>
     */
    private function presentSubscription(string $org, Subscription $subscription, ?DateTimeImmutable $canceledAt = null): array
    {
        return [
            'id' => $subscription->id !== '' ? $subscription->id : ($this->records[$org]['id'] ?? FakePublicId::make('sub', 0)),
            'plan' => $subscription->plan,
            'organization_ref' => $subscription->organizationRef ?? explode('#', $org, 2)[0],
            'status' => $subscription->status,
            'paused' => $subscription->isPaused(),
            'pause_reason' => $subscription->pauseReason,
            'discount' => $this->presentDiscount($subscription->discount),
            'seats' => $subscription->seats,
            'period_start' => $this->date($subscription->periodStart),
            'period_end' => $this->date($subscription->periodEnd),
            'renews_at' => $this->date($subscription->renewsAt),
            'trial_ends_at' => $this->date($subscription->trialEndsAt),
            'canceled_at' => $this->date($canceledAt),
            'pending_change' => $subscription->pendingChange === null ? null : [
                'plan' => $subscription->pendingChange->plan,
                'effective_at' => $this->date($subscription->pendingChange->effectiveAt),
            ],
            'add_ons' => [],
            'bundle' => $subscription->bundle?->toArray(),
            'channel' => $subscription->channel,
            'app_store' => $subscription->appStore?->toArray(),
        ];
    }

    /**
     * Issue and charge an invoice of `$due` for `$org`, as the server's opening period and
     * immediate plan change do, and answer it in the shape of `SubscriptionController::presentCharged()`.
     * It is listed by `invoices()` afterwards.
     *
     * @return array{id: string, number: string, status: string, amount_due_minor: int, currency: string, payment: string}
     */
    private function charge(string $org, int $due, string $currency): array
    {
        $payment = match (true) {
            $due <= 0 => InvoicePayment::NoneDue,
            $this->chargesPending => InvoicePayment::Pending,
            default => InvoicePayment::Paid,
        };
        $sequence = ++$this->chargedSeq;
        $id = FakePublicId::make('inv', $sequence);
        $number = sprintf('SUB-%04d', $sequence);
        $status = $payment === InvoicePayment::Pending ? 'open' : 'paid';
        $this->invoices[$org][] = new Invoice($number, new DateTimeImmutable, max(0, $due), $currency, $status, id: $id);

        return [
            'id' => $id,
            'number' => $number,
            'status' => $status,
            'amount_due_minor' => max(0, $due),
            'currency' => $currency,
            'payment' => $payment->value,
        ];
    }

    /**
     * `SubscriptionChangesController::present()`.
     *
     * @return array<string, mixed>
     */
    private function presentChange(string $org, string $id, Subscription $subscription, ?DateTimeImmutable $canceledAt, DateTimeImmutable $updatedAt): array
    {
        return [
            'id' => $id,
            'organization_id' => $this->billingId($org),
            'organization_ref' => $subscription->organizationRef ?? $org,
            'plan' => $subscription->plan,
            'product' => null,
            'status' => $subscription->status,
            'paused' => $subscription->isPaused(),
            'pause_reason' => $subscription->pauseReason,
            'seats' => $subscription->seats,
            'period_start' => $this->date($subscription->periodStart),
            'period_end' => $this->date($subscription->periodEnd),
            'cancel_at_period_end' => $canceledAt === null && $subscription->cancelsAtPeriodEnd(),
            'trial_ends_at' => $this->date($subscription->trialEndsAt),
            'canceled_at' => $this->date($canceledAt),
            'discount' => $this->presentDiscount($subscription->discount),
            'reference' => null,
            'bundle' => $subscription->bundle?->toArray(),
            'channel' => $subscription->channel,
            'app_store' => $subscription->appStore?->toArray(),
            'updated_at' => $this->date($updatedAt),
        ];
    }

    /**
     * The bound-coupon block on every subscription payload and preview.
     *
     * @return array<string, mixed>|null
     */
    private function presentDiscount(?SubscriptionDiscount $discount): ?array
    {
        if ($discount === null) {
            return null;
        }

        return [
            'code' => $discount->code,
            'name' => $discount->name,
            'percent_off' => $discount->percentOff,
            'amount_off_minor' => $discount->amountOffMinor,
            'currency' => $discount->currency,
            'duration' => $discount->duration,
            'ends_at' => $this->date($discount->endsAt),
        ];
    }

    /** A stand-in for Billing's own organization id, stable per org. */
    private function billingId(string $org): string
    {
        return '01FAKE'.strtoupper(substr(hash('sha256', $org), 0, 20));
    }

    /**
     * `SubscriptionController::presentPreview()`.
     *
     * @return array<string, mixed>
     */
    private function presentPreview(string $org, Plan $target): array
    {
        $current = $this->subscriptions[$org] ?? null;
        $currentPlan = $current !== null ? ($this->plans[$current->plan] ?? null) : null;
        $credit = $currentPlan !== null ? $currentPlan->priceMinor : 0;

        $lines = [['description' => 'Subscribe to '.$target->name, 'minor' => $target->priceMinor]];

        if ($currentPlan !== null && $credit > 0) {
            $lines[] = ['description' => 'Credit for unused '.$currentPlan->name, 'minor' => -$credit];
        }

        $dueNow = $this->dueNowNet($org, $target);

        return [
            'due_now_minor' => $dueNow,
            'due_now_net_minor' => $dueNow,
            'due_now_tax_minor' => 0,
            'credit_minor' => $credit,
            'new_recurring_minor' => $target->priceMinor,
            'effective_at' => $this->date(new DateTimeImmutable),
            'credit_delta' => ['forfeited' => 0, 'granted' => 0, 'carried' => 0],
            'lines' => $lines,
            'discount' => $this->presentDiscount($current?->discount),
            'consequences' => $this->presentConsequences($org),
        ];
    }

    /** What a change to `$target` charges now, net: its price less the current plan's, never below zero. */
    private function dueNowNet(string $org, Plan $target): int
    {
        $current = $this->subscriptions[$org] ?? null;
        $currentPlan = $current !== null ? ($this->plans[$current->plan] ?? null) : null;

        return max(0, $target->priceMinor - ($currentPlan->priceMinor ?? 0));
    }

    /**
     * `[$key => tax]` for a price, or nothing when no answer is seeded (an older server).
     *
     * @return array<string, array<string, mixed>>
     */
    private function taxBlock(string $key, int $netMinor, ?string $org, ?string $country): array
    {
        $tax = $this->taxFor($netMinor, $org, $country);

        return $tax === null ? [] : [$key => $tax];
    }

    /**
     * The tax answer for a net price, as billing sends it: the seeded answer for the buyer with
     * its amounts worked out from its rate, `unavailable` while {@see taxUnavailable()}, or null
     * when none is seeded.
     *
     * @return array<string, mixed>|null
     */
    private function taxFor(int $netMinor, ?string $org, ?string $country): ?array
    {
        $template = ($org !== null ? ($this->taxes[self::taxKey($this->taxOrganization($org), null)] ?? null) : null)
            ?? ($country !== null ? ($this->taxes[self::taxKey(null, $country)] ?? null) : null)
            ?? ($this->taxes[''] ?? null);

        if ($this->taxUnavailable) {
            return (new PriceTax(TaxStatus::Unavailable, $template->basis ?? TaxBasis::SellerDefault, $template?->country, $template->customer ?? 'consumer', reason: 'tax_calculation_unavailable'))->toArray();
        }

        if ($template === null) {
            return null;
        }

        if ($template->status !== TaxStatus::Calculated) {
            return $template->withAmounts(null, null)->toArray();
        }

        $tax = $template->rate === null || ! is_numeric($template->rate) ? 0 : (int) round($netMinor * (float) $template->rate / 100);

        return $template->withAmounts($tax, $netMinor + $tax)->toArray();
    }

    /**
     * The organization a tax answer is seeded under for `$org` as this fake keys it. A subclass
     * that keys subscriptions by something finer (an organization and a website) maps it back.
     */
    protected function taxOrganization(string $org): string
    {
        return explode('#', $org, 2)[0];
    }

    private static function taxKey(?string $org, ?string $country): string
    {
        return match (true) {
            $org !== null => 'org:'.$org,
            $country !== null => 'country:'.strtoupper($country),
            default => '',
        };
    }

    /**
     * `PlanCatalogView::presentOne()`.
     *
     * @return array<string, mixed>
     */
    private function presentPlan(Plan $plan): array
    {
        $entitlements = [];

        foreach ($plan->entitlements as $entitlement) {
            $entitlements[$entitlement->meter] = $this->presentEntitlement($entitlement);
        }

        ksort($entitlements);

        $features = $plan->features;
        ksort($features);

        return [
            'key' => $plan->key,
            'name' => $plan->name,
            'interval' => $plan->interval,
            'product' => $plan->product,
            'entitlements' => $entitlements,
            'features' => $features,
            ...($plan->usagePrices === null ? [] : ['usage_prices' => array_map(static fn ($rate): array => $rate->toArray(), $plan->usagePrices)]),
            'price' => ['minor' => $plan->priceMinor, 'currency' => $plan->currency, 'tax_inclusive' => $plan->taxInclusive ?? false],
            'prices' => array_map(static fn (PlanPrice $price): array => $price->toArray(), $plan->prices ?? [new PlanPrice($plan->interval, $plan->priceMinor, $plan->currency)]),
        ];
    }

    /**
     * `SubscriptionController::atRequestedInterval`: an `interval` the plan is not sold at is a 422.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function refuseInterval(Plan $plan, array $payload): ?FakeResponse
    {
        $interval = $this->string($payload, 'interval');

        if ($interval === '' || $plan->priceAt($interval) !== null) {
            return null;
        }

        return FakeResponse::error(422, 'This plan is not sold on that interval.');
    }

    /**
     * @return array{enabled: bool, allowance: int|null, weight: float|null, overage: string}
     */
    private function presentEntitlement(Entitlement $entitlement): array
    {
        if (! $entitlement->enabled) {
            return ['enabled' => false, 'allowance' => null, 'weight' => null, 'overage' => 'block'];
        }

        return [
            'enabled' => true,
            'allowance' => $entitlement->allowance,
            'weight' => $entitlement->weight,
            'overage' => $entitlement->overage,
        ];
    }

    /**
     * `OrganizationController::present()`.
     *
     * @return array<string, mixed>
     */
    private function presentOrganization(string $org): array
    {
        $attributes = $this->organizations[$org] ?? [];

        return [
            'id' => $org,
            'external_ref' => $attributes['external_ref'] ?? null,
            'name' => $attributes['name'] ?? null,
            'billing_email' => $attributes['billing_email'] ?? null,
            'billing_address_line1' => $attributes['billing_address_line1'] ?? null,
            'billing_address_line2' => $attributes['billing_address_line2'] ?? null,
            'billing_postal_code' => $attributes['billing_postal_code'] ?? null,
            'billing_city' => $attributes['billing_city'] ?? null,
            'billing_subdivision' => $attributes['billing_subdivision'] ?? null,
            'billing_country' => $attributes['billing_country'] ?? null,
            'billing_currency' => $attributes['billing_currency'] ?? null,
            'locale' => $attributes['locale'] ?? null,
            'purchaser_type' => $attributes['purchaser_type'] ?? null,
            'ean_number' => $attributes['ean_number'] ?? null,
            'order_reference' => $attributes['order_reference'] ?? null,
            'revenue_class' => $attributes['revenue_class'] ?? 'customer',
            'tax_id' => $attributes['tax_id'] ?? null,
            'tax_id_validated' => isset($attributes['tax_id']) ? false : null,
            'account' => 'owned',
        ];
    }

    /** The server's rule: 13 digits (spaces and dashes ignored) with a valid GS1 check digit. */
    private static function validEan(string $value): bool
    {
        $digits = preg_replace('/[\s\-]/', '', $value) ?? '';

        if (preg_match('/^\d{13}$/', $digits) !== 1) {
            return false;
        }

        $sum = 0;

        foreach (str_split(substr($digits, 0, 12)) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return (int) $digits[12] === (10 - $sum % 10) % 10;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentPaymentMethod(PaymentMethod $method): array
    {
        return [
            'id' => $method->id,
            'brand' => $method->brand,
            'last4' => $method->last4,
            'exp_month' => $method->expMonth,
            'exp_year' => $method->expYear,
            'is_default' => $method->isDefault,
        ];
    }

    /**
     * `CursorPage::envelope()` — every list endpoint pages. The fake always returns one page.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function page(array $items): array
    {
        return ['data' => $items, 'has_more' => false, 'next_cursor' => null];
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function string(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /** ISO-8601, as the server's `toIso8601String()` writes it. */
    private function date(?DateTimeInterface $date): ?string
    {
        return $date?->format(DateTimeInterface::ATOM);
    }
}
