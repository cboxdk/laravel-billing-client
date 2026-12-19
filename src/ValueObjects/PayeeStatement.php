<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

use Cbox\Billing\Client\Exceptions\TransportException;
use DateTimeImmutable;
use Throwable;

/**
 * A developer's monthly payout statement: for `period` (`YYYY-MM`), in `currency`, the
 * `gross` its apps sold excluding VAT, the `fee` Cbox kept, the `refunds` reversed, and the `net`
 * owed. `carriedOver` is what an earlier month left below the payout minimum and is added here.
 * `payout` is null until the month's payout is made. Amounts are minor units. `lines` are Billing's
 * statement lines as it sends them.
 */
readonly class PayeeStatement
{
    /** @param  list<array<string, mixed>>  $lines */
    public function __construct(
        public string $period,
        public string $currency,
        public int $gross,
        public int $fee,
        public int $refunds,
        public int $net,
        public int $carriedOver = 0,
        public ?PayeePayout $payout = null,
        public array $lines = [],
    ) {}

    /** @return array<string, mixed> the wire shape Billing answers with */
    public function toArray(): array
    {
        return [
            'period' => $this->period,
            'currency' => $this->currency,
            'gross' => $this->gross,
            'fee' => $this->fee,
            'refunds' => $this->refunds,
            'net' => $this->net,
            'carried_over' => $this->carriedOver,
            'payout' => $this->payout === null ? null : [
                'status' => $this->payout->status,
                'amount' => $this->payout->amount,
                'paid_at' => $this->payout->paidAt?->format(DATE_ATOM),
            ],
            'lines' => $this->lines,
        ];
    }

    /**
     * Read Billing's answer: the statement itself, or wrapped in `statement` or `data`.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws TransportException a malformed answer
     */
    public static function fromResponse(array $body, string $path): self
    {
        $raw = is_array($body['statement'] ?? null) ? $body['statement'] : (is_array($body['data'] ?? null) ? $body['data'] : $body);
        $period = $raw['period'] ?? null;

        if (! is_string($period) || $period === '') {
            throw TransportException::malformed($path, 'missing string field [period]');
        }

        $amount = static function (string $key) use ($raw, $path): int {
            $value = $raw[$key] ?? null;

            return is_int($value) ? $value : throw TransportException::malformed($path, "missing integer field [{$key}]");
        };

        $carried = $raw['carried_over'] ?? null;
        $lines = [];

        foreach (is_array($raw['lines'] ?? null) ? $raw['lines'] : [] as $line) {
            if (is_array($line)) {
                $row = [];
                foreach ($line as $key => $value) {
                    $row[(string) $key] = $value;
                }
                $lines[] = $row;
            }
        }

        return new self(
            period: $period,
            currency: is_string($raw['currency'] ?? null) ? strtoupper($raw['currency']) : '',
            gross: $amount('gross'),
            fee: $amount('fee'),
            refunds: $amount('refunds'),
            net: $amount('net'),
            carriedOver: is_int($carried) ? $carried : 0,
            payout: self::payout($raw['payout'] ?? null),
            lines: $lines,
        );
    }

    private static function payout(mixed $raw): ?PayeePayout
    {
        if (! is_array($raw) || ! is_string($raw['status'] ?? null)) {
            return null;
        }

        $paidAt = null;

        if (is_string($raw['paid_at'] ?? null) && $raw['paid_at'] !== '') {
            try {
                $paidAt = new DateTimeImmutable($raw['paid_at']);
            } catch (Throwable) {
                $paidAt = null;
            }
        }

        return new PayeePayout($raw['status'], is_int($raw['amount'] ?? null) ? $raw['amount'] : 0, $paidAt);
    }
}
