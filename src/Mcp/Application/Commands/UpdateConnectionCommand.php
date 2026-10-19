<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\UpdateConnectionCommandHandler;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\ValueObjects\Status;
use SensitiveParameter;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

/**
 * Change a user's connection: their on/off switch or their request header
 * values. Fields left null stay as they are.
 */
#[Handler(UpdateConnectionCommandHandler::class)]
class UpdateConnectionCommand
{
    public Id|ConnectionEntity $connection;
    public ?Status $status = null;

    /** @var array<string,string>|null */
    public ?array $headers = null;

    public function __construct(string|Id|ConnectionEntity $connection)
    {
        $this->connection = is_string($connection) ? new Id($connection) : $connection;
    }

    public function setStatus(int|Status $status): self
    {
        $this->status = $status instanceof Status ? $status : Status::from($status);
        return $this;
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
