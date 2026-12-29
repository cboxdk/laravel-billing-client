<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\Http\CboxIdMachineToken;
use Cbox\Billing\Client\Http\StaticBearerToken;

/**
 * The bearer a transport sends, asked for on every call (since 0.8.3). {@see StaticBearerToken} is a fixed
 * API token; {@see CboxIdMachineToken} is the product's own Cbox ID machine token (cbox-billing ADR 0007),
 * which expires and is minted again. The container binds the configured one (since 0.8.4), so an app's own
 * calls to Billing send the same bearer as the client.
 */
interface BearerToken
{
    /** The bearer for the next call, or '' when there is none (Billing then refuses the call). */
    public function token(): string;

    /** Whether a credential is configured at all, without minting or calling anything. */
    public function configured(): bool;
}
