<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Ai\Application\Commands\ListLibraryItemsCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\Visibility;
use Shared\Domain\ValueObjects\CursorDirection;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ListLibraryItemsCommandHandler
{
    public function __construct(
        private LibraryItemRepositoryInterface $repo,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    /**
     * @return Traversable<AbstractLibraryItemEntity>
     * @throws LibraryItemNotFoundException
     */
    public function handle(ListLibraryItemsCommand $cmd): Traversable
    {
        $items = $this->repo;
        $accessIds = null;

        // The trash (e22): first, as it sets the base query again.
        if ($cmd->trash) {
            $items = $items->filterTrashed();
        }

        if ($cmd->sortDirection) {
            $items = $items->sort($cmd->sortDirection, $cmd->sortParameter);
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
            $accessIds = $this->accessScope->ids(ResourceType::LIBRARY_ITEM, $cmd->user, $cmd->workspace, $cmd->trash);
            $items = $items->filterById($accessIds);
        } elseif ($cmd->user) {
            $items = $items->filterByUser(
                $cmd->user,
                $cmd->workspace ?: Visibility::PRIVATE
            );
        }

        $cursor = $cmd->cursor ? $this->repo->ofId($cmd->cursor) : null;
        if ($cursor !== null && $accessIds !== null) {
            $allowed = false;
            foreach ($accessIds as $id) {
                $allowed = $allowed || $cursor->getId()->equals($id);
            }
            if (!$allowed) {
                throw new LibraryItemNotFoundException($cmd->cursor);
            }
        }

        if ($cmd->query) {
            // search() ne regarde que le titre, qu'un souvenir n'a jamais.
            $items = $cmd->type === ItemType::MEMORY
                ? $items->searchMemoryContent($cmd->query)
                : $items->search($cmd->query);
        }

        if ($cmd->state) {
            $items = $items->filterByState(...$cmd->state);
        }

        if ($cmd->community) {
            $items = $items->filterByCommunity();
        }

        if ($cmd->pinned) {
            $items = $items->filterByPinned();
        }

        // The member's own stars, on top of the access scope above: an item they can no longer read drops out.
        if ($cmd->favorites) {
            $items = $cmd->user !== null && $cmd->workspace !== null
                ? $items->filterByFavoriteOf($cmd->user, $cmd->workspace)
                : $items->filterById([]);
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

        if ($cmd->maxResults) {
            $items = $items->setMaxResults($cmd->maxResults);
        }

        if ($cursor) {
            if ($cmd->cursorDirection == CursorDirection::ENDING_BEFORE) {
                return $items = $items->endingBefore($cursor);
            }

            return $items->startingAfter($cursor);
        }

        return $items;
    }
}
