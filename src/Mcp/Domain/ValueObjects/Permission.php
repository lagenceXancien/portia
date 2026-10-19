<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * When the assistant may call a tool.
 */
enum Permission: string implements JsonSerializable
{
    /** Runs without asking. */
    case ALWAYS = 'always';

    /** Pauses the reply for the user to approve each call. The default. */
    case ASK = 'ask';

    /** Never offered to the model at all. */
    case NEVER = 'never';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
