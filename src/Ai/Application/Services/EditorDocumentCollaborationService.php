<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\EditorDocumentSessionEntity;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;

final class EditorDocumentCollaborationService
{
    public function __construct(
        private EntityManagerInterface $em
    ) {
    }

    /**
     * @return EditorDocumentSessionEntity[]
     */
    public function activeSessions(DocumentEntity $document, int $ttlSeconds = 45): array
    {
        $this->removeExpiredSessions($document, $ttlSeconds);

        return $this->em->getRepository(EditorDocumentSessionEntity::class)
            ->createQueryBuilder('s')
            ->where('s.document = :document')
            ->setParameter('document', $document)
            ->orderBy('s.lastSeenAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function touch(
        DocumentEntity $document,
        UserEntity $user,
        string $tabId,
        string $mode = 'viewing',
        ?string $focusedBlockId = null,
        ?string $selectionExcerpt = null
    ): EditorDocumentSessionEntity {
        $session = $this->em->getRepository(EditorDocumentSessionEntity::class)
            ->findOneBy([
                'document' => $document,
                'user' => $user,
                'tabId' => trim($tabId),
            ]);

        if (!$session instanceof EditorDocumentSessionEntity) {
            $session = new EditorDocumentSessionEntity(
                $document,
                $document->getWorkspace(),
                $user,
                trim($tabId)
            );
            $this->em->persist($session);
        }

        return $session->touch($mode, $focusedBlockId, $selectionExcerpt);
    }

    public function leave(
        DocumentEntity $document,
        UserEntity $user,
        string $tabId
    ): void {
        $session = $this->em->getRepository(EditorDocumentSessionEntity::class)
            ->findOneBy([
                'document' => $document,
                'user' => $user,
                'tabId' => trim($tabId),
            ]);

        if ($session instanceof EditorDocumentSessionEntity) {
            $this->em->remove($session);
        }
    }

    private function removeExpiredSessions(
        DocumentEntity $document,
        int $ttlSeconds
    ): void {
        $expired = $this->em->getRepository(EditorDocumentSessionEntity::class)
            ->createQueryBuilder('s')
            ->where('s.document = :document')
            ->andWhere('s.lastSeenAt < :expires')
            ->setParameter('document', $document)
            ->setParameter('expires', new DateTimeImmutable('-' . $ttlSeconds . ' seconds'))
            ->getQuery()
            ->getResult();

        foreach ($expired as $session) {
            $this->em->remove($session);
        }
    }
}
