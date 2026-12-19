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
            ['key' => 'free', 'model' => 'free', 'prices' => ['DKK' => 0, 'EUR' => 0]],
            ['key' => 'pro', 'model' => 'recurring', 'prices' => ['DKK' => 4900, 'EUR' => 659], 'interval' => 'month', 'trial_days' => 14],
            ['key' => 'metered', 'model' => 'usage', 'prices' => ['DKK' => 0, 'EUR' => 0], 'meter' => 'reviews.sent',
                'unit_price' => ['DKK' => 50, 'EUR' => 7], 'cap' => ['DKK' => 50000, 'EUR' => 6700], 'base' => ['DKK' => 1000, 'EUR' => 134]],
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

it('puts an app with its plans and reads each plan’s Billing plan key', function (): void {
    $answer = reviewsApp();
    $answer['key'] = 'reviews';
    $answer['plans'][1]['billing_plan'] = 'app-reviews-pro';
    Http::fake(['billing.test/api/v1/marketplace/apps/reviews' => Http::response(['app' => $answer])]);

    $app = marketplaceHttp()->putMarketplaceApp('reviews', reviewsApp());

    expect($app->key)->toBe('reviews')
        ->and($app->payee)->toBe('org_dev')
        ->and($app->platformFeeBp)->toBe(2000)
        ->and($app->taxClass)->toBe('digital_service')
        ->and($app->plan('pro')?->billingPlan)->toBe('app-reviews-pro')
        ->and($app->plan('pro')?->prices)->toBe(['DKK' => 4900, 'EUR' => 659])
        ->and($app->plan('pro')?->trialDays)->toBe(14)
        // Without `billing_plan` it is the name Billing gives it.
        ->and($app->plan('metered')?->billingPlan)->toBe('app-reviews-metered')
        ->and($app->plan('metered')?->unitPrice)->toBe(['DKK' => 50, 'EUR' => 7])
        ->and($app->plan('metered')?->cap)->toBe(['DKK' => 50000, 'EUR' => 6700])
        ->and($app->plan('metered')?->base)->toBe(['DKK' => 1000, 'EUR' => 134])
        ->and($app->plan('import')?->model)->toBe('one_time');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://billing.test/api/v1/marketplace/apps/reviews'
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
        ->and(fn () => marketplaceHttp()->payee('org_route'))->toThrow(BillingRefused::class);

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

it('adds an invoice item for an app plan, and reads one held for approval', function (): void {
    Http::fakeSequence('billing.test/api/v1/subscriptions/org_m/invoice-items')
        ->push(['item' => ['id' => 'pii_1', 'description' => 'Reviews import', 'amount_minor' => 29900, 'currency' => 'DKK',
            'reason' => 'app install', 'status' => 'pending', 'invoice' => null, 'created_at' => '2026-12-19T10:00:00+00:00']], 201)
        ->push(['status' => 'pending_approval', 'approval' => 'blapr_1'], 202);

    $item = marketplaceHttp()->addInvoiceItem('org_m', 'org_m:reviews', 'Reviews import', 29900, 'app install', 'charge-1', 'app-reviews-import');
    $held = marketplaceHttp()->addInvoiceItem('org_m', 'org_m:reviews', 'Reviews import', 29900, 'app install', 'charge-2');

    expect($item->id)->toBe('pii_1')
        ->and($item->amountMinor)->toBe(29900)
        ->and($item->isPendingApproval())->toBeFalse()
        ->and($held->isPendingApproval())->toBeTrue()
        ->and($held->approval)->toBe('blapr_1');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->hasHeader('Idempotency-Key', 'charge-1')
        && $request->data() === ['reference' => 'org_m:reviews', 'description' => 'Reviews import', 'amount_minor' => 29900, 'reason' => 'app install', 'app_plan' => 'app-reviews-import']);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', 'charge-2') && ! array_key_exists('app_plan', $request->data()));
});

it('says which contract a transport of its own is missing', function (): void {
    $billing = new BillingManagement(Mockery::mock(ManagementTransport::class));

    expect(fn () => $billing->putMarketplaceApp('reviews', reviewsApp()))->toThrow(UnsupportedOperation::class, 'putMarketplaceApp() needs a transport that implements')
        ->and(fn () => $billing->payee('org_dev'))->toThrow(UnsupportedOperation::class)
        ->and(fn () => $billing->cancel('org_m', reference: 'org_m:reviews'))->toThrow(UnsupportedOperation::class, 'cancel() needs a transport that implements Cbox\Billing\Client\Contracts\ReferencedSubscriptionTransport')
        ->and(fn () => $billing->addInvoiceItem('org_m', 'org_m:reviews', 'x', 1, 'y', 'k'))->toThrow(UnsupportedOperation::class);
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

    expect($app->plan('pro')?->billingPlan)->toBe('app-reviews-pro')
        ->and($billing->marketplaceApp('reviews')->plans)->toHaveCount(4);

    $billing->subscribe('org_m', 'app-reviews-pro', reference: 'org_m:reviews');

    expect($billing->subscription('org_m', 'org_m:reviews')?->plan)->toBe('app-reviews-pro')
        ->and($billing->subscription('org_m', 'org_m:reviews')?->organizationRef)->toBe('org_m')
        ->and($billing->subscription('org_m')?->plan)->toBe('commerce-pro');

    $billing->ingestUsageEvents('org_m', [new UsageEvent('evt_1', 'reviews.sent', 2, new DateTimeImmutable, 'commerce')], 'org_m:reviews');
    $item = $billing->addInvoiceItem('org_m', 'org_m:reviews', 'Reviews import', 29_900, 'app install', 'charge-1', 'app-reviews-import');
    $again = $billing->addInvoiceItem('org_m', 'org_m:reviews', 'Reviews import', 29_900, 'app install', 'charge-1', 'app-reviews-import');
    $canceled = $billing->cancel('org_m', reference: 'org_m:reviews');

    expect($fake->recordedUsageEvents('org_m', 'org_m:reviews'))->toHaveCount(1)
        ->and($fake->recordedUsageEvents('org_m'))->toBe([])
        ->and($again->id)->toBe($item->id)
        ->and($fake->invoiceItems('org_m', 'org_m:reviews'))->toHaveCount(1)
        ->and($fake->invoiceItems('org_m', 'org_m:reviews')[0]['app_plan'])->toBe('app-reviews-import')
        ->and($canceled->renewsAt)->toBeNull()
        ->and($billing->subscription('org_m')?->renewsAt)->not->toBeNull()
        ->and(fn () => $billing->addInvoiceItem('org_m', 'org_m:reviews', 'x', 100, 'y', 'charge-2', 'app-unknown-plan'))->toThrow(BillingRefused::class)
        ->and(fn () => $billing->addInvoiceItem('org_m', 'org_m:other', 'x', 100, 'y', 'charge-3'))->toThrow(BillingRefused::class);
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
