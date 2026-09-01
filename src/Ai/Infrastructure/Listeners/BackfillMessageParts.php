<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Listeners;

use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\LegacyContentParser;
use Chatbot\Domain\Entities\MessageEntity as ChatbotMessageEntity;
use Cron\Domain\Events\CronEvent;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Batched backfill of legacy tagged message content into structured parts JSON.
 */
class BackfillMessageParts
{
    private const BATCH_SIZE = 100;
    private const MAX_BATCHES_PER_RUN = 20;

    public function __construct(
        private EntityManagerInterface $em,
        private LegacyContentParser $parser,
    ) {}

    public function __invoke(CronEvent $event): void
    {
        $this->backfill(MessageEntity::class);
        $this->backfill(ChatbotMessageEntity::class);
    }

    /**
     * @param class-string $entityClass
     */
    private function backfill(string $entityClass): void
    {
        $batches = 0;

        while ($batches < self::MAX_BATCHES_PER_RUN) {
            /** @var array<int,MessageEntity|ChatbotMessageEntity> $candidates */
            $candidates = $this->em->createQueryBuilder()
                ->select('m')
                ->from($entityClass, 'm')
                ->where('m.content.value IS NOT NULL')
                ->andWhere('m.parts.data IS NULL')
                ->orderBy('m.createdAt', 'ASC')
                ->setMaxResults(self::BATCH_SIZE)
                ->getQuery()
                ->getResult();

            $messages = array_values(array_filter(
                $candidates,
                fn($m) => $m->getParts()->isEmpty()
            ));

            if (empty($messages)) {
                break;
            }

            foreach ($messages as $message) {
                $legacyContent = $message->getContent();
                $parts = $this->parser->parseRaw($legacyContent->value);
                $message->setParts($parts);
                $message->setContent($legacyContent);
            }

            $this->em->flush();
            $this->em->clear();
            $batches++;
        }
    }
}
