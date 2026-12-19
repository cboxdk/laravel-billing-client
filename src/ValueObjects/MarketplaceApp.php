<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use Cbox\Billing\Client\Exceptions\TransportException;

/**
 * A paid third-party app as Billing sells it: who is paid for it (`payee`, the developer
 * organization), the share Cbox keeps in basis points (2000 is 20 %), the tax class its lines are
 * taxed by, and its plans, including ones no longer sold (`active` false).
 *
 * The answer to a put also says whether it `created` the app (Billing's 201) and, per plan whose
 * terms changed, what happened to its subscribers (`priceChanges`). A read leaves both empty.
 */
readonly class MarketplaceApp
{
    /**
     * @param  list<MarketplaceAppPlan>  $plans
     * @param  list<AppPriceChange>  $priceChanges
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $payee,
        public int $platformFeeBp,
        public ?string $taxClass = null,
        public array $plans = [],
        public ?string $id = null,
        public ?string $product = null,
        public array $priceChanges = [],
        public bool $created = false,
    ) {}

    /** The plan with `$key` (the app's own key, `pro`, or Billing's, `app-labels-pro`), or null. */
    public function plan(string $key): ?MarketplaceAppPlan
    {
        foreach ($this->plans as $plan) {
            if ($plan->key === $key || $plan->billingPlan === $key) {
                return $plan;
            }
        }

        return null;
    }

    /** @return array<string, mixed> the wire shape Billing answers with */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->name,
            'product' => $this->product,
            'payee' => $this->payee,
            'platform_fee_bp' => $this->platformFeeBp,
            'tax_class' => $this->taxClass,
            'plans' => array_map(static fn (MarketplaceAppPlan $plan): array => $plan->toArray(), $this->plans),
        ];
    }

    /**
     * Read Billing's answer. Each plan's Billing key is its `plan`; an answer without one gets the
     * key Billing names it by, `app-{app key}-{plan key}`. `$created` is whether Billing answered 201.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws TransportException a malformed answer
     */
    public static function fromResponse(array $body, string $path, bool $created = false): self
    {
        $raw = $body;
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

            $text = static fn (string $field): ?string => is_string($plan[$field] ?? null) && $plan[$field] !== '' ? $plan[$field] : null;
            $int = static fn (string $field): ?int => is_int($plan[$field] ?? null) ? $plan[$field] : null;
            $plans[] = new MarketplaceAppPlan(
                key: $plan['key'],
                billingPlan: $text('plan') ?? "app-{$key}-{$plan['key']}",
                model: $plan['model'],
                prices: self::money($plan['prices'] ?? null) ?? [],
                interval: $text('interval'),
                trialDays: $int('trial_days'),
                meter: $text('meter'),
                unitPrice: self::money($plan['unit_price'] ?? null),
                cap: UsageCap::from($plan['cap'] ?? null),
                base: self::money($plan['base'] ?? null),
                id: $text('id'),
                planId: $text('plan_id'),
                name: $text('name'),
                active: ($plan['active'] ?? true) !== false,
                version: $int('version'),
                meterKey: $text('meter_key'),
            );
        }

        $changes = [];

        foreach (is_array($raw['price_changes'] ?? null) ? $raw['price_changes'] : [] as $change) {
            if (! is_array($change) || ! is_string($change['plan'] ?? null) || ! is_int($change['version'] ?? null)) {
                throw TransportException::malformed($path, 'invalid price change row');
            }

            $count = static fn (string $field): int => is_int($change[$field] ?? null) ? $change[$field] : 0;
            $changes[] = new AppPriceChange($change['plan'], $change['version'], $count('moved_now'), $count('noticed'), $count('notice_days'));
        }

        return new self(
            key: $key,
            name: is_string($raw['name'] ?? null) ? $raw['name'] : '',
            payee: is_string($raw['payee'] ?? null) ? $raw['payee'] : '',
            platformFeeBp: $fee,
            taxClass: is_string($raw['tax_class'] ?? null) ? $raw['tax_class'] : null,
            plans: $plans,
            id: is_string($raw['id'] ?? null) ? $raw['id'] : null,
            product: is_string($raw['product'] ?? null) ? $raw['product'] : null,
            priceChanges: $changes,
            created: $created,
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
