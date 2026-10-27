<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

/**
 * Ce que le chat crée (fichier, image, vidéo, voix, transcription, canvas,
 * livrable de l'Agent) n'était que joint au message : le dossier choisi dans
 * le compositeur restait vide. La création y est rangée, et liée pour que la
 * page du dossier la liste (elle lit ses liens, pas la colonne work_folder_id).
 */
final class ChatCreationFiler
{
    public function __construct(
        private EntityManagerInterface $em,
        private ?\AgentWork\Application\MissionSourceEvents $events = null,
    ) {
    }

    public function file(ConversationEntity $conversation, AbstractLibraryItemEntity $item, UserEntity $user): void
    {
        $this->fileIn($conversation->getWorkFolder(), $item, $user);
    }

    public function fileIn(?WorkFolderEntity $folder, AbstractLibraryItemEntity $item, ?UserEntity $user): void
    {
        // Déjà rangée : un objet repris de la Bibliothèque ne change pas de dossier.
        if ($folder === null || $item->getWorkFolder() !== null || $item instanceof ConversationEntity) {
            return;
        }

        $item->setWorkFolder($folder);
        $link = new WorkFolderLinkEntity($folder, WorkFolderLinkType::LIBRARY_ITEM, $item->getId(), $user);
        $link->setTitle($item->getTitle()->value ?: null);
        $this->em->persist($link);
        // A document or a transcript made in a folder's chat reaches its routines, and its client's (27/10).
        $this->events?->folderLink($link);
    }
}
