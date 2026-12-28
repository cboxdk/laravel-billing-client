<?php

declare(strict_types=1);

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Contracts\ManagementTransport;
use Cbox\Billing\Client\Exceptions\BillingRefused;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\Exceptions\UnsupportedOperation;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\Plan;
use Cbox\Billing\Client\ValueObjects\PlanPrice;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * A plan sold by the month and by the year: its prices, and subscribe, change and checkout at one
 * of them (Billing's `interval`).
 */

function intervalsOverHttp(): BillingManagement
{
    return new BillingManagement(new HttpManagementTransport(app(HttpFactory::class), 'https://billing.test/api/v1', 'secret-token'));
}

function yearlyPlan(string $key = 'horses-3', int $month = 3120): Plan
{
    return new Plan($key, '3 horses', $month, 'DKK', 'month', [], [], 'cbox-foderplan', prices: [
        new PlanPrice('month', $month, 'DKK'), new PlanPrice('year', $month * 10, 'DKK'),
    ]);
}

it('reads every interval a plan is sold at, and only its own from a server that sends none', function (): void {
    Http::fake(['billing.test/api/v1/plans*' => Http::response(['currency' => 'DKK', 'data' => [
        ['key' => 'horses-3', 'name' => '3 horses', 'interval' => 'month', 'price' => ['minor' => 3120, 'currency' => 'DKK'],
            'prices' => [['interval' => 'month', 'minor' => 3120, 'currency' => 'DKK'], ['interval' => 'year', 'minor' => 31200, 'currency' => 'dkk']]],
        ['key' => 'old', 'name' => 'Old', 'interval' => 'month', 'price' => ['minor' => 900, 'currency' => 'DKK']],
    ], 'has_more' => false])]);

    [$plan, $old] = intervalsOverHttp()->plans('DKK');

    expect($plan->priceAt('year'))->toBe(31200)->and($plan->priceAt('month'))->toBe(3120)->and($plan->priceAt('week'))->toBeNull()
        ->and($plan->prices)->toHaveCount(2)->and($plan->prices[1]->currency)->toBe('DKK')
        ->and($old->prices)->toBeNull()->and($old->priceAt('month'))->toBe(900)->and($old->priceAt('year'))->toBeNull();
});

it('refuses a prices entry it cannot read rather than reading the plan as not sold by the year', function (): void {
    Http::fake(['billing.test/api/v1/plans*' => Http::response(['currency' => 'DKK', 'data' => [
        ['key' => 'horses-3', 'name' => '3 horses', 'interval' => 'month', 'price' => ['minor' => 3120, 'currency' => 'DKK'],
            'prices' => [['interval' => 'year', 'minor' => '31200.5', 'currency' => 'DKK']]],
    ], 'has_more' => false])]);

    expect(fn () => intervalsOverHttp()->plans('DKK'))->toThrow(TransportException::class);
});

it('sends interval on subscribe, change and checkout only when one is named', function (): void {
    Http::fake([
        'billing.test/api/v1/subscriptions' => Http::response(['subscription' => ['plan' => 'horses-3', 'status' => 'active']], 201),
        'billing.test/api/v1/subscriptions/org_a/change' => Http::response(json_decode((string) file_get_contents(__DIR__.'/../Fixtures/server/change.json'), true)['body']),
        'billing.test/api/v1/checkout-sessions' => Http::response(['url' => 'https://billing.test/checkout/1', 'expires_at' => null], 201),
    ]);
    $billing = intervalsOverHttp();

    $billing->subscribe('org_a', 'horses-3', 'sub-1', billingAnchorDate: new DateTimeImmutable('2027-01-21 10:00', new DateTimeZone('Europe/Copenhagen')), interval: 'year');
    $billing->subscribe('org_a', 'horses-3');
    $billing->changePlan('org_a', 'horses-5', 'chg-1', interval: 'month');
    $billing->createCheckoutSession('org_a', 'horses-3', 'https://app.test/billing', 'DKK', coupon: ' ', interval: 'year');

    $sent = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0]);
    expect($sent[0]->data())->toBe(['org' => 'org_a', 'plan' => 'horses-3', 'billing_anchor_date' => '2027-01-21', 'interval' => 'year'])
        ->and($sent[0]->header('Idempotency-Key'))->toBe(['sub-1'])
        ->and($sent[1]->data())->toBe(['org' => 'org_a', 'plan' => 'horses-3'])
        ->and($sent[2]->data())->toBe(['plan' => 'horses-5', 'interval' => 'month'])
        ->and($sent[3]->data())->toBe(['org' => 'org_a', 'plan' => 'horses-3', 'return_url' => 'https://app.test/billing', 'currency' => 'DKK', 'interval' => 'year']);
});

it('keeps the interval in the fake and refuses one the plan is not sold at, as Billing does', function (): void {
    $fake = (new FakeManagementTransport)->withPlan(yearlyPlan())->withPlan(yearlyPlan('horses-5', 4720))
        ->withPlan(new Plan('monthly', 'Monthly', 500, 'DKK', 'month', []));
    $billing = new BillingManagement($fake);

    $billing->subscribe('org_a', 'horses-3', interval: 'year');
    expect($fake->subscriptionInterval('org_a'))->toBe('year')->and($fake->subscription('org_a')?->plan)->toBe('horses-3');

    $billing->changePlan('org_a', 'horses-5', interval: 'month');
    expect($fake->subscriptionInterval('org_a'))->toBe('month')->and($fake->subscription('org_a')?->plan)->toBe('horses-5');

    $billing->createCheckoutSession('org_b', 'horses-5', 'https://app.test/billing', interval: 'year');
    expect($fake->checkoutSessions()[0]['interval'])->toBe('year');

    expect(fn () => $billing->changePlan('org_a', 'monthly', interval: 'year'))->toThrow(BillingRefused::class)
        ->and(fn () => $billing->subscribe('org_c', 'monthly', interval: 'year'))->toThrow(BillingRefused::class)
        ->and($fake->subscription('org_a')?->plan)->toBe('horses-5')->and($fake->subscription('org_c'))->toBeNull()
        ->and($billing->plans('DKK')[0]->priceAt('year'))->toBe(31200);
});

it('needs the interval contract of a transport of your own only when an interval is named', function (): void {
    $transport = Mockery::mock(ManagementTransport::class);
    $billing = new BillingManagement($transport);

    expect(fn () => $billing->subscribe('org_a', 'horses-3', interval: 'year'))->toThrow(UnsupportedOperation::class)
        ->and(fn () => $billing->changePlan('org_a', 'horses-3', interval: 'year'))->toThrow(UnsupportedOperation::class)
        ->and(fn () => $billing->changePlan('org_a', 'horses-3', reference: 'org_a:labels', interval: 'year'))->toThrow(InvalidArgumentException::class);
});
