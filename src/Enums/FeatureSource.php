<?php

declare(strict_types=1);

namespace Cbox\Billing\Client\Enums;

/**
 * Where Billing's answer for a feature came from. Provenance only: `enabled` and `value` carry
 * the decision, so a source this client does not know yet reads as {@see self::Default}.
 */
enum FeatureSource: string
{
    case AccessProgram = 'access_program';
    case Plan = 'plan';
    case Override = 'override';
    case Default = 'default';

    public static function fromAnswer(string $source): self
    {
        return self::tryFrom($source) ?? self::Default;
    }
}
