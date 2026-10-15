<?php

declare(strict_types=1);

namespace Plugin\Application\Commands;

use Plugin\Application\CommandHandlers\UninstallPluginCommandHandler;
use Plugin\Domain\ValueObjects\Name;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(UninstallPluginCommandHandler::class)]
class UninstallPluginCommand
{
    public Name $name;

    /**
     * @param string|null $actorId The administrator who asked, for the deletion log (C2-15)
     */
    public function __construct(string $name, public readonly ?string $actorId = null)
    {
        $this->name = new Name($name);
    }
}
