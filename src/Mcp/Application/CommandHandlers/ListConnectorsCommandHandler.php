<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\ListConnectorsCommand;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Shared\Domain\ValueObjects\CursorDirection;
use Shared\Domain\ValueObjects\SortDirection;
use Traversable;

class ListConnectorsCommandHandler
{
    public function __construct(
        private ConnectorRepositoryInterface $repo,
    ) {}

    /**
     * @return Traversable<int,ConnectorEntity>
     * @throws ConnectorNotFoundException
     */
    public function handle(ListConnectorsCommand $cmd): Traversable
    {
        $connectors = CountConnectorsCommandHandler::filter($this->repo, $cmd)
            ->sort(SortDirection::ASC);

        if ($cmd->maxResults) {
            $connectors = $connectors->setMaxResults($cmd->maxResults);
        }

        if ($cmd->cursor) {
            $cursor = $this->repo->ofId($cmd->cursor);

            return $cmd->cursorDirection === CursorDirection::ENDING_BEFORE
                ? $connectors->endingBefore($cursor)
                : $connectors->startingAfter($cursor);
        }

        return $connectors;
    }
}
