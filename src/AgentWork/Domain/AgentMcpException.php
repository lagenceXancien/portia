<?php

declare(strict_types=1);

namespace AgentWork\Domain;

use RuntimeException;

/**
 * A connector an Agent cannot use, with a stable code the interface turns
 * into a sentence; `details` never carries a secret (the connection id).
 */
final class AgentMcpException extends RuntimeException
{
    /** @param array<string,scalar|null> $details */
    public function __construct(public readonly string $reason, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($reason);
    }
}
