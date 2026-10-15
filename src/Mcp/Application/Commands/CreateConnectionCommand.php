<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\CreateConnectionCommandHandler;
use Mcp\Domain\Entities\ConnectorEntity;
use SensitiveParameter;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Give a user their own connection to a connector, within a workspace.
 * Returns the existing one if they already have it.
 */
#[Handler(CreateConnectionCommandHandler::class)]
class CreateConnectionCommand
{
    public Id|ConnectorEntity $connector;
    public Id|WorkspaceEntity $workspace;
    public Id|UserEntity $user;

    /** @var array<string,string>|null The user's request header values. */
    public ?array $headers = null;

    public function __construct(
        string|Id|ConnectorEntity $connector,
        string|Id|WorkspaceEntity $workspace,
        string|Id|UserEntity $user,
    ) {
        $this->connector = is_string($connector) ? new Id($connector) : $connector;
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        $this->user = is_string($user) ? new Id($user) : $user;
    }

    /**
     * @param array<string,string> $headers
     */
    public function setHeaders(#[SensitiveParameter] array $headers): self
    {
        $this->headers = $headers;
        return $this;
    }
}
