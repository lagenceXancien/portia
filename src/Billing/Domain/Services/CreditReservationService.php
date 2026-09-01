<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Ramsey\Uuid\Uuid;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Tracks credit allocation and settlement as one durable, idempotent unit. */
final class CreditReservationService
{
    public function __construct(
        private EntityManagerInterface $em,
        private BillingService $billing,
    ) {
    }

    public function reserve(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        Model $model,
        string $operation,
        string $correlationId,
    ): ?string {
        if ($estimate->value === null || (float) $estimate->value <= 0) {
            return null;
        }

        if (!$this->billing->isBillable($workspace, $model)) {
            return null;
        }

        $id = Uuid::uuid7();
        $now = new DateTimeImmutable();
        $connection = $this->em->getConnection();

        $connection->transactional(function (Connection $connection) use (
            $workspace,
            $estimate,
            $model,
            $operation,
            $correlationId,
            $id,
            $now,
        ): void {
            $this->em->lock($workspace, LockMode::PESSIMISTIC_WRITE);
            $this->billing->reserve($workspace, $estimate, $model);
            $this->em->flush();

            $connection->insert('credit_reservation', [
                'id' => $id->getBytes(),
                'workspace_id' => $this->bytes((string) $workspace->getId()),
                'correlation_id' => $correlationId,
                'operation' => $operation,
                'model' => $model->value,
                'estimated_credit_count' => $estimate->value,
                'status' => 'reserved',
                'created_at' => $now->format('Y-m-d H:i:s'),
                'expires_at' => $now->modify('+1 hour')->format('Y-m-d H:i:s'),
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
            ]);
        });

        return $id->toString();
    }

    public function settle(
        ?string $reservationId,
        WorkspaceEntity $workspace,
        CreditCount $actual,
        Model $model,
    ): void {
        if ($reservationId === null) {
            $this->billing->consume($workspace, $actual, $model);
            return;
        }

        $this->transition($reservationId, $workspace, 'settled', function (array $row) use (
            $workspace,
            $actual,
            $model,
        ): void {
            $this->billing->release(
                $workspace,
                new CreditCount((float) $row['estimated_credit_count']),
                new Model((string) $row['model'])
            );
            $this->billing->consume($workspace, $actual, $model);
        }, $actual);
    }

    public function release(?string $reservationId, WorkspaceEntity $workspace): void
    {
        if ($reservationId === null) {
            return;
        }

        $this->transition($reservationId, $workspace, 'released', function (array $row) use (
            $workspace,
        ): void {
            $this->billing->release(
                $workspace,
                new CreditCount((float) $row['estimated_credit_count']),
                new Model((string) $row['model'])
            );
        });
    }

    /**
     * @param callable(array<string,mixed>):void $mutate
     */
    private function transition(
        string $reservationId,
        WorkspaceEntity $workspace,
        string $status,
        callable $mutate,
        ?CreditCount $actual = null,
    ): void {
        $connection = $this->em->getConnection();
        $connection->transactional(function (Connection $connection) use (
            $reservationId,
            $workspace,
            $status,
            $mutate,
            $actual,
        ): void {
            $id = $this->bytes($reservationId);
            $workspaceId = $this->bytes((string) $workspace->getId());
            $claimed = $connection->executeStatement(
                "UPDATE credit_reservation SET status = 'settling'"
                    . " WHERE id = ? AND workspace_id = ? AND status = 'reserved'",
                [$id, $workspaceId],
                [ParameterType::BINARY, ParameterType::BINARY]
            );

            if ($claimed !== 1) {
                return;
            }

            $row = $connection->fetchAssociative(
                'SELECT estimated_credit_count, model FROM credit_reservation'
                    . ' WHERE id = ? AND workspace_id = ?',
                [$id, $workspaceId],
                [ParameterType::BINARY, ParameterType::BINARY]
            );
            if ($row === false) {
                return;
            }

            $this->em->lock($workspace, LockMode::PESSIMISTIC_WRITE);
            $mutate($row);
            $this->em->flush();

            $connection->update('credit_reservation', [
                'status' => $status,
                'actual_credit_count' => $actual?->value,
                'settled_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ], ['id' => $id], ['id' => ParameterType::BINARY]);
        });
    }

    private function bytes(string $uuid): string
    {
        return Uuid::fromString($uuid)->getBytes();
    }
}
