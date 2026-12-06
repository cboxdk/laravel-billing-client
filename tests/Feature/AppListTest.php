<?php

declare(strict_types=1);

use Cbox\Billing\Client\AppList\AppListRoutes;
use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Cbox\Billing\Client\ValueObjects\OrganizationApp;
use Cbox\Billing\Client\ValueObjects\OrganizationApps;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;

/*
 * 0.7.4: the app switcher's list from Billing, and the same-origin route cbox-ui's shell reads.
 */

function switcherApps(): OrganizationApps
{
    return new OrganizationApps([
        new OrganizationApp('brain', 'Cbox Brain', 'https://app.cboxbrain.com', true, 'Memory', 210, 'https://id.test/app-icons/1/a'),
        new OrganizationApp('sites', 'Cbox Sites', 'https://app.cboxsites.com', false, admissionUrl: 'https://billing.test/waitlists/acp_1'),
    ], 30);
}

it('reads the list and leaves out a row it cannot open', function (): void {
    $apps = OrganizationApps::fromArray(['apps' => [
        ['key' => 'brain', 'name' => 'Brain', 'launch_url' => 'https://brain.test', 'in_organization' => true, 'hue' => 400, 'icon_url' => 'http://insecure.test/i.png'],
        ['key' => 'bad', 'name' => 'Bad', 'launch_url' => 'javascript:alert(1)'],
        ['name' => 'No key', 'launch_url' => 'https://x.test'],
    ], 'refresh_after' => 0]);

    expect(array_map(static fn (OrganizationApp $app): string => $app->key, $apps->apps))->toBe(['brain'])
        ->and($apps->apps[0]->hue)->toBeNull()
        ->and($apps->apps[0]->iconUrl)->toBeNull()
        ->and($apps->refreshAfter)->toBe(60);
});

it('serves the organization’s list on the host’s origin, and refuses a request without one', function (): void {
    $fake = (new FakeManagementTransport)->withApps('org_a', switcherApps());
    app()->instance(BillingManagement::class, new BillingManagement($fake));
    AppListRoutes::register(static fn (Request $request): ?string => $request->query('as') === 'member' ? 'org_a' : null, middleware: []);

    $this->getJson('/apps/billing')->assertForbidden();
    $this->getJson('/apps/billing?as=member')->assertOk()
        ->assertJsonPath('refresh_after', 30)
        ->assertJsonPath('apps.0.key', 'brain')
        ->assertJsonPath('apps.0.in_organization', true)
        ->assertJsonPath('apps.0.icon_url', 'https://id.test/app-icons/1/a')
        ->assertJsonPath('apps.1.in_organization', false)
        ->assertJsonPath('apps.1.admission_url', 'https://billing.test/waitlists/acp_1');
});

it('keeps answering from the last list while Billing cannot', function (): void {
    $fake = (new FakeManagementTransport)->withApps('org_a', switcherApps());
    app()->instance(BillingManagement::class, new BillingManagement($fake));
    AppListRoutes::register(static fn (): string => 'org_a', middleware: []);

    $this->getJson('/apps/billing')->assertOk();
    $this->travel(31)->seconds();
    $fake->refuseWith(503);

    $this->getJson('/apps/billing')->assertOk()->assertJsonPath('apps.0.key', 'brain');
});

it('says so when Billing cannot answer and nothing was kept', function (): void {
    app()->instance(BillingManagement::class, new BillingManagement((new FakeManagementTransport)->refuseWith(503)));
    AppListRoutes::register(static fn (): string => 'org_new', middleware: []);

    $this->getJson('/apps/billing')->assertStatus(503);
});

it('asks Billing for the purpose lines in the app’s locale and keeps each locale on its own', function (): void {
    $sent = [];
    $http = (new HttpFactory)->fake(function (HttpRequest $request) use (&$sent) {
        $sent[] = $request->url();
        $danish = str_contains($request->url(), 'locale=da');

        return HttpFactory::response(['apps' => [
            ['key' => 'brain', 'name' => 'Cbox Brain', 'launch_url' => 'https://brain.test', 'in_organization' => true, 'purpose' => $danish ? 'Jeres fælles hukommelse' : 'Your team’s shared memory'],
        ], 'refresh_after' => 60]);
    });
    app()->instance(BillingManagement::class, new BillingManagement(new HttpManagementTransport($http, 'https://billing.test/api/v1', 'token')));
    AppListRoutes::register(static fn (): string => 'org_a', middleware: []);

    app()->setLocale('da');
    $this->getJson('/apps/billing')->assertOk()->assertJsonPath('apps.0.purpose', 'Jeres fælles hukommelse');
    app()->setLocale('en');
    $this->getJson('/apps/billing')->assertOk()->assertJsonPath('apps.0.purpose', 'Your team’s shared memory');

    expect($sent)->toBe([
        'https://billing.test/api/v1/organizations/org_a/apps?locale=da',
        'https://billing.test/api/v1/organizations/org_a/apps?locale=en',
    ]);
});
