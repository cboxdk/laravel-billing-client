<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Http;

use Cbox\Billing\Client\Contracts\AppListTransport;
use Cbox\Billing\Client\Contracts\BearerToken;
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
use Cbox\Billing\Client\ValueObjects\AppStoreSubscription;
use Cbox\Billing\Client\ValueObjects\BillingPeriod;
use Cbox\Billing\Client\ValueObjects\CancelPreview;
use Cbox\Billing\Client\ValueObjects\ChangePreview;
use Cbox\Billing\Client\ValueObjects\CheckoutSession;
use Cbox\Billing\Client\ValueObjects\Enrollment;
use Cbox\Billing\Client\ValueObjects\Entitlement;
use Cbox\Billing\Client\ValueObjects\Invoice;
use Cbox\Billing\Client\ValueObjects\InvoiceRefundResult;
use Cbox\Billing\Client\ValueObjects\IssuedInvoice;
use Cbox\Billing\Client\ValueObjects\IssuedInvoiceLine;
use Cbox\Billing\Client\ValueObjects\LimitIncrease;
use Cbox\Billing\Client\ValueObjects\LimitIncreaseInput;
use Cbox\Billing\Client\ValueObjects\LimitIncreasePage;
use Cbox\Billing\Client\ValueObjects\MarketplaceApp;
use Cbox\Billing\Client\ValueObjects\MarketplacePayee;
use Cbox\Billing\Client\ValueObjects\MeterUsage;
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
use Cbox\Billing\Client\ValueObjects\PlanPrice;
use Cbox\Billing\Client\ValueObjects\PortalSession;
use Cbox\Billing\Client\ValueObjects\PreviewLine;
use Cbox\Billing\Client\ValueObjects\PurchasedSeats;
use Cbox\Billing\Client\ValueObjects\ResourceLimit;
use Cbox\Billing\Client\ValueObjects\SetupIntent;
use Cbox\Billing\Client\ValueObjects\Subscription;
use Cbox\Billing\Client\ValueObjects\SubscriptionChange;
use Cbox\Billing\Client\ValueObjects\SubscriptionDiscount;
use Cbox\Billing\Client\ValueObjects\SubscriptionInvoiceItem;
use Cbox\Billing\Client\ValueObjects\SubscriptionPage;
use Cbox\Billing\Client\ValueObjects\SubscriptionResult;
use Cbox\Billing\Client\ValueObjects\UsageEvent;
use Cbox\Billing\Client\ValueObjects\UsageEventReceipt;
use Cbox\Billing\Client\ValueObjects\UsageGroup;
use Cbox\Billing\Client\ValueObjects\UsagePrice;
use Cbox\Billing\Client\ValueObjects\UsageSummary;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;
use Throwable;

/**
 * The real {@see ManagementTransport}: it speaks the Cbox Billing management HTTP API
 * with a bearer token over Laravel's HTTP client. Like the enforcement transport it is
 * deny-by-default about responses — any non-2xx status, connection error, or malformed
 * body raises a {@see TransportException} rather than fabricating a success: a
 * {@see BillingRefused} when billing said no (a 4xx other than 408/429), a
 * {@see BillingUnavailable} when it could not answer. The one exception is the 404
 * {@see Subscription()} gets for an organization with no subscription, which is null. Every
 * value pulled off the wire is validated and cast explicitly; a missing or wrong-typed
 * required field is a malformed response, not a silent default.
 */
class HttpManagementTransport implements AppListTransport, BundleTransport, CouponCheckoutTransport, EnrollmentTransport, HostedSessionTransport, IdempotentSessionTransport, IdempotentSubscriptionTransport, IntervalTransport, InvoiceTransport, ManagementTransport, MarketplaceTransport, OneOffCheckoutTransport, OneOffQuoteTransport, OrganizationProfileTransport, OrganizationReadTransport, PlanChangeSessionTransport, PortalSectionTransport, ReferencedSubscriptionTransport, ResourceLimitTransport, SeatTransport, SubscribeOptionsTransport, SubscriptionTransport, TaxedPlanTransport, UsageEventTransport
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $baseUrl,
        private readonly string|BearerToken $token,
        private readonly int $timeout = 5,
        private readonly int $connectTimeout = 2,
    ) {}

    public function plans(?string $currency = null): array
    {
        return $this->plansFor($currency);
    }

    public function plansFor(?string $currency = null, ?string $org = null, ?string $country = null): array
    {
        $params = array_filter([
            'currency' => $currency !== null && $currency !== '' ? strtoupper($currency) : null,
            'org' => $org !== null && $org !== '' ? $org : null,
            'country' => $country !== null && $country !== '' ? strtoupper($country) : null,
        ], static fn (?string $value): bool => $value !== null);
        $query = $params === [] ? '' : '?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $body = $this->get('/plans'.$query);

        $rawPlans = $body['plans'] ?? $body['data'] ?? null;

        if (! is_array($rawPlans)) {
            throw TransportException::malformed('/plans', 'missing plans array');
        }

        $plans = [];

        foreach ($rawPlans as $raw) {
            if (! is_array($raw)) {
                throw TransportException::malformed('/plans', 'invalid plan row');
            }
            $plans[] = $this->toPlan($raw);
        }

        return $plans;
    }

    /**
     * The server answers 404 for an organization with no serving subscription
     * (`SubscriptionController::show`). That is the normal state of a brand-new
     * organization, so it reads as null. Throwing on it meant a new organization could not
     * even load the page it subscribes from. Every other refusal (401, 403) still throws,
     * and so does a 404 without the controller's `{error}` body: that is a route 404 from a
     * wrong base URL or an older server, not an answer.
     */
    public function subscription(string $org): ?Subscription
    {
        try {
            $body = $this->get('/subscriptions/'.rawurlencode($org));
        } catch (BillingRefused $e) {
            if ($e->status === 404 && $this->isControllerNotFound($e->body)) {
                return null;
            }

            throw $e;
        }

        $raw = $body['subscription'] ?? $body;

        if (! is_array($raw) || ! is_string($raw['plan'] ?? null)) {
            return null;
        }

        return $this->toSubscription($raw, '/subscriptions/{org}');
    }

    public function ensureOrganization(string $org, array $attributes): void
    {
        $this->putDiscardingBody('/organizations/'.rawurlencode($org), $attributes);
    }

    public function upsertOrganization(string $org, array $attributes): OrganizationProfile
    {
        $path = '/organizations/'.rawurlencode($org);

        try {
            $response = $this->request()->put($this->url($path), $attributes);
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }

        return $this->profileFrom($response->json(), $path);
    }

    public function organizationProfile(string $org): OrganizationProfile
    {
        $path = '/organizations/'.rawurlencode($org);

        return $this->profileFrom($this->get($path), $path);
    }

    /** The `organization` of an upsert's or a read's answer. */
    private function profileFrom(mixed $body, string $path): OrganizationProfile
    {
        $raw = is_array($body) ? ($body['organization'] ?? null) : null;

        if (! is_array($raw)) {
            throw TransportException::malformed($path, 'missing organization object');
        }

        $text = static fn (string $key): ?string => is_string($raw[$key] ?? null) && $raw[$key] !== '' ? $raw[$key] : null;
        $validated = $raw['tax_id_validated'] ?? null;

        return new OrganizationProfile(
            id: $this->idField($raw, 'id', $path),
            externalRef: $text('external_ref'),
            name: $this->stringOr($raw, 'name', ''),
            billingEmail: $text('billing_email'),
            billingPhone: $text('billing_phone'),
            addressLine1: $text('billing_address_line1'),
            addressLine2: $text('billing_address_line2'),
            postalCode: $text('billing_postal_code'),
            city: $text('billing_city'),
            subdivision: $text('billing_subdivision'),
            country: $text('billing_country'),
            currency: $text('billing_currency'),
            locale: $text('locale'),
            purchaserType: $text('purchaser_type'),
            eanNumber: $text('ean_number'),
            orderReference: $text('order_reference'),
            taxId: $text('tax_id'),
            taxIdValidated: is_bool($validated) ? $validated : null,
            taxIdSupported: array_key_exists('tax_id', $raw),
            shared: ($raw['account'] ?? null) === 'shared',
        );
    }

    public function enroll(string $service, string $org, string $subject, string $name, string $email): Enrollment
    {
        $path = '/access/services/'.rawurlencode($service).'/enroll';
        $body = $this->post($path, ['subject' => $subject, 'organization' => $org, 'organization_name' => $name, 'email' => $email]);

        if (! is_bool($body['enrolled'] ?? null) || ! is_string($body['reason'] ?? null)) {
            throw TransportException::malformed($path, 'missing boolean [enrolled] or string [reason]');
        }

        return new Enrollment($body['enrolled'], $body['reason']);
    }

    public function leave(string $service, string $org, string $subject): bool
    {
        $path = '/access/services/'.rawurlencode($service).'/leave';
        $body = $this->post($path, ['subject' => $subject, 'organization' => $org]);

        if (! is_bool($body['left'] ?? null)) {
            throw TransportException::malformed($path, 'missing boolean [left]');
        }

        return $body['left'];
    }

    public function subscribe(string $org, string $plan, ?string $idempotencyKey = null): SubscriptionResult
    {
        return $this->subscribeWith($org, $plan, null, null, $idempotencyKey);
    }

    public function subscribeWith(string $org, string $plan, ?string $reference, ?DateTimeInterface $billingAnchorDate, ?string $idempotencyKey = null): SubscriptionResult
    {
        return $this->openSubscription($org, $plan, $reference, $billingAnchorDate, $idempotencyKey, null);
    }

    public function subscribeAtInterval(string $org, string $plan, string $interval, ?string $reference = null, ?DateTimeInterface $billingAnchorDate = null, ?string $idempotencyKey = null): SubscriptionResult
    {
        return $this->openSubscription($org, $plan, $reference, $billingAnchorDate, $idempotencyKey, self::interval($interval));
    }

    /** A non-empty interval, such as `month` or `year`. */
    private static function interval(string $interval): string
    {
        if (trim($interval) === '') {
            throw new InvalidArgumentException('An interval such as month or year is required.');
        }

        return trim($interval);
    }

    private function openSubscription(string $org, string $plan, ?string $reference, ?DateTimeInterface $billingAnchorDate, ?string $idempotencyKey, ?string $interval): SubscriptionResult
    {
        if ($idempotencyKey !== null && ($idempotencyKey === '' || strlen($idempotencyKey) > 190)) {
            throw new InvalidArgumentException('Idempotency key must contain 1–190 bytes.');
        }

        // Only what was asked for is sent, so a plain subscribe sends what it always has.
        $payload = ['org' => $org, 'plan' => $plan]
            + ($reference === null ? [] : ['reference' => $reference])
            + ($billingAnchorDate === null ? [] : ['billing_anchor_date' => DateTimeImmutable::createFromInterface($billingAnchorDate)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d')])
            + ($interval === null ? [] : ['interval' => $interval]);

        $body = $this->postWithHeaders('/subscriptions', $payload, $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey]);

        $rawSubscription = $body['subscription'] ?? null;

        if (! is_array($rawSubscription)) {
            throw TransportException::malformed('/subscriptions', 'missing subscription object');
        }

        $rawIntent = $body['payment_intent'] ?? null;

        return new SubscriptionResult(
            $this->toSubscription($rawSubscription, '/subscriptions'),
            is_array($rawIntent) ? $this->toPaymentIntent($rawIntent) : null,
            SubscriptionPayload::chargedInvoice($body['invoice'] ?? null, '/subscriptions'),
        );
    }

    public function previewChange(string $org, string $plan): ChangePreview
    {
        $path = '/subscriptions/'.rawurlencode($org).'/preview';

        return $this->toChangePreview($this->post($path, ['plan' => $plan]), $path);
    }

    /**
     * Map the server's change-preview envelope.
     *
     * ONE mapper for both `/preview` and `/change`, because the server returns the identical
     * envelope from both — `presentPreview()` builds it in a single place. Two hand-written copies
     * are how `/change` came to read a `subscription` key the server never sends.
     *
     * @param  array<array-key, mixed>  $body
     */
    private function toChangePreview(array $body, string $path): ChangePreview
    {
        $rawLines = $body['lines'] ?? [];
        $lines = [];

        if (is_array($rawLines)) {
            foreach ($rawLines as $line) {
                if (is_array($line)) {
                    // The server emits `minor` on a proration line, not `amount_minor`. Reading the
                    // wrong key threw whenever a change actually prorated — i.e. every mid-cycle
                    // change, which is the case these methods exist for.
                    $lines[] = new PreviewLine(
                        $this->stringOr($line, 'description', ''),
                        $this->intField($line, 'minor', $path),
                    );
                }
            }
        }

        return new ChangePreview(
            $this->intField($body, 'due_now_minor', $path),
            $this->intField($body, 'credit_minor', $path),
            $this->intField($body, 'new_recurring_minor', $path),
            $this->date($body['effective_at'] ?? null),
            $lines,
            $this->toDiscount($body['discount'] ?? null, $path),
            BundlePayload::consequences($body['consequences'] ?? null, $path),
            TaxPayload::int($body['due_now_net_minor'] ?? null),
            TaxPayload::int($body['due_now_tax_minor'] ?? null),
            TaxPayload::priceTax($body['due_now_tax'] ?? null),
            TaxPayload::priceTax($body['new_recurring_tax'] ?? null),
            SubscriptionPayload::chargedInvoice($body['invoice'] ?? null, $path),
        );
    }

    /**
     * `POST /subscriptions/{org}/change` answers with a PREVIEW envelope — `{scheduled, due_now,
     * credit, new_recurring, effective_at, lines}` — not a subscription object. This method
     * required `$body['subscription']` and therefore threw on EVERY call, against every version of
     * the server. It now returns the change preview the endpoint actually produces.
     */
    public function changePlan(string $org, string $plan, ?string $idempotencyKey = null): ChangePreview
    {
        return $this->change($org, ['plan' => $plan], $idempotencyKey);
    }

    public function changePlanAtInterval(string $org, string $plan, string $interval, ?string $idempotencyKey = null): ChangePreview
    {
        if ($idempotencyKey !== null && ($idempotencyKey === '' || strlen($idempotencyKey) > 190)) {
            throw new InvalidArgumentException('Idempotency key must contain 1–190 bytes.');
        }

        return $this->change($org, ['plan' => $plan, 'interval' => self::interval($interval)], $idempotencyKey);
    }

    /** @param  array<string, string>  $payload */
    private function change(string $org, array $payload, ?string $idempotencyKey): ChangePreview
    {
        $path = '/subscriptions/'.rawurlencode($org).'/change';

        return $this->toChangePreview($this->postWithHeaders($path, $payload, $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey]), $path);
    }

    /**
     * `POST /subscriptions/{org}/cancel` answers with the subscription UNWRAPPED. Requiring a
     * `subscription` envelope made this throw on every call.
     */
    public function cancel(string $org, bool $atPeriodEnd, ?string $idempotencyKey = null): Subscription
    {
        $path = '/subscriptions/'.rawurlencode($org).'/cancel';

        return $this->toSubscription($this->postWithHeaders($path, ['at_period_end' => $atPeriodEnd], $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey]), $path);
    }

    /**
     * `GET /v1/subscriptions?updated_since=&cursor=&limit=` answers the cursor envelope every
     * list endpoint uses: `{data, has_more, next_cursor}`.
     */
    public function subscriptions(?DateTimeInterface $updatedSince = null, ?string $cursor = null, ?int $limit = null): SubscriptionPage
    {
        $path = '/subscriptions';
        $query = array_filter([
            'updated_since' => $updatedSince?->format(DateTimeInterface::ATOM),
            'cursor' => $cursor,
            'limit' => $limit,
        ], static fn (string|int|null $value): bool => $value !== null && $value !== '');

        $body = $this->get($query === [] ? $path : $path.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        $rawRows = $body['data'] ?? null;

        if (! is_array($rawRows)) {
            throw TransportException::malformed($path, 'missing data array');
        }

        $rows = [];

        foreach ($rawRows as $raw) {
            if (is_array($raw)) {
                $rows[] = $this->toSubscriptionChange($raw, $path);
            }
        }

        $next = $body['next_cursor'] ?? null;

        return new SubscriptionPage(
            $rows,
            ($body['has_more'] ?? false) === true,
            is_string($next) && $next !== '' ? $next : null,
        );
    }

    /**
     * `POST /subscriptions/{org}/reactivate` answers with the subscription unwrapped, like
     * `/cancel`. No body is sent.
     */
    public function reactivate(string $org, ?string $idempotencyKey = null): Subscription
    {
        $path = '/subscriptions/'.rawurlencode($org).'/reactivate';

        return $this->toSubscription($this->postWithHeaders($path, [], $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey]), $path);
    }

    public function referencedSubscription(string $org, string $reference): ?Subscription
    {
        $path = '/subscriptions/'.rawurlencode($org);

        try {
            $body = $this->get($path, ['reference' => $reference]);
        } catch (BillingRefused $e) {
            if ($e->status === 404 && $this->isControllerNotFound($e->body)) {
                return null;
            }

            throw $e;
        }

        $raw = $body['subscription'] ?? $body;

        if (! is_array($raw) || ! is_string($raw['plan'] ?? null)) {
            return null;
        }

        return $this->toSubscription($raw, '/subscriptions/{org}');
    }

    public function changeReferencedPlan(string $org, string $reference, string $plan, ?string $idempotencyKey = null): ChangePreview
    {
        $path = '/subscriptions/'.rawurlencode($org).'/change';

        return $this->toChangePreview($this->postWithHeaders($path, ['plan' => $plan, 'reference' => $reference], $this->idempotency($idempotencyKey)), $path);
    }

    public function cancelReferenced(string $org, string $reference, bool $atPeriodEnd, ?string $idempotencyKey = null): Subscription
    {
        $path = '/subscriptions/'.rawurlencode($org).'/cancel';

        return $this->toSubscription($this->postWithHeaders($path, ['at_period_end' => $atPeriodEnd, 'reference' => $reference], $this->idempotency($idempotencyKey)), $path);
    }

    /** @param list<UsageEvent> $events */
    public function ingestReferencedUsageEvents(string $org, string $reference, array $events): UsageEventReceipt
    {
        UsageEvent::validateBatch($org, $events);
        $body = $this->post('/events', ['org' => $org, 'reference' => $reference,
            'events' => array_map(static fn (UsageEvent $event): array => $event->toArray(), $events)]);

        return UsageEventReceipt::fromResponse($body, $events);
    }

    /**
     * `POST /v1/subscriptions/{org}/invoice-items`: 201 `{item}`, or 202 `{status: pending_approval,
     * approval}` when Billing holds it for an approval.
     */
    public function addInvoiceItem(string $org, string $description, int $amountMinor, string $reason, string $idempotencyKey, ?string $reference = null): SubscriptionInvoiceItem
    {
        $path = '/subscriptions/'.rawurlencode($org).'/invoice-items';
        $payload = ['description' => $description, 'amount_minor' => $amountMinor, 'reason' => $reason]
            + ($reference === null ? [] : ['reference' => $reference]);

        return SubscriptionInvoiceItem::fromResponse($this->postWithHeaders($path, $payload, $this->idempotency($idempotencyKey)), $path);
    }

    /** Billing prohibits `description` and `amount_minor` beside `app_plan`: the plan prices the line. */
    public function chargeAppPlan(string $org, string $appKey, string $planKey, string $idempotencyKey, ?string $reference = null): SubscriptionInvoiceItem
    {
        $path = '/subscriptions/'.rawurlencode($org).'/invoice-items';
        $payload = ['app_plan' => $appKey.'/'.$planKey] + ($reference === null ? [] : ['reference' => $reference]);

        return SubscriptionInvoiceItem::fromResponse($this->postWithHeaders($path, $payload, $this->idempotency($idempotencyKey)), $path);
    }

    /** 201 for a new app, 200 otherwise; both with `price_changes`. */
    public function putMarketplaceApp(string $appKey, array $app): MarketplaceApp
    {
        $path = '/marketplace/apps/'.rawurlencode($appKey);

        try {
            $response = $this->request()->put($this->url($path), $app);
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }

        return MarketplaceApp::fromResponse($this->decode($response->json(), $path), $path, $response->status() === 201);
    }

    public function marketplaceApp(string $appKey): MarketplaceApp
    {
        $path = '/marketplace/apps/'.rawurlencode($appKey);

        return MarketplaceApp::fromResponse($this->get($path), $path);
    }

    public function putPayee(string $org, array $attributes): MarketplacePayee
    {
        $path = '/marketplace/payees/'.rawurlencode($org);

        return MarketplacePayee::fromResponse($this->put($path, $attributes), $path);
    }

    /**
     * A 404 with the controller's `{error}` body is "no payee yet"; a route 404 still throws, and so
     * does `marketplace_disabled`, Billing's answer while its marketplace is switched off.
     */
    public function payee(string $org): ?MarketplacePayee
    {
        $path = '/marketplace/payees/'.rawurlencode($org);

        try {
            return MarketplacePayee::fromResponse($this->get($path), $path);
        } catch (BillingRefused $e) {
            if ($e->status === 404 && $this->isControllerNotFound($e->body) && $e->errorCode() !== 'marketplace_disabled') {
                return null;
            }

            throw $e;
        }
    }

    public function payeeOnboardingLink(string $org, string $returnUrl, string $refreshUrl): PayeeOnboardingLink
    {
        $path = '/marketplace/payees/'.rawurlencode($org).'/onboarding-link';
        $body = $this->post($path, ['return_url' => $returnUrl, 'refresh_url' => $refreshUrl]);
        $raw = is_array($body['link'] ?? null) ? $body['link'] : $body;

        return new PayeeOnboardingLink($this->stringField($raw, 'url', $path), $this->date($raw['expires_at'] ?? null));
    }

    public function payeeStatement(string $org, string $period): PayeeStatement
    {
        $path = '/marketplace/payees/'.rawurlencode($org).'/statements';

        return PayeeStatement::fromResponse($this->get($path, ['period' => $period]), $path);
    }

    public function payeeStatementPdf(string $org, string $period): string
    {
        $path = '/marketplace/payees/'.rawurlencode($org).'/statements/'.rawurlencode($period).'/pdf';

        try {
            $response = $this->request()->accept('application/pdf')->get($this->url($path));
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }

        if (! str_contains(strtolower($response->header('Content-Type')), 'application/pdf')) {
            throw TransportException::malformed($path, 'expected application/pdf');
        }

        return $response->body();
    }

    /** `GET /v1/organizations/{org}/apps?locale=`: the app switcher's list. */
    public function apps(string $org, ?string $locale = null): OrganizationApps
    {
        $query = $locale !== null && $locale !== '' ? ['locale' => $locale] : [];

        return OrganizationApps::fromArray($this->get('/organizations/'.rawurlencode($org).'/apps', $query));
    }

    /**
     * `GET /v1/organizations/{org}/bundles?product=&locale=`: the bundle benefits and offers.
     */
    public function bundles(string $org, ?string $product = null, ?string $locale = null): OrganizationBundles
    {
        $path = '/organizations/'.rawurlencode($org).'/bundles';
        $query = array_filter(['product' => $product, 'locale' => $locale], static fn (?string $value): bool => $value !== null && $value !== '');

        return BundlePayload::organizationBundles(
            $this->get($query === [] ? $path : $path.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986)),
            $path,
        );
    }

    /**
     * `POST /v1/subscriptions/{org}/cancel/preview`: changes nothing.
     */
    public function previewCancel(string $org, bool $atPeriodEnd = true, ?string $locale = null): CancelPreview
    {
        $path = '/subscriptions/'.rawurlencode($org).'/cancel/preview';
        $payload = ['mode' => $atPeriodEnd ? 'period_end' : 'immediate'];

        if ($locale !== null && $locale !== '') {
            $payload['locale'] = $locale;
        }

        return BundlePayload::cancelPreview($this->post($path, $payload), $path);
    }

    /** @param list<UsageEvent> $events */
    public function ingestUsageEvents(string $org, array $events): UsageEventReceipt
    {
        UsageEvent::validateBatch($org, $events);
        $body = $this->post('/events', ['org' => $org,
            'events' => array_map(static fn (UsageEvent $event): array => $event->toArray(), $events)]);

        return UsageEventReceipt::fromResponse($body, $events);
    }

    /** @return array<string, ResourceLimit> */
    public function resourceLimits(string $org, ?string $product = null): array
    {
        $path = $this->resourcePath($org, 'limits', $product);

        return ResourceLimitPayload::limits($this->get($path), $path);
    }

    public function limitIncreaseRequests(string $org, int $page = 1, ?string $product = null): LimitIncreasePage
    {
        if ($page < 1) {
            throw new InvalidArgumentException('The page must be positive.');
        }
        $path = $this->resourcePath($org, 'limit-increase-requests', $product, $page);

        $result = ResourceLimitPayload::page($this->get($path), $path);
        if ($result->currentPage !== $page) {
            throw TransportException::malformed($path, 'response page does not match the request');
        }

        return $result;
    }

    public function requestLimitIncrease(string $org, LimitIncreaseInput $request, ?string $product = null): LimitIncrease
    {
        $path = $this->resourcePath($org, 'limit-increase-requests', $product);
        $receipt = ResourceLimitPayload::request($this->post($path, $request->toArray()), $path);
        if ($receipt->requestKey !== $request->requestKey || $receipt->feature !== $request->feature || $receipt->requestedLimit !== $request->requestedLimit || $receipt->reason !== $request->reason) {
            throw TransportException::malformed($path, 'receipt does not match the submitted request');
        }

        return $receipt;
    }

    public function cancelLimitIncrease(string $org, string $requestId, ?string $product = null): LimitIncrease
    {
        if (trim($requestId) === '') {
            throw new InvalidArgumentException('The request id must not be empty.');
        }
        $path = $this->resourcePath($org, 'limit-increase-requests/'.rawurlencode($requestId).'/cancel', $product);
        $receipt = ResourceLimitPayload::request($this->post($path, []), $path);
        if ($receipt->id !== $requestId || $receipt->status !== 'cancelled') {
            throw TransportException::malformed($path, 'cancellation does not match the request');
        }

        return $receipt;
    }

    private function resourcePath(string $org, string $suffix, ?string $product, ?int $page = null): string
    {
        if (trim($org) === '' || ($product !== null && trim($product) === '')) {
            throw new InvalidArgumentException('Organization and any supplied product must be non-empty.');
        }
        $query = http_build_query(array_filter(['product' => $product, 'page' => $page], static fn ($value) => $value !== null), '', '&', PHP_QUERY_RFC3986);

        return '/organizations/'.rawurlencode($org).'/'.$suffix.($query === '' ? '' : '?'.$query);
    }

    public function usage(string $org): UsageSummary
    {
        $path = '/usage/'.rawurlencode($org);
        $body = $this->get($path);

        $rawMeters = $body['meters'] ?? null;
        $meters = [];

        if (is_array($rawMeters)) {
            foreach ($rawMeters as $meter => $definition) {
                if (is_string($meter) && is_array($definition)) {
                    // `allowance` is legitimately null for an unlimited meter — required-int
                    // parsing rejected it and took the whole usage view down with it.
                    $meters[$meter] = new MeterUsage(
                        $this->intField($definition, 'used', $path),
                        ($definition['allowance'] ?? null) === null ? null : $this->intField($definition, 'allowance', $path),
                        $this->intOr($definition, 'overage', 0),
                        $this->usageGroups($definition['breakdown'] ?? null, $path),
                    );
                }
            }
        }

        $rawPeriod = $body['period'] ?? null;
        $period = is_array($rawPeriod)
            ? new BillingPeriod($this->date($rawPeriod['start'] ?? null), $this->date($rawPeriod['end'] ?? null))
            : new BillingPeriod;

        return new UsageSummary($meters, $period);
    }

    /** @return list<UsageGroup>|null */
    private function usageGroups(mixed $raw, string $path): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw TransportException::malformed($path, 'invalid usage breakdown');
        }
        $groups = [];
        foreach ($raw as $row) {
            if (! is_array($row) || ! is_int($row['used'] ?? null) || $row['used'] < 0
                || ! is_array($row['dimensions'] ?? null)) {
                throw TransportException::malformed($path, 'invalid usage group');
            }
            $dimensions = [];
            foreach ($row['dimensions'] as $key => $value) {
                if (! is_string($key) || $key === '' || (! is_string($value) && $value !== null)) {
                    throw TransportException::malformed($path, 'invalid usage dimension');
                }
                $dimensions[$key] = $value;
            }
            $groups[] = new UsageGroup($dimensions, $row['used']);
        }

        return $groups;
    }

    public function invoices(string $org): array
    {
        $path = '/invoices/'.rawurlencode($org);
        $rawInvoices = $this->allPages($path, 'invoices');

        $invoices = [];

        foreach ($rawInvoices as $raw) {
            if (is_array($raw)) {
                $invoices[] = new Invoice(
                    $this->stringField($raw, 'number', $path),
                    $this->date($raw['date'] ?? null),
                    $this->intField($raw, 'amount_minor', $path),
                    $this->stringOr($raw, 'currency', ''),
                    $this->stringOr($raw, 'status', 'open'),
                    TaxPayload::int($raw['subtotal_minor'] ?? null),
                    TaxPayload::int($raw['tax_minor'] ?? null),
                    WireId::from($raw['id'] ?? null) ?? '',
                );
            }
        }

        return $invoices;
    }

    public function createInvoice(string $org, NewInvoice $invoice, string $idempotencyKey): IssuedInvoice
    {
        $path = '/invoices/'.rawurlencode($org);

        return $this->toIssuedInvoice(
            $this->postWithHeaders($path, $invoice->toArray(), ['Idempotency-Key' => $idempotencyKey]),
            $path,
        );
    }

    public function invoice(string $org, string $number): IssuedInvoice
    {
        $path = '/invoices/'.rawurlencode($org).'/'.rawurlencode($number);

        return $this->toIssuedInvoice($this->get($path), $path);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function toIssuedInvoice(array $body, string $path): IssuedInvoice
    {
        $raw = is_array($body['data'] ?? null) ? $body['data'] : $body;

        $lines = [];

        foreach (is_array($raw['lines'] ?? null) ? $raw['lines'] : [] as $line) {
            if (! is_array($line)) {
                continue;
            }

            $lines[] = new IssuedInvoiceLine(
                $this->stringOr($line, 'description', ''),
                $this->quantity($line['quantity'] ?? null, $path),
                $this->nullableString($line, 'unit'),
                $this->intField($line, 'unit_amount_minor', $path),
                $this->intOr($line, 'net_minor', 0),
                $this->intOr($line, 'tax_minor', 0),
                $this->intOr($line, 'amount_minor', 0),
            );
        }

        $metadata = [];

        foreach (is_array($raw['metadata'] ?? null) ? $raw['metadata'] : [] as $key => $value) {
            if (is_string($value)) {
                $metadata[(string) $key] = $value;
            }
        }

        $appendix = null;

        if (is_array($raw['appendix'] ?? null)) {
            /** @var array<string, mixed> $appendix */
            $appendix = $raw['appendix'];
        }

        return new IssuedInvoice(
            $this->stringField($raw, 'number', $path),
            $this->date($raw['date'] ?? null),
            $this->intField($raw, 'amount_minor', $path),
            $this->stringOr($raw, 'currency', ''),
            $this->stringOr($raw, 'status', 'open'),
            TaxPayload::int($raw['subtotal_minor'] ?? null),
            TaxPayload::int($raw['tax_minor'] ?? null),
            $this->idField($raw, 'id', $path),
            $lines,
            $appendix,
            $metadata,
            $this->nullableString($raw, 'pdf_url'),
            $this->stringOr($raw, 'environment', 'live'),
        );
    }

    /** A quantity travels as the decimal string the server validates; a bare number is normalised, never parsed into a float. */
    private function quantity(mixed $value, string $path): string
    {
        if (is_string($value) && is_numeric($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        throw TransportException::malformed($path, 'missing decimal field [quantity]');
    }

    public function createOneOffQuote(string $org, string $reference, string $product, string $idempotencyKey, ?string $currency = null, int $quantity = 1): OneOffQuote
    {
        $path = '/one-off-quotes';
        $payload = ['org' => $org, 'reference' => $reference, 'product' => $product, 'quantity' => $quantity];
        if ($currency !== null) {
            $payload['currency'] = $currency;
        }

        return $this->toOneOffQuote($this->postWithHeaders($path, $payload, ['Idempotency-Key' => $idempotencyKey]), $path);
    }

    public function oneOffQuote(string $org, string $id): OneOffQuote
    {
        $path = '/one-off-quotes/'.rawurlencode($id);

        return $this->toOneOffQuote($this->get($path.'?'.http_build_query(['org' => $org])), $path);
    }

    public function oneOffQuoteByReference(string $org, string $reference): OneOffQuote
    {
        $path = '/one-off-quotes/by-reference';

        return $this->toOneOffQuote($this->get($path.'?'.http_build_query(['org' => $org, 'reference' => $reference])), $path);
    }

    public function acceptOneOffQuote(string $org, string $id, string $idempotencyKey): OneOffQuote
    {
        $path = '/one-off-quotes/'.rawurlencode($id).'/accept';

        return $this->toOneOffQuote($this->postWithHeaders($path, ['org' => $org], ['Idempotency-Key' => $idempotencyKey]), $path);
    }

    public function reconcileOneOffQuote(string $org, string $id): OneOffQuote
    {
        $path = '/one-off-quotes/'.rawurlencode($id).'/reconcile';

        return $this->toOneOffQuote($this->post($path, ['org' => $org]), $path);
    }

    public function cancelOneOffQuote(string $org, string $id, string $idempotencyKey): OneOffQuote
    {
        $path = '/one-off-quotes/'.rawurlencode($id).'/cancel';

        return $this->toOneOffQuote($this->postWithHeaders($path, ['org' => $org], ['Idempotency-Key' => $idempotencyKey]), $path);
    }

    public function createOneOffQuotePaymentIntent(string $org, string $id): PaymentIntent
    {
        return $this->toPaymentIntent($this->post('/one-off-quotes/'.rawurlencode($id).'/payment-intent', ['org' => $org]));
    }

    public function refundInvoice(string $org, string $number, string $idempotencyKey, string $reason = 'requested', ?int $amountMinor = null): InvoiceRefundResult
    {
        $path = '/invoices/'.rawurlencode($org).'/'.rawurlencode($number).'/refunds';
        $payload = ['reason' => $reason];
        if ($amountMinor !== null) {
            $payload['amount_minor'] = $amountMinor;
        }
        $body = $this->postWithHeaders($path, $payload, ['Idempotency-Key' => $idempotencyKey]);
        $refund = $body['refund'] ?? null;

        return new InvoiceRefundResult($this->stringField($body, 'status', $path), is_array($refund) ? WireId::from($refund['id'] ?? null) : null, WireId::from($body['approval'] ?? null));
    }

    /** @param array<string, mixed> $body */
    private function toOneOffQuote(array $body, string $path): OneOffQuote
    {
        $expiresAt = $this->date($body['expires_at'] ?? null);
        if ($expiresAt === null) {
            throw TransportException::malformed($path, 'missing quote expiry');
        }

        return new OneOffQuote(
            $this->idField($body, 'id', $path), $this->idField($body, 'organization', $path),
            $this->stringField($body, 'reference', $path), $this->stringField($body, 'product', $path),
            $this->intField($body, 'quantity', $path), $this->stringField($body, 'currency', $path),
            $this->intField($body, 'net_minor', $path), $this->intField($body, 'tax_minor', $path),
            $this->intField($body, 'total_minor', $path), $this->stringField($body, 'price_version', $path),
            $expiresAt, $this->stringField($body, 'status', $path), WireId::from($body['invoice'] ?? null),
            $this->stringField($body, 'payment_status', $path),
        );
    }

    /** @param list<OneOffCheckoutItem> $items */
    public function createOneOffCheckoutSession(string $org, array $items, string $returnUrl, string $reference, string $idempotencyKey, ?string $currency = null): OneOffCheckoutSession
    {
        $path = '/checkout-sessions';
        $payload = ['org' => $org, 'items' => array_map(static fn (OneOffCheckoutItem $item): array => $item->toArray(), $items), 'return_url' => $returnUrl, 'reference' => $reference];
        if ($currency !== null) {
            $payload['currency'] = $currency;
        }
        $body = $this->postWithHeaders($path, $payload, ['Idempotency-Key' => $idempotencyKey]);

        $expiresAt = $this->date($body['expires_at'] ?? null);
        if ($expiresAt === null) {
            throw TransportException::malformed($path, 'missing checkout expiry');
        }

        return new OneOffCheckoutSession(
            url: array_key_exists('url', $body) ? $this->stringField($body, 'url', $path) : null,
            expiresAt: $expiresAt,
        );
    }

    public function createCheckoutSession(string $org, string $plan, string $returnUrl, ?string $currency = null, ?string $idempotencyKey = null, ?string $coupon = null, ?int $seats = null, ?string $cancelUrl = null): CheckoutSession
    {
        return $this->checkout($org, $plan, null, $returnUrl, $currency, $idempotencyKey, $coupon, $seats, $cancelUrl);
    }

    public function createCheckoutSessionAtInterval(string $org, string $plan, string $interval, string $returnUrl, ?string $currency = null, ?string $idempotencyKey = null, ?string $coupon = null, ?int $seats = null, ?string $cancelUrl = null): CheckoutSession
    {
        return $this->checkout($org, $plan, self::interval($interval), $returnUrl, $currency, $idempotencyKey, $coupon, $seats, $cancelUrl);
    }

    private function checkout(string $org, string $plan, ?string $interval, string $returnUrl, ?string $currency, ?string $idempotencyKey, ?string $coupon, ?int $seats, ?string $cancelUrl): CheckoutSession
    {
        $path = '/checkout-sessions';

        if ($seats !== null && $seats < 1) {
            throw new InvalidArgumentException('A checkout buys at least one seat.');
        }

        /** @var array<string, mixed> $payload */
        $payload = ['org' => $org, 'plan' => $plan, 'return_url' => $returnUrl];

        if ($currency !== null) {
            $payload['currency'] = $currency;
        }

        // Only sent when given, so a checkout without a code is the request it was before 0.6.3.
        if ($coupon !== null) {
            $payload['coupon'] = $coupon;
        }

        // Likewise since 0.7.1: the seats to buy and the page's way back to the app.
        if ($seats !== null) {
            $payload['seats'] = $seats;
        }

        if ($cancelUrl !== null) {
            $payload['cancel_url'] = $cancelUrl;
        }

        if ($interval !== null) {
            $payload['interval'] = $interval;
        }

        $body = $this->postWithHeaders($path, $payload, $this->sessionHeaders($idempotencyKey));
        $raw = is_array($body['checkout_session'] ?? null) ? $body['checkout_session'] : $body;

        return new CheckoutSession(
            url: $this->stringField($raw, 'url', $path),
            expiresAt: $this->date($raw['expires_at'] ?? null),
        );
    }

    public function createPortalSession(string $org, string $returnUrl, ?string $idempotencyKey = null, ?PortalSection $section = null, ?string $invoice = null, ?string $subscription = null, bool $allProducts = false): PortalSession
    {
        $path = '/portal-sessions';
        $payload = self::portalPayload($org, $returnUrl, $section, $invoice, $subscription);

        // Only sent when asked (0.7.1): without it Billing shows the session's product only.
        if ($allProducts) {
            $payload['all_products'] = true;
        }

        $body = $this->postWithHeaders($path, $payload, $this->sessionHeaders($idempotencyKey));
        $raw = is_array($body['portal_session'] ?? null) ? $body['portal_session'] : $body;

        return new PortalSession(url: $this->stringField($raw, 'url', $path));
    }

    public function openPlanChange(string $org, string $plan, string $returnUrl, ?int $seats = null, ?string $coupon = null, ?string $idempotencyKey = null): PortalSession
    {
        if (trim($plan) === '') {
            throw new InvalidArgumentException('A plan change needs the plan to change to.');
        }

        if ($seats !== null && $seats < 1) {
            throw new InvalidArgumentException('Seats must be at least 1.');
        }

        $path = '/portal-sessions';
        $payload = array_filter([
            'org' => $org,
            'return_url' => $returnUrl,
            'section' => PortalSection::Subscriptions->value,
            'plan' => $plan,
            'seats' => $seats,
            'coupon' => $coupon === null || trim($coupon) === '' ? null : trim($coupon),
        ], static fn (string|int|null $value): bool => $value !== null);

        $body = $this->postWithHeaders($path, $payload, $this->sessionHeaders($idempotencyKey));
        $raw = is_array($body['portal_session'] ?? null) ? $body['portal_session'] : $body;

        return new PortalSession(url: $this->stringField($raw, 'url', $path));
    }

    /**
     * The portal-session body: only the fields given. `invoice` and `subscription` name what a
     * {@see PortalSection::PendingPayment} session pays, and mean nothing to any other section.
     *
     * @return array<string, string>
     */
    private static function portalPayload(string $org, string $returnUrl, ?PortalSection $section, ?string $invoice, ?string $subscription): array
    {
        $pays = $section === PortalSection::PendingPayment;

        if ($pays && ($invoice ?? '') === '' && ($subscription ?? '') === '') {
            throw new InvalidArgumentException('A pending_payment portal session needs an invoice or a subscription.');
        }

        if (! $pays && ($invoice !== null || $subscription !== null)) {
            throw new InvalidArgumentException('An invoice or a subscription is only sent with the pending_payment section.');
        }

        return array_filter([
            'org' => $org,
            'return_url' => $returnUrl,
            'section' => $section?->value,
            'invoice' => $invoice,
            'subscription' => $subscription,
        ], static fn (?string $value): bool => $value !== null);
    }

    /** @return array<string,string> */
    private function sessionHeaders(?string $key): array
    {
        if ($key === null) {
            return [];
        }
        if ($key === '' || strlen($key) > 190 || preg_match('/[[:cntrl:]]/', $key)) {
            throw new InvalidArgumentException('Invalid session idempotency key.');
        }

        return ['Idempotency-Key' => $key];
    }

    public function createSetupIntent(string $org): SetupIntent
    {
        $path = '/setup-intents';
        $body = $this->post($path, ['org' => $org]);
        $raw = is_array($body['setup_intent'] ?? null) ? $body['setup_intent'] : $body;

        return new SetupIntent(
            gateway: $this->stringField($raw, 'gateway', $path),
            publishableKey: $this->stringField($raw, 'publishable_key', $path),
            clientSecret: $this->stringField($raw, 'client_secret', $path),
            status: $this->stringOr($raw, 'status', ''),
            reference: $this->stringOr($raw, 'reference', ''),
        );
    }

    public function createPaymentIntent(string $org, ?string $reference = null, ?int $amountMinor = null, ?string $currency = null): PaymentIntent
    {
        if ($reference === null && $amountMinor === null) {
            throw new InvalidArgumentException('createPaymentIntent requires either a reference or an amount.');
        }

        $path = '/payment-intents';

        /** @var array<string, mixed> $payload */
        $payload = ['org' => $org];

        // The server validates `invoice` and `amount`, not `reference` and `amount_minor` —
        // posting the old names failed validation with a 422 on every call.
        if ($reference !== null) {
            $payload['invoice'] = $reference;
        }

        if ($amountMinor !== null) {
            $payload['amount'] = $amountMinor;
        }

        if ($currency !== null) {
            $payload['currency'] = $currency;
        }

        $body = $this->post($path, $payload);
        $raw = is_array($body['payment_intent'] ?? null) ? $body['payment_intent'] : $body;

        return new PaymentIntent(
            gateway: $this->stringField($raw, 'gateway', $path),
            publishableKey: $this->stringField($raw, 'publishable_key', $path),
            clientSecret: $this->stringField($raw, 'client_secret', $path),
            status: $this->stringOr($raw, 'status', ''),
            reference: $this->stringOr($raw, 'reference', ''),
        );
    }

    public function paymentMethods(string $org): array
    {
        $path = '/payment-methods/'.rawurlencode($org);
        $rawMethods = $this->allPages($path, 'payment_methods');

        $methods = [];

        foreach ($rawMethods as $raw) {
            if (is_array($raw)) {
                $methods[] = new PaymentMethod(
                    id: $this->idField($raw, 'id', $path),
                    brand: $this->stringOr($raw, 'brand', ''),
                    last4: $this->stringOr($raw, 'last4', ''),
                    expMonth: $this->intOr($raw, 'exp_month', 0),
                    expYear: $this->intOr($raw, 'exp_year', 0),
                    isDefault: (bool) ($raw['is_default'] ?? false),
                );
            }
        }

        return $methods;
    }

    public function setDefaultPaymentMethod(string $org, string $id): void
    {
        $this->postDiscardingBody(
            '/payment-methods/'.rawurlencode($org).'/default',
            // The server validates `id`; `payment_method` was rejected with a 422 every time.
            ['id' => $id],
        );
    }

    public function removePaymentMethod(string $org, string $id): void
    {
        $this->deleteDiscardingBody(
            '/payment-methods/'.rawurlencode($org).'/'.rawurlencode($id),
        );
    }

    /**
     * @param  array<array-key, mixed>  $raw
     */
    private function toPlan(array $raw): Plan
    {
        $rawEntitlements = $raw['entitlements'] ?? null;
        $entitlements = [];

        if (is_array($rawEntitlements)) {
            foreach ($rawEntitlements as $key => $definition) {
                if (! is_array($definition)) {
                    continue;
                }

                // Entitlements may arrive keyed by meter or as a list with a `meter` field.
                $meter = is_string($key) ? $key : ($definition['meter'] ?? null);

                if (! is_string($meter) || $meter === '') {
                    continue;
                }

                $entitlements[] = new Entitlement(
                    meter: $meter,
                    enabled: (bool) ($definition['enabled'] ?? true),
                    allowance: ($definition['allowance'] ?? null) === null ? null : $this->toInt($definition['allowance']),
                    weight: $this->toFloat($definition['weight'] ?? 1.0),
                    overage: is_string($definition['overage'] ?? null) ? (string) $definition['overage'] : 'block',
                );
            }
        }

        // The catalog endpoint nests the resolved price (`price: {minor, currency}`);
        // accept the flat `price_minor`/`currency` shape too for older services.
        $price = array_key_exists('price', $raw)
            ? $raw['price']
            : ['minor' => $raw['price_minor'] ?? null, 'currency' => $raw['currency'] ?? null];
        if (! is_array($price)) {
            throw TransportException::malformed('/plans', 'missing or invalid price');
        }
        $minor = $price['minor'] ?? null;
        if (is_string($minor) && preg_match('/^(0|[1-9][0-9]*)$/D', $minor) === 1) {
            $minor = filter_var($minor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        }
        $currency = $price['currency'] ?? null;
        if (! is_int($minor) || $minor < 0 || ! is_string($currency) || preg_match('/^[A-Za-z]{3}$/D', $currency) !== 1) {
            throw TransportException::malformed('/plans', 'invalid price amount or currency');
        }

        return new Plan(
            key: $this->stringOr($raw, 'key', ''),
            name: $this->stringOr($raw, 'name', ''),
            priceMinor: $minor,
            currency: $currency,
            interval: $this->stringOr($raw, 'interval', ''),
            entitlements: $entitlements,
            features: $this->toFeatures($raw['features'] ?? null),
            product: is_string($raw['product'] ?? null) ? $raw['product'] : null,
            taxInclusive: is_bool($price['tax_inclusive'] ?? null) ? $price['tax_inclusive'] : null,
            tax: TaxPayload::priceTax($raw['tax'] ?? null),
            usagePrices: $this->toUsagePrices($raw['usage_prices'] ?? null, $currency),
            prices: $this->toPlanPrices($raw['prices'] ?? null),
        );
    }

    /**
     * Every interval the plan is sold at (`prices[]`, since 0.8.1); null when the server sends none.
     * An entry this client cannot read is malformed, not skipped: a missing year price would
     * read as "not sold by the year".
     *
     * @return list<PlanPrice>|null
     */
    private function toPlanPrices(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $prices = [];

        foreach ($raw as $entry) {
            $minor = is_array($entry) ? ($entry['minor'] ?? null) : null;
            $interval = is_array($entry) ? ($entry['interval'] ?? null) : null;
            $currency = is_array($entry) ? ($entry['currency'] ?? null) : null;

            if (! is_int($minor) || $minor < 0 || ! is_string($interval) || $interval === '' || ! is_string($currency) || preg_match('/^[A-Za-z]{3}$/D', $currency) !== 1) {
                throw TransportException::malformed('/plans', 'invalid entry in prices');
            }

            $prices[] = new PlanPrice($interval, $minor, strtoupper($currency));
        }

        return $prices;
    }

    /** @return array<string, UsagePrice>|null */
    private function toUsagePrices(mixed $raw, string $currency): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (! is_array($raw)) {
            throw TransportException::malformed('/plans', 'invalid usage prices');
        }
        $prices = [];
        foreach ($raw as $meter => $rate) {
            if (! is_string($meter) || $meter === '' || ! is_array($rate)
                || ! is_int($rate['minor'] ?? null) || $rate['minor'] < 0
                || ! is_int($rate['per'] ?? null) || $rate['per'] < 1
                || ! is_string($rate['currency'] ?? null)
                || strtoupper($rate['currency']) !== strtoupper($currency)) {
                throw TransportException::malformed('/plans', 'invalid usage rate');
            }
            $prices[$meter] = new UsagePrice($rate['minor'], $rate['currency'], $rate['per']);
        }
        ksort($prices);

        return $prices;
    }

    /**
     * A plan's `{key: value}` feature map. A server that predates features sends none (an empty
     * map); an entry whose key or value is not a feature value is skipped rather than guessed.
     *
     * @return array<string, int|string|bool|null>
     */
    private function toFeatures(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $features = [];

        foreach ($raw as $key => $value) {
            if (is_string($key) && $key !== '' && (is_int($value) || is_string($value) || is_bool($value) || $value === null)) {
                $features[$key] = $value;
            }
        }

        ksort($features);

        return $features;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     */
    private function toSubscription(array $raw, string $path): Subscription
    {
        return SubscriptionPayload::subscription($raw, $path);
    }

    /**
     * One change-feed row. `id`, `organization_id` and `status` are required; the rest is
     * optional, so a server that predates a field still parses.
     *
     * @param  array<array-key, mixed>  $raw
     */
    private function toSubscriptionChange(array $raw, string $path): SubscriptionChange
    {
        return new SubscriptionChange(
            id: $this->idField($raw, 'id', $path),
            organizationId: $this->idField($raw, 'organization_id', $path),
            organizationRef: $this->nullableString($raw, 'organization_ref'),
            plan: $this->nullableString($raw, 'plan'),
            product: $this->nullableString($raw, 'product'),
            status: $this->stringField($raw, 'status', $path),
            paused: ($raw['paused'] ?? false) === true,
            pauseReason: $this->nullableString($raw, 'pause_reason'),
            seats: $this->intOr($raw, 'seats', 1),
            periodStart: $this->date($raw['period_start'] ?? null),
            periodEnd: $this->date($raw['period_end'] ?? null),
            cancelAtPeriodEnd: ($raw['cancel_at_period_end'] ?? false) === true,
            trialEndsAt: $this->date($raw['trial_ends_at'] ?? null),
            canceledAt: $this->date($raw['canceled_at'] ?? null),
            discount: $this->toDiscount($raw['discount'] ?? null, $path),
            updatedAt: $this->date($raw['updated_at'] ?? null),
            reference: $this->nullableString($raw, 'reference'),
            bundle: BundlePayload::subscriptionBundle($raw['bundle'] ?? null, $path),
            channel: $this->nullableString($raw, 'channel') ?? Subscription::CHANNEL_BILLING,
            appStore: AppStoreSubscription::fromArray($raw['app_store'] ?? null),
        );
    }

    /**
     * The bound coupon, or null when there is none (or the server predates the field). A
     * discount object without its `code` or `duration` is malformed, not absent.
     */
    private function toDiscount(mixed $raw, string $path): ?SubscriptionDiscount
    {
        return SubscriptionPayload::discount($raw, $path);
    }

    /**
     * @param  array<array-key, mixed>  $raw
     */
    private function toPaymentIntent(array $raw): PaymentIntent
    {
        return new PaymentIntent(
            gateway: $this->stringOr($raw, 'gateway', ''),
            publishableKey: $this->stringOr($raw, 'publishable_key', ''),
            clientSecret: is_string($raw['client_secret'] ?? null) ? (string) $raw['client_secret'] : null,
            status: $this->stringOr($raw, 'status', ''),
            reference: $this->stringOr($raw, 'reference', WireId::from($raw['id'] ?? null) ?? ''),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        try {
            $response = $this->request()->post($this->url($path), $payload);
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }

        return $this->decode($response->json(), $path);
    }

    /**
     * A POST that carries extra request headers (the `Idempotency-Key` of a create).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function postWithHeaders(string $path, array $payload, array $headers): array
    {
        try {
            $response = $this->request()->withHeaders($headers)->post($this->url($path), $payload);
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }

        return $this->decode($response->json(), $path);
    }

    /**
     * A POST whose success is all that matters (no response body is read) — for
     * side-effecting endpoints like setting a default payment method.
     *
     * @param  array<string, mixed>  $payload
     */
    private function postDiscardingBody(string $path, array $payload): void
    {
        try {
            $response = $this->request()->post($this->url($path), $payload);
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }
    }

    /**
     * A PUT whose success is all that matters (no response body is read) — for
     * idempotent upserts like organization provisioning.
     *
     * @param  array<string, mixed>  $payload
     */
    private function putDiscardingBody(string $path, array $payload): void
    {
        try {
            $response = $this->request()->put($this->url($path), $payload);
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }
    }

    /**
     * A PUT whose answer is read.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function put(string $path, array $payload): array
    {
        try {
            $response = $this->request()->put($this->url($path), $payload);
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }

        return $this->decode($response->json(), $path);
    }

    /** @return array<string, string> */
    private function idempotency(?string $key): array
    {
        if ($key !== null && ($key === '' || strlen($key) > 190)) {
            throw new InvalidArgumentException('Idempotency key must contain 1–190 bytes.');
        }

        return $key === null ? [] : ['Idempotency-Key' => $key];
    }

    /**
     * A DELETE whose success is all that matters (no response body is read).
     */
    private function deleteDiscardingBody(string $path): void
    {
        try {
            $response = $this->request()->delete($this->url($path));
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }
    }

    /**
     * Read the complete collection from a fixed endpoint. Cursors are opaque data,
     * never URLs; incomplete or looping responses must not look like complete lists.
     *
     * @return list<mixed>
     */
    private function allPages(string $path, string $collection): array
    {
        $rows = [];
        $cursor = null;
        $seen = [];

        for ($page = 0; $page < 1000; $page++) {
            $body = $this->get($path, $cursor === null ? [] : ['cursor' => $cursor]);
            $items = $body[$collection] ?? $body['data'] ?? null;
            if (! is_array($items) || ! array_is_list($items)) {
                throw TransportException::malformed($path, 'missing collection array');
            }
            foreach ($items as $item) {
                if (! is_array($item)) {
                    throw TransportException::malformed($path, 'invalid collection item');
                }
                $rows[] = $item;
            }

            $hasMore = array_key_exists('has_more', $body) ? $body['has_more'] : false;
            if (! is_bool($hasMore)) {
                throw TransportException::malformed($path, 'invalid has_more flag');
            }
            if (! $hasMore) {
                return $rows;
            }
            $cursor = $body['next_cursor'] ?? null;
            if (! is_string($cursor) || trim($cursor) === '' || isset($seen[$cursor])) {
                throw TransportException::malformed($path, 'missing or repeated pagination cursor');
            }
            $seen[$cursor] = true;
        }

        throw TransportException::malformed($path, 'pagination limit exceeded');
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        try {
            $response = $query === []
                ? $this->request()->get($this->url($path))
                : $this->request()->get($this->url($path), $query);
        } catch (ConnectionException $e) {
            throw TransportException::unreachable($path, $e);
        }

        if (! $response->successful()) {
            throw TransportException::fromResponse($path, $response);
        }

        return $this->decode($response->json(), $path);
    }

    /** True when a 404 body is the controller's `{"error": "..."}`, not Laravel's route 404. */
    private function isControllerNotFound(?string $body): bool
    {
        $decoded = json_decode((string) $body, true);

        return is_array($decoded) && is_string($decoded['error'] ?? null);
    }

    public function subscribeIdempotently(string $org, string $plan, string $idempotencyKey): SubscriptionResult
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 190) {
            throw new InvalidArgumentException('Idempotency key must contain 1–190 bytes.');
        }

        return $this->subscribe($org, $plan, $idempotencyKey);
    }

    public function setSeats(string $org, int $seats, string $idempotencyKey): PurchasedSeats
    {
        if ($seats < 1) {
            throw new InvalidArgumentException('A subscription keeps at least one seat.');
        }

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 190) {
            throw new InvalidArgumentException('Idempotency key must contain 1–190 bytes.');
        }

        $path = '/subscriptions/'.rawurlencode($org).'/seats';
        $body = $this->postWithHeaders($path, ['seats' => $seats], ['Idempotency-Key' => $idempotencyKey]);
        $purchased = $body['purchased'] ?? null;
        $pending = $body['pending_seats'] ?? null;
        $at = $body['pending_effective_at'] ?? null;

        if (! is_int($purchased)) {
            throw TransportException::malformed($path, 'missing integer field [purchased]');
        }

        try {
            $effective = is_string($at) && $at !== '' ? new DateTimeImmutable($at) : null;
        } catch (Throwable) {
            $effective = null;
        }

        return new PurchasedSeats($purchased, is_int($pending) ? $pending : null, $effective);
    }

    public function changePlanIdempotently(string $org, string $plan, string $idempotencyKey): ChangePreview
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 190) {
            throw new InvalidArgumentException('Idempotency key must contain 1–190 bytes.');
        }

        return $this->changePlan($org, $plan, $idempotencyKey);
    }

    public function cancelIdempotently(string $org, bool $atPeriodEnd, string $idempotencyKey): Subscription
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 190) {
            throw new InvalidArgumentException('Idempotency key must contain 1–190 bytes.');
        }

        return $this->cancel($org, $atPeriodEnd, $idempotencyKey);
    }

    public function reactivateIdempotently(string $org, string $idempotencyKey): Subscription
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 190) {
            throw new InvalidArgumentException('Idempotency key must contain 1–190 bytes.');
        }

        return $this->reactivate($org, $idempotencyKey);
    }

    private function request(): PendingRequest
    {
        return $this->http
            ->asJson()
            ->acceptJson()
            ->withToken($this->bearer())
            ->connectTimeout(max(1, min($this->connectTimeout, $this->timeout)))
            ->timeout(max(1, $this->timeout));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $body, string $path): array
    {
        if (! is_array($body)) {
            throw TransportException::malformed($path, 'expected a JSON object');
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function idField(array $body, string $key, string $path): string
    {
        return WireId::from($body[$key] ?? null) ?? throw TransportException::malformed($path, "missing id field [{$key}]");
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function stringField(array $body, string $key, string $path): string
    {
        $value = $body[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw TransportException::malformed($path, "missing string field [{$key}]");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function intField(array $body, string $key, string $path): int
    {
        $value = $body[$key] ?? null;

        if (! is_int($value) && ! (is_string($value) && is_numeric($value))) {
            throw TransportException::malformed($path, "missing integer field [{$key}]");
        }

        return (int) $value;
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function stringOr(array $body, string $key, string $default): string
    {
        $value = $body[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function nullableString(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private function intOr(array $body, string $key, int $default): int
    {
        $value = $body[$key] ?? null;

        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : $default;
    }

    private function toInt(mixed $value): int
    {
        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : 0;
    }

    private function toFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : 1.0;
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }

    private function bearer(): string
    {
        return $this->token instanceof BearerToken ? $this->token->token() : $this->token;
    }
}
