<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

/**
 * One app in the switcher. `inOrganization`: the organization has the service (it opens at
 * `launchUrl`); otherwise it can sign up at `admissionUrl`. The icons are Cbox ID's uploads.
 */
readonly class OrganizationApp
{
    public function __construct(
        public string $key,
        public string $name,
        public string $launchUrl,
        public bool $inOrganization,
        public ?string $purpose = null,
        public ?int $hue = null,
        public ?string $iconUrl = null,
        public ?string $iconDarkUrl = null,
        public ?string $admissionUrl = null,
    ) {}

    /** @return array<string, mixed> the wire shape, which cbox-ui's app switcher reads */
    public function toArray(): array
    {
        return [
            'key' => $this->key, 'name' => $this->name, 'purpose' => $this->purpose, 'hue' => $this->hue,
            'icon_url' => $this->iconUrl, 'icon_dark_url' => $this->iconDarkUrl,
            'launch_url' => $this->launchUrl, 'admission_url' => $this->admissionUrl, 'in_organization' => $this->inOrganization,
        ];
    }
}
