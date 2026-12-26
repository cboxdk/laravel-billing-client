<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * A subscription bought in the App Store (Billing ADR 0004), as Apple's App Store Server
 * Notifications say it stands: the `app_store` block of a subscription read and of the change feed.
 *
 * Show it as "Subscription via App Store" and send people to {@see $manageUrl} to change or
 * cancel it, in the Settings on their iPhone. Apple charges for it and handles the receipt, VAT
 * and refunds: Billing refuses every change, cancel and payment call for it (409
 * `app_store_subscription`), so offer none.
 *
 * `status` is one of the STATUS_* constants: `renewing`, `expiring` (auto-renew off),
 * `grace_period` (Apple retries while the plan serves), `billing_retry` (Apple retries, the free
 * plan serves meanwhile), `expired`, `refunded` and `revoked` (ended at Apple; the free plan
 * serves). `active` is false once Apple ended it.
 *
 * Since 0.8.1. An older Billing sends no block: {@see Subscription::$appStore} reads null.
 */
readonly class AppStoreSubscription
{
    public const string STATUS_RENEWING = 'renewing';

    public const string STATUS_EXPIRING = 'expiring';

    public const string STATUS_GRACE_PERIOD = 'grace_period';

    public const string STATUS_BILLING_RETRY = 'billing_retry';

    public const string STATUS_EXPIRED = 'expired';

    public const string STATUS_REFUNDED = 'refunded';

    public const string STATUS_REVOKED = 'revoked';

    /** Where an App Store subscription is changed and cancelled. */
    public const string MANAGE_URL = 'https://apps.apple.com/account/subscriptions';

    public function __construct(
        public bool $active,
        public string $status,
        public bool $servesBoughtPlan = false,
        public bool $renews = false,
        public ?string $plan = null,
        public ?string $productId = null,
        public ?string $environment = null,
        public ?DateTimeImmutable $expiresAt = null,
        public string $chargedBy = 'apple',
        public string $manageUrl = self::MANAGE_URL,
    ) {}

    /** The block off the wire, or null when there is none (a subscription Apple never sold, or an older Billing). */
    public static function fromArray(mixed $raw): ?self
    {
        if (! is_array($raw) || ! is_string($raw['status'] ?? null) || $raw['status'] === '') {
            return null;
        }

        $string = static fn (string $key): ?string => is_string($raw[$key] ?? null) && $raw[$key] !== '' ? $raw[$key] : null;
        $expires = $string('expires_at');

        try {
            $expiresAt = $expires === null ? null : new DateTimeImmutable($expires);
        } catch (Throwable) {
            $expiresAt = null;
        }

        return new self(
            active: ($raw['active'] ?? false) === true,
            status: $raw['status'],
            servesBoughtPlan: ($raw['serves_bought_plan'] ?? false) === true,
            renews: ($raw['renews'] ?? false) === true,
            plan: $string('plan'),
            productId: $string('product_id'),
            environment: $string('environment'),
            expiresAt: $expiresAt,
            chargedBy: $string('charged_by') ?? 'apple',
            manageUrl: $string('manage_url') ?? self::MANAGE_URL,
        );
    }

    /**
     * The block in the wire shape {@see fromArray()} reads.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'active' => $this->active,
            'status' => $this->status,
            'serves_bought_plan' => $this->servesBoughtPlan,
            'renews' => $this->renews,
            'plan' => $this->plan,
            'product_id' => $this->productId,
            'environment' => $this->environment,
            'expires_at' => $this->expiresAt?->format(DateTimeInterface::ATOM),
            'charged_by' => $this->chargedBy,
            'manage_url' => $this->manageUrl,
        ];
    }

    /** Apple is retrying a renewal it could not charge: in the grace period or in billing retry. */
    public function isRetrying(): bool
    {
        return in_array($this->status, [self::STATUS_GRACE_PERIOD, self::STATUS_BILLING_RETRY], true);
    }

    /** Apple ended it: expired, refunded or revoked. */
    public function hasEnded(): bool
    {
        return in_array($this->status, [self::STATUS_EXPIRED, self::STATUS_REFUNDED, self::STATUS_REVOKED], true);
    }
}
