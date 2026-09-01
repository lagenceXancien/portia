<?php

declare(strict_types=1);

namespace Dataset\Application\CommandHandlers;

use Dataset\Application\Commands\ListDataUnitsCommand;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Shared\Domain\ValueObjects\CursorDirection;
use Traversable;

class ListDataUnitsCommandHandler
{
    public function __construct(
        private DataUnitRepositoryInterface $repo
    ) {}

    public function handle(ListDataUnitsCommand $cmd): Traversable
    {
        $cursor = $cmd->cursor
            ? $this->repo->ofId($cmd->cursor)
            : null;

        $units = $this->repo;

        if ($cmd->sortDirection) {
            $units = $units->sort($cmd->sortDirection, $cmd->sortParameter);
        }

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

        if ($cmd->maxResults) {
            $units = $units->setMaxResults($cmd->maxResults);
        }

        if ($cursor) {
            if ($cmd->cursorDirection == CursorDirection::ENDING_BEFORE) {
                return $units = $units->endingBefore($cursor);
            }

            return $units->startingAfter($cursor);
        }

        return $units;
    }
}
