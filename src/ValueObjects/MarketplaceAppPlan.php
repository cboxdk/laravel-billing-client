<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

/**
 * One pricing plan of a marketplace app, as Billing keeps it. `model` is `free`,
 * `recurring`, `usage` or `one_time`. Every amount is a map of currency to minor units excluding
 * VAT (`['DKK' => 4900, 'EUR' => 659]`). `billingPlan` is the plan key Billing gives it
 * (`app-{app key}-{plan key}`): subscribe an installation to that.
 */
readonly class MarketplaceAppPlan
{
    /**
     * @param  array<string, int>  $prices
     * @param  array<string, int>|null  $unitPrice
     * @param  array<string, int>|null  $cap
     * @param  array<string, int>|null  $base
     */
    public function __construct(
        public string $key,
        public string $billingPlan,
        public string $model,
        public array $prices = [],
        public ?string $interval = null,
        public ?int $trialDays = null,
        public ?string $meter = null,
        public ?array $unitPrice = null,
        public ?array $cap = null,
        public ?array $base = null,
    ) {}

    /**
     * The wire shape of one plan in Billing's answer; a field that is not set is left out.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'key' => $this->key,
            'billing_plan' => $this->billingPlan,
            'model' => $this->model,
            'prices' => $this->prices,
            'interval' => $this->interval,
            'trial_days' => $this->trialDays,
            'meter' => $this->meter,
            'unit_price' => $this->unitPrice,
            'cap' => $this->cap,
            'base' => $this->base,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
