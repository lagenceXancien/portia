<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Listeners;

use Ai\Application\Services\Memory\ConversationConsolidationService;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\State;
use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Periodically consolidates idle, permanent conversations into episodic
 * summaries (`conversation_summary`) for `chat_history` v2 and optional
 * asynchronous memory extraction.
 */
final class ConsolidateConversations
{
    private const BATCH_SIZE = 8;
    private const IDLE_MINUTES = 30;

    public function __construct(
        private EntityManagerInterface $em,
        private ConversationConsolidationService $consolidation,
        private ?LoggerInterface $logger = null,
        #[Inject('option.features.chat.episodic_summary_enabled')]
        private bool $enabled = true,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        $cutoff = (new DateTimeImmutable())->modify('-' . self::IDLE_MINUTES . ' minutes');

        /** @var list<ConversationEntity> $conversations */
        $conversations = $this->em->createQueryBuilder()
            ->select('c')
            ->from(ConversationEntity::class, 'c')
            ->where('c.expiresAt IS NULL')
            ->andWhere('c.state IN (:states)')
            ->andWhere('c.updatedAt IS NOT NULL')
            ->andWhere('c.updatedAt < :cutoff')
            ->setParameter('states', [
                State::COMPLETED->value,
                State::UNREAD->value,
            ])
            ->setParameter('cutoff', $cutoff)
            ->orderBy('c.updatedAt', 'DESC')
            ->setMaxResults(self::BATCH_SIZE)
            ->getQuery()
            ->getResult();

        foreach ($conversations as $conversation) {
            try {
                $this->consolidation->consolidate($conversation);
            } catch (Throwable $error) {
                $this->logger?->warning('Conversation consolidation listener skipped a conversation.', [
                    'conversation_id' => (string) $conversation->getId(),
                    'exception' => $error,
                ]);
            }
        }
    }
}
