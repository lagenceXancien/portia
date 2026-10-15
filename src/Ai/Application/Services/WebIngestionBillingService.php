<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Billing\Domain\Services\CreditReservationHandle;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use LogicException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One billing boundary for every provider and embedding call made by Web
 * ingestion.
 */
final class WebIngestionBillingService
{
    public const EXPIRY_SETTLE_ESTIMATE = 'settle_estimate';

    private bool $chargeForDataUnits;

    public function __construct(
        private WebResearchProviderInterface $provider,
        private CostCalculator $calculator,
        private ?CreditReservationService $reservations = null,
        #[Inject('option.billing.charge_for_data_units')]
        mixed $chargeForDataUnits = null,
    ) {
        $this->chargeForDataUnits = $chargeForDataUnits === null
            || (bool) $chargeForDataUnits;
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function estimateProviderCost(
        WorkspaceEntity $workspace,
        string $operation,
        array $payload,
        Model $model,
    ): CreditCount {
        $estimate = $this->provider->estimateMaximumCredits(
            $operation,
            $payload,
        );
        if ($estimate < 1) {
            if (!$this->isBillable($workspace, $model)) {
                return new CreditCount(0);
            }
            throw new WebResearchRequestException(
                'Web research provider cannot provide a billable cost bound.'
            );
        }

        return $this->calculate($estimate, $model);
    }

    public function estimateEmbeddingCost(
        string $content,
        Model $model,
    ): CreditCount {
        // One Unicode character is a conservative upper bound for one
        // tokenizer unit, including every chunk created from this content.
        return $this->calculate(max(1, mb_strlen($content)), $model);
    }

    public function calculate(float|int $amount, Model $model): CreditCount
    {
        return $this->calculator->calculate($amount, $model);
    }

    public function reserve(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        Model $model,
        string $operation,
        string $correlationId,
        string $expiryPolicy = CreditReservationService::EXPIRY_RELEASE,
        ?string $requestFingerprint = null,
    ): ?CreditReservationHandle {
        $reservations = $this->reservationService();
        $billable = $this->chargeForDataUnits
            && $reservations->isBillable($workspace, $model);
        if (
            $billable
            && !$this->isPositiveFinite($estimate)
        ) {
            throw new WebResearchRequestException(
                'Web billing is not configured for this operation.',
            );
        }

        if (!$billable) {
            return $reservations->reserveLedgerHandle(
                $workspace,
                $model,
                $operation,
                $correlationId,
                $expiryPolicy,
                requestFingerprint: $requestFingerprint,
            );
        }

        return $reservations->reserveHandle(
            $workspace,
            $estimate,
            $model,
            $operation,
            $correlationId,
            $expiryPolicy,
            requestFingerprint: $requestFingerprint,
        );
    }

    public function settle(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
        CreditCount $actual,
        Model $model,
    ): void {
        if ($reservation === null && !$this->chargeForDataUnits) {
            return;
        }

        $reservations = $this->reservationService();
        $settledActual = $this->chargeForDataUnits
            && $reservations->isBillable($workspace, $model)
                ? $actual
                : new CreditCount(0);
        $reservations->settle(
            $reservation,
            $workspace,
            $settledActual,
            $model,
        );
    }

    public function release(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): void {
        if ($reservation === null) {
            return;
        }

        $this->reservationService()->release(
            $reservation,
            $workspace,
        );
    }

    public function isBillable(WorkspaceEntity $workspace, Model $model): bool
    {
        if (!$this->chargeForDataUnits) {
            return false;
        }

        return $this->reservationService()->isBillable($workspace, $model);
    }

    public function claimProviderCall(
        string|CreditReservationHandle|null $reservation,
        WorkspaceEntity $workspace,
    ): void {
        if ($reservation === null) {
            return;
        }

        if (
            !$this->reservationService()->claimProviderCall(
                $reservation,
                $workspace,
            )
        ) {
            throw new WebIngestionProviderCallClaimedException(
                'This Web operation has already been claimed.',
            );
        }
    }

    public function isCompletedReplay(
        ?CreditReservationHandle $reservation,
    ): bool {
        return $reservation?->isReplay() === true
            && $reservation->status === 'settled';
    }

    private function reservationService(): CreditReservationService
    {
        return $this->reservations ?? throw new LogicException(
            'Credit reservations are required for billable Web ingestion.'
        );
    }

    private function isPositiveFinite(CreditCount $estimate): bool
    {
        if ($estimate->value === null) {
            return false;
        }

        $value = (float) $estimate->value;

        return is_finite($value) && $value > 0;
    }
}
