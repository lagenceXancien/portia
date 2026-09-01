<?php

declare(strict_types=1);

namespace Plugin\Application\Commands;

use Plugin\Application\CommandHandlers\InstallPluginCommandHandler;
use Plugin\Domain\ValueObjects\Name;
use Plugin\Domain\ValueObjects\Version;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(InstallPluginCommandHandler::class)]
class InstallPluginCommand
{
    public Name $name;
    public Version $version;

    public function __construct(string|Name $name, string|Version|null $version = null)
    {
        $this->name = $name instanceof Name ? $name : new Name($name);
        $this->version = $version instanceof Version ? $version : new Version($version);
    }
}
