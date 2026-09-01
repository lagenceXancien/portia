<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use JsonSerializable;
use Override;

enum Effort: string implements JsonSerializable
{
    case NONE = 'none';
    case MINIMAL = 'minimal';
    case LOW = 'low';
    case MEDIUM = 'medium';
    case HIGH = 'high';
    case XHIGH = 'xhigh';
    case MAX = 'max';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }

    public function toBudgetTokens(): int
    {
        return match ($this) {
            self::NONE => 0,
            self::MINIMAL => 1024,
            self::LOW => 2048,
            self::MEDIUM => 4096,
            self::HIGH => 10000,
            self::XHIGH => 16000,
            self::MAX => 16000,
        };
    }
}
