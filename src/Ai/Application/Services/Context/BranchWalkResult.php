<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\Entities\MessageEntity;

final readonly class BranchWalkResult
{
    /**
     * @param list<MessageEntity> $messagesAfterCheckpoint Chronological (oldest -> leaf).
     */
    public function __construct(
        public ?CompactionSnapshot $checkpoint,
        public array $messagesAfterCheckpoint,
    ) {
    }
}
