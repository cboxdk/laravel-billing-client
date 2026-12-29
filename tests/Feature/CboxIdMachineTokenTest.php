<?php

declare(strict_types=1);

use Cbox\Billing\Client\Contracts\BearerToken;
use Cbox\Billing\Client\Exceptions\BillingUnavailable;
use Cbox\Billing\Client\Http\CboxIdMachineToken;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * cbox-billing ADR 0007: a product calls Billing with its own Cbox ID machine token, minted once and
 * kept until a minute before it expires; Cbox ID failing to mint one is an outage, not a refusal.
 */

function machineJwt(int $exp): string
{
    $part = static fn (array $data): string => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');

    return $part(['alg' => 'RS256']).'.'.$part(['sub' => 'cid_app', 'exp' => $exp]).'.sig';
}

it('sends the machine token for billing:api and mints it once while it lives', function (): void {
    $minted = [];
    $jwt = machineJwt(time() + 3600);
    $token = new CboxIdMachineToken(function (array $scopes, string $resource) use (&$minted, $jwt): string {
        $minted[] = [$scopes, $resource];

        return $jwt;
    }, 'https://app.billing.test/api/v1', Cache::store('array'), 'test:token');

    Http::preventStrayRequests();
    Http::fake(['app.billing.test/api/v1/plans*' => Http::response(['data' => []])]);
    $transport = new HttpManagementTransport(app(Factory::class), 'https://app.billing.test/api/v1', $token);

    $transport->plans();
    $transport->plans();

    expect($minted)->toBe([[['billing:api'], 'https://app.billing.test/api/v1']]);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer '.$jwt]);
});

it('mints again once the kept token is within a minute of expiring', function (): void {
    $count = 0;
    $token = new CboxIdMachineToken(function () use (&$count): string {
        $count++;

        return machineJwt(time() + 30);
    }, 'https://app.billing.test/api/v1', Cache::store('array'), 'test:short');

    $token->token();
    $token->token();

    expect($count)->toBe(2);
});

it('reports Billing unavailable, not refused, when Cbox ID cannot mint a token', function (): void {
    $token = new CboxIdMachineToken(fn (): string => throw new RuntimeException('Machine token request failed'),
        'https://app.billing.test/api/v1', Cache::store('array'), 'test:down');

    Http::preventStrayRequests();
    $transport = new HttpManagementTransport(app(Factory::class), 'https://app.billing.test/api/v1', $token);

    expect(fn () => $transport->plans())->toThrow(BillingUnavailable::class);
    Http::assertNothingSent();
});

it('binds the configured bearer so an app sends the same one as the client', function (): void {
    config(['billing-client.api_token' => 'cbl_runtime', 'billing-client.cbox_id_resource' => null]);
    app()->forgetInstance(BearerToken::class);
    expect(app(BearerToken::class)->token())->toBe('cbl_runtime')
        ->and(app(BearerToken::class)->configured())->toBeTrue();

    config(['billing-client.api_token' => null]);
    app()->forgetInstance(BearerToken::class);
    expect(app(BearerToken::class)->configured())->toBeFalse();
});
