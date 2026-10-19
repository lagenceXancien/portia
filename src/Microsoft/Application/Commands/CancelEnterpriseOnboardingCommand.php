<?php

declare(strict_types=1);

namespace Microsoft\Application\Commands;

use Microsoft\Application\CommandHandlers\CancelEnterpriseOnboardingCommandHandler;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CancelEnterpriseOnboardingCommandHandler::class)]
final readonly class CancelEnterpriseOnboardingCommand
{
    public Id $draftId;

    public function __construct(
        public WorkspaceEntity $workspace,
        public UserEntity $operator,
        string|Id $draftId,
    ) {
        $this->draftId = is_string($draftId) ? new Id($draftId) : $draftId;
    }
}
