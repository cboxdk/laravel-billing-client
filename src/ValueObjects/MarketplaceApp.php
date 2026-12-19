<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use Cbox\Billing\Client\Exceptions\TransportException;

/**
 * A paid third-party app as Billing sells it: who is paid for it (`payee`, the developer
 * organization), the share Cbox keeps in basis points (2000 is 20 %), the tax class its lines are
 * taxed by, and its plans.
 */
readonly class MarketplaceApp
{
    /** @param  list<MarketplaceAppPlan>  $plans */
    public function __construct(
        public string $key,
        public string $name,
        public string $payee,
        public int $platformFeeBp,
        public ?string $taxClass = null,
        public array $plans = [],
    ) {}

    /** The plan with `$key`, or null. */
    public function plan(string $key): ?MarketplaceAppPlan
    {
        foreach ($this->plans as $plan) {
            if ($plan->key === $key) {
                return $plan;
            }
        }

        return null;
    }

    /** @return array<string, mixed> the wire shape Billing answers with */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'payee' => $this->payee,
            'platform_fee_bp' => $this->platformFeeBp,
            'tax_class' => $this->taxClass,
            'plans' => array_map(static fn (MarketplaceAppPlan $plan): array => $plan->toArray(), $this->plans),
        ];
    }

    /**
     * Read Billing's answer: the app itself, or wrapped in `app` or `data`. A plan without a
     * Billing plan key gets the one Billing names it by, `app-{app key}-{plan key}`.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws TransportException a malformed answer
     */
    public static function fromResponse(array $body, string $path): self
    {
        $raw = is_array($body['app'] ?? null) ? $body['app'] : (is_array($body['data'] ?? null) ? $body['data'] : $body);
        $key = $raw['key'] ?? null;
        $fee = $raw['platform_fee_bp'] ?? null;

        if (! is_string($key) || $key === '') {
            throw TransportException::malformed($path, 'missing string field [key]');
        }

        if (! is_int($fee)) {
            throw TransportException::malformed($path, 'missing integer field [platform_fee_bp]');
        }

        $plans = [];

        foreach (is_array($raw['plans'] ?? null) ? $raw['plans'] : [] as $plan) {
            if (! is_array($plan) || ! is_string($plan['key'] ?? null) || ! is_string($plan['model'] ?? null)) {
                throw TransportException::malformed($path, 'invalid plan row');
            }

            $trial = $plan['trial_days'] ?? null;
            $plans[] = new MarketplaceAppPlan(
                key: $plan['key'],
                billingPlan: is_string($plan['billing_plan'] ?? null) && $plan['billing_plan'] !== '' ? $plan['billing_plan'] : "app-{$key}-{$plan['key']}",
                model: $plan['model'],
                prices: self::money($plan['prices'] ?? null) ?? [],
                interval: is_string($plan['interval'] ?? null) ? $plan['interval'] : null,
                trialDays: is_int($trial) ? $trial : null,
                meter: is_string($plan['meter'] ?? null) ? $plan['meter'] : null,
                unitPrice: self::money($plan['unit_price'] ?? null),
                cap: self::money($plan['cap'] ?? null),
                base: self::money($plan['base'] ?? null),
            );
        }

        return new self(
            key: $key,
            name: is_string($raw['name'] ?? null) ? $raw['name'] : '',
            payee: is_string($raw['payee'] ?? null) ? $raw['payee'] : '',
            platformFeeBp: $fee,
            taxClass: is_string($raw['tax_class'] ?? null) ? $raw['tax_class'] : null,
            plans: $plans,
        );
    }

    /**
     * A `{CURRENCY: minor}` map, upper-cased; null when absent. An amount that is not an integer
     * is left out.
     *
     * @return array<string, int>|null
     */
    public static function money(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $amounts = [];

        foreach ($raw as $currency => $minor) {
            if (is_string($currency) && is_int($minor)) {
                $amounts[strtoupper($currency)] = $minor;
            }
        }

        return $amounts;
    }
}
