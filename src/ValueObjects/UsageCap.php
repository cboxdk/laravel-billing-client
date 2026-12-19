<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

/**
 * The most a usage plan bills in one period, which the merchant accepts at install: a number of
 * units (`{units: 1000}`) or an amount of money (`{amount: 500000, currency: "DKK"}`, minor units
 * excluding VAT). Usage beyond it is not charged.
 */
readonly class UsageCap
{
    private function __construct(
        public ?int $units,
        public ?int $amountMinor,
        public ?string $currency,
    ) {}

    public static function units(int $units): self
    {
        return new self($units, null, null);
    }

    public static function money(int $amountMinor, string $currency): self
    {
        return new self(null, $amountMinor, strtoupper($currency));
    }

    /** Read `{units}` or `{amount, currency}`; null for anything else. */
    public static function from(mixed $raw): ?self
    {
        if (! is_array($raw)) {
            return null;
        }

        if (is_int($raw['units'] ?? null)) {
            return self::units($raw['units']);
        }

        if (is_int($raw['amount'] ?? null) && is_string($raw['currency'] ?? null) && $raw['currency'] !== '') {
            return self::money($raw['amount'], $raw['currency']);
        }

        return null;
    }

    /** @return array{units: int}|array{amount: int, currency: string} */
    public function toArray(): array
    {
        return $this->units !== null
            ? ['units' => $this->units]
            : ['amount' => (int) $this->amountMinor, 'currency' => (string) $this->currency];
    }
}
