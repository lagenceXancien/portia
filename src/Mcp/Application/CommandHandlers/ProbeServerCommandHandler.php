<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\ProbeServerCommand;
use Mcp\Infrastructure\Sync\ProbeReport;
use Mcp\Infrastructure\Sync\ServerProbe;

class ProbeServerCommandHandler
{
    public function __construct(
        private ServerProbe $probe,
    ) {}

    public function handle(ProbeServerCommand $cmd): ProbeReport
    {
        return $this->probe->probe($cmd->url, $cmd->headers);
    }
}
