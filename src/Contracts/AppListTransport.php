<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Contracts;

use Cbox\Billing\Client\BillingManagement;
use Cbox\Billing\Client\Exceptions\TransportException;
use Cbox\Billing\Client\ValueObjects\OrganizationApps;

/**
 * The app switcher's list, from Billing (0.7.4). A separate contract, like {@see BundleTransport},
 * so a transport written against an earlier release keeps compiling; {@see BillingManagement}
 * throws an UnsupportedOperation when its transport does not implement it.
 */
interface AppListTransport
{
    /**
     * The apps to show `org` in the switcher (`GET /v1/organizations/{org}/apps`): the services it
     * has first, then the ones it can sign up for. Each purpose line is in `$locale` where Billing
     * has it (0.7.5), in English otherwise.
     *
     * @throws TransportException a BillingRefused when billing says no, a BillingUnavailable when it cannot answer
     */
    public function apps(string $org, ?string $locale = null): OrganizationApps;
}
