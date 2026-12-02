<?php

declare(strict_types=1);

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Enums\PortalSection;
use Cbox\Billing\Client\Exceptions\BillingRefused;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;

function hostedHttp(): BillingManagement
{
    return new BillingManagement(new HttpManagementTransport(app(HttpFactory::class), 'https://billing.test/api/v1', 'secret-token'));
}

it('sends seats and cancel_url with a checkout only when given', function (): void {
    Http::fake(['billing.test/api/v1/checkout-sessions' => Http::response(['url' => 'https://billing.test/pay/cs_1'], 201)]);

    hostedHttp()->createCheckoutSession('org_a', 'team', 'https://app.test/done');
    hostedHttp()->createCheckoutSession('org_a', 'team', 'https://app.test/done', seats: 3, cancelUrl: 'https://app.test/billing');
    hostedHttp()->createCheckoutSession('org_a', 'team', 'https://app.test/done', coupon: ' LAUNCH ', cancelUrl: 'https://app.test/billing');

    $sent = Http::recorded()->map(fn (array $pair): array => $pair[0]->data())->all();

    expect($sent[0])->toBe(['org' => 'org_a', 'plan' => 'team', 'return_url' => 'https://app.test/done'])
        ->and($sent[1])->toBe(['org' => 'org_a', 'plan' => 'team', 'return_url' => 'https://app.test/done', 'seats' => 3, 'cancel_url' => 'https://app.test/billing'])
        ->and($sent[2])->toBe(['org' => 'org_a', 'plan' => 'team', 'return_url' => 'https://app.test/done', 'coupon' => 'LAUNCH', 'cancel_url' => 'https://app.test/billing']);
});

it('refuses zero seats before asking billing', function (): void {
    Http::fake();

    expect(fn () => hostedHttp()->createCheckoutSession('org_a', 'team', 'https://app.test/done', seats: 0))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('turns a seat count outside the plan into BillingRefused', function (): void {
    Http::fake(['billing.test/api/v1/checkout-sessions' => Http::response(['code' => 'seats_out_of_range', 'error' => 'Plan [team] is bought for 2 to 20 users.', 'min_seats' => 2, 'max_seats' => 20], 422)]);

    expect(fn () => hostedHttp()->createCheckoutSession('org_a', 'team', 'https://app.test/done', seats: 50))
        ->toThrow(BillingRefused::class);
});

it('sends all_products only when asked, with or without a section', function (): void {
    Http::fake(['billing.test/api/v1/portal-sessions' => Http::response(['url' => 'https://billing.test/portal/t'], 201)]);

    hostedHttp()->createPortalSession('org_a', 'https://app.test/settings');
    hostedHttp()->createPortalSession('org_a', 'https://app.test/settings', allProducts: true);
    hostedHttp()->createPortalSession('org_a', 'https://app.test/settings', section: 'subscriptions', allProducts: true);

    $sent = Http::recorded()->map(fn (array $pair): array => $pair[0]->data())->all();

    expect($sent[0])->toBe(['org' => 'org_a', 'return_url' => 'https://app.test/settings'])
        ->and($sent[1])->toBe(['org' => 'org_a', 'return_url' => 'https://app.test/settings', 'all_products' => true])
        ->and($sent[2])->toBe(['org' => 'org_a', 'return_url' => 'https://app.test/settings', 'section' => PortalSection::Subscriptions->value, 'all_products' => true]);
});

it('opens the fake portal on every product when asked', function (): void {
    $fake = $this->managementTransport();

    expect($fake->createPortalSession('org_a', 'https://app.test/s', allProducts: true)->url)->toEndWith('?all=1')
        ->and($fake->createPortalSession('org_a', 'https://app.test/s')->url)->not->toContain('all=1')
        ->and($fake->createPortalSession('org_a', 'https://app.test/s', section: PortalSection::Invoices, allProducts: true)->url)->not->toContain('all=1');
});

it('opens the plan change filled in: the plan, the users and a trimmed code, nothing that was not given', function (): void {
    Http::fake(['billing.test/api/v1/portal-sessions' => Http::response(['url' => 'https://billing.test/portal/t/subscriptions'], 201)]);

    hostedHttp()->openPlanChange('org_a', 'team', 'https://app.test/settings', seats: 4, coupon: '  LAUNCH ');
    hostedHttp()->openPlanChange('org_a', 'pro', 'https://app.test/settings', coupon: ' ');

    $sent = Http::recorded()->map(fn (array $pair): array => $pair[0]->data())->all();

    expect($sent[0])->toBe(['org' => 'org_a', 'return_url' => 'https://app.test/settings', 'section' => 'subscriptions', 'plan' => 'team', 'seats' => 4, 'coupon' => 'LAUNCH'])
        ->and($sent[1])->toBe(['org' => 'org_a', 'return_url' => 'https://app.test/settings', 'section' => 'subscriptions', 'plan' => 'pro']);
});

it('turns a code Billing will not apply to the plan change into BillingRefused with its code', function (): void {
    Http::fake(['billing.test/api/v1/portal-sessions' => Http::response(['code' => 'coupon_invalid', 'error' => 'That code does not apply.'], 422)]);

    try {
        hostedHttp()->openPlanChange('org_a', 'team', 'https://app.test/settings', coupon: 'NOPE');
        $this->fail('Expected BillingRefused.');
    } catch (BillingRefused $e) {
        expect($e->status)->toBe(422)->and($e->body)->toContain('coupon_invalid');
    }
});

it('opens the fake portal on the filled-in plan change', function (): void {
    expect($this->managementTransport()->openPlanChange('org_a', 'team', 'https://app.test/s', seats: 3, coupon: 'X')->url)->toEndWith('/subscriptions?plan=team&seats=3&coupon=X#plan');
});
