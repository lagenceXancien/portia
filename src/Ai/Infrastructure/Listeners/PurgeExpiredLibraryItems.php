<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Listeners;

use Ai\Application\CommandHandlers\DeleteLibraryItemCommandHandler;
use Ai\Application\Commands\DeleteLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Cron\Domain\Events\CronEvent;
use Doctrine\ORM\EntityManagerInterface;

class PurgeExpiredLibraryItems
{
    public function __construct(
        private EntityManagerInterface $em,
        private DeleteLibraryItemCommandHandler $delete,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $now = new \DateTimeImmutable();

        do {
            /** @var list<AbstractLibraryItemEntity> $expired */
            $expired = $this->em->createQueryBuilder()
                ->select('li')
                ->from(AbstractLibraryItemEntity::class, 'li')
                ->where('li.expiresAt IS NOT NULL')
                ->andWhere('li.expiresAt < :now')
                ->setParameter('now', $now)
                ->setMaxResults(100)
                ->getQuery()
                ->getResult();

            foreach ($expired as $item) {
                $this->delete->handle(new DeleteLibraryItemCommand($item));
            }

            if ($expired !== []) {
                $this->em->flush();
            }
        } while (count($expired) === 100);
    }
}
