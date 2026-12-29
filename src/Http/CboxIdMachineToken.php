<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Http;

use Cbox\Billing\Client\Contracts\BearerToken;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * The product's own Cbox ID client-credentials token for Billing's API (cbox-billing ADR 0007):
 * audienced to Billing and carrying `billing:api`, so no Billing secret lives in the product.
 *
 * It is kept in the cache until a minute before it expires, so Cbox ID is asked about once an hour,
 * not on every call. When Cbox ID cannot mint one, the call fails as if Billing were unreachable
 * (a ConnectionException, which every transport maps to BillingUnavailable), so the failure policy
 * decides as for any outage.
 */
final readonly class CboxIdMachineToken implements BearerToken
{
    /** The scope Cbox ID registers on Billing's API resource. */
    public const string SCOPE = 'billing:api';

    /**
     * @param  Closure(list<string>, string): string  $mint  mints a machine token for the scopes and resource
     */
    public function __construct(
        private Closure $mint,
        private string $resource,
        private Repository $cache,
        private string $key,
    ) {}

    public function configured(): bool
    {
        return true;
    }

    public function token(): string
    {
        $kept = $this->cache->get($this->key);

        if (is_string($kept) && $kept !== '') {
            return $kept;
        }

        try {
            $token = ($this->mint)([self::SCOPE], $this->resource);
        } catch (Throwable $e) {
            throw new ConnectionException('Cbox ID could not mint a machine token for Billing: '.$e->getMessage(), 0, $e);
        }

        $ttl = self::expiresAt($token) - time() - 60;

        if ($ttl > 0) {
            $this->cache->put($this->key, $token, $ttl);
        }

        return $token;
    }

    /** The token's `exp`, read without verifying (Billing verifies it); 0 when it has none. */
    private static function expiresAt(string $jwt): int
    {
        $parts = explode('.', $jwt);
        $payload = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;

        return is_array($payload) && is_int($payload['exp'] ?? null) ? $payload['exp'] : 0;
    }
}
