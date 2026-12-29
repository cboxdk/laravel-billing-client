# Changelog

All notable changes to `cboxdk/laravel-billing-client`. The package is 0.x: a minor
release may change behaviour, and every such change is listed with an upgrade note.


## [0.8.4] - 2026-12-29

An app's own calls to Billing send the same bearer as the client. A patch: `^0.8` keeps resolving.

### Added

- The container binds `Contracts\BearerToken` to the configured credential: the Cbox ID machine token when `cbox_id_resource` is set (one instance, so one cached token), otherwise `api_token` as `Http\StaticBearerToken`. Use `app(BearerToken::class)->token()` for a call the client does not make, and `->configured()` to ask whether Billing is set up instead of reading `api_token`.

### Changed

- `BearerToken` gains `configured(): bool`. It came in 0.8.3 an hour earlier; a host's own implementation must add it.

## [0.8.3] - 2026-12-29

A product can call Billing with its own Cbox ID machine token instead of a Billing token (cbox-billing ADR 0007). Nothing existing changes; a patch: `^0.8` keeps resolving. Needs a Billing with ADR 0007 (cbox-billing #595) and a Cbox ID client registered for `billing:api`.

### Added

- `cbox_id_resource` (`BILLING_CLIENT_CBOX_ID_RESOURCE`, e.g. `https://app.cboxbilling.com/api/v1`): when set and `cboxdk/laravel-id-client` is installed, the API transports send a `billing:api` machine token for that resource (`IdentityClient::machineToken`) instead of `api_token`. The token is kept in the cache until a minute before it expires; when Cbox ID cannot mint one, the call fails as `BillingUnavailable`, so the failure policy decides as for any outage. `definition_token` is unchanged.
- `Contracts\BearerToken` and `Http\CboxIdMachineToken`: the four API transports accept `string|BearerToken` as their token.

## [0.8.2] - 2026-12-28

One enrollment per organization and product (cbox-billing ADR 0006). Nothing existing changes; a patch: `^0.8` keeps resolving. Needs a Billing with ADR 0006 (cbox-billing #588).

### Added

- `enroll($service, $org, $subject, $name, $email)`: `POST /v1/access/services/{service}/enroll` with the product's runtime token, when a person creates the stable, family or household. Returns `Enrollment` (`enrolled`, `reason`); when not enrolled, `reason` names the mode the person must pass (`waitlist`, `invite_only`). Under an open policy Billing also creates the customer. A product in Billing's `enrollment_required` can subscribe only enrolled organizations: `subscribe()` then refuses with 409 `not_enrolled` (`BillingRefused::errorCode()`).
- `leave($service, $org, $subject)`: `POST /v1/access/services/{service}/leave` when the person deletes it; Billing refuses while a subscription to the product serves. False when it was not enrolled.
- Behind a new contract, `EnrollmentTransport`; the HTTP transport and `FakeManagementTransport` implement it, a transport of your own without it gets an `UnsupportedOperation`. The fake keeps enrollments (`isEnrolled()`, `withEnrollment()`) and answers a non-open policy with `withEnrollmentMode($service, 'waitlist')`.
- Billing announces both as the webhooks `product.enrolled` and `product.left` (`enrollment_id`, `product`, `organization_id`, `cbox_org_id`, `subject`, `occurred_at`).

## [0.8.1] - 2026-12-28

Subscriptions bought in the App Store read as such (cbox-billing ADR 0004), and a plan can be bought and changed at a month or a year. Nothing existing changes; a patch: `^0.8` keeps resolving.

### Added

- `Plan::$prices` (`PlanPrice`: `interval`, `minor`, `currency`) lists every interval Billing sells the plan at (`GET /v1/plans` `prices[]`), and `Plan::priceAt($interval)` reads one; null for an interval it is not sold at. An older Billing sends none: `prices` is null and only the plan's own interval is known. An entry the client cannot read is malformed, never skipped.
- `interval` on `subscribe()`, `changePlan()` and `createCheckoutSession()`, such as `year` for a plan sold by the month and by the year. Sent only when given; Billing refuses an interval the plan is not sold at with a 422. Behind a new contract, `IntervalTransport` (`subscribeAtInterval`, `changePlanAtInterval`, `createCheckoutSessionAtInterval`); the HTTP transport and the fake implement it, and a transport of your own without it gets an `UnsupportedOperation` only when an interval is named. `changePlan()` with both `reference` and `interval` is an `InvalidArgumentException`.
- `FakeManagementTransport` sells a plan at the intervals in its `prices`, refuses another as Billing does, keeps the interval a subscription was bought or changed at (`subscriptionInterval($org)`), records it on `checkoutSessions()` when named, and lists `prices` on `GET /plans`.

- `Subscription::$channel` and `SubscriptionChange::$channel`: `billing`, or `app_store` when it was bought in an iPhone app, with `isAppStore()` and the `CHANNEL_*` constants. An older Billing omits it: `billing`.
- `Subscription::$appStore` and `SubscriptionChange::$appStore` (`AppStoreSubscription`, null when Apple never sold it): `active`, `status` (`renewing`, `expiring`, `grace_period`, `billing_retry`, `expired`, `refunded`, `revoked`), `servesBoughtPlan`, `renews`, `plan`, `productId`, `environment`, `expiresAt`, `chargedBy` (`apple`) and `manageUrl` (`https://apps.apple.com/account/subscriptions`), with `isRetrying()` and `hasEnded()`. Billing refuses change, cancel and payment calls on an App Store subscription with 409 `app_store_subscription`: send people to `manageUrl` instead.
- The kept copy and `FakeManagementTransport` carry both, and the recorded server fixtures do too.

## [0.8.0] - 2026-12-19

Paid marketplace apps: their plans, the developers Billing pays, and one installation's subscription by its reference. Nothing existing changes, but this is a new minor: an app constrained to `^0.7` must widen to `^0.7 || ^0.8` (or `^0.8`) to get it. Every endpoint matches Cbox Billing's marketplace (cbox-billing #569; scopes `marketplace:read`, `marketplace:write`). A Billing that has the marketplace switched off (`CBOX_BILLING_MARKETPLACE_ENABLED`) refuses these calls with 404 `marketplace_disabled`, which reaches you as `BillingRefused` with that `errorCode()`.

### Added

- `putMarketplaceApp($appKey, $app)` and `marketplaceApp($appKey)`: `PUT`/`GET /v1/marketplace/apps/{app_key}` with `{name, payee, platform_fee_bp?, tax_class?, plans}`. Each plan is `free`, `recurring`, `usage` or `one_time`, priced per currency in minor units excluding VAT; a usage plan has a `meter`, a `unit_price`, a `base` and a `cap` of `{units}` or `{amount, currency}` (`UsageCap`). Each comes back with Billing's plan key to subscribe an installation to (`MarketplaceAppPlan::$billingPlan`, Billing's `plan`, such as `app-labels-pro`), its ids, `active` and `version`. A put says whether it `created` the app (201) and, in `priceChanges`, how many subscribers of each changed plan moved now and how many got notice (`AppPriceChange`). Needs an operator token bound to the product.
- `chargeAppPlan($org, $appKey, $planKey, $idempotencyKey, $reference)`: an app's one-time charge, `POST /v1/subscriptions/{org}/invoice-items` with `app_plan: {app_key}/{plan_key}` alone; Billing prices the line from the plan in the account currency.
- `addInvoiceItem($org, $description, $amountMinor, $reason, $idempotencyKey, $reference)`: a plain one-off line or credit on the next invoice. An item Billing holds for an approval reads `isPendingApproval()`. Both need an operator token.
- `BillingRefused::errorCode()`: Billing's code from a refusal's `code` or `error`, such as `app_reference_required`, `app_plan_unavailable` and `app_cancels_at_period_end`; null when the body carries a sentence instead.
- `putPayee($org, $attributes)`, `payee($org)` (null when Billing has none; `marketplace_disabled` still throws) and `payeeOnboardingLink($org, $returnUrl, $refreshUrl)`: the developer organization Billing pays through Stripe Connect, and the onboarding link to send its owner to.
- `payeeStatement($org, $period)` and `payeeStatementPdf($org, $period)`: the monthly statement (`gross`, Cbox's `fee`, `refunds`, `net`, `carried_over`, `payout`) for `YYYY-MM`, and its PDF bytes.
- `reference` on `subscription()`, `changePlan()`, `cancel()` and `ingestUsageEvents()`: they act on the organization's subscription for that reference (an app installation `{organization}:{app key}`) and leave its others alone. Subscribe already took one.
- Behind two new contracts, `MarketplaceTransport` and `ReferencedSubscriptionTransport`; the HTTP transport and the fake implement both, and a transport of your own without them gets an `UnsupportedOperation`.
- `FakeManagementTransport` keeps apps and payees and refuses what Billing refuses for an app (the codes above, a plan spec Billing cannot sell), versions a changed plan and gives a raised plan's subscribers notice, retires a plan left out, keeps each referenced subscription apart under `{org}#{reference}`, and adds `completePayeeOnboarding()`, `withPayeeStatement()`, `invoiceItems($org, $reference)` and a `$reference` on `recordedUsageEvents()`. `FakeResponse::bytes()` answers a body that is not JSON.

### Changed

- The fake answers a referenced subscription's `organization_ref` with the organization, as Billing does, and prices it with the organization's seeded tax.

## [0.7.6] - 2026-12-08

Feature answers with an access programme grant are read again. A fix: `^0.7` keeps resolving.

### Fixed

- `features()` threw `invalid feature value` and dropped the whole answer when one feature came with `source: access_program` (an organization admitted through an access programme), so an app fell back to its own plan config. `FeatureSource::AccessProgram` is new, and a source this client does not know yet reads as `FeatureSource::Default`, in the live answer and in a kept one: the source is provenance, `enabled` and `value` carry the decision.

## [0.7.5] - 2026-12-06

The app switcher's purpose lines in the app's language. Additive: `^0.7` keeps resolving.

### Changed

- `BillingManagement::apps($org, $locale)` sends `?locale=` to Billing, which answers each app's purpose line in that locale where it has one and in English otherwise (Billing PR to follow). `AppListTransport::apps()` takes the same optional `$locale`; a transport of your own must add it.
- `AppListRoutes`' `/apps/billing` asks for the app's current locale (`app()->getLocale()`) and keeps the list per organization and locale.

## [0.7.4] - 2026-12-06

The app switcher's list from Billing. Additive: `^0.7` keeps resolving.

### Added

- `BillingManagement::apps($org)` reads `GET /v1/organizations/{org}/apps` (Billing PR #526): the services the organization has first (`inOrganization`, open at `launchUrl`), then the ones it can sign up for (`admissionUrl`), with Cbox ID's icons. A separate `AppListTransport` contract; the fake seeds it with `withApps()`.
- `AppListRoutes::register($organization)` serves that list on the app's own origin at `/apps/billing` (`cbox-billing.apps`), in the shape cbox-ui's app switcher reads; point the shell's `appCatalogUrl` at it. `$organization` turns the request into the organization's id, or null for a 403. The list is kept per organization for its `refresh_after`, and served from the last answer for a day while Billing cannot answer.

## [0.7.3] - 2026-12-02

The plan change opened in the portal, already filled in. Additive: `^0.7` keeps resolving.

### Added

- `openPlanChange($org, $plan, $returnUrl, $seats, $coupon)`: `POST /v1/portal-sessions` with
  `section: subscriptions`, `plan`, `seats` and `coupon`. The portal opens on the organization's
  subscription with the change to the plan chosen, the users and the promo code filled in and
  priced, for the customer to confirm, and takes a first card there. For an organization that
  already subscribes (a free plan included), where a checkout is refused with a 409. Billing
  refuses with a 422 and a `code`: `plan_not_selectable` (no live subscription to change, or a
  plan it cannot change to), `seats_out_of_range` (with `min_seats` and `max_seats`),
  `seats_not_per_user`, `coupon_invalid`. Behind the new `Contracts\PlanChangeSessionTransport`; the HTTP
  transport and the fake implement it.

## [0.7.2] - 2026-12-02

The seats a subscription buys, read and changed. Additive: `^0.7` keeps resolving.

### Added

- `Subscription::$seats`: the base seats the organization bought, read from the management API's
  `seats` and kept by `KeptSubscriptions`, so an app can hold its members to them. An older Billing
  or a kept copy from before reads as 1. The fake carries it through plan changes, cancels and
  reactivations, and `withSubscription()` takes it like any other field.
- `setSeats($org, $seats, $idempotencyKey)`: `POST /v1/subscriptions/{org}/seats`. Seats added
  are prorated and charged now; seats released stay until the period ends (`PurchasedSeats::$pendingSeats`).
  Billing refuses a count outside the plan's `min_seats`–`max_seats` with a 409. Behind the new
  `Contracts\SeatTransport`; the HTTP transport and the fake implement it.

## [0.7.1] - 2026-12-01

Hosted sessions scoped to the product and the plan's seats. Additive: a call without the new
arguments sends exactly what it did before, so `^0.7` keeps resolving and no code change is needed.

### Added

- `createCheckoutSession(..., ?int $seats = null, ?string $cancelUrl = null)`: sends `seats` (the
  base seats to buy, within the plan's `min_seats`–`max_seats`; outside is a `BillingRefused`
  with `code: seats_out_of_range`) and `cancel_url` (the page's "Back to {product}" link). Seats
  below 1 throw `InvalidArgumentException` before any request.
- `createPortalSession(..., bool $allProducts = false)`: sends `all_products: true`, so the portal
  lists every product's subscriptions instead of only the session's product.
- `Contracts\HostedSessionTransport`, implemented by the HTTP transport and the fake; a custom
  transport without it gets an `UnsupportedOperation` only when a call uses the new arguments.
  Needs Cbox Billing with cboxdk/cbox-billing#473; an older Billing ignores the fields.

## [0.7.0] - 2026-11-27

Read an organization's meter limits from Billing without waiting on it. Additive: nothing
existing changes. It is a minor release, so bump the constraint to `^0.7` (or
`^0.6 || ^0.7`); no code change is needed.

### Added

- `Kept\KeptEntitlements`: an organization's meter entitlements (`GET /entitlements/{org}`:
  allowance, overage and weight per meter, plan and overrides applied) as a kept answer, so a
  page that shows a limit, or a request that falls back to one, never waits on Billing.
  `entitlements($org, acting:)`, `refresh()` and `forget()`, like `KeptFeatures`; a
  `KeptChanges` mark about the organization or a plan asks again. An unlimited meter keeps its
  null allowance. Use it instead of a plan copied into the app, which misses the organization's
  overrides. Additive: nothing existing changes.

## [0.6.6] - 2026-11-26

### Added

- `Contracts\SponsoredCapacityTransport`, its container-bound HTTP implementation,
  typed `CapacityClaim`/`CapacityAllocation`, and a scripted testing fake. Six provider
  operations reserve, inspect, settle, cancel and release durable capacity against an
  operator-approved finite Billing agreement. Separate from local leases and customer
  subscriptions; no automatic retries, TTL reclamation or fail-open fallback. Requires
  the new server API and explicit provider `capacity:read`/`capacity:write` scopes.

### Changed

- Approval request ids are `blapr_…` (they were `apr_…`): Billing renamed the contested `apr`
  prefix on 2026-11-26 and kept each id's 22 characters, so `apr_X` and `blapr_X` are the same
  request. The client hands `InvoiceRefundResult::$approvalId` on as Billing sends it and needs no
  change; an app that compares the prefix should accept both, and one that stores the id can
  rewrite `apr_` to `blapr_` (Billing still accepts `apr_` for an overlap).

## [0.6.5] - 2026-11-25

Subscribe for one thing inside an organization, and open a subscription that is first invoiced on
a chosen day. Additive: every existing call sends what it sent before.

### Added

- `subscribe()` on `BillingManagement` and the `BillingManager` facade takes `reference` and
  `billingAnchorDate`, as named arguments after `idempotencyKey`:
  - `reference` names what inside the organization the subscription is for, such as a Sites
    website: one live subscription per product and reference.
  - `billingAnchorDate` (`DateTimeInterface`) is the day it is first invoiced and renews on. It
    serves from now and nothing is invoiced when it opens (`$result->invoice` is null). It is
    sent as that instant's UTC day. Billing takes a day after today and less than one period of
    the plan away, and refuses it beside a trial: a `BillingRefused` with status 422 and
    `billing_anchor_date_out_of_range` (with `earliest` and `latest`) or
    `billing_anchor_date_with_trial`.
  Both need a Billing server with them (cbox-billing #448, 2026-11-25). A subscribe without them
  sends what it sent before.
- `Contracts\SubscribeOptionsTransport` (`subscribeWith()`), a separate contract so a transport
  written against an earlier release keeps compiling. `HttpManagementTransport` and
  `FakeManagementTransport` implement it; `subscribe()` with either argument throws an
  `UnsupportedOperation` when the transport does not.
- `FakeManagementTransport` takes a `billing_anchor_date` as the server does: no opening invoice,
  `renewsAt` on that day, and a 422 out of range.

## [0.6.4] - 2026-11-24

### Fixed

- A reservation is no longer refused with `QuotaExceeded` while Billing still has allowance.
  Under concurrency, a refill that waited on the single-flight lock could find the slice
  refilled and lease nothing, and other reservations could take those units before this one's
  take, so it was refused without Billing being asked
  ([cbox-billing#427](https://github.com/cboxdk/cbox-billing/issues/427)). A reservation's
  refill now takes its units in the same step: from the slice under the lock, or kept back from
  its own lease's grant. It is refused only when Billing granted less than it needs.

### Added

- `LeaseManager::refillAndTake(string $org, string $meter, int $want): bool`, which the client
  now uses. `refill()` is unchanged.

## [0.6.3] - 2026-11-12

Read the billing details without writing them, pass a promo code to a hosted checkout, keep the
public ids of invoices and subscriptions, and follow a first charge that is stuck on 3-D Secure.
Additive: every existing call sends what it sent before.

### Added

- `organizationProfile(string $org): OrganizationProfile` on `BillingManagement` and the
  `BillingManager` facade: `GET /v1/organizations/{org}`, the customer's billing details
  read-only (name, billing email and phone, address with ISO country and subdivision, `taxId`
  with `taxIdValidated`, purchaser type, EAN, order reference, currency), for an app that shows
  them next to "Manage in Cbox Billing". It never creates the organization: an unknown one throws
  a `BillingRefused` with status 404. Needs a Billing server with that route and a token holding
  `organizations:read` (`organizations:write` does not include it).
- `Contracts\OrganizationReadTransport`, implemented by `HttpManagementTransport` and
  `FakeManagementTransport`. A transport written against 0.6.2 keeps compiling; calling
  `organizationProfile()` on it throws `UnsupportedOperation`.
- The fake server answers the read with the customer's view of what was provisioned, and 404 for
  an organization that never was.
- `createCheckoutSession(..., ?string $coupon = null)`: a trailing promo code, sent as `coupon`
  to `POST /v1/checkout-sessions`. Billing validates it against the plan, the currency and the
  organization before minting the session; a code it will not apply is a `BillingRefused` with
  status 422. A blank code counts as none. The facade's docblock now lists `idempotencyKey` and
  `coupon`.
- `Contracts\CouponCheckoutTransport`, implemented by `HttpManagementTransport` and
  `FakeManagementTransport`. A transport written against 0.6.2 keeps compiling and still opens a
  checkout; passing a coupon to it throws `UnsupportedOperation`.
- The fake takes seeded codes with `withCoupon($code, ...$plans)` and answers an unknown code, one
  not valid for the plan, or one on one-off products alone with a 422, as the server does.
  `checkoutSessions()` records every plan checkout with its org, plan, currency and coupon.
- `Invoice::$id` (`string`, default `''`): Billing's public id (`inv_…`) of each invoice
  `invoices()` lists, as the last, optional constructor parameter. An empty string means the
  server sent no id (an older Billing). `IssuedInvoice::$id` keeps its `string` type. The fake
  lists the seeded id, or a stable stand-in derived from the organization and number.
- `SubscriptionResult::$invoice` (`?ChargedInvoice`): the opening invoice a subscribe issued and
  what its off-session charge did: `id` (`inv_…`), `number`, `status`, `amountDueMinor`,
  `currency` and `payment`, an `Enums\InvoicePayment` (`Paid`, `Pending`, `NoneDue`). `Pending`
  means the customer has to act (3-D Secure, a declined card, bank transfer): open
  `createPortalSession(section: PortalSection::PendingPayment, invoice: $invoice->id)`. Null when
  nothing was billed (a trial) and from a server that does not send it. A `payment` value this
  client does not know reads as `Pending`.
- `ChangePreview::$invoice` (`?ChargedInvoice`): the prorated invoice an upgrade applied now by
  `changePlan()` charged. Null for a preview, a scheduled change, or nothing due now.
- `Subscription::$id` (`string`, default `''`): Billing's public id (`sub_…`). An empty string
  means the server sent no id (an older Billing). Kept subscription answers keep it.
- The fake answers the charged invoice on subscribe and on an upgrade (`paid`, or `none_due` for a
  zero amount), lists it in `invoices()`, and gives every subscription an `id`.
  `chargesPending()` leaves those charges `pending`, to test the 3-D Secure flow.
- `invoice` needs a Billing server with cboxdk/cbox-billing#384; until then it reads null.

### Changed

- The subscribe cookbook no longer branches on `requiresPayment()`: Billing answers
  `payment_intent: null` on every subscribe (the field is reserved), so it was always false. Follow
  `$result->invoice` instead.

## [0.6.2] - 2026-11-12

No call signature changes; an app on `^0.6` gets it by `composer update`.
The kept-answer rules change as listed under Changed.

A returning person's request no longer waits on Billing for the admission check, and a
Billing outage no longer keeps them out.

### Added

- `Kept\KeptChanges`: tell the client what a Billing webhook said changed, so a kept "yes"
  does not outlive the subscription. `fromWebhook($type, $data)` marks the organization of a
  `subscription.*`, `customer.*` or `access.*` event, and everything for `plan.*`;
  `organization($ref)` and `everything()` do it directly. An answer asked at or before the
  mark is asked again on its next use, on a page too; if Billing fails then, a page is still
  served the kept answer.
- `Kept\KeptFeatures`: an organization's features (`GET /entitlements/{org}/features`) as a
  kept answer: `features($org, acting:)`, `refresh($org)`, `forget($org)`. Returns the same
  `FeatureEntitlements` as `Billing::features()`.
- `Contracts\OrganizationQuestion`: a kept question about one organization, which
  `KeptChanges` covers. `ServiceAccessQuestion`, `SubscriptionQuestion` and the new
  `FeaturesQuestion` implement it.
- `Contracts\JudgesKeptAnswer`: a kept question that decides per answer how long it is fresh
  and whether a stale one may be served.
- `Kept\CurrentRequest::instance()`: the request being served, or null.

### Changed

- **Longer window.** `kept.max_age` defaults to 30 days (was 1 day) and `kept.keep_for` to
  60 days (was 7). A person who comes back after weeks is served the kept answer at once and
  it is refreshed in the background. Set `BILLING_CLIENT_KEPT_MAX_AGE=86400` and
  `BILLING_CLIENT_KEPT_KEEP_FOR=604800` to keep the old window.
- **One read per request.** Within one HTTP request a question is read from the cache store
  once, a refresh is queued once and Billing is asked at most once, however many times the
  request asks. A request that found Billing failing on a question gets the same failure (or
  the kept answer) for that question without a second try.
- **A refusal is not served stale.** `ServiceAccess` reuses a "no" for 5 seconds
  (`ServiceAccessQuestion::REFUSAL_FRESH_FOR`) and then asks Billing again in the request, so
  somebody Billing just let in is in on their next page. It used to be served stale to a page
  for up to `max_age` while a refresh was queued. An app that worked around this with
  `allows() || check()->allowed` can drop the second half.
- **No queue, no wait.** On the `sync` queue connection a kept-answer refresh and a lease
  top-up used to run inside the request that queued them. While an HTTP request is served
  they now run after the response has been sent. A command on `sync` runs them inline as before.
- **Backoff in an outage.** When a page had to ask now (the answer is past `max_age`, its
  organization changed, or it is a refusal), Billing failed and the kept answer was served,
  pages take the kept answer for the next 60 seconds without trying Billing. It used to wait
  for the timeout on every such page.
- `CacheKeptAnswers` takes a `KeptChanges` as an optional last constructor argument.

## [0.6.1] - 2026-11-12

Portal deep links. Additive: every existing call sends what it sent before.

### Added

- `createPortalSession()` takes `section`, `invoice` and `subscription` after the idempotency
  key: `createPortalSession(string $org, string $returnUrl, ?string $idempotencyKey = null,
  PortalSection|string|null $section = null, ?string $invoice = null, ?string $subscription = null)`.
  `section` opens a portal page or a Settings section (`payment_methods`, `billing_details`)
  instead of the overview, so an app can drop its own billing forms. `pending_payment` with an
  `invoice` or a `subscription` opens that invoice's pay page, which runs 3-D Secure and returns
  to `return_url` with `billing_payment=paid|open` and `billing_invoice` added. Only the fields
  given are sent. Needs a Billing server that knows `section`; an older one opens the overview.
- `Enums\PortalSection`, the sections Billing accepts.
- `Contracts\PortalSectionTransport`, implemented by `HttpManagementTransport` and
  `FakeManagementTransport`. A transport written against 0.6.0 keeps working for calls without a
  section; with one, `BillingManagement` throws `UnsupportedOperation`.
- The fake server answers sections with Billing's URL layout (`/settings#payment`,
  `/invoices/{invoice}/pay?then=return`).

## [0.6.0] - 2026-11-11

Billing v2: the API has its own host, and every id is a string.

**Works against both Billing versions.** Every id the client reads accepts the public id of
Billing v2 (`inv_…`) and the positive integer of Billing before v2 (`17`, handed on as `"17"`),
and an app that sets only `BILLING_CLIENT_BASE_URL` keeps calling `{base_url}/api/v1`, which both
answer. Bump the apps first, then deploy Billing v2.

### Changed (breaking)

- **Ids are strings.** Billing v2 gives every object that leaves it a public id, `{prefix}_`
  plus 22 base62 characters, and answers an old numeric id with a 404. These are now strings:
  `IssuedInvoice::$id` (`inv_…`), `SubscriptionChange::$id` (`sub_…`), `LimitIncrease::$id` and
  `ResourceLimit::$grantRequestId` (`lir_…`), `InvoiceRefundResult::$approvalId` (`apr_…`).
  `cancelLimitIncrease(string $org, string $requestId, ...)` takes the string id (on
  `BillingManagement`, `ResourceLimitTransport` and the fakes).
- **API host.** The transports append their paths to a versioned API URL:
  `https://api.cboxbilling.com/v1` + `/leases`. A transport built by hand takes that URL (with
  `/v1` or `/api/v1`) as its `baseUrl`, not the app root.
- `TransportException::$endpoint` is the path under the API URL (`/leases`, was
  `/api/v1/leases`).
- **No URL now means the hosted API.** With neither `api_url` nor `base_url` set, the transports
  used to call an empty URL and fail; they now call `https://api.cboxbilling.com/v1`. An app that
  runs without Billing must not set a Billing token, or must bind its own transports.
- The fakes hand out public ids (`Testing\FakePublicId`), and the subscription change feed's
  fake cursor carries the string id.

### Added

- `api_url` (`BILLING_CLIENT_API_URL`): Billing's API with its version.
  With nothing set, the client uses the hosted `https://api.cboxbilling.com/v1`.
- `Http\WireId`: reads an id off the wire as a string, from a public id or an old integer id.
- `Http\ApiUrl`: resolves the API URL. `ApiUrl::fromConfig(config())` gives an app the same URL
  for the calls it makes to Billing itself.

### Deprecated

- `base_url` (`BILLING_CLIENT_BASE_URL`), the Billing app root. When `api_url` is empty the client
  still calls `{base_url}/api/v1`, which Billing's app host answers with `Deprecation` and `Link`
  headers. A `service_access.url` that does not end in `/v1` is read the same way.

### Upgrade

1. `"cboxdk/laravel-billing-client": "^0.6"`.
2. Env, keeping the old line until the app's own code no longer reads `billing-client.base_url`:

   ```dotenv
   BILLING_CLIENT_API_URL=https://api.cboxbilling.com/v1
   BILLING_CLIENT_BASE_URL=https://app.cboxbilling.com
   ```

3. Store any id from Billing in a string column; re-read rows that hold a numeric id.
4. Replace hand-built `config('billing-client.base_url').'/api/v1/…'` calls with
   `ApiUrl::fromConfig(config()).'/…'`.
5. Apps that read Billing webhooks or events themselves: event ids changed shape (dedupe on the new
   ones), `dispute.*` ids are `dsp_…` with the gateway id in `dispute_reference`, waitlist programs
   are `acp_…`. See `docs/getting-started/installation.md#upgrading-to-06`.

## [0.5.0] - 2026-11-09

Pages no longer wait on Billing, and a Billing outage no longer takes them down.

### Added

- **Kept answers** (stale-while-revalidate): `Contracts\KeptAnswers`, `Contracts\KeptQuestion`,
  `Kept\CacheKeptAnswers` and the `RefreshKeptAnswer` job. An answer is fresh for
  `kept.fresh_for` (30 s); a safe request is served a stale one at once and one refresh is
  queued; a change, `acting: true` and work outside a request ask now; nothing kept or older
  than `kept.max_age` (1 day) asks now; while Billing fails, a safe request is served the
  last answer up to `kept.keep_for` (7 days). Only plain data is stored, validated on read.
- **`Access\ServiceAccess`**: the per-page service-admission check
  (`POST /api/v1/access/services/{service}/check`) as a kept answer: `allows()`,
  `decision()`, `check()`, `remember()`, `forget()`, `forService()`. New
  `Contracts\ServiceAccessTransport`, `Http\HttpServiceAccessTransport`,
  `ValueObjects\AccessDecision` and `Testing\FakeServiceAccessTransport`. Config
  `service_access.service|url|token` (`BILLING_CLIENT_SERVICE`, `BILLING_CLIENT_ACCESS_URL`,
  `BILLING_CLIENT_ACCESS_TOKEN`, falling back to `CBOX_SERVICE_ACCESS_URL|TOKEN`).
- **`Kept\KeptSubscriptions`**: the organization's subscription as a kept answer, the
  primitive for an app's plan and limit reads. `Http\SubscriptionPayload` writes a
  `Subscription` back in the wire shape.
- **Outage grace** for `last_known` (`grace.units` 100 per organization and meter per
  `grace.window` 3600 s, `grace.meters` overrides): admitted when the last known allowance
  cannot cover a request, committed and reported like any usage. `Reservation::$grace` and
  `BucketHold::$grace` mark such holds, and `$graceWindow` records the window unused grace returns to.
- `connect_timeout` (2 s) and `lease_timeout` (2 s) settings; `queue.connection|name` for
  the background jobs.

### Changed

- `LeaseManager::refillIfLow()` queues a unique `RefillLease` job instead of refilling inside
  the request (`refill` = `queue`, the default; `sync` restores the old behaviour).
- A synchronous refill that finds Billing unreachable opens a refill breaker for
  `refill_breaker` seconds (30); meanwhile empty slices go straight to the failure policy.
- Every HTTP call sets a connect timeout (the management and definition transports had none).
- A top-up of a low but not empty slice no longer skips under the single-flight lock: it
  asked for one unit, so the double-check found the slice "big enough" and never refilled.

### Upgrade

- Run a queue worker; on the `sync` queue the background jobs run inside the request.
- Default wiring now admits up to 100 units of grace per (organization, meter) per hour
  during an outage where it used to refuse. Set `BILLING_CLIENT_GRACE_UNITS=0` to keep the
  old behaviour.
- Replace the per-page admission call with `ServiceAccess::allows()` and the app's cached
  subscription read with `KeptSubscriptions::subscription()`; see
  `docs/cookbook/service-admission.md`.

## [0.4.14] - 2026-11-07

### Changes

Publish definition catalogs automatically without assigning grants; expose typed live feature decisions and preserve OrganizationFeatures compatibility.

Invoice and payment-method reads now consume every cursor page from the same endpoint. Malformed, repeated or excessive cursors fail explicitly instead of returning partial financial records.

### Upgrade

Configure definition publication credentials and run the SDK definition sync command during deployment. Publication creates or updates definitions only; entitlements and grants stay manual. Existing FeatureReader consumers retain value() and suspended behavior through the compatible base object.

## Unreleased

### Added

- Read current feature entitlements through `BillingClient::features()` and the optional `FeatureTransport` contract, with typed values and a scriptable fake. Apps can enforce feature access against the exact Billing organization without treating local plan names as grants.

- Preserve the published `FeatureReader` API alongside typed feature decisions through a shared snapshot, parser and fake state. Published resource limits, idempotent operations and contact phone remain available.

### Security

- Update development dependency locks and the production SBOM for patched Symfony components.

## 0.4.13 — 2026-11-06

- Optional idempotent subscription and session operations, and organization feature
  reads. Existing custom transports remain supported.
- Optional resource limit reads, durable increase requests, history and cancellation.
  Strict response validation preserves zero, refuses inconsistent limits and exposes
  observation/expiry times. Resource ceilings never grant monetary credit.
- Typed limit receipts and shared fake support without breaking older transports.
- Development test support includes Pest 5; runtime requirements are unchanged.

## 0.4.12 — 2026-11-05

- Organization profiles expose the optional billing contact phone.

## 0.4.11 — 2026-11-04

### Added

- Standalone one-off checkout with an exact external order reference and typed
  checkout items. Replayed responses may omit the ephemeral checkout URL.
- Durable one-off quote creation, acceptance, payment intent retrieval,
  reconciliation and cancellation through optional transport contracts. Quotes
  retain Billing-calculated net, tax and total amounts and current settlement state.
- Invoice refund requests with typed completed or pending-approval receipts.
  Scripted quote fakes retain organization boundaries without simulating charges.

## 0.4.10 — 2026-11-04

### Added

- Raw event submission through `UsageEventTransport`, with stable event DTOs, validated
  partial-delivery receipts and replay support in the shared fake. The caller owns
  persistence and retries; malformed acknowledgements never establish delivery.
- `MeterUsage::breakdown` preserves Billing's grouped quantities and dimension
  values as `UsageGroup` rows, including unknown dimension values. Older servers
  yield null instead of fabricated empty usage; malformed groups fail the read.
  The shared fake supports the same round trip.

## 0.4.9 — 2026-11-04

### Added

- Optional `Plan::usagePrices` maps meter keys to `UsagePrice` values from the
  public catalog. A rate retains integer minor units, currency and the number of
  units in each started block. Absent rates stay unknown, explicit zero remains
  zero, and malformed rates reject the catalog instead of becoming free usage.
  The shared fake server round-trips the same contract.

## 0.4.8 — 2026-11-04

### Fixed

- Catalog reads reject missing, negative, fractional or malformed prices with
  `BillingUnavailable`, instead of inventing a zero price. Explicit zero prices,
  integer-string minor units and legacy flat prices remain supported. A malformed
  row fails the complete response so a consumer cannot retire an omitted plan.

## 0.4.7 — 2026-11-02

A patch release. Additive only: no existing signature or default changes.

### Added

- **Manual invoices.** `BillingManagement::createInvoice($org, NewInvoice $invoice, $idempotencyKey)`
  issues an invoice (`POST /api/v1/invoices/{org}` with an `Idempotency-Key`) and
  `invoice($org, $number)` reads one back (`GET /api/v1/invoices/{org}/{number}`), both returning an
  `IssuedInvoice` (an `Invoice` plus `id`, `lines`, `appendix`, `metadata`, signed `pdfUrl` and
  `environment`, `live` or `sandbox`; `id` is an int). New value objects: `NewInvoice`, `NewInvoiceLine`, `InvoiceAppendix`,
  `IssuedInvoiceLine`, `IssuedInvoice`.
- A new `Contracts\InvoiceTransport`, implemented by `HttpManagementTransport` and
  `FakeManagementTransport`; another transport throws `UnsupportedOperation` (the same pattern as
  `SubscriptionTransport` and `BundleTransport`).
- `FakeManagementTransport::withIssuedInvoice()`; the fake numbers invoices `INV-n` and replays an
  idempotency key to the same invoice.

## 0.4.6

A patch release. Everything is additive: no existing signature or default changes, and the
client still talks to an older server.

### Added

- **Prices with tax.** Billing works out the tax on the prices it shows through Cbox Tax, the way
  the customer's invoice is taxed. `Plan` gains an optional trailing `tax` (`PriceTax`) and
  `Plan::grossMinor()`, what the buyer pays with tax (`null` when the tax is not known).
- `BillingManagement::plans()` takes optional `$org` (a billing account: its country, business or
  consumer status and validated VAT number decide the tax) and `$country` (an anonymous buyer,
  priced as a consumer there). With neither, billing prices for a consumer in the seller's own
  country. Naming a buyer needs the new `Contracts\TaxedPlanTransport` (`plansFor()`), which
  `HttpManagementTransport` and `FakeManagementTransport` implement; another transport throws
  `UnsupportedOperation`.
- `PriceTax`: `status` (`Enums\TaxStatus`: `Calculated`, `Pending`, `Unavailable`), `basis`
  (`Enums\TaxBasis`: `Customer`, `Country`, `SellerDefault`), `country`, `customer`, `treatment`
  (`standard`, `reverse_charge`, …), `rate`, `taxMinor`, `totalMinor`, `reason`, and
  `isCalculated()`, `isReverseCharge()`, `chargesTax()`. Only a calculated answer has amounts; an
  answer whose status or basis the client does not know reads as `null`.
- `Subscription` gains an optional trailing `recurring` (`RecurringPrice`: `netMinor` after the
  bundle benefit and coupon, `currency`, `tax`, `totalMinor()`), read from the subscription read.
- `ChangePreview` gains optional trailing `dueNowNetMinor`, `dueNowTaxMinor`, `dueNowTax` and
  `newRecurringTax`. `dueNowMinor` has always included tax; the lines, the credit and
  `newRecurringMinor` are net.
- `Invoice` gains optional trailing `subtotalMinor` and `taxMinor` (`amountMinor` is the total).
- `FakeManagementTransport::withTax(PriceTax $tax, ?string $org = null, ?string $country = null)`
  seeds billing's answer per buyer and prices every plan, subscription and preview from its rate;
  `taxUnavailable()` answers `unavailable`. Unseeded, the fake sends no `tax`.
- `BillingManagement::upsertOrganization()`: `ensureOrganization()` with billing's answer, as an
  `OrganizationProfile` (billing email, address, VAT number and its verdict, and whether the
  account is shared). A new `OrganizationProfileTransport` contract, so an older custom transport
  keeps compiling; it gets an `UnsupportedOperation`.
- `tax_id` on the organization upsert, for a server that takes it.
- `FakeManagementTransport` presents the address, `tax_id` and `account` on the organization.

### Upgrade notes

- Nothing to change. Against a server without tax, `tax`, `recurring` and the new preview and
  invoice fields read as `null`.
- Show `grossMinor()` (or `recurring->totalMinor()`) instead of adding a VAT rate yourself, and say
  the price excludes VAT when the tax is `Pending` or `Unavailable`.
- The recorded server fixtures (`plans`, `subscription`, `preview`, `change`, `invoices`) carry the
  new fields.

## 0.4.5

A patch release. Everything is additive: no existing signature or default changes, and the
client still talks to an older server.

### Added

- **Plan features.** `Plan` gains optional trailing `features` (`array<string, int|string|bool|null>`),
  `product` (the product key) and `taxInclusive` (whether the seller quotes the price including
  tax), read from `GET /api/v1/plans`. Billing lists every feature any plan of the product grants,
  deny-by-default: `false` not granted, `true` a granted boolean feature, the value of a granted
  config feature. Cache the catalog instead of hard-coding limits.
- `Plan::feature(string $key)` (the value, `null` when unlisted), `Plan::hasFeature(string $key)`
  and `Plan::featureInt(string $key)` (an integer limit, `0` when not granted).
- `FakeManagementTransport` presents `product`, `features` and `price.tax_inclusive` for the plans
  it is seeded with.
- Docs: caching the catalog and refreshing it on Billing's `plan.changed` webhook. The package
  does not receive webhooks; your app verifies and routes them.

### Upgrade notes

- Nothing to change. A server without features gives an empty `features` map, a `null` `product`
  and a `null` `taxInclusive`.
- The recorded `plans` server fixture now carries `product`, `features` and `price.tax_inclusive`.

## 0.4.4

A patch release. Everything is additive: no existing signature or default changes, and the
client still talks to an older server.

### Added

- **Cross-product bundles.** `BillingManagement::bundles(string $org, ?string $product = null,
  ?string $locale = null): OrganizationBundles` reads `GET /api/v1/organizations/{org}/bundles`:
  the benefits on the organization's subscriptions (`active`, a list of `ActiveBundle`) and what it
  could add to save (`offers`, a list of `BundleOffer` of kind `add_product`, `unlock` or
  `multi_product`, with `BundleOfferPlan`s carrying prices and a checkout link). Copy comes
  ready to render in the requested language.
- **Cancel consequences.** `BillingManagement::previewCancel(string $org, bool $atPeriodEnd = true,
  ?string $locale = null): CancelPreview` calls `POST /api/v1/subscriptions/{org}/cancel/preview`:
  when the subscription ends and the `BundleConsequence`s on the organization's other
  subscriptions (lost or reduced, from when, the price before and after, a `message` to show).
  `ChangePreview` gains an optional `consequences` list for a downgrade that ends a benefit.
- `Subscription` gains optional trailing `trialEndsAt`, `pendingChange` (a `PendingChange` with
  the plan key and `effectiveAt`) and `bundle` (a `SubscriptionBundle`), plus `isTrialing()`.
- `SubscriptionChange` gains optional trailing `reference` (what inside the organization it is for,
  such as a Sites website) and `bundle`.
- `Contracts\BundleTransport`, implemented by `HttpManagementTransport` and
  `FakeManagementTransport`. `BillingManagement` throws `UnsupportedOperation` for the two new
  calls on a transport that does not implement it.
- `FakeManagementTransport::withBundles()` and `withConsequences()`, and the fake presents
  `trial_ends_at`, `pending_change`, `reference` and `bundle` from what it was seeded with.

### Upgrade notes

- Nothing to change. Apps that read `trial_ends_at` or `pending_change` with a raw HTTP call can
  use `Subscription::$trialEndsAt` and `Subscription::$pendingChange` instead.
- The recorded server fixtures now carry `bundle`, `pending_change` and `consequences`, and two new
  fixtures record the bundles endpoint and the cancel preview.

## 0.4.3

A patch release. Everything is additive: no existing signature or default changes, and the
client still talks to an older server, which ignores the new fields.

### Added

- **Purchaser type and public-sector invoice data on the organization upsert.**
  `ensureOrganization()` documents three optional attributes:
  - `purchaser_type`: who the customer buys as, where that can exempt the sale. The values
    are the tax engine's `PurchaserType` (`state_or_local_government`,
    `charitable_organization`, `diplomatic_or_consular`, `public_body`, …). It asks the
    place's own rule and never exempts by itself; most rules also need a verified exemption
    certificate on file.
  - `ean_number`: the 13-digit EAN location number (GLN) a Danish public body is invoiced
    to. Billing validates the GS1 check digit and holds a DK public body's invoices until
    it is set.
  - `order_reference`: the purchase order or contact person printed on every invoice.
- `FakeManagementTransport` stores and presents the three fields and mirrors the server's
  validation: an unknown purchaser type or an EAN with a wrong check digit is a 422.

## 0.4.2

A patch release. Everything is additive: no existing signature or default changes, and the
client still talks to an older server.

### Added

- **The subscription change feed.** `BillingManagement::subscriptions(?DateTimeInterface
  $updatedSince = null, ?string $cursor = null, ?int $limit = null): SubscriptionPage` reads
  `GET /api/v1/subscriptions`. A page has `data` (a list of `SubscriptionChange`), `hasMore`
  and `nextCursor`. `allSubscriptions(?DateTimeInterface $updatedSince = null, ?int
  $pageSize = null)` returns a generator that reads every page as you iterate. Use it to sync
  every subscriber's plan and status in a few calls instead of one call per organization.
- `ValueObjects\SubscriptionChange`, one feed row. `id` and `organizationId` are Billing's
  ids; key your records on `organizationRef`, your own tenant key. `organizationKey()`
  falls back to Billing's id for an organization provisioned without one.
- **Reactivate.** `BillingManagement::reactivate(string $org): Subscription` calls
  `POST /api/v1/subscriptions/{org}/reactivate`. It resumes a pause, undoes a period-end
  cancel, or brings back a subscription canceled within the win-back window. An active
  subscription is a 409 and no subscription a 404, both as `BillingRefused`.
- **Discounts, pauses and the organization key on a subscription.** `Subscription` gains
  optional trailing arguments `discount` (`?SubscriptionDiscount`), `organizationRef`,
  `pauseReason` and `paused`, plus `isPaused()`. `ChangePreview` gains an optional
  `discount`. The new `ValueObjects\SubscriptionDiscount` has `code`, `duration`, `name`,
  `percentOff`, `amountOffMinor`, `currency` and `endsAt`, plus `isPercentage()` and
  `isForever()`. An older server omits these fields; they read as null and false.
- `Contracts\SubscriptionTransport`, the contract for the feed and reactivate, implemented
  by `HttpManagementTransport` and `FakeManagementTransport`.
- `Exceptions\UnsupportedOperation`, thrown by `BillingManagement` when its transport does
  not implement `SubscriptionTransport`.
- `FakeManagementTransport` serves the feed (paged, filtered by `updated_since`, canceled
  subscriptions included) and reactivate, and presents the discount, `organization_ref` and
  `pause_reason`. `withSubscription()` takes an optional third argument, when the row last
  changed.

### Fixed

- The `BillingManager` facade docblock now says `changePlan()` returns a `ChangePreview` and
  `cancel()` defaults to the end of the period, as the methods have since 0.4.0.

### Upgrade notes

- **Why a new contract.** Adding methods to `ManagementTransport` would break every
  transport written outside this package. The feed and reactivate live on
  `SubscriptionTransport` instead. If you wrote your own management transport, it keeps
  working; implement `SubscriptionTransport` too when you want the new calls. Until then
  `reactivate()`, `subscriptions()` and `allSubscriptions()` throw `UnsupportedOperation`
  and send nothing. The two contracts may merge in the next minor release.
- The recorded server fixtures in `tests/Fixtures/server` now carry `organization_ref`,
  `pause_reason` and `discount`. The contract suite expects a server that sends them.

## 0.4.1

A patch release. No public signature changes, but the default outage behaviour changes:
read the upgrade notes.

### Fixed

- **An outage no longer over-admits or blocks too early.** While billing was unreachable
  the client either admitted every request (`allow`) or refused as soon as the local lease
  was spent (`deny`). A free organization with a 1,000,000-span block meter, 300,000 used
  and a 100,000 lease unspent, ended an outage at 1,200,000 under `allow` and was cut off
  at 400,000 under `deny`. The new default policy stops it at 1,000,000.

### Added

- `FailurePolicy::LastKnown` (`fail = last_known`), now the default. During an outage the
  client admits up to the last known allowance minus what billing has leased to it, then
  refuses with `QuotaExceeded` on a hard-limit meter. `bill`-overage and unlimited meters
  keep admitting. With no known entitlement it refuses as `deny` does. A refusal emits the
  `denied` signal with reason `outage_limit`. See `docs/core-concepts/failure-policy.md`.
- `Contracts\AllowanceSnapshots` and `Stores\CacheAllowanceSnapshots`, bound by the
  provider, and the `snapshot_refresh` setting (`BILLING_CLIENT_SNAPSHOT_REFRESH`,
  default 300 seconds).
- `Entitlement::isCapped()`, `FailurePolicy::enforcesLastKnown()` and
  `InteractsWithBillingClient::allowanceSnapshots()`.
- An optional trailing `snapshots` constructor argument on `BillingClient` and
  `LeaseManager`.

### Upgrade notes

- **The default policy is `last_known`.** Under it the client reads
  `GET /api/v1/entitlements/{org}` on a lease refill, at most once per `snapshot_refresh`
  seconds. To keep the 0.4.0 behaviour, set `BILLING_CLIENT_FAIL=allow`. `allow` and
  `deny` are unchanged.
- An unrecognised `fail` value now falls back to `last_known` instead of `allow`.
- A `BillingClient` built by hand, and `makeBillingClient()` in tests, still default to
  `allow`. Pass `FailurePolicy::LastKnown` (and, by hand, an `AllowanceSnapshots`) to use
  the new policy there.

## 0.4.0

A behaviour release. Widen your constraint to `^0.4` and read the upgrade notes.

### Fixed

- **A revoked token no longer admits everything.** Client errors now carry their cause.
  A 4xx other than 408 and 429 raises `BillingRefused`, which fails closed under every
  failure policy; only `BillingUnavailable` (connection error, timeout, 5xx, 408, 429,
  malformed body) is resolved by the `fail` policy. Before, a 401 on a lease refill was
  treated as an outage and the default `allow` policy admitted every request.
- **A new organization can load its billing page.** `subscription($org)` returns `null`
  on the server's 404 for an organization with no subscription instead of throwing.
- **Unlimited meters stay unlimited.** An entitlement's `allowance: null` was read as `0`,
  so an unlimited meter looked exhausted. It is now `null`; `Entitlement::isUnlimited()`
  is new.
- **Lease expiry is read.** The server sends `expires_at` as ISO-8601; it was only read as
  an integer, so every real lease had no expiry. `LeaseGrant::$expiresAt` is now the
  millisecond epoch of that time.
- **A long hold is credited back once.** A reservation that outlived its TTL was given
  back twice, by the sweeper and again by the late `commit()`/`release()`, inflating the
  local slice past what billing leased. Whoever closes the hold first now owns the
  give-back.
- **`cancel()` defaults to the end of the period**, matching the server. It used to cancel
  immediately by default, cutting a paying customer off mid-period.

### Added

- `Exceptions\BillingRefused` and `Exceptions\BillingUnavailable`, both subclasses of
  `TransportException`, with read-only `endpoint`, `status`, `body` and `retryAfter`.
- `FakeBillingTransport::refuseWith($status)` and
  `FakeManagementTransport::refuseWith($status)`, to test a revoked token or rate limit.
- `FakeManagementTransport::requireProvisionedOrganizations()`, to refuse a subscribe or
  checkout for an organization that was never provisioned, as the server does.
- Recorded server responses in `tests/Fixtures/server`, a test that holds both the real
  transports and the fakes to them, and a contract suite (`composer test:contract`) that
  holds a live sandbox server to them. See `docs/getting-started/testing.md`.

### Changed

- The fakes are rebuilt as in-memory servers behind the real HTTP transports. They answer
  with the server's JSON and status codes, and the real transport parses them, so a fake
  can no longer return a shape the server never sends.

### Upgrade notes

- **Catching errors.** `catch (TransportException)` and `catch (BillingClientException)`
  still catch everything. To tell a refusal from an outage, catch `BillingRefused` and
  `BillingUnavailable`, and read `$e->status`, `$e->body` and `$e->retryAfter`.
- **Fail-open is narrower.** Under `fail = allow`, a refusal (401, 403, 404, 422, …) on a
  lease refill now throws `BillingRefused` from `reserve()`, and `can()` returns `false`.
  If a misconfigured token used to be masked by fail-open, it now surfaces.
- **`cancel($org)` now cancels at period end.** Pass `atPeriodEnd: false` for an immediate
  cancel. Calls that already pass `atPeriodEnd` explicitly are unaffected.
- **`subscription($org)` returns `null` for a 404.** Code that caught the exception to
  detect "no subscription" can drop the catch.
- **Custom `BillingTransport` implementations** must throw `BillingUnavailable` for an
  outage. A bare `TransportException` is no longer treated as an outage and fails closed.
- **Custom `ReservationRegistry` implementations**: `close(string $id)` now returns
  `bool`, true only for the one call that closed an open hold, and must claim it
  atomically.
- **`TransportException` constructor.** It now takes
  `(string $message, string $endpoint = '', ?int $status = null, ?string $body = null, ?int $retryAfter = null, ?Throwable $previous = null)`.
  Code that constructed it with `RuntimeException`'s `($message, $code, $previous)` must
  use the named factories (`status()`, `unreachable()`, `malformed()`) or the new order.
- **Fakes.** `FakeManagementTransport::subscribe()` returns `paymentIntent: null` for every
  plan, as the server does; a test that relied on the fake's invented intent for a paid
  plan must stub it. An immediate `cancel()` removes the subscription, so a following
  `subscription()` is `null`. `ensureOrganization()` without a `name` is a 422
  (`BillingRefused`). An unknown remote reservation on `commit()` is a 404
  (`BillingRefused`), not a `RuntimeException`. `takeDown()` now raises
  `BillingUnavailable`.
