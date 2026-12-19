<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use Cbox\Billing\Client\Exceptions\TransportException;
use DateTimeImmutable;
use Throwable;

/**
 * A one-off amount added to a subscription's next invoice
 * (`POST /v1/subscriptions/{org}/invoice-items`), such as a marketplace app's one-time charge.
 * `status` is `pending` until an invoice bills it (`invoiced`, with the invoice's number) or it is
 * removed. When Billing holds the item for an approval (a large credit) it answers 202: `status` is
 * `pending_approval`, `approval` names the request, and the item fields are empty until approved.
 */
readonly class SubscriptionInvoiceItem
{
    public function __construct(
        public string $status,
        public ?string $id = null,
        public ?string $description = null,
        public ?int $amountMinor = null,
        public ?string $currency = null,
        public ?string $invoice = null,
        public ?string $approval = null,
        public ?DateTimeImmutable $createdAt = null,
        public ?string $reason = null,
    ) {}

    public function isPendingApproval(): bool
    {
        return $this->status === 'pending_approval';
    }

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws TransportException a malformed answer
     */
    public static function fromResponse(array $body, string $path): self
    {
        if (($body['status'] ?? null) === 'pending_approval') {
            return new self('pending_approval', approval: is_string($body['approval'] ?? null) ? $body['approval'] : null);
        }

        $raw = $body['item'] ?? null;

        if (! is_array($raw) || ! is_string($raw['id'] ?? null) || ! is_int($raw['amount_minor'] ?? null)) {
            throw TransportException::malformed($path, 'missing item object');
        }

        $created = null;

        if (is_string($raw['created_at'] ?? null) && $raw['created_at'] !== '') {
            try {
                $created = new DateTimeImmutable($raw['created_at']);
            } catch (Throwable) {
                $created = null;
            }
        }

        return new self(
            status: is_string($raw['status'] ?? null) ? $raw['status'] : 'pending',
            id: $raw['id'],
            description: is_string($raw['description'] ?? null) ? $raw['description'] : null,
            amountMinor: $raw['amount_minor'],
            currency: is_string($raw['currency'] ?? null) ? $raw['currency'] : null,
            invoice: is_string($raw['invoice'] ?? null) ? $raw['invoice'] : null,
            createdAt: $created,
            reason: is_string($raw['reason'] ?? null) ? $raw['reason'] : null,
        );
    }
}
