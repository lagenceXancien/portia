<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\CodeDocumentEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;

class UpdateLibraryItemCommandHandler
{
    public function __construct(
        private LibraryItemRepositoryInterface $repo,
    ) {
    }

    /**
     * @throws LibraryItemNotFoundException
     */
    public function handle(UpdateLibraryItemCommand $cmd): AbstractLibraryItemEntity
    {
        $item =
            $cmd->itemReference instanceof AbstractLibraryItemEntity
            ? $cmd->itemReference
            : $this->repo->ofId($cmd->itemReference);

        if ($cmd->title) {
            $item->setTitle($cmd->title);
        }

        if (
            $item instanceof DocumentEntity
            || $item instanceof CodeDocumentEntity
        ) {
            if ($cmd->content) {
                $item->setContent($cmd->content);
            }
        }

        if ($cmd->visibility) {
            $item->setVisibility($cmd->visibility);
        }

        if ($cmd->meta) {
            foreach ($cmd->meta as $key => $value) {
                $item->addMeta($key, $value);
            }
        }

        if ($cmd->isPermanentRequested()) {
            $item->makePermanent();
        }

        if ($cmd->isPinned !== null) {
            $cmd->isPinned ? $item->pin() : $item->unpin();
        }

        return $item;
    }
}
