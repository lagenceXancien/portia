<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Billing\Domain\Services\CreditReservationHandle;
use Billing\Domain\ValueObjects\CreditCount;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Billing/replay boundary for a complete multi-map preview operation.
 */
final class WebIngestionPreviewReservationService
{
    public function __construct(
        private WebIngestionBillingService $billing,
        private WebIngestionOperationService $operations,
    ) {
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<null|string> $queries
     * @param array<string,mixed> $options
     */
    public function reserve(
        ?WorkspaceEntity $workspace,
        array $payload,
        array $queries,
        array $options,
    ): ?CreditReservationHandle {
        if ($workspace === null) {
            return null;
        }

        $model = $this->model();
        $estimatedCredits = 0.0;
        foreach ($queries as $term) {
            $estimate = $this->billing->estimateProviderCost(
                $workspace,
                'map',
                $term === null
                    ? $payload
                    : [...$payload, 'search' => $term],
                $model,
            );
            $estimatedCredits += (float) $estimate->value;
        }

        return $this->billing->reserve(
            $workspace,
            new CreditCount($estimatedCredits),
            $model,
            'web_preview',
            $this->operations->correlationId(
                $options['idempotency_key'] ?? null,
            ),
            requestFingerprint: $this->operations->fingerprint([
                'operation' => 'map',
                'payload' => $payload,
                'queries' => $queries,
                'estimated_credits' => $estimatedCredits,
            ]),
        );
    }

    /**
     * @return null|array<string,mixed>
     */
    public function replay(
        ?CreditReservationHandle $reservation,
        ?WorkspaceEntity $workspace,
    ): ?array {
        if ($workspace === null) {
            return null;
        }

        $stored = $this->operations->result($reservation, $workspace);
        $preview = $stored['preview'] ?? null;
        if (is_array($preview)) {
            if ($reservation?->isTerminal() === false) {
                $this->settle(
                    $reservation,
                    $workspace,
                    (int) ($preview['credits_used'] ?? 0),
                );
            }

            return $preview;
        }
        if ($reservation?->isTerminal() === true) {
            throw new WebResearchRequestException(
                'The completed Web preview result is unavailable.',
            );
        }

        return null;
    }

    public function claim(
        ?CreditReservationHandle $reservation,
        ?WorkspaceEntity $workspace,
    ): void {
        if ($workspace !== null) {
            $this->billing->claimProviderCall($reservation, $workspace);
        }
    }

    public function chargedValue(
        ?WorkspaceEntity $workspace,
        int $credits,
    ): float|int|string|null {
        if ($workspace === null) {
            return 0;
        }

        $model = $this->model();
        $actual = $this->billing->calculate($credits, $model);

        return $this->billing->isBillable($workspace, $model)
            ? $actual->value
            : 0;
    }

    /**
     * @param array<string,mixed> $preview
     */
    public function complete(
        ?CreditReservationHandle $reservation,
        ?WorkspaceEntity $workspace,
        array $preview,
        int $actualCredits,
    ): void {
        if ($workspace === null) {
            return;
        }

        $actual = $this->billing->calculate(
            $actualCredits,
            $this->model(),
        );
        try {
            $this->operations->store(
                $reservation,
                $workspace,
                ['preview' => $preview],
            );
        } catch (Throwable $error) {
            $this->settleCost($reservation, $workspace, $actual);
            throw $error;
        }
        $this->settleCost($reservation, $workspace, $actual);
    }

    public function release(
        ?CreditReservationHandle $reservation,
        ?WorkspaceEntity $workspace,
    ): void {
        if ($workspace !== null) {
            $this->billing->release($reservation, $workspace);
        }
    }

    private function settle(
        ?CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
        int $credits,
    ): void {
        $this->settleCost(
            $reservation,
            $workspace,
            $this->billing->calculate($credits, $this->model()),
        );
    }

    private function settleCost(
        ?CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
        CreditCount $actual,
    ): void {
        $this->billing->settle(
            $reservation,
            $workspace,
            $actual,
            $this->model(),
        );
    }

    private function model(): Model
    {
        return new Model('web_research');
    }
}
