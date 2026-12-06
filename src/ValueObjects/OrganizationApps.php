<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

/** The app switcher's list for one organization, the organization's own apps first. */
readonly class OrganizationApps
{
    /** @param  list<OrganizationApp>  $apps */
    public function __construct(
        public array $apps = [],
        public int $refreshAfter = 60,
    ) {}

    /** @return array{apps: list<array<string, mixed>>, refresh_after: int} */
    public function toArray(): array
    {
        return ['apps' => array_map(static fn (OrganizationApp $app): array => $app->toArray(), $this->apps), 'refresh_after' => $this->refreshAfter];
    }

    /**
     * Read the wire shape. An entry without a key, a name or an HTTPS launch address is left out,
     * so one bad row never empties the switcher.
     *
     * @param  array<array-key, mixed>  $raw
     */
    public static function fromArray(array $raw): self
    {
        $https = static fn (mixed $value): ?string => is_string($value) && preg_match('#\Ahttps://#i', $value) === 1 ? $value : null;
        $apps = [];
        foreach (is_array($raw['apps'] ?? null) ? $raw['apps'] : [] as $item) {
            if (! is_array($item) || ! is_string($item['key'] ?? null) || ! is_string($item['name'] ?? null) || $https($item['launch_url'] ?? null) === null) {
                continue;
            }
            $hue = $item['hue'] ?? null;
            $apps[] = new OrganizationApp(
                $item['key'], $item['name'], (string) $https($item['launch_url']), ($item['in_organization'] ?? false) === true,
                is_string($item['purpose'] ?? null) ? $item['purpose'] : null,
                is_int($hue) && $hue >= 0 && $hue <= 359 ? $hue : null,
                $https($item['icon_url'] ?? null), $https($item['icon_dark_url'] ?? null), $https($item['admission_url'] ?? null),
            );
        }
        $refresh = $raw['refresh_after'] ?? null;

        return new self($apps, is_int($refresh) && $refresh > 0 ? $refresh : 60);
    }
}
