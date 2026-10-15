<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use JsonSerializable;
use Override;

enum State: int implements JsonSerializable
{
    case DRAFT = 0;
    case QUEUED = 1;
    case PROCESSING = 2;
    case COMPLETED = 3;
    case FAILED = 4;

    /** Generation paused, waiting for the user to answer something. */
    case AWAITING_INPUT = 5;

    /** Finished successfully, but the user has not opened it yet. */
    case UNREAD = 6;

    /** Generation has not finished yet. */
    public function isInFlight(): bool
    {
        return match ($this) {
            self::DRAFT, self::QUEUED, self::PROCESSING => true,
            default => false,
        };
    }

    /** Finished successfully, whether or not the user has seen it. */
    public function isSuccess(): bool
    {
        return match ($this) {
            self::COMPLETED, self::UNREAD => true,
            default => false,
        };
    }

    /** Nothing more will happen without new input. */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::COMPLETED, self::UNREAD, self::FAILED => true,
            default => false,
        };
    }

    #[Override]
    public function jsonSerialize(): int
    {
        return $this->value;
    }
}
