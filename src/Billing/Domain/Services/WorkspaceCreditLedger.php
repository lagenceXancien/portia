<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The one place where the credits of a workspace change (C2-31).
 *
 * Two requests that debit the same workspace at the same time used to read
 * the same balance and write back two different results: the second write
 * won and one debit was lost. Every change now runs inside a transaction
 * that locks the workspace row (SELECT ... FOR UPDATE), reads the balances
 * again, applies the change and writes it, so changes queue up and the
 * balance is exact. The subscription that pays first is locked and reread
 * with it.
 *
 * A workspace that is not in the database yet, as in unit tests, has
 * nothing to lock: the change is applied directly.
 */
final class WorkspaceCreditLedger
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Runs $mutation on the workspace under the row lock. The mutation reads
     * the balance it needs from the entity, which has just been reread.
     */
    public function apply(WorkspaceEntity $workspace, callable $mutation): void
    {
        if (!$this->isStored($workspace)) {
            $mutation();

            return;
        }

        if (!$this->entityManager->isOpen()) {
            throw new LogicException('The credits cannot change: the entity manager is closed.');
        }

        $this->entityManager->wrapInTransaction(function () use ($workspace, $mutation): void {
            // Pending changes of the request are written first, so that the
            // balances read below are the latest.
            $this->entityManager->flush();
            $this->lockAndReread($workspace);
            $mutation();
            $this->entityManager->flush();
        });
    }

    public function credit(WorkspaceEntity $workspace, CreditCount $count): void
    {
        $this->apply($workspace, static function () use ($workspace, $count): void {
            $workspace->addCredits($count);
        });
    }

    private function lockAndReread(WorkspaceEntity $workspace): void
    {
        $this->entityManager->lock($workspace, LockMode::PESSIMISTIC_WRITE);
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT credit_count, allocated_credit_count, usage_session_credit_count, usage_session_resets_at'
            . ' FROM workspace WHERE id = ?',
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        if ($row === false) {
            throw new LogicException('The workspace row is gone.');
        }

        $workspace->reloadCredits(
            $this->count($row['credit_count']),
            $this->count($row['allocated_credit_count']),
            $this->count($row['usage_session_credit_count']),
            $row['usage_session_resets_at'] === null
                ? null
                : new DateTimeImmutable((string) $row['usage_session_resets_at'], new DateTimeZone('UTC')),
        );

        $subscription = $workspace->getSubscription();
        if ($subscription instanceof SubscriptionEntity && $this->isStored($subscription)) {
            $this->entityManager->lock($subscription, LockMode::PESSIMISTIC_WRITE);
            $usage = $this->entityManager->getConnection()->fetchOne(
                'SELECT usage_count FROM subscription WHERE id = ?',
                [$subscription->getId()->getValue()->getBytes()],
                [ParameterType::BINARY],
            );
            $subscription->reloadUsageCount($this->count($usage));
        }
    }

    private function count(mixed $value): CreditCount
    {
        return new CreditCount($value === null ? null : (float) $value);
    }

    private function isStored(object $entity): bool
    {
        return $this->entityManager->contains($entity)
            && !$this->entityManager->getUnitOfWork()->isScheduledForInsert($entity);
    }
}
