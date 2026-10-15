<?php

declare(strict_types=1);

namespace Assistant\Application\CommandHandlers;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Assistant\Application\Commands\ListAssistantsCommand;
use Assistant\Domain\Scope;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Shared\Domain\ValueObjects\CursorDirection;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ListAssistantsCommandHandler
{
    public function __construct(
        private AssistantRepositoryInterface $repo,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    /**
     * @return Traversable<AssistantEntity>
     * @throws AssistantNotFoundException
     */
    public function handle(ListAssistantsCommand $cmd): Traversable
    {
        $cursor = $cmd->cursor
            ? $this->repo->ofId($cmd->cursor)
            : null;

        $assistants = $this->repo;

        if (
            AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            && $this->accessScope !== null
            && $cmd->user instanceof UserEntity
            && $cmd->workspace instanceof WorkspaceEntity
        ) {
            if ($cmd->scope === Scope::COMMUNITY) {
                // Community assistants are an external/public projection. They
                // remain discoverable without manufacturing an internal role.
                $assistants = $assistants->filterByAccessScope(
                    Scope::COMMUNITY,
                    $cmd->user,
                    $cmd->workspace,
                );
            } else {
                $assistants = $assistants->filterById(
                    $this->accessScope->ids(ResourceType::ASSISTANT, $cmd->user, $cmd->workspace),
                );
                $assistants = match ($cmd->scope) {
                    Scope::PRIVATE => $assistants->filterByUser($cmd->user)->filterByWorkspace($cmd->workspace),
                    Scope::TEAM => $assistants->filterByWorkspace($cmd->workspace)->excludeOwnedBy($cmd->user),
                    Scope::SYSTEM => $assistants->filterByAccessScope(Scope::SYSTEM),
                    default => $assistants,
                };
            }
            $cmdScopeApplied = true;
        } else {
            $cmdScopeApplied = false;
        }

        if (!$cmdScopeApplied && $cmd->scope) {
            $assistants = $assistants->filterByAccessScope(
                $cmd->scope,
                $cmd->user,
                $cmd->workspace
            );
        } elseif (!$cmdScopeApplied) {
            if ($cmd->workspace) {
                $assistants = $assistants->filterByWorkspace($cmd->workspace);
            }

            if ($cmd->user) {
                $assistants = $assistants->filterByUser($cmd->user);
            }
        }

        $assistants = $assistants->sort($cmd->sortDirection, $cmd->sortParameter);

        if ($cmd->status) {
            $assistants = $assistants->filterByStatus($cmd->status);
        }

        if ($cmd->ids) {
            $assistants = $assistants->filterById($cmd->ids);
        }

        if ($cmd->query) {
            $assistants = $assistants->search($cmd->query);
        }

        if ($cmd->category) {
            $assistants = $assistants->filterByCategory($cmd->category);
        }

        if ($cmd->maxResults) {
            $assistants = $assistants->setMaxResults($cmd->maxResults);
        }

        if ($cursor) {
            if ($cmd->cursorDirection == CursorDirection::ENDING_BEFORE) {
                return $assistants = $assistants->endingBefore($cursor);
            }

            return $assistants->startingAfter($cursor);
        }

        return $assistants;
    }
}
