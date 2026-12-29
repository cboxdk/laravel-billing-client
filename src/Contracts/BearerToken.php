<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\Http\CboxIdMachineToken;

/**
 * The bearer a transport sends, asked for on every call (since 0.9.0). A fixed API token is a plain
 * string; {@see CboxIdMachineToken} is the product's own Cbox ID machine token (cbox-billing ADR 0007),
 * which expires and is minted again.
 */
interface BearerToken
{
    /** The bearer for the next call, or '' when there is none (Billing then refuses the call). */
    public function token(): string;
}
