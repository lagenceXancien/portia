<?php

declare(strict_types=1);

namespace Stat\Domain\ValueObjects;

/**
 * The single low-cardinality dimension attached to a product event: a public
 * model key or a typed error category. The character whitelist is what makes
 * the "no user content" guarantee auditable — prompts contain spaces, private
 * URLs contain "://", both are rejected here.
 */
final class ProductEventAttribute
{
    public const MAX_LENGTH = 64;

    public static function sanitize(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $value = trim($value);

        if (
            $value === ''
            || strlen($value) > self::MAX_LENGTH
            || str_contains($value, '://')
            || preg_match('/^[a-z0-9][a-z0-9_.:\/-]*$/i', $value) !== 1
        ) {
            return '';
        }

        return strtolower($value);
    }
}
