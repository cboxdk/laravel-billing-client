<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\MarketplaceApp;
use Cbox\Billing\Client\ValueObjects\MarketplacePayee;
use Cbox\Billing\Client\ValueObjects\PayeeOnboardingLink;
use Cbox\Billing\Client\ValueObjects\PayeeStatement;
use Cbox\Billing\Client\ValueObjects\SubscriptionInvoiceItem;

/**
 * The marketplace endpoints (scopes `marketplace:read` and `marketplace:write`): paid third-party
 * apps Billing charges for on the merchant's invoice, and the developer organizations (payees) it
 * pays through Stripe Connect. A separate contract, like {@see AppListTransport}, so a transport
 * written against an earlier release keeps compiling. {@see HttpManagementTransport} and
 * {@see FakeManagementTransport} implement it; {@see BillingManagement} throws an
 * UnsupportedOperation when its transport does not.
 *
 * Deny-by-default like {@see ManagementTransport}: a call that cannot complete throws a
 * {@see TransportException}.
 */
interface MarketplaceTransport
{
    /**
     * Create or replace the app `$appKey` and its plans (`PUT /v1/marketplace/apps/{app_key}`).
     * Amounts are minor units excluding VAT, keyed by ISO currency in capitals. Billing answers 201
     * for a new app and 200 otherwise, with `price_changes`. It needs an operator token bound to the
     * product the app is sold under.
     *
     * @param  array{name: string, payee: string, platform_fee_bp?: int, tax_class?: string, plans: list<array{key: string, name?: string, model: string, prices?: array<string, int>, interval?: string, trial_days?: int, meter?: string, unit_price?: array<string, int>, cap?: array{units: int}|array{amount: int, currency: string}, base?: array<string, int>}>}  $app
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function putMarketplaceApp(string $appKey, array $app): MarketplaceApp;

    /**
     * The app `$appKey` with its plans (`GET /v1/marketplace/apps/{app_key}`).
     *
     * @throws TransportException a BillingRefused when billing says no (404 for an unknown app), a BillingUnavailable when it cannot answer
     */
    public function marketplaceApp(string $appKey): MarketplaceApp;

    /**
     * Charge `$org` a marketplace app's one-time plan (`POST /v1/subscriptions/{org}/invoice-items`
     * with `app_plan: {app_key}/{plan_key}`): a line on the next invoice of its subscription for
     * `$reference` (the organization's own with null), priced by the plan in the account's currency.
     *
     * @throws TransportException a BillingRefused when billing says no (422 `app_plan_unavailable` for a plan that is not one-time or not on sale, `plan_currency_unavailable`; 404 with no subscription to carry it; 403 for a token that is not an operator token), a BillingUnavailable when it cannot answer
     */
    public function chargeAppPlan(string $org, string $appKey, string $planKey, string $idempotencyKey, ?string $reference = null): SubscriptionInvoiceItem;

    /**
     * Create or update the payee for developer organization `$org` (`PUT /v1/marketplace/payees/{org}`).
     *
     * @param  array{business_name: string, country: string, vat_id: string}  $attributes
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function putPayee(string $org, array $attributes): MarketplacePayee;

    /**
     * The payee for `$org` (`GET /v1/marketplace/payees/{org}`), or null when Billing has none. The
     * server answers that case with a 404, which an implementation returns as null.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function payee(string $org): ?MarketplacePayee;

    /**
     * A Stripe Connect onboarding link for `$org` (`POST /v1/marketplace/payees/{org}/onboarding-link`).
     * Stripe returns the owner to `$returnUrl` when done, and to `$refreshUrl` when the link expired.
     *
     * @throws TransportException a BillingRefused when billing says no (404 before {@see putPayee()}), a BillingUnavailable when it cannot answer
     */
    public function payeeOnboardingLink(string $org, string $returnUrl, string $refreshUrl): PayeeOnboardingLink;

    /**
     * `$org`'s statement for `$period`, `YYYY-MM` (`GET /v1/marketplace/payees/{org}/statements?period=`).
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function payeeStatement(string $org, string $period): PayeeStatement;

    /**
     * The statement as a PDF (`GET /v1/marketplace/payees/{org}/statements/{period}/pdf`): the
     * document's bytes.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer or answers something other than a PDF
     */
    public function payeeStatementPdf(string $org, string $period): string;
}
