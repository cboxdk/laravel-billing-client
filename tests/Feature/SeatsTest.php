<?php

declare(strict_types=1);

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\BillingRefused;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\ValueObjects\Subscription;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function seatsOverHttp(): BillingManagement
{
    return new BillingManagement(new HttpManagementTransport(app(HttpFactory::class), 'https://billing.test/api/v1', 'secret-token'));
}

it('sets the seats over HTTP with an idempotency key and reads a reduction waiting for the period end', function (): void {
    Http::fake([
        'billing.test/api/v1/subscriptions/org_a/seats' => Http::response([
            'purchased' => 12, 'pending_seats' => 8, 'pending_effective_at' => '2027-01-01T00:00:00+00:00', 'assigned' => 0,
        ]),
    ]);

    $seats = seatsOverHttp()->setSeats('org_a', 8, 'seats-1');

    expect($seats->purchased)->toBe(12)
        ->and($seats->pendingSeats)->toBe(8)
        ->and($seats->pendingEffectiveAt?->format('Y-m-d'))->toBe('2027-01-01');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://billing.test/api/v1/subscriptions/org_a/seats'
        && $request->hasHeader('Idempotency-Key', 'seats-1')
        && $request['seats'] === 8);
});

it('refuses fewer than one seat before any request', function (): void {
    Http::fake();

    expect(fn () => seatsOverHttp()->setSeats('org_a', 0, 'seats-1'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('adds seats at once in the fake and keeps a reduction for the period end', function (): void {
    $this->managementTransport()->withSubscription('org_a', new Subscription('team', 'active', seats: 3));
    $billing = new BillingManagement($this->managementTransport());

    $up = $billing->setSeats('org_a', 5, 'up');
    $down = $billing->setSeats('org_a', 2, 'down');

    expect($up->purchased)->toBe(5)
        ->and($down->purchased)->toBe(5)
        ->and($down->pendingSeats)->toBe(2)
        ->and($billing->subscription('org_a')?->seats)->toBe(5)
        ->and($billing->setSeats('org_a', 5, 'keep')->pendingSeats)->toBeNull();
});

it('answers a 404 for seats without a subscription', function (): void {
    expect(fn () => new BillingManagement($this->managementTransport())->setSeats('org_none', 2, 'k'))->toThrow(BillingRefused::class);
});
