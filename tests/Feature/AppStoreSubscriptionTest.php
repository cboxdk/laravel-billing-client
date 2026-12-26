<?php

declare(strict_types=1);

use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Http\SubscriptionPayload;
use Cbox\Billing\Client\ValueObjects\AppStoreSubscription;
use Cbox\Billing\Client\ValueObjects\Subscription;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;

/*
 * 0.8.1: the `channel` and `app_store` block on a subscription read and the change feed (Billing
 * ADR 0004). An older server sends neither: the subscription reads as sold by Billing.
 */

function appStoreManagement(): HttpManagementTransport
{
    return new HttpManagementTransport(app(HttpFactory::class), 'https://billing.test/api/v1', 'secret-token');
}

/** @return array<string, mixed> */
function appStoreFeedRow(string $ref, array $overrides = []): array
{
    return array_merge([
        'id' => 'sub_'.str_pad($ref, 22, '0', STR_PAD_LEFT),
        'organization_id' => '01JBX7Q3W9T0S2M4V6Y8Z1A3C7',
        'organization_ref' => $ref,
        'plan' => 'minder-plus',
        'product' => 'cbox-minder',
        'status' => 'active',
        'paused' => false,
        'seats' => 1,
        'period_start' => '2026-12-01T00:00:00+00:00',
        'period_end' => '2027-01-01T00:00:00+00:00',
        'cancel_at_period_end' => false,
        'updated_at' => '2026-12-20T09:00:00+00:00',
    ], $overrides);
}

/** @return array<string, mixed> */
function appStoreBlock(array $overrides = []): array
{
    return array_merge([
        'active' => true,
        'status' => 'grace_period',
        'serves_bought_plan' => true,
        'renews' => true,
        'plan' => 'minder-plus',
        'product_id' => 'dk.cbox.minder.plus.monthly',
        'environment' => 'Production',
        'expires_at' => '2026-12-31T10:00:00+00:00',
        'charged_by' => 'apple',
        'manage_url' => 'https://apps.apple.com/account/subscriptions',
    ], $overrides);
}

it('reads an App Store subscription with its channel and Apple status', function (): void {
    Http::fake([
        'billing.test/api/v1/subscriptions/org_a' => Http::response([
            'subscription' => [
                'plan' => 'minder-plus',
                'status' => 'active',
                'channel' => 'app_store',
                'app_store' => appStoreBlock(),
            ],
        ]),
    ]);

    $subscription = appStoreManagement()->subscription('org_a');
    $appStore = $subscription?->appStore;

    expect($subscription?->channel)->toBe(Subscription::CHANNEL_APP_STORE)
        ->and($subscription?->isAppStore())->toBeTrue()
        ->and($appStore)->toBeInstanceOf(AppStoreSubscription::class)
        ->and($appStore?->active)->toBeTrue()
        ->and($appStore?->status)->toBe(AppStoreSubscription::STATUS_GRACE_PERIOD)
        ->and($appStore?->isRetrying())->toBeTrue()
        ->and($appStore?->hasEnded())->toBeFalse()
        ->and($appStore?->servesBoughtPlan)->toBeTrue()
        ->and($appStore?->plan)->toBe('minder-plus')
        ->and($appStore?->productId)->toBe('dk.cbox.minder.plus.monthly')
        ->and($appStore?->expiresAt?->format('Y-m-d'))->toBe('2026-12-31')
        ->and($appStore?->chargedBy)->toBe('apple')
        ->and($appStore?->manageUrl)->toBe(AppStoreSubscription::MANAGE_URL);
});

it('reads an App Store subscription Apple ended', function (): void {
    Http::fake([
        'billing.test/api/v1/subscriptions/org_a' => Http::response([
            'subscription' => [
                'plan' => 'free',
                'status' => 'active',
                'channel' => 'billing',
                'app_store' => appStoreBlock(['active' => false, 'status' => 'refunded', 'serves_bought_plan' => false, 'renews' => false]),
            ],
        ]),
    ]);

    $subscription = appStoreManagement()->subscription('org_a');

    expect($subscription?->isAppStore())->toBeFalse()
        ->and($subscription?->appStore?->active)->toBeFalse()
        ->and($subscription?->appStore?->hasEnded())->toBeTrue();
});

it('reads an older server subscription as sold by Billing', function (): void {
    Http::fake([
        'billing.test/api/v1/subscriptions/org_a' => Http::response([
            'subscription' => ['plan' => 'pro', 'status' => 'active'],
        ]),
    ]);

    $subscription = appStoreManagement()->subscription('org_a');

    expect($subscription?->channel)->toBe(Subscription::CHANNEL_BILLING)
        ->and($subscription?->isAppStore())->toBeFalse()
        ->and($subscription?->appStore)->toBeNull();
});

it('reads the channel and App Store block on the change feed', function (): void {
    $older = appStoreFeedRow('8');

    Http::fake([
        'billing.test/api/v1/subscriptions' => Http::response([
            'data' => [
                appStoreFeedRow('7', ['channel' => 'app_store', 'app_store' => appStoreBlock(['status' => 'renewing'])]),
                $older,
            ],
            'has_more' => false,
            'next_cursor' => null,
        ]),
    ]);

    [$appStore, $web] = appStoreManagement()->subscriptions()->data;

    expect($appStore->isAppStore())->toBeTrue()
        ->and($appStore->appStore?->status)->toBe(AppStoreSubscription::STATUS_RENEWING)
        ->and($web->channel)->toBe(Subscription::CHANNEL_BILLING)
        ->and($web->appStore)->toBeNull();
});

it('keeps the channel and App Store block through the kept copy', function (): void {
    $subscription = SubscriptionPayload::subscription([
        'plan' => 'minder-plus',
        'status' => 'active',
        'channel' => 'app_store',
        'app_store' => appStoreBlock(),
    ], 'subscription');

    $again = SubscriptionPayload::subscription(SubscriptionPayload::toArray($subscription), 'subscription');

    expect($again->isAppStore())->toBeTrue()
        ->and($again->appStore?->toArray())->toBe($subscription->appStore?->toArray());
});

it('ignores an App Store block without a status', function (): void {
    expect(AppStoreSubscription::fromArray(['active' => true]))->toBeNull()
        ->and(AppStoreSubscription::fromArray(null))->toBeNull();
});
