<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Exceptions;

use Cbox\Billing\Client\Enums\FailurePolicy;

/**
 * Billing answered and refused the call: a 4xx other than 408 and 429. A revoked or
 * wrong token (401), a forbidden organization (403), an unknown plan or organization
 * (404), a conflict (409), a validation error (422).
 *
 * This is a DECISION, not an outage, so the enforcement client never fails open on it,
 * whatever the {@see FailurePolicy}: a revoked token must not admit every request. Read
 * `status` and `body` to tell the cases apart, or {@see errorCode()} for Billing's code.
 */
class BillingRefused extends TransportException
{
    /**
     * Billing's machine-readable reason, when the body carries one: its `code`, or an `error` that
     * is a code rather than a sentence (`app_reference_required`, `app_plan_unavailable`,
     * `app_cancels_at_period_end`). Null for a refusal without one, such as a validation failure.
     */
    public function errorCode(): ?string
    {
        $decoded = json_decode((string) $this->body, true);

        if (! is_array($decoded)) {
            return null;
        }

        foreach (['code', 'error'] as $key) {
            $value = $decoded[$key] ?? null;

            if (is_string($value) && preg_match('/\A[a-z][a-z0-9_]*\z/', $value) === 1) {
                return $value;
            }
        }

        return null;
    }
}
