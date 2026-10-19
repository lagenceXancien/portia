<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes sign-ins that were started and never finished.
 *
 * A sign-in keeps its state -- with the encrypted PKCE verifier -- only
 * until the user comes back from the authorization server. One who closes
 * the tab never does, and the row would stay for good. Once expired it can
 * no longer be completed anyway.
 */
class PruneOAuthStates
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {}

    public function __invoke(CronEvent $event): void
    {
        $this->em->createQuery(
            'DELETE FROM Mcp\Domain\Entities\OAuthStateEntity s
             WHERE s.expiresAt < :now'
        )
            ->setParameter('now', new DateTimeImmutable())
            ->execute();
    }
}
