<?php

declare(strict_types=1);

namespace Ai\Domain\Repositories;

use Ai\Application\Services\Context\CompactionSnapshotProviderInterface;
use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\ConversationEntity;

interface ConversationCompactionRepositoryInterface extends CompactionSnapshotProviderInterface
{
    public function add(ConversationCompactionEntity $compaction): self;

    /**
     * @return list<ConversationCompactionEntity> Ordered oldest -> newest.
     */
    public function findByConversation(ConversationEntity $conversation): array;

    public function flush(): void;
}
