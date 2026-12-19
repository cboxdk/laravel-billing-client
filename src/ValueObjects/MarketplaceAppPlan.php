<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

/**
 * One pricing plan of a marketplace app, as Billing keeps it. `model` is `free`, `recurring`,
 * `usage` or `one_time`. Every amount is a map of currency to minor units excluding VAT
 * (`['DKK' => 4900, 'EUR' => 659]`): a recurring or one-time plan has `prices`; a usage plan has
 * a `base`, a `unitPrice` per unit of its `meter` and a `cap`. `billingPlan` is the plan key Billing
 * gives it (`app-{app key}-{plan key}`): subscribe an installation to that. `id` is the app plan's
 * public id (`mapl_…`), `planId` the Billing plan's (`pln_…`), `version` the plan's current price
 * version. A plan left out of the last update is no longer `active`; whoever holds it keeps it.
 */
readonly class MarketplaceAppPlan
{
    /**
     * @param  array<string, int>  $prices
     * @param  array<string, int>|null  $unitPrice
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
        public ?UsageCap $cap = null,
        public ?array $base = null,
        public ?string $id = null,
        public ?string $planId = null,
        public ?string $name = null,
        public bool $active = true,
        public ?int $version = null,
        public ?string $meterKey = null,
    ) {}

    /**
     * Billing's wire shape of one plan.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $usage = $this->model === 'usage';

        return [
            'key' => $this->key,
            'id' => $this->id,
            'plan' => $this->billingPlan,
            'plan_id' => $this->planId,
            'name' => $this->name,
            'model' => $this->model,
            'active' => $this->active,
            'interval' => $this->interval,
            'prices' => $usage ? null : $this->prices,
            'base' => $this->base,
            'trial_days' => $this->trialDays,
            'meter' => $this->meter,
            'meter_key' => $this->meterKey,
            'unit_price' => $this->unitPrice,
            'cap' => $this->cap?->toArray(),
            'version' => $this->version,
        ];
    }
}
