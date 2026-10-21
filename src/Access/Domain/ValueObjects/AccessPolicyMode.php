<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

enum AccessPolicyMode: string
{
    case SHADOW = 'shadow';
    case ENFORCE = 'enforce';

    /**
     * Sharing is enforced unless a server explicitly asks for shadow, the
     * temporary rollout and rollback mode. A missing, empty or mistyped value
     * enforces: in shadow every member reads and edits every folder.
     */
    public static function current(): self
    {
        $value = strtolower(trim((string) env('ACCESS_POLICY_MODE', self::ENFORCE->value)));

        return self::tryFrom($value) ?? self::ENFORCE;
    }

    public static function enforced(): bool
    {
        return self::current() === self::ENFORCE;
    }
}
