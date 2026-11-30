<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

enum MemoryKind: string
{
    case PREFERENCE = 'preference';
    case FACT = 'fact';
    case PROJECT_STATE = 'project_state';
    case REFERENCE = 'reference';

    public static function fromInput(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (!is_string($value)) {
            return self::FACT;
        }

        return self::tryFrom(strtolower(trim($value))) ?? self::FACT;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn(self $kind): string => $kind->value,
            self::cases(),
        );
    }
}
