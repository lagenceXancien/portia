<?php

declare(strict_types=1);

namespace Assistant\Application\CommandHandlers;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Assistant\Application\Commands\CountAssistantsCommand;
use Assistant\Domain\Scope;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class CountAssistantsCommandHandler
{
    public function __construct(
        private AssistantRepositoryInterface $repo,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    public function handle(CountAssistantsCommand $cmd): int
    {
        $assistants = $this->repo;

        if (
            AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            && $this->accessScope !== null
            && $cmd->user instanceof UserEntity
            && $cmd->workspace instanceof WorkspaceEntity
        ) {
            if ($cmd->scope === Scope::COMMUNITY) {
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
        } elseif ($cmd->scope) {
            $assistants = $assistants->filterByAccessScope(
                $cmd->scope,
                $cmd->user,
                $cmd->workspace
            );
        } else {
            if ($cmd->workspace) {
                $assistants = $assistants->filterByWorkspace($cmd->workspace);
            }

            if ($cmd->user) {
                $assistants = $assistants->filterByUser($cmd->user);
            }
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

        if ($cmd->status) {
            $assistants = $assistants->filterByStatus($cmd->status);
        }

        return $assistants->count();
    }
}
