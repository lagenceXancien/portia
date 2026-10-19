<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * How a tool is grouped on the permissions page.
 *
 * Derived from annotations that only the server vouches for -- a server can
 * label a destructive tool read-only. So a group decides layout and nothing
 * else: never a default of "always", and never whether a call is allowed. A
 * tool that cannot be offered at all is shown apart, because
 * ToolEntity::isValid() says so, not because of its group.
 */
enum ToolGroup: string implements JsonSerializable
{
    /** Reported as not modifying anything (readOnlyHint). */
    case READ_ONLY = 'read_only';

    /** Reported as destructive, or as neither read-only nor idempotent. */
    case WRITE = 'write';

    /** No annotations to go on. */
    case OTHER = 'other';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
