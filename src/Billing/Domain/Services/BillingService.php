<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\Exceptions\UsageLimitException;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

class BillingService
{
    public function __construct(
        private UsageWindowService $usageWindow,
        private ByokCreditEligibility $byok,
        private EventDispatcherInterface $dispatcher,
        #[Inject('option.billing.usage_mode')]
        private string $usageMode = 'unpaced',
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $allowNegative = false,
        // Locks the workspace row around every change (C2-31). Absent only
        // in unit tests that work on entities never written to a database.
        private ?WorkspaceCreditLedger $ledger = null,
    ) {
    }

    public function assertCanConsume(
        WorkspaceEntity $workspace,
        ?Model $model = null,
    ): void {
        if (!$this->byok->willDeductCredits($workspace, $model)) {
            return;
        }

        if ($this->usageMode !== 'session') {
            $this->assertHasBillableCredits($workspace);
            return;
        }

        if ($this->usageWindow->isSessionCapReached($workspace)) {
            if ($this->hasAddonCredits($workspace)) {
                return;
            }

            throw new UsageLimitException();
        }

        $this->assertHasBillableCredits($workspace);
    }

    public function isBillable(
        WorkspaceEntity $workspace,
        ?Model $model = null,
    ): bool {
        return $this->byok->willDeductCredits($workspace, $model);
    }

    public function reserve(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        ?Model $model = null,
    ): void {
        if (!$this->byok->willDeductCredits($workspace, $model)) {
            return;
        }

        // The check and the allocation run on the same locked balance.
        $this->guarded($workspace, function () use ($workspace, $estimate): void {
            if (
                !$workspace->hasSufficientCredit($estimate)
                || !$this->hasSufficientSessionCredit($workspace, $estimate)
            ) {
                throw new InsufficientCreditsException();
            }

            $workspace->allocate($estimate);
        });
    }

    public function release(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        ?Model $model = null,
    ): void {
        if (!$this->byok->willDeductCredits($workspace, $model)) {
            return;
        }

        if ((float) $estimate->value <= 0) {
            return;
        }

        $this->guarded($workspace, static function () use ($workspace, $estimate): void {
            $workspace->unallocate($estimate);
        });
    }

    public function consume(
        WorkspaceEntity $workspace,
        CreditCount $cost,
        ?Model $model = null,
    ): void {
        if (!$this->byok->willDeductCredits($workspace, $model)) {
            return;
        }

        if (is_null($cost->value) || (float) $cost->value <= 0) {
            return;
        }

        $this->guarded($workspace, function () use ($workspace, $cost): void {
            $this->deduct($workspace, $cost);
        });

        $this->dispatcher->dispatch(new CreditUsageEvent($workspace, $cost));
    }

    /** Runs a change of the balance under the row lock when a ledger is set. */
    private function guarded(WorkspaceEntity $workspace, callable $mutation): void
    {
        if ($this->ledger === null) {
            $mutation();

            return;
        }

        $this->ledger->apply($workspace, $mutation);
    }

    private function deduct(WorkspaceEntity $workspace, CreditCount $cost): void
    {
        if ($this->usageMode !== 'session') {
            $workspace->deductCredit($cost, $this->allowNegative);

            return;
        }

        $this->usageWindow->ensureSessionForConsumption($workspace);

        $includedValue = $this->includedCreditAvailable($workspace);
        $costValue = (float) $cost->value;
        $includedCost = $includedValue === null
            ? $costValue
            : min($costValue, $includedValue);

        if ($includedCost > 0) {
            $included = new CreditCount($includedCost);
            $workspace->deductCredit($included, $this->allowNegative);
            $workspace->addUsageSessionCredits($included);
        }

        $addonCost = $costValue - $includedCost;
        if ($addonCost > 0) {
            $workspace->deductAddonCredit(
                new CreditCount($addonCost),
                $this->allowNegative
            );
        }
    }

    private function assertHasBillableCredits(WorkspaceEntity $workspace): void
    {
        $total = $workspace->getTotalCreditCount()->value;

        if ($total !== null && (float) $total <= 0) {
            throw new InsufficientCreditsException();
        }
    }

    private function hasAddonCredits(WorkspaceEntity $workspace): bool
    {
        $addon = $workspace->getCreditCount()->value;

        return $addon === null || (float) $addon > 0;
    }

    private function hasSufficientSessionCredit(
        WorkspaceEntity $workspace,
        CreditCount $estimate
    ): bool {
        if ($this->usageMode !== 'session' || $estimate->value === null) {
            return true;
        }

        $included = $this->includedCreditAvailable($workspace);
        $addon = $workspace->getCreditCount()->value;

        if ($included === null || $addon === null) {
            return true;
        }

        $available = $included
            + (float) $addon
            - (float) $workspace->getAllocatedCreditCount()->value;

        return $available >= (float) $estimate->value;
    }

    private function includedCreditAvailable(WorkspaceEntity $workspace): ?float
    {
        $remaining = $this->usageWindow->remainingCreditsForWorkspace($workspace);
        if ($remaining === null) {
            return null;
        }

        $subscriptionCredit = $workspace->getSubscription()?->getCredit()->value;
        if ($subscriptionCredit === null) {
            return $remaining;
        }

        return min($remaining, max(0.0, (float) $subscriptionCredit));
    }
}
