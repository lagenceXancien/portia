<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Exceptions\CommunitySharingNotSupportedException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\TemporaryItemSharingException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Visibility;

class UpdateLibraryItemCommandHandler
{
    public function __construct(
        private LibraryItemRepositoryInterface $repo,
    ) {
    }

    /**
     * @throws LibraryItemNotFoundException
     * @throws CommunitySharingNotSupportedException
     * @throws TemporaryItemSharingException
     */
    public function handle(UpdateLibraryItemCommand $cmd): AbstractLibraryItemEntity
    {
        $item =
            $cmd->itemReference instanceof AbstractLibraryItemEntity
            ? $cmd->itemReference
            : $this->repo->ofId($cmd->itemReference);

        // Checked up front, before a single field is touched: the entity
        // manager flushes once the response is emitted, whatever the response
        // was, so a half-applied update would be persisted anyway. Refusing
        // late would leave a conversation publicly reachable off the back of a
        // request that failed.
        if ($cmd->community === true && !$item->isCommunityShareable()) {
            throw new CommunitySharingNotSupportedException($item::class);
        }

        // Same reason, same place. Saving in the same request is fine: the
        // item is made permanent before the visibility is touched.
        if (
            $item->isTemporary()
            && !$cmd->isPermanentRequested()
            && (
                $cmd->community === true
                || ($cmd->visibility && $cmd->visibility !== Visibility::PRIVATE)
            )
        ) {
            throw new TemporaryItemSharingException();
        }

        if ($cmd->isPermanentRequested()) {
            $item->makePermanent();
        }

        if ($cmd->title) {
            $item->setTitle($cmd->title);
        }

        // Un souvenir porte lui aussi un contenu editable : sans cette branche
        // un PATCH renvoyait 200 en jetant silencieusement la modification.
        if ($item instanceof DocumentEntity || $item instanceof MemoryEntity || $item instanceof ArtifactEntity) {
            if ($cmd->content) {
                $item->setContent($cmd->content);
            }
        }

        if ($item instanceof MemoryEntity && $cmd->memoryKind !== null) {
            $item->setKind($cmd->memoryKind);
        }

        if ($cmd->visibility) {
            $item->setVisibility($cmd->visibility);
        }

        // After setVisibility, which un-lists anything dropping below PUBLIC.
        // Sharing sets both halves itself: listed in the feed, and reachable
        // by the people reading it.
        if ($cmd->community === true) {
            $item->shareToCommunity();
        } elseif ($cmd->community === false) {
            $item->unshareFromCommunity();
        }

        if ($cmd->meta) {
            foreach ($cmd->meta as $key => $value) {
                $item->addMeta($key, $value);
            }
        }

        if ($cmd->isPinned !== null) {
            $cmd->isPinned ? $item->pin() : $item->unpin();
        }

        if ($cmd->read !== null) {
            $cmd->read ? $item->markRead() : $item->markUnread();
        }

        return $item;
    }
}
