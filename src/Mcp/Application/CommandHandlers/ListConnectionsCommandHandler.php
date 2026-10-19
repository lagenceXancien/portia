<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\ListConnectionsCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Shared\Domain\ValueObjects\CursorDirection;
use Shared\Domain\ValueObjects\SortDirection;
use Traversable;

class ListConnectionsCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $repo,
    ) {}

    /**
     * @return Traversable<int,ConnectionEntity>
     * @throws ConnectionNotFoundException
     */
    public function handle(ListConnectionsCommand $cmd): Traversable
    {
        $connections = CountConnectionsCommandHandler::filter($this->repo, $cmd)
            ->sort(SortDirection::ASC);

        if ($cmd->maxResults) {
            $connections = $connections->setMaxResults($cmd->maxResults);
        }

        if ($cmd->cursor) {
            $cursor = $this->repo->ofId($cmd->cursor);

            return $cmd->cursorDirection === CursorDirection::ENDING_BEFORE
                ? $connections->endingBefore($cursor)
                : $connections->startingAfter($cursor);
        }

        return $connections;
    }
}
