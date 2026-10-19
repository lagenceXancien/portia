<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Listeners;

use Ai\Application\Commands\DeleteLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\State;
use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;

/**
 * Deletes temporary (private-mode) items once they expire.
 *
 * One at a time through DeleteLibraryItemCommand rather than a bulk DQL
 * delete: a bulk delete only drops the rows, and leaves the item's files on
 * the CDN and its embeddings in the vector store -- exactly the data private
 * mode promised not to keep.
 *
 * Items still generating are left alone. Their webhook has to find the row to
 * charge (or release) the reserved credit; EndFailedGenerations fails the
 * ones that never come back, and the next run takes them.
 */
class PurgeExpiredLibraryItems
{
    /** Per cron run; the rest waits for the next one. */
    private const BATCH_SIZE = 50;

    public function __construct(
        private EntityManagerInterface $em,
        private Dispatcher $dispatcher,
    ) {}

    public function __invoke(CronEvent $event): void
    {
        /** @var AbstractLibraryItemEntity[] $items */
        $items = $this->em->createQueryBuilder()
            ->select('li')
            ->from(AbstractLibraryItemEntity::class, 'li')
            ->where('li.expiresAt IS NOT NULL')
            ->andWhere('li.expiresAt < :now')
            ->andWhere('li.state NOT IN (:inFlight)')
            ->setParameter('now', new DateTimeImmutable())
            ->setParameter('inFlight', [
                State::DRAFT->value,
                State::QUEUED->value,
                State::PROCESSING->value,
            ])
            ->setMaxResults(self::BATCH_SIZE)
            ->getQuery()
            ->getResult();

        foreach ($items as $item) {
            try {
                $this->dispatcher->dispatch(new DeleteLibraryItemCommand($item));
            } catch (Throwable $th) {
                // One item failing must not hold the rest back; it is retried
                // on the next run.
                continue;
            }
        }
    }
}
