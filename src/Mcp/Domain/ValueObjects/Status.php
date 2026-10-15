<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * Switched on or off -- by the administrator for a catalogue connector, by a
 * workspace for its own, by a user for their connection.
 */
enum Status: int implements JsonSerializable
{
    case INACTIVE = 0;
    case ACTIVE = 1;

    #[Override]
    public function jsonSerialize(): int
    {
        return $this->value;
    }
}
