<?php

declare(strict_types=1);

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\BillingRefused;
use Cbox\Billing\Client\Http\HttpManagementTransport;
use Cbox\Billing\Client\Testing\FakeManagementTransport;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('enrolls and leaves over the wire with the person and the organization', function (): void {
    Http::fake([
        'billing.test/api/v1/access/services/cbox-foderplan/enroll' => Http::response(['enrolled' => false, 'reason' => 'waitlist', 'service' => 'cbox-foderplan', 'organization' => 'org_stald']),
        'billing.test/api/v1/access/services/cbox-foderplan/leave' => Http::response(['message' => 'Cancel the subscription first.', 'errors' => ['organization' => ['x']]], 422),
    ]);
    $client = new BillingManagement(new HttpManagementTransport(app(Factory::class), 'https://billing.test/api/v1', 'runtime'));

    $enrollment = $client->enroll('cbox-foderplan', 'org_stald', 'usr_sheila', 'Sheilas stald', 'sheila@example.test');

    expect([$enrollment->enrolled, $enrollment->reason])->toBe([false, 'waitlist']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/enroll')
        && $request->data() === ['subject' => 'usr_sheila', 'organization' => 'org_stald', 'organization_name' => 'Sheilas stald', 'email' => 'sheila@example.test']);
    expect(fn () => $client->leave('cbox-foderplan', 'org_stald', 'usr_sheila'))->toThrow(BillingRefused::class);
});

it('keeps enrollments in the fake as Billing does', function (): void {
    $fake = (new FakeManagementTransport)->withEnrollmentMode('cbox-minder', 'waitlist');
    $client = new BillingManagement($fake);

    expect($client->enroll('cbox-foderplan', 'org_a', 'usr_1', 'A', 'a@example.test')->enrolled)->toBeTrue()
        ->and($fake->isEnrolled('cbox-foderplan', 'org_a'))->toBeTrue()
        ->and($fake->isEnrolled('cbox-minder', 'org_a'))->toBeFalse()
        ->and($client->enroll('cbox-minder', 'org_a', 'usr_1', 'A', 'a@example.test')->reason)->toBe('waitlist')
        ->and($client->leave('cbox-foderplan', 'org_a', 'usr_1'))->toBeTrue()
        ->and($client->leave('cbox-foderplan', 'org_a', 'usr_1'))->toBeFalse()
        ->and($fake->isEnrolled('cbox-foderplan', 'org_a'))->toBeFalse();
});
