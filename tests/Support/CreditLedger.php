<?php

declare(strict_types=1);

namespace Tests\Support;

use AgentWork\Application\{MissionBilling, MissionBillingInterface};
use AgentWork\Domain\MissionException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The credits set aside for the works, by the rules of CreditReservationService and MissionBilling: one reservation
 * for each key, none held any longer once it is paid, and paid once.
 *
 * ponytail: what is set aside is not taken off the workspace's balance; a test on two works that share it needs it.
 */
final class CreditLedger implements MissionBillingInterface
{
    /** @var array<string,array{key:string,amount:float,paid:?float}> by reservation */
    public array $rows = [];
    /** @var list<array{0:string,1:float}> what each work cost when it ended */
    public array $charged = [];

    public function reserve(WorkspaceEntity $workspace, array $mission, string $key, float $amount): string
    {
        if (!is_finite($amount) || $amount <= 0) {
            throw new MissionException('positive_credit_cap_required', 422);
        }
        $id = 'reservation:' . $mission['id'] . ':' . $key;
        $this->rows[$id] ??= ['key' => $key, 'amount' => $amount, 'paid' => null];
        if ($this->rows[$id]['amount'] !== $amount) {
            throw new \InvalidArgumentException('Reservation idempotency fingerprint mismatch.');
        }

        return $id;
    }

    public function extend(WorkspaceEntity $workspace, array $mission, string $key, float $amount): ?array
    {
        $amount = min($amount, MissionBilling::available($workspace) ?? $amount);

        return $amount < 0.0001
            ? null : ['id' => $this->reserve($workspace, $mission, $key, $amount), 'amount' => $amount];
    }

    public function maintain(WorkspaceEntity $workspace, array $mission): void
    {
        foreach ($mission['payload']['charged_credits'] === null ? $mission['payload']['reservations'] : [] as $held) {
            if ($this->rows[$held['id']]['paid'] !== null) {
                throw new MissionException('reservation_requires_reconciliation');
            }
        }
    }

    public function settle(WorkspaceEntity $workspace, array $mission, float $actual): float
    {
        $this->charged[] = [$mission['id'], round($actual, 2)];
        $paid = (float) ($mission['payload']['charged_base'] ?? 0);
        $left = max(0, min(max(0, $actual), (float) $mission['payload']['credit_cap']) - $paid);
        foreach (array_column($mission['payload']['reservations'], 'amount', 'id') as $id => $amount) {
            $this->rows[$id]['paid'] ??= min($left, (float) $amount);
            $paid += $this->rows[$id]['paid'];
            $left = max(0, $left - $this->rows[$id]['paid']);
        }

        return $paid;
    }
}
