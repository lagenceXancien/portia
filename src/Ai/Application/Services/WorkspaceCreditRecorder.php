<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WorkspaceCreditRecorder
{
    public function __construct(
        private EventDispatcherInterface $events,
        #[Inject('option.billing.negative_balance_enabled')]
        private ?bool $negativeBalance = null,
    ) {
    }

    public function record(WorkspaceEntity $workspace, CreditCount $cost): void
    {
        $workspace->deductCredit($cost, $this->negativeBalance ?? false);
        $this->events->dispatch(new CreditUsageEvent($workspace, $cost));
    }
}
