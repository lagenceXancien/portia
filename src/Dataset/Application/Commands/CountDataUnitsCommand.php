<?php

declare(strict_types=1);

namespace Dataset\Application\Commands;

use Dataset\Application\CommandHandlers\CountDataUnitsCommandHandler;
use Dataset\Domain\ValueObjects\Scope;
use Dataset\Domain\ValueObjects\Type;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CountDataUnitsCommandHandler::class)]
class CountDataUnitsCommand
{
    public ?Scope $scope = Scope::ACCESSIBLE;
    public null|Id|UserEntity $user = null;
    public null|Id|WorkspaceEntity $workspace = null;
    public ?Type $type = null;

    /** Search terms/query */
    public ?string $query = null;

    public function setWorkspace(string|Id|WorkspaceEntity $workspace): void
    {
        $this->workspace = is_string($workspace)
            ? new Id($workspace)
            : $workspace;
    }
}
