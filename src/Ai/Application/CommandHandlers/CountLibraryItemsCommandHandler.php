<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Ai\Application\Commands\CountLibraryItemsCommand;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\Visibility;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class CountLibraryItemsCommandHandler
{
    public function __construct(
        private LibraryItemRepositoryInterface $repo,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    public function handle(CountLibraryItemsCommand $cmd): int
    {
        $items = $this->repo;

        // The same filters as the list (r11): the trash, a folder's pages, the montages.
        if ($cmd->trash) {
            $items = $items->filterTrashed();
        }

        if ($cmd->community) {
            // Explorer : publié = lisible par tout compte, le cloisonnement
            // par espace ne s'applique pas (même règle que les assistants publics).
            $items = $items->filterPublic();
        } elseif ($cmd->workspace) {
            $items = $items->filterByWorkspace($cmd->workspace);
        }

        if ($cmd->community) {
            // rien : la publication est le choix explicite de l'auteur
        } elseif (
            (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE || $cmd->trash)
            && $this->accessScope !== null
            && $cmd->user instanceof UserEntity
            && $cmd->workspace instanceof WorkspaceEntity
        ) {
            $items = $items->filterById(
                $this->accessScope->ids(ResourceType::LIBRARY_ITEM, $cmd->user, $cmd->workspace, $cmd->trash),
            );
        } elseif ($cmd->user) {
            $items = $items->filterByUser(
                $cmd->user,
                $cmd->workspace ?: Visibility::PRIVATE
            );
        }

        if ($cmd->state) {
            $items = $items->filterByState(...$cmd->state);
        }

        if ($cmd->community) {
            $items = $items->filterByCommunity();
        }

        if ($cmd->type) {
            $items = $items->filterByType($cmd->type);
        }

        if ($cmd->model) {
            $items = $items->filterByModel($cmd->model);
        }

        if (!$cmd->includeVisualStudioDryRun) {
            $items = $items->excludeMetaKey('visual_studio_dry_run');
        }

        if (!$cmd->includeCoachRuntime) {
            $items = $items->excludeMetaKey('coach_runtime');
        }

        // La réponse texte d'un travail d'Agent reste dans sa conversation.
        $items = $items->excludeMetaKey('agent_answer');
        // Ni les cartes de travail qu'un Agent dessine pour son montage, tant qu'il ne les livre pas (02/10).
        $items = $items->excludeMetaKey('agent_working_card');

        if ($cmd->type !== ItemType::MEMORY) {
            // What an Agent remembers of a project is read with the memories, not among its files (25/12).
            $items = $items->excludeMetaKey('memory_agent');
        }

        if ($cmd->workFolderId) {
            $items = $items->filterByMetaValue('work_folder_id', $cmd->workFolderId)
                ->excludeMetaKey('work_folder_task_id');
        } elseif ($cmd->withoutWorkFolder) {
            // « Sans projet » counts and lists the same creations (18/11).
            $items = $items->excludeMetaKey('work_folder_id')->onlyCreations();
        }

        if ($cmd->montages) {
            $items = $items->withMetaKey('montage');
        }

        if ($cmd->query) {
            // search() ne regarde que le titre, qu'un souvenir n'a jamais.
            $items = $cmd->type === ItemType::MEMORY
                ? $items->searchMemoryContent($cmd->query)
                : $items->search($cmd->query);
        }

        if ($cmd->createdAfter) {
            $items = $items->createdAfter($cmd->createdAfter);
        }

        if ($cmd->createdBefore) {
            $items = $items->createdBefore($cmd->createdBefore);
        }

        if ($cmd->privateSession) {
            $items = $items->filterByPrivateSession($cmd->privateSession);
        } elseif ($cmd->excludeTemporary) {
            $items = $items->excludeTemporary();
        }

        return $items->count();
    }
}
