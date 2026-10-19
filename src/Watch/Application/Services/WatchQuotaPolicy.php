<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use Billing\Domain\ValueObjects\PlanConfig\WatchConfig;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class WatchQuotaPolicy
{
    public function __construct(
        private WatchRepositoryInterface $watches,
        private WatchQuotaTransactionInterface $transaction,
    ) {
    }

    public function assertCanCreate(WorkspaceEntity $workspace): void
    {
        $cap = $this->config($workspace)->activeWatchCap;
        if ($this->watches->countActiveByWorkspace($workspace) >= $cap) {
            throw new WatchQuotaExceededException('active_watch_cap', required: 1, remaining: 0);
        }
    }

    /**
     * The count and the creation callback share the same workspace lock.
     *
     * @template T
     * @param callable():T $create
     * @return T
     */
    public function withinActiveWatchSlot(WorkspaceEntity $workspace, callable $create): mixed
    {
        return $this->transaction->forWorkspace($workspace, function () use ($workspace, $create): mixed {
            $this->assertCanCreate($workspace);
            return $create();
        });
    }

    public function maxSourcesPerRun(WatchEntity $watch): int
    {
        return $this->config($watch->getWorkspace())->maxSourcesPerRun;
    }

    public function monthlyProviderCreditCap(WorkspaceEntity $workspace): ?int
    {
        return $this->config($workspace)->monthlyCreditCap;
    }

    public function periodStart(DateTimeImmutable $timestamp): DateTimeImmutable
    {
        return $timestamp->setTimezone(new DateTimeZone('UTC'))->modify('first day of this month midnight');
    }

    private function config(WorkspaceEntity $workspace): WatchConfig
    {
        return $workspace->getSubscription()?->getPlan()->getConfig()->watch
            ?? new WatchConfig();
    }
}
