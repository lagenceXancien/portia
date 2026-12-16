<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Ai\Domain\Entities\ConversationSummaryEntity;
use Ai\Domain\Memory\MemoryText;
use Ai\Domain\Repositories\ConversationSummaryRepositoryInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ConversationSummaryRepository implements ConversationSummaryRepositoryInterface
{
    private const MAX_CANDIDATES = 200;

    private MemoryText $text;

    public function __construct(
        private EntityManagerInterface $em,
        ?MemoryText $text = null,
    ) {
        $this->text = $text ?? new MemoryText();
    }

    #[Override]
    public function findByConversationId(Id $conversationId): ?ConversationSummaryEntity
    {
        $rows = $this->em->createQueryBuilder()
            ->select('s')
            ->from(ConversationSummaryEntity::class, 's')
            ->where('s.conversationId = :id')
            ->setParameter('id', $conversationId->getValue()->getBytes(), Types::BINARY)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $rows[0] ?? null;
    }

    #[Override]
    public function findByConversationIds(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $bytes = array_map(
            static fn(Id $id): string => $id->getValue()->getBytes(),
            $conversationIds,
        );

        /** @var list<ConversationSummaryEntity> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('s')
            ->from(ConversationSummaryEntity::class, 's')
            ->where('s.conversationId IN (:ids)')
            ->setParameter('ids', $bytes, ArrayParameterType::BINARY)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($rows as $row) {
            $map[$row->getConversationId()->toString()] = $row;
        }

        return $map;
    }

    #[Override]
    public function searchForUser(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $query,
        int $limit = 10,
    ): array {
        /** @var list<ConversationSummaryEntity> $candidates */
        $candidates = $this->em->createQueryBuilder()
            ->select('s')
            ->from(ConversationSummaryEntity::class, 's')
            ->where('s.workspaceId = :workspace')
            ->andWhere('s.userId = :user')
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), Types::BINARY)
            ->setParameter('user', $user->getId()->getValue()->getBytes(), Types::BINARY)
            ->orderBy('s.updatedAt', 'DESC')
            ->setMaxResults(self::MAX_CANDIDATES)
            ->getQuery()
            ->getResult();

        if ($candidates === []) {
            return [];
        }

        $queryNorm = $this->text->normalize($query);
        $terms = array_keys($this->text->tokens($query));
        if ($terms === [] && $queryNorm === '') {
            return array_slice($candidates, 0, max(1, $limit));
        }

        $total = count($candidates);
        $scored = [];
        foreach ($candidates as $position => $summary) {
            $haystack = $this->text->normalize(
                $summary->getSummaryText() . ' ' . ($summary->getKeywords() ?? '')
            );

            $hits = 0;
            foreach ($terms as $term) {
                if (str_contains($haystack, $term)) {
                    $hits++;
                }
            }

            $exact = $queryNorm !== '' && mb_strlen($queryNorm) >= 4 && str_contains($haystack, $queryNorm)
                ? 0.25
                : 0.0;
            $lexical = $terms !== [] ? ($hits / count($terms)) : 0.0;

            if ($lexical <= 0.0 && $exact <= 0.0) {
                continue;
            }

            $recency = 0.05 * (1.0 - ($position / max(1, $total)));
            $scored[] = [
                'summary' => $summary,
                'score' => $lexical + $exact + $recency,
                'position' => $position,
            ];
        }

        usort(
            $scored,
            static fn(array $a, array $b): int =>
                $b['score'] <=> $a['score'] ?: $a['position'] <=> $b['position']
        );

        return array_map(
            static fn(array $row): ConversationSummaryEntity => $row['summary'],
            array_slice($scored, 0, max(1, $limit)),
        );
    }

    #[Override]
    public function save(ConversationSummaryEntity $summary): void
    {
        $this->em->persist($summary);
        $this->em->flush();
    }
}
