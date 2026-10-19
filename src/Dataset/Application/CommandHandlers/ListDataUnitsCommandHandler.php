<?php

declare(strict_types=1);

namespace Dataset\Application\CommandHandlers;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Dataset\Application\Commands\ListDataUnitsCommand;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Shared\Domain\ValueObjects\CursorDirection;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Dataset\Domain\ValueObjects\Scope;

class ListDataUnitsCommandHandler
{
    public function __construct(
        private DataUnitRepositoryInterface $repo,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    public function handle(ListDataUnitsCommand $cmd): Traversable
    {
        $cursor = $cmd->cursor
            ? $this->repo->ofId($cmd->cursor)
            : null;

        $units = $this->repo;

        if ($cmd->sortDirection) {
            $units = $units->sort($cmd->sortDirection, $cmd->sortParameter);
        }

        if (
            $cmd->user instanceof UserEntity
            && $cmd->workspace instanceof WorkspaceEntity
            && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            && $this->accessScope !== null
        ) {
            $units = $units->filterById(
                $this->accessScope->ids(ResourceType::DATA_UNIT, $cmd->user, $cmd->workspace),
            );
            $units = match ($cmd->scope) {
                Scope::PRIVATE => $units->filterByUser($cmd->user)->filterByWorkspace($cmd->workspace),
                Scope::TEAM => $units->filterByWorkspace($cmd->workspace)->excludeOwnedBy($cmd->user),
                default => $units,
            };
        } elseif ($cmd->scope) {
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
