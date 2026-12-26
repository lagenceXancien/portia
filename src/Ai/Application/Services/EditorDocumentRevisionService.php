<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\EditorDocumentRevisionEntity;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use User\Domain\Entities\UserEntity;

final class EditorDocumentRevisionService
{
    public function __construct(
        private EntityManagerInterface $entityManager
    ) {
    }

    /** The versions of a document, the latest first: two made in the same second keep their order. */
    public function versions(DocumentEntity $document): QueryBuilder
    {
        return $this->entityManager->getRepository(EditorDocumentRevisionEntity::class)
            ->createQueryBuilder('r')
            ->where('r.document = :document')
            ->setParameter('document', $document->getId()->getValue()->getBytes(), Types::BINARY)
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id.value', 'DESC');
    }

    /** What a version shows in the editor: its text's blocks when it never went through it, as an Agent's does. */
    public static function shown(EditorDocumentRevisionEntity $revision): array
    {
        return (new EditorDocumentFormatter())
            ->ensureEditorValue($revision->getEditorValue(), $revision->getContent());
    }

    public function record(
        DocumentEntity $document,
        UserEntity $user,
        string $reason = 'autosave'
    ): EditorDocumentRevisionEntity {
        $reason = trim($reason) ?: 'autosave';
        $last = $this->versions($document)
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
        if ($last instanceof EditorDocumentRevisionEntity && $last->shows($revision)) {
            return $last;
        }

        $this->entityManager->persist($revision);

        return $revision;
    }
}
