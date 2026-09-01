<?php

declare(strict_types=1);

namespace Dataset\Application\CommandHandlers;

use Dataset\Application\Commands\CountDataUnitsCommand;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;

class CountDataUnitsCommandHandler
{
    public function __construct(
        private DataUnitRepositoryInterface $repo
    ) {}

    public function handle(CountDataUnitsCommand $cmd): int
    {
        $units = $this->repo;

        if ($cmd->scope) {
            $units = $units->filterByAccessScope(
                $cmd->scope,
                $cmd->user,
                $cmd->workspace
            );
        } else {
            if ($cmd->workspace) {
                $units = $units->filterByWorkspace($cmd->workspace);
            }

            if ($cmd->user) {
                $units = $units->filterByUser($cmd->user);
            }
        }

        if ($cmd->type) {
            $units = $units->filterByType($cmd->type);
        }

        if ($cmd->query) {
            $units = $units->search($cmd->query);
        }

        return $units->count();
    }
}
