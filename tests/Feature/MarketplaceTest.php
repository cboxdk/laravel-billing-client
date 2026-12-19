<?php

declare(strict_types=1);

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Contracts\ManagementTransport;
use Cbox\Billing\Client\Exceptions\BillingRefused;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Exceptions\UnsupportedOperation;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\PayeePayout;
use Cbox\Billing\Client\ValueObjects\PayeeStatement;
use Cbox\Billing\Client\ValueObjects\Plan;
use Cbox\Billing\Client\ValueObjects\Subscription;
use Cbox\Billing\Client\ValueObjects\UsageEvent;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * The marketplace: paid third-party apps Billing charges for, developer payees it pays through
 * Stripe Connect, and the calls on one installation's subscription named by its reference.
 */

function marketplaceHttp(): BillingManagement
{
    return new BillingManagement(new HttpManagementTransport(app(HttpFactory::class), 'https://billing.test/api/v1', 'secret-token'));
}

/** @return array{name: string, payee: string, platform_fee_bp: int, tax_class: string, plans: list<array<string, mixed>>} */
function reviewsApp(): array
{
    return [
        'name' => 'Reviews',
        'payee' => 'org_dev',
        'platform_fee_bp' => 2000,
        'tax_class' => 'digital_service',
        'plans' => [
            ['key' => 'free', 'model' => 'free'],
            ['key' => 'pro', 'model' => 'recurring', 'prices' => ['DKK' => 4900, 'EUR' => 659], 'interval' => 'month', 'trial_days' => 14],
            ['key' => 'metered', 'name' => 'Pay per review', 'model' => 'usage', 'meter' => 'sent',
                'unit_price' => ['DKK' => 50, 'EUR' => 7], 'cap' => ['units' => 1000], 'base' => ['DKK' => 1000, 'EUR' => 134]],
            ['key' => 'import', 'model' => 'one_time', 'prices' => ['DKK' => 29900, 'EUR' => 4000]],
        ],
    ];
}

/** @return array<string, mixed> */
function statementBody(): array
{
    return [
        'period' => '2026-11', 'currency' => 'DKK', 'gross' => 100_000, 'fee' => 20_000, 'refunds' => 4_900,
        'net' => 75_100, 'carried_over' => 3_000,
        'payout' => ['status' => 'paid', 'amount' => 78_100, 'paid_at' => '2026-12-15T09:00:00+00:00'],
        'lines' => [['app' => 'reviews', 'gross' => 100_000]],
    ];
}

// --- Over HTTP ----------------------------------------------------------------------------

it('puts an app, reads each plan’s Billing key from `plan`, the cap and the price changes', function (): void {
    Http::fakeSequence('billing.test/api/v1/marketplace/apps/labels')
        ->push(['id' => 'mapp_1', 'key' => 'labels', 'name' => 'Shipping Labels', 'product' => 'commerce', 'payee' => 'org_dev',
            'platform_fee_bp' => 2000, 'tax_class' => 'digital_service', 'plans' => [
                ['key' => 'pro', 'id' => 'mapl_1', 'plan' => 'app-labels-pro', 'plan_id' => 'pln_1', 'name' => 'Shipping Labels · Pro', 'model' => 'recurring',
                    'active' => true, 'interval' => 'month', 'prices' => ['DKK' => 4900, 'EUR' => 700], 'base' => null, 'trial_days' => 14,
                    'meter' => null, 'meter_key' => null, 'unit_price' => null, 'cap' => null, 'version' => 1],
                ['key' => 'metered', 'id' => 'mapl_2', 'plan' => 'app-labels-metered', 'plan_id' => 'pln_2', 'name' => 'Shipping Labels · Pay per label', 'model' => 'usage',
                    'active' => true, 'interval' => null, 'prices' => null, 'base' => ['DKK' => 0, 'EUR' => 0], 'trial_days' => null,
                    'meter' => 'labels', 'meter_key' => 'app.labels.labels', 'unit_price' => ['DKK' => 150, 'EUR' => 20], 'cap' => ['units' => 1000], 'version' => 1],
                ['key' => 'capped', 'id' => 'mapl_3', 'plan' => 'app-labels-capped', 'plan_id' => 'pln_3', 'model' => 'usage', 'active' => false,
                    'unit_price' => ['DKK' => 150], 'cap' => ['amount' => 500000, 'currency' => 'DKK'], 'version' => 3],
            ], 'created_at' => '2026-12-19T09:00:00+00:00', 'price_changes' => []], 201)
        ->push(['key' => 'labels', 'name' => 'Shipping Labels', 'payee' => 'org_dev', 'platform_fee_bp' => 2000, 'plans' => [],
            'price_changes' => [['plan' => 'app-labels-pro', 'version' => 2, 'moved_now' => 0, 'noticed' => 12, 'notice_days' => 30]]]);

    $created = marketplaceHttp()->putMarketplaceApp('labels', reviewsApp());
    $updated = marketplaceHttp()->putMarketplaceApp('labels', reviewsApp());
    $pro = $created->plan('pro');
    $metered = $created->plan('app-labels-metered');

    expect($created->created)->toBeTrue()
        ->and($created->id)->toBe('mapp_1')
        ->and($created->product)->toBe('commerce')
        ->and($created->priceChanges)->toBe([])
        ->and($pro?->billingPlan)->toBe('app-labels-pro')
        ->and([$pro?->id, $pro?->planId, $pro?->name, $pro?->version, $pro?->active])->toBe(['mapl_1', 'pln_1', 'Shipping Labels · Pro', 1, true])
        ->and($pro?->prices)->toBe(['DKK' => 4900, 'EUR' => 700])
        ->and($pro?->trialDays)->toBe(14)
        ->and($pro?->cap)->toBeNull()
        ->and($metered?->key)->toBe('metered')
        ->and($metered?->prices)->toBe([])
        ->and($metered?->base)->toBe(['DKK' => 0, 'EUR' => 0])
        ->and($metered?->meterKey)->toBe('app.labels.labels')
        ->and($metered?->unitPrice)->toBe(['DKK' => 150, 'EUR' => 20])
        ->and($metered?->cap?->units)->toBe(1000)
        ->and($metered?->cap?->toArray())->toBe(['units' => 1000])
        ->and($created->plan('capped')?->cap?->toArray())->toBe(['amount' => 500000, 'currency' => 'DKK'])
        ->and($created->plan('capped')?->active)->toBeFalse()
        ->and($updated->created)->toBeFalse()
        ->and($updated->priceChanges[0]->toArray())->toBe(['plan' => 'app-labels-pro', 'version' => 2, 'moved_now' => 0, 'noticed' => 12, 'notice_days' => 30]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://billing.test/api/v1/marketplace/apps/labels'
        && $request->hasHeader('Authorization', 'Bearer secret-token')
        && $request->data() === reviewsApp());
});

it('reads an app and refuses an answer without its key', function (): void {
    Http::fake([
        'billing.test/api/v1/marketplace/apps/reviews' => Http::response(['key' => 'reviews', 'name' => 'Reviews', 'payee' => 'org_dev', 'platform_fee_bp' => 2000, 'plans' => []]),
        'billing.test/api/v1/marketplace/apps/broken' => Http::response(['name' => 'Broken']),
    ]);

    expect(marketplaceHttp()->marketplaceApp('reviews')->name)->toBe('Reviews')
        ->and(fn () => marketplaceHttp()->marketplaceApp('broken'))->toThrow(TransportException::class, 'missing string field [key]');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === 'https://billing.test/api/v1/marketplace/apps/reviews');
});

it('puts a payee and reads it back, with no payee as null', function (): void {
    $payee = ['organization' => 'org_dev', 'status' => 'restricted', 'country' => 'DK', 'vat_id' => 'DK12345678',
        'business_name' => 'Dev ApS', 'charges_enabled' => true, 'payouts_enabled' => false, 'stripe_account' => 'acct_1'];
    Http::fake([
        'billing.test/api/v1/marketplace/payees/org_dev' => Http::response(['payee' => $payee]),
        'billing.test/api/v1/marketplace/payees/org_new' => Http::response(['error' => 'This organization is not a payee.'], 404),
        'billing.test/api/v1/marketplace/payees/org_route' => Http::response(['message' => 'Not Found'], 404),
        'billing.test/api/v1/marketplace/payees/org_off' => Http::response(['error' => 'marketplace_disabled', 'message' => 'The marketplace is not enabled on this Billing.'], 404),
    ]);
    $body = ['business_name' => 'Dev ApS', 'country' => 'DK', 'vat_id' => 'DK12345678'];

    $put = marketplaceHttp()->putPayee('org_dev', $body);
    $read = marketplaceHttp()->payee('org_dev');

    expect($put->status)->toBe('restricted')
        ->and($put->chargesEnabled)->toBeTrue()
        ->and($put->payoutsEnabled)->toBeFalse()
        ->and($put->stripeAccount)->toBe('acct_1')
        ->and($put->vatId)->toBe('DK12345678')
        ->and($read?->businessName)->toBe('Dev ApS')
        ->and(marketplaceHttp()->payee('org_new'))->toBeNull()
        ->and(fn () => marketplaceHttp()->payee('org_route'))->toThrow(BillingRefused::class)
        // A Billing with the marketplace switched off is a refusal, not "no payee".
        ->and(fn () => marketplaceHttp()->payee('org_off'))->toThrow(fn (BillingRefused $e) => expect($e->errorCode())->toBe('marketplace_disabled'));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://billing.test/api/v1/marketplace/payees/org_dev'
        && $request->data() === $body);
});

it('asks for an onboarding link with the return and refresh addresses', function (): void {
    Http::fake(['billing.test/api/v1/marketplace/payees/org_dev/onboarding-link' => Http::response([
        'url' => 'https://connect.stripe.com/setup/e/acct_1/abc', 'expires_at' => '2026-12-19T12:05:00+00:00',
    ])]);

    $link = marketplaceHttp()->payeeOnboardingLink('org_dev', 'https://commerce.test/payouts', 'https://commerce.test/payouts/refresh');

    expect($link->url)->toBe('https://connect.stripe.com/setup/e/acct_1/abc')
        ->and($link->expiresAt?->format(DATE_ATOM))->toBe('2026-12-19T12:05:00+00:00');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://billing.test/api/v1/marketplace/payees/org_dev/onboarding-link'
        && $request->data() === ['return_url' => 'https://commerce.test/payouts', 'refresh_url' => 'https://commerce.test/payouts/refresh']);
});

it('reads a statement for a period with its payout', function (): void {
    Http::fake(['billing.test/api/v1/marketplace/payees/org_dev/statements*' => Http::response(statementBody())]);

    $statement = marketplaceHttp()->payeeStatement('org_dev', '2026-11');

    expect($statement->period)->toBe('2026-11')
        ->and($statement->currency)->toBe('DKK')
        ->and([$statement->gross, $statement->fee, $statement->refunds, $statement->net, $statement->carriedOver])->toBe([100_000, 20_000, 4_900, 75_100, 3_000])
        ->and($statement->payout?->status)->toBe('paid')
        ->and($statement->payout?->amount)->toBe(78_100)
        ->and($statement->payout?->paidAt?->format('Y-m-d'))->toBe('2026-12-15')
        ->and($statement->lines)->toBe([['app' => 'reviews', 'gross' => 100_000]]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://billing.test/api/v1/marketplace/payees/org_dev/statements?period=2026-11');
});

it('refuses a statement without its amounts, and a period that is not YYYY-MM before sending', function (): void {
    Http::fake(['billing.test/api/v1/marketplace/payees/org_dev/statements*' => Http::response(['period' => '2026-11', 'currency' => 'DKK'])]);

    expect(fn () => marketplaceHttp()->payeeStatement('org_dev', '2026-11'))->toThrow(TransportException::class, 'missing integer field [gross]')
        ->and(fn () => marketplaceHttp()->payeeStatement('org_dev', '2026-13'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => marketplaceHttp()->payeeStatementPdf('org_dev', 'november'))->toThrow(InvalidArgumentException::class);

    Http::assertSentCount(1);
});

it('downloads the statement PDF as bytes, and refuses an answer that is not a PDF', function (): void {
    Http::fake([
        'billing.test/api/v1/marketplace/payees/org_dev/statements/2026-11/pdf' => Http::response('%PDF-1.7 bytes', 200, ['Content-Type' => 'application/pdf']),
        'billing.test/api/v1/marketplace/payees/org_dev/statements/2026-10/pdf' => Http::response(['ok' => true]),
    ]);

    expect(marketplaceHttp()->payeeStatementPdf('org_dev', '2026-11'))->toBe('%PDF-1.7 bytes')
        ->and(fn () => marketplaceHttp()->payeeStatementPdf('org_dev', '2026-10'))->toThrow(TransportException::class, 'expected application/pdf');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://billing.test/api/v1/marketplace/payees/org_dev/statements/2026-11/pdf'
        && $request->hasHeader('Accept', 'application/pdf'));
});

it('names the reference on a read, a change, a cancel and usage events', function (): void {
    $subscription = ['id' => 'sub_1', 'plan' => 'app-reviews-pro', 'status' => 'active'];
    Http::fake([
        'billing.test/api/v1/subscriptions/org_m?reference=*' => Http::response(['subscription' => $subscription]),
        'billing.test/api/v1/subscriptions/org_m/cancel' => Http::response($subscription),
        'billing.test/api/v1/subscriptions/org_m/change' => Http::response(['scheduled' => false, 'due_now_minor' => 0, 'credit_minor' => 0, 'new_recurring_minor' => 9900, 'currency' => 'DKK', 'lines' => []]),
        'billing.test/api/v1/events' => Http::response(['ok' => true, 'accepted' => 1, 'duplicates' => 0, 'rejected' => []]),
    ]);
    $billing = marketplaceHttp();

    expect($billing->subscription('org_m', 'org_m:reviews')?->plan)->toBe('app-reviews-pro');
    $billing->cancel('org_m', idempotencyKey: 'uninstall-1', reference: 'org_m:reviews');
    $billing->changePlan('org_m', 'app-reviews-max', reference: 'org_m:reviews');
    $receipt = $billing->ingestUsageEvents('org_m', [new UsageEvent('evt_1', 'reviews.sent', 3, new DateTimeImmutable('2026-12-19T10:00:00Z'), 'commerce')], 'org_m:reviews');

    expect($receipt->accepted)->toBe(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://billing.test/api/v1/subscriptions/org_m?reference=org_m%3Areviews');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://billing.test/api/v1/subscriptions/org_m/cancel'
        && $request->data() === ['at_period_end' => true, 'reference' => 'org_m:reviews']
        && $request->hasHeader('Idempotency-Key', 'uninstall-1'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://billing.test/api/v1/subscriptions/org_m/change'
        && $request->data() === ['plan' => 'app-reviews-max', 'reference' => 'org_m:reviews']);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://billing.test/api/v1/events'
        && $request['org'] === 'org_m' && $request['reference'] === 'org_m:reviews' && count($request['events']) === 1);
});

it('adds a plain invoice item, and reads one held for approval', function (): void {
    Http::fakeSequence('billing.test/api/v1/subscriptions/org_m/invoice-items')
        ->push(['item' => ['id' => 'pii_1', 'description' => 'Setup fee', 'amount_minor' => 5000, 'currency' => 'DKK',
            'reason' => 'Agreed by phone', 'status' => 'pending', 'invoice' => null, 'created_at' => '2026-12-19T10:00:00+00:00']], 201)
        ->push(['status' => 'pending_approval', 'approval' => 'blapr_1'], 202);

    $item = marketplaceHttp()->addInvoiceItem('org_m', 'Setup fee', 5000, 'Agreed by phone', 'charge-1');
    $held = marketplaceHttp()->addInvoiceItem('org_m', 'Goodwill', -90000, 'Outage', 'charge-2', 'org_m:labels');

    expect($item->id)->toBe('pii_1')
        ->and($item->amountMinor)->toBe(5000)
        ->and($item->reason)->toBe('Agreed by phone')
        ->and($item->isPendingApproval())->toBeFalse()
        ->and($held->isPendingApproval())->toBeTrue()
        ->and($held->approval)->toBe('blapr_1');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->hasHeader('Idempotency-Key', 'charge-1')
        && $request->data() === ['description' => 'Setup fee', 'amount_minor' => 5000, 'reason' => 'Agreed by phone']);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', 'charge-2')
        && $request->data() === ['description' => 'Goodwill', 'amount_minor' => -90000, 'reason' => 'Outage', 'reference' => 'org_m:labels']);
});

it('charges an app’s one-time plan with app_plan alone, the plan pricing it', function (): void {
    Http::fake(['billing.test/api/v1/subscriptions/org_m/invoice-items' => Http::response(['item' => [
        'id' => 'pii_2', 'description' => 'Shipping Labels · Setup', 'amount_minor' => 99500, 'currency' => 'DKK',
        'reason' => 'Marketplace app labels', 'status' => 'pending', 'invoice' => null, 'created_at' => '2026-12-19T10:00:00+00:00',
    ]], 201)]);

    $item = marketplaceHttp()->chargeAppPlan('org_m', 'labels', 'setup', 'install-1');
    marketplaceHttp()->chargeAppPlan('org_m', 'labels', 'setup', 'install-2', 'org_m:labels');

    expect($item->description)->toBe('Shipping Labels · Setup')
        ->and($item->amountMinor)->toBe(99500);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://billing.test/api/v1/subscriptions/org_m/invoice-items'
        && $request->hasHeader('Idempotency-Key', 'install-1')
        && $request->data() === ['app_plan' => 'labels/setup']);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', 'install-2')
        && $request->data() === ['app_plan' => 'labels/setup', 'reference' => 'org_m:labels']);
});

it('reads Billing’s code off a refusal', function (): void {
    Http::fake([
        'billing.test/api/v1/subscriptions' => Http::response(['error' => 'app_reference_required', 'message' => 'Subscribe to an app plan with the reference {organization}:labels.'], 422),
        'billing.test/api/v1/subscriptions/org_m/cancel' => Http::response(['error' => 'app_cancels_at_period_end', 'message' => 'A marketplace app subscription is cancelled at the end of its period.'], 422),
        'billing.test/api/v1/subscriptions/org_m/invoice-items' => Http::response(['error' => 'app_plan_unavailable', 'message' => 'No one-time plan of that app is on sale under this product.'], 422),
        'billing.test/api/v1/marketplace/apps/labels' => Http::response(['error' => 'Plan pro: a recurring plan needs prices.'], 422),
    ]);
    $refusal = static function (callable $call): BillingRefused {
        try {
            $call();
        } catch (BillingRefused $refused) {
            return $refused;
        }

        throw new RuntimeException('Billing did not refuse.');
    };

    expect($refusal(fn () => marketplaceHttp()->subscribe('org_m', 'app-labels-pro', reference: 'org_m'))->errorCode())->toBe('app_reference_required')
        ->and($refusal(fn () => marketplaceHttp()->cancel('org_m', false, reference: 'org_m:labels'))->errorCode())->toBe('app_cancels_at_period_end')
        ->and($refusal(fn () => marketplaceHttp()->chargeAppPlan('org_m', 'labels', 'pro', 'k'))->errorCode())->toBe('app_plan_unavailable')
        ->and($refusal(fn () => marketplaceHttp()->chargeAppPlan('org_m', 'labels', 'pro', 'k'))->status)->toBe(422)
        // A sentence is not a code.
        ->and($refusal(fn () => marketplaceHttp()->putMarketplaceApp('labels', reviewsApp()))->errorCode())->toBeNull();
});

it('says which contract a transport of its own is missing', function (): void {
    $billing = new BillingManagement(Mockery::mock(ManagementTransport::class));

    expect(fn () => $billing->putMarketplaceApp('reviews', reviewsApp()))->toThrow(UnsupportedOperation::class, 'putMarketplaceApp() needs a transport that implements')
        ->and(fn () => $billing->payee('org_dev'))->toThrow(UnsupportedOperation::class)
        ->and(fn () => $billing->cancel('org_m', reference: 'org_m:reviews'))->toThrow(UnsupportedOperation::class, 'cancel() needs a transport that implements Cbox\Billing\Client\Contracts\ReferencedSubscriptionTransport')
        ->and(fn () => $billing->addInvoiceItem('org_m', 'x', 1, 'y', 'k'))->toThrow(UnsupportedOperation::class)
        ->and(fn () => $billing->chargeAppPlan('org_m', 'labels', 'setup', 'k'))->toThrow(UnsupportedOperation::class, 'chargeAppPlan() needs a transport that implements Cbox\Billing\Client\Contracts\MarketplaceTransport');
});

// --- The fake -----------------------------------------------------------------------------

it('onboards a payee in the fake: pending, a link, then active', function (): void {
    $fake = new FakeManagementTransport;
    $billing = new BillingManagement($fake);

    expect($billing->payee('org_dev'))->toBeNull()
        ->and(fn () => $billing->payeeOnboardingLink('org_dev', 'https://c.test/r', 'https://c.test/f'))->toThrow(BillingRefused::class);

    $payee = $billing->putPayee('org_dev', ['business_name' => 'Dev ApS', 'country' => 'dk', 'vat_id' => 'DK12345678']);
    $link = $billing->payeeOnboardingLink('org_dev', 'https://c.test/r', 'https://c.test/f');

    expect($payee->status)->toBe('pending')
        ->and($payee->country)->toBe('DK')
        ->and($payee->payoutsEnabled)->toBeFalse()
        ->and($link->url)->toStartWith('https://')
        ->and($link->expiresAt)->not->toBeNull()
        ->and($billing->payee('org_dev')?->stripeAccount)->toStartWith('acct_');

    $fake->completePayeeOnboarding('org_dev');

    expect($billing->payee('org_dev')?->status)->toBe('active')
        ->and($billing->payee('org_dev')?->payoutsEnabled)->toBeTrue()
        ->and(fn () => $billing->putPayee('org_x', ['business_name' => 'X', 'country' => 'Denmark', 'vat_id' => '1']))->toThrow(BillingRefused::class);
});

it('charges an installation on its own subscription in the fake, leaving the organization’s plan alone', function (): void {
    $fake = (new FakeManagementTransport)
        ->withPlan(new Plan('commerce-pro', 'Commerce Pro', 19_900, 'DKK', 'month', []))
        ->withSubscription('org_m', new Subscription('commerce-pro', 'active', new DateTimeImmutable('-1 day'), new DateTimeImmutable('+1 month'), new DateTimeImmutable('+1 month')))
        ->withUsageEventMeter('reviews.sent');
    $billing = new BillingManagement($fake);
    $app = $billing->putMarketplaceApp('reviews', reviewsApp());

    expect($app->created)->toBeTrue()
        ->and($app->plan('pro')?->billingPlan)->toBe('app-reviews-pro')
        ->and($app->plan('metered')?->cap?->toArray())->toBe(['units' => 1000])
        ->and($app->plan('metered')?->meterKey)->toBe('app.reviews.sent')
        ->and($app->plan('metered')?->name)->toBe('Reviews · Pay per review')
        ->and($billing->marketplaceApp('reviews')->plans)->toHaveCount(4);

    $billing->subscribe('org_m', 'app-reviews-pro', reference: 'org_m:reviews');

    expect($billing->subscription('org_m', 'org_m:reviews')?->plan)->toBe('app-reviews-pro')
        ->and($billing->subscription('org_m', 'org_m:reviews')?->organizationRef)->toBe('org_m')
        ->and($billing->subscription('org_m')?->plan)->toBe('commerce-pro');

    $billing->ingestUsageEvents('org_m', [new UsageEvent('evt_1', 'reviews.sent', 2, new DateTimeImmutable, 'commerce')], 'org_m:reviews');
    $item = $billing->chargeAppPlan('org_m', 'reviews', 'import', 'charge-1', 'org_m:reviews');
    $again = $billing->chargeAppPlan('org_m', 'reviews', 'import', 'charge-1', 'org_m:reviews');
    $plain = $billing->addInvoiceItem('org_m', 'Setup help', 5_000, 'Agreed by phone', 'charge-2');
    $canceled = $billing->cancel('org_m', reference: 'org_m:reviews');

    expect($fake->recordedUsageEvents('org_m', 'org_m:reviews'))->toHaveCount(1)
        ->and($fake->recordedUsageEvents('org_m'))->toBe([])
        ->and($item->amountMinor)->toBe(29_900)
        ->and($item->description)->toBe('Reviews · Import')
        ->and($item->currency)->toBe('DKK')
        ->and($again->id)->toBe($item->id)
        ->and($fake->invoiceItems('org_m', 'org_m:reviews'))->toHaveCount(1)
        ->and($fake->invoiceItems('org_m', 'org_m:reviews')[0]['app_plan'])->toBe('reviews/import')
        ->and($fake->invoiceItems('org_m'))->toHaveCount(1)
        ->and($plain->amountMinor)->toBe(5_000)
        ->and($canceled->renewsAt)->toBeNull()
        ->and($billing->subscription('org_m')?->renewsAt)->not->toBeNull();
});

it('refuses in the fake what Billing refuses for an app, with its code', function (): void {
    $fake = (new FakeManagementTransport)
        ->withPlan(new Plan('commerce-pro', 'Commerce Pro', 19_900, 'DKK', 'month', []))
        ->withSubscription('org_m', new Subscription('commerce-pro', 'active', new DateTimeImmutable('-1 day'), new DateTimeImmutable('+1 month')));
    $billing = new BillingManagement($fake);
    $billing->putMarketplaceApp('reviews', reviewsApp());
    $code = static function (callable $call): ?string {
        try {
            $call();
        } catch (BillingRefused $refused) {
            return $refused->errorCode() ?? 'refused without a code';
        }

        return null;
    };

    expect($code(fn () => $billing->subscribe('org_n', 'app-reviews-pro')))->toBe('app_reference_required')
        ->and($code(fn () => $billing->subscribe('org_n', 'app-reviews-pro', reference: 'org_n:other')))->toBe('app_reference_required')
        ->and($code(fn () => $billing->subscribe('org_n', 'app-reviews-import', reference: 'org_n:reviews')))->toBe('app_plan_unavailable')
        ->and($code(fn () => $billing->changePlan('org_m', 'app-reviews-pro')))->toBe('app_plan_unavailable')
        ->and($code(fn () => $billing->chargeAppPlan('org_m', 'reviews', 'pro', 'k1')))->toBe('app_plan_unavailable')
        ->and($code(fn () => $billing->chargeAppPlan('org_m', 'reviews', 'nope', 'k2')))->toBe('app_plan_unavailable');

    $billing->subscribe('org_m', 'app-reviews-pro', reference: 'org_m:reviews');

    expect($code(fn () => $billing->cancel('org_m', false, reference: 'org_m:reviews')))->toBe('app_cancels_at_period_end')
        ->and($code(fn () => $billing->changePlan('org_m', 'commerce-pro', reference: 'org_m:reviews')))->toBe('app_plan_unavailable')
        ->and($code(fn () => $billing->changePlan('org_m', 'app-reviews-metered', reference: 'org_m:reviews')))->toBeNull()
        ->and($code(fn () => $billing->cancel('org_m', false)))->toBeNull()
        ->and($code(fn () => $billing->chargeAppPlan('org_m', 'reviews', 'import', 'k3', 'org_m:other')))->toBe('refused without a code');
});

it('tells subscribers of a raised plan in the fake, and retires a plan left out', function (): void {
    $billing = new BillingManagement(new FakeManagementTransport);
    $billing->putMarketplaceApp('reviews', reviewsApp());
    $billing->subscribe('org_m', 'app-reviews-pro', reference: 'org_m:reviews');
    $raised = reviewsApp();
    $raised['plans'] = [['key' => 'pro', 'model' => 'recurring', 'prices' => ['DKK' => 5900, 'EUR' => 800], 'interval' => 'month']];

    $app = $billing->putMarketplaceApp('reviews', $raised);

    expect($app->created)->toBeFalse()
        ->and($app->plan('pro')?->version)->toBe(2)
        ->and($app->priceChanges[0]->toArray())->toBe(['plan' => 'app-reviews-pro', 'version' => 2, 'moved_now' => 0, 'noticed' => 1, 'notice_days' => 30])
        ->and($app->plan('import')?->active)->toBeFalse()
        ->and(fn () => $billing->putMarketplaceApp('reviews', ['name' => 'Reviews', 'payee' => 'org_dev', 'plans' => [['key' => 'metered', 'model' => 'usage', 'meter' => 'sent', 'unit_price' => ['DKK' => 1]]]]))
        ->toThrow(BillingRefused::class);
});

it('answers statements and their PDF in the fake', function (): void {
    $fake = (new FakeManagementTransport)->withPayeeStatement('org_dev', new PayeeStatement('2026-11', 'DKK', 100_000, 20_000, 0, 80_000, 0, new PayeePayout('scheduled', 80_000)));
    $billing = new BillingManagement($fake);

    expect(fn () => $billing->payeeStatement('org_dev', '2026-11'))->toThrow(BillingRefused::class);

    $billing->putPayee('org_dev', ['business_name' => 'Dev ApS', 'country' => 'DK', 'vat_id' => 'DK12345678']);

    expect($billing->payeeStatement('org_dev', '2026-11')->net)->toBe(80_000)
        ->and($billing->payeeStatement('org_dev', '2026-11')->payout?->status)->toBe('scheduled')
        ->and($billing->payeeStatement('org_dev', '2026-10')->gross)->toBe(0)
        ->and($billing->payeeStatement('org_dev', '2026-10')->payout)->toBeNull()
        ->and($billing->payeeStatementPdf('org_dev', '2026-11'))->toStartWith('%PDF-');
});
