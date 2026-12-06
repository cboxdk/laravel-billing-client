<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\AppList;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * The app switcher's list on the host's own origin, so cbox-ui's shell reads it like any page
 * request (`appCatalogUrl`):
 *
 *  - GET `path` (`/apps/billing`)   cbox-billing.apps
 *
 * `$organization` turns the request into the Billing organization id of the organization the
 * person works in (for a Cbox ID app, its Cbox ID organization id), or null when the person may
 * not see it; the route then answers 403. Register it from a service provider's `boot`:
 *
 *     AppListRoutes::register(fn (Request $request): ?string => $request->user()?->currentOrganization()?->cbox_id);
 */
final class AppListRoutes
{
    /**
     * @param  Closure(Request): ?string  $organization
     * @param  list<string>  $middleware
     */
    public static function register(Closure $organization, string $path = '/apps/billing', array $middleware = ['web', 'auth']): void
    {
        app()->instance(self::class.'.organization', $organization);

        Route::middleware($middleware)->get($path, AppListController::class)->name('cbox-billing.apps');
    }
}
