<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\EditorDocumentRevisionEntity;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;

final class EditorDocumentRevisionService
{
    public function __construct(
        private EntityManagerInterface $entityManager
    ) {
    }

    public function record(
        DocumentEntity $document,
        UserEntity $user,
        string $reason = 'autosave'
    ): EditorDocumentRevisionEntity {
        $reason = trim($reason) ?: 'autosave';
        $last = $this->entityManager->getRepository(EditorDocumentRevisionEntity::class)
            ->createQueryBuilder('r')
            ->where('r.document = :document')
            ->setParameter('document', $document->getId()->getValue()->getBytes(), \Doctrine\DBAL\Types\Types::BINARY)
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (
            $last instanceof EditorDocumentRevisionEntity
            && $reason === 'autosave'
            && $last->getReason() === 'autosave'
            && $last->getUser()->getId()->equals($user->getId())
            && $last->getCreatedAt() > new DateTimeImmutable('-2 minutes')
        ) {
            return $last->setSnapshot($document);
        }

        $revision = new EditorDocumentRevisionEntity(
            $document,
            $document->getWorkspace(),
            $user,
            $reason
        );

        $this->entityManager->persist($revision);

        return $revision;
    }
}
