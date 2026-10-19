<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\CountConnectorsCommandHandler;
use Mcp\Domain\ValueObjects\ConnectorScope;
use Mcp\Domain\ValueObjects\Status;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CountConnectorsCommandHandler::class)]
class CountConnectorsCommand
{
    public ?ConnectorScope $scope = null;
    public ?Status $status = null;
    public null|Id|WorkspaceEntity $workspace = null;
    public ?Id $category = null;
    public ?string $query = null;

    public function setScope(string|ConnectorScope $scope): self
    {
        $this->scope = $scope instanceof ConnectorScope ? $scope : ConnectorScope::from($scope);
        return $this;
    }

    public function setStatus(int|Status $status): self
    {
        $this->status = $status instanceof Status ? $status : Status::from($status);
        return $this;
    }

    public function setCategory(string|Id $category): self
    {
        $this->category = is_string($category) ? new Id($category) : $category;
        return $this;
    }

    public function setWorkspace(string|Id|WorkspaceEntity $workspace): self
    {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        return $this;
    }
}
