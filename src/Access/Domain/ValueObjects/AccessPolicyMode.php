<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

enum AccessPolicyMode: string
{
    case SHADOW = 'shadow';
    case ENFORCE = 'enforce';

    public static function current(): self
    {
        $value = strtolower(trim((string) env('ACCESS_POLICY_MODE', self::SHADOW->value)));

        return self::tryFrom($value) ?? self::SHADOW;
    }
}
