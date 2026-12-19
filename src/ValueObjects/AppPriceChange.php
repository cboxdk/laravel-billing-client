<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\ValueObjects;

/**
 * What a marketplace app update did to one plan's subscribers: the plan's Billing key and its new
 * `version`, how many moved to it at once (`movedNow`: they pay the same or less) and how many were
 * given `noticeDays` of notice before they pay more (`noticed`).
 */
readonly class AppPriceChange
{
    public function __construct(
        public string $plan,
        public int $version,
        public int $movedNow,
        public int $noticed,
        public int $noticeDays,
    ) {}

    /** @return array{plan: string, version: int, moved_now: int, noticed: int, notice_days: int} */
    public function toArray(): array
    {
        return ['plan' => $this->plan, 'version' => $this->version, 'moved_now' => $this->movedNow, 'noticed' => $this->noticed, 'notice_days' => $this->noticeDays];
    }
}
