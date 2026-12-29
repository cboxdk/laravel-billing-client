<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Http;

use Cbox\Billing\Client\Contracts\BearerToken;

/** A fixed API token (`api_token`), as the bound {@see BearerToken} when no Cbox ID resource is configured. */
final readonly class StaticBearerToken implements BearerToken
{
    public function __construct(private string $token) {}

    public function token(): string
    {
        return $this->token;
    }

    public function configured(): bool
    {
        return $this->token !== '';
    }
}
