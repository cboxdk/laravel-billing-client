<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\AppList;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\TransportException;
use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Serves `GET /v1/organizations/{org}/apps` on the host's origin, in the shape cbox-ui's app
 * switcher reads. The list is the organization's, not the person's, so it is kept per
 * organization: fresh for its `refresh_after`, and served stale for a day when Billing cannot
 * answer, so the switcher keeps working through a Billing outage. The purpose lines follow the
 * app's locale (`app()->getLocale()`), so each locale is kept on its own.
 */
final class AppListController
{
    private const int STALE_FOR = 86_400;

    public function __invoke(Request $request, BillingManagement $billing, CacheFactory $caches, Config $config): JsonResponse
    {
        $resolve = app(AppListRoutes::class.'.organization');
        $org = $resolve instanceof Closure ? $resolve($request) : null;
        if (! is_string($org) || $org === '') {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }

        $store = $config->get('billing-client.cache_store');
        $cache = $caches->store(is_string($store) && $store !== '' ? $store : null);
        $prefix = $config->get('billing-client.prefix', 'cbox-billing-client');
        $locale = app()->getLocale();
        $key = (is_string($prefix) ? $prefix : 'cbox-billing-client').':apps:'.$org.':'.$locale;

        $kept = $cache->get($key);
        if (is_array($kept) && is_int($kept['until'] ?? null) && $kept['until'] > now()->getTimestamp() && is_array($kept['body'] ?? null)) {
            return new JsonResponse($kept['body']);
        }

        try {
            $apps = $billing->apps($org, $locale);
        } catch (TransportException) {
            return is_array($kept) && is_array($kept['body'] ?? null)
                ? new JsonResponse($kept['body'])
                : new JsonResponse(['error' => 'unavailable'], 503);
        }

        $body = $apps->toArray();
        $cache->put($key, ['body' => $body, 'until' => now()->getTimestamp() + $apps->refreshAfter], self::STALE_FOR);

        return new JsonResponse($body);
    }
}
