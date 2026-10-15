<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use InvalidArgumentException;

final readonly class ExecuteWatchInput
{
    public function __construct(
        public string $watchId,
        public string $runId,
        public string $idempotencyKey,
        public string $requestedAt,
    ) {
        if (trim($watchId) === '' || trim($runId) === '' || trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('ExecuteWatch input identifiers cannot be empty.');
        }
    }
}
