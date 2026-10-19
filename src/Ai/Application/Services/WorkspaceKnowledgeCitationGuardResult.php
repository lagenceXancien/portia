<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Parts\PartCollection;

final readonly class WorkspaceKnowledgeCitationGuardResult
{
    public function __construct(
        public PartCollection $parts,
        public bool $knowledgeUsed,
        public bool $valid,
        public bool $replacedWithSafeAbstention,
        public ?string $reason = null,
    ) {
    }
}
