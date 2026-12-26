<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\DeleteLibraryItemCommand;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use File\Domain\Entities\FileEntity;
use File\Infrastructure\FileService;
use Throwable;

class DeleteLibraryItemCommandHandler
{
    public function __construct(
        private LibraryItemRepositoryInterface $repo,
        private VectorStoreInterface $store,
        private FileService $files,
        private ?\AgentWork\Infrastructure\Chat\AgentToolProvider $agentTool = null,
    ) {
    }

    /**
     * @throws LibraryItemNotFoundException
     */
    public function handle(DeleteLibraryItemCommand $cmd): void
    {
        $item = $cmd->item instanceof AbstractLibraryItemEntity
            ? $cmd->item
            : $this->repo->ofId($cmd->item);

        // Un travail agentique vit sur le serveur : supprimer la conversation
        // qui le montrait ne doit pas le laisser dépenser sans surveillance.
        if ($item instanceof ConversationEntity) {
            $this->agentTool?->release($item);
        }

        $files = [
            ...iterator_to_array($item->getFiles(), false),
            ...($item instanceof DocumentEntity ? $item->getFormerFiles() : []),
        ];
        $this->repo->remove($item);

        // Un souvenir supprime doit cesser d'influencer les reponses, donc son
        // vecteur part avec lui. Un vecteur deja absent n'est pas une erreur.
        if ($item instanceof MemoryEntity) {
            try {
                $this->store->remove($item->getId());
            } catch (Throwable) {
                // Rien a rattraper.
            }
        }

        foreach ($files as $file) {
            try {
                $this->files->delete($file);

                if ($file instanceof FileEntity && $file->isVectorized()) {
                    $this->store->remove($file->getId());
                }
            } catch (Throwable $e) {
                // Unable to delete file from CDN, this is not a critical error
                // and we can safely ignore it
            }
        }
    }
}
