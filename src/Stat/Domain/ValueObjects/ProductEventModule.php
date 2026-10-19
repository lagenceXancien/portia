<?php

declare(strict_types=1);

namespace Stat\Domain\ValueObjects;

/** Modules whose journeys are instrumented. */
enum ProductEventModule: string
{
    case IMAGINE = 'imagine';
    case VIDEO = 'video';

    /** Returns the module value, or an empty string for anything unknown. */
    public static function sanitize(mixed $value): string
    {
        return is_string($value)
            ? (self::tryFrom(strtolower(trim($value)))?->value ?? '')
            : '';
    }
}
