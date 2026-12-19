<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use Cbox\Billing\Client\Exceptions\TransportException;

/**
 * A developer organization Billing pays for its apps through Stripe Connect. `status` is
 * Billing's word for how far onboarding got (for example `pending`, `active`, `restricted`).
 * Payouts reach the developer only while `payoutsEnabled`. `stripeAccount` is the connected
 * account's id once onboarding started.
 */
readonly class MarketplacePayee
{
    public function __construct(
        public string $organization,
        public string $status,
        public ?string $country = null,
        public ?string $vatId = null,
        public ?string $businessName = null,
        public bool $chargesEnabled = false,
        public bool $payoutsEnabled = false,
        public ?string $stripeAccount = null,
    ) {}

    /** @return array<string, mixed> the wire shape Billing answers with */
    public function toArray(): array
    {
        return [
            'organization' => $this->organization,
            'status' => $this->status,
            'country' => $this->country,
            'vat_id' => $this->vatId,
            'business_name' => $this->businessName,
            'charges_enabled' => $this->chargesEnabled,
            'payouts_enabled' => $this->payoutsEnabled,
            'stripe_account' => $this->stripeAccount,
        ];
    }

    /**
     * Read Billing's answer: the payee itself, or wrapped in `payee` or `data`.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws TransportException a malformed answer
     */
    public static function fromResponse(array $body, string $path): self
    {
        $raw = is_array($body['payee'] ?? null) ? $body['payee'] : (is_array($body['data'] ?? null) ? $body['data'] : $body);
        $text = static fn (string $key): ?string => is_string($raw[$key] ?? null) && $raw[$key] !== '' ? $raw[$key] : null;
        $organization = $text('organization');
        $status = $text('status');

        if ($organization === null || $status === null) {
            throw TransportException::malformed($path, 'missing string field ['.($organization === null ? 'organization' : 'status').']');
        }

        return new self(
            organization: $organization,
            status: $status,
            country: $text('country'),
            vatId: $text('vat_id'),
            businessName: $text('business_name'),
            chargesEnabled: ($raw['charges_enabled'] ?? false) === true,
            payoutsEnabled: ($raw['payouts_enabled'] ?? false) === true,
            stripeAccount: $text('stripe_account'),
        );
    }
}
