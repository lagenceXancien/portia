<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\CountConnectionsCommandHandler;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\ValueObjects\ConnectionState;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CountConnectionsCommandHandler::class)]
class CountConnectionsCommand
{
    public null|Id|ConnectorEntity $connector = null;
    public null|Id|WorkspaceEntity $workspace = null;
    public null|Id|UserEntity $user = null;
    public ?ConnectionState $state = null;

    public function setConnector(string|Id|ConnectorEntity $connector): self
    {
        $this->connector = is_string($connector) ? new Id($connector) : $connector;
        return $this;
    }

    public function setWorkspace(string|Id|WorkspaceEntity $workspace): self
    {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        return $this;
    }

    public function setUser(string|Id|UserEntity $user): self
    {
        $this->user = is_string($user) ? new Id($user) : $user;
        return $this;
    }

    public function setState(string|ConnectionState $state): self
    {
        $this->state = $state instanceof ConnectionState ? $state : ConnectionState::from($state);
        return $this;
    }
}
