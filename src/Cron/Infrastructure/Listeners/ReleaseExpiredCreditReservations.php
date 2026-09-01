<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final class ReleaseExpiredCreditReservations
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $connection = $this->em->getConnection();
        $schema = $connection->createSchemaManager();
        if (!$schema->tablesExist(['credit_reservation'])) {
            return;
        }

        $now = new DateTimeImmutable();
        if ($schema->tablesExist(['conversation_generation_run'])) {
            $staleRuns = $connection->fetchFirstColumn(
                "SELECT id FROM conversation_generation_run WHERE status = 'running'"
                    . ' AND (heartbeat_at < ? OR started_at < ?)',
                [
                    $now->modify('-5 minutes')->format('Y-m-d H:i:s'),
                    $now->modify('-1 hour')->format('Y-m-d H:i:s'),
                ]
            );
            foreach ($staleRuns as $runId) {
                $connection->executeStatement(
                    "UPDATE credit_reservation SET expires_at = ?"
                        . " WHERE correlation_id = ? AND status = 'reserved'",
                    [
                        $now->modify('-1 second')->format('Y-m-d H:i:s'),
                        Uuid::fromBytes((string) $runId)->toString(),
                    ]
                );
            }
            $connection->executeStatement(
                "UPDATE conversation_generation_run SET status = 'failed',"
                    . ' active_conversation_id = NULL, finished_at = ?'
                    . " WHERE status = 'running' AND (heartbeat_at < ? OR started_at < ?)",
                [
                    $now->format('Y-m-d H:i:s'),
                    $now->modify('-5 minutes')->format('Y-m-d H:i:s'),
                    $now->modify('-1 hour')->format('Y-m-d H:i:s'),
                ]
            );
            $connection->executeStatement(
                "DELETE FROM conversation_generation_run WHERE status <> 'running'"
                    . ' AND finished_at < ?',
                [$now->modify('-24 hours')->format('Y-m-d H:i:s')]
            );
        }

        $rows = $connection->fetchAllAssociative(
            'SELECT id, workspace_id, estimated_credit_count FROM credit_reservation'
                . " WHERE status = 'reserved' AND expires_at <= ?",
            [$now->format('Y-m-d H:i:s')]
        );

        foreach ($rows as $row) {
            $reservationId = $this->binary($row['id']);
            $workspaceId = $this->binary($row['workspace_id']);
            $connection->transactional(function (Connection $connection) use (
                $row,
                $reservationId,
                $workspaceId,
            ): void {
                $claimed = $connection->executeStatement(
                    "UPDATE credit_reservation SET status = 'settling'"
                        . " WHERE id = ? AND status = 'reserved'",
                    [$reservationId],
                    [ParameterType::BINARY]
                );
                if ($claimed !== 1) {
                    return;
                }

                $platform = strtolower($connection->getDatabasePlatform()::class);
                $clamp = str_contains($platform, 'sqlite') ? 'MAX' : 'GREATEST';
                $connection->executeStatement(
                    "UPDATE workspace SET allocated_credit_count = {$clamp}(0,"
                        . ' COALESCE(allocated_credit_count, 0) - ?) WHERE id = ?',
                    [$row['estimated_credit_count'], $workspaceId],
                    [ParameterType::STRING, ParameterType::BINARY]
                );
                $connection->update('credit_reservation', [
                    'status' => 'released',
                    'settled_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                ], ['id' => $reservationId], ['id' => ParameterType::BINARY]);
            });
        }
    }

    private function binary(mixed $value): string
    {
        if (is_resource($value)) {
            $contents = stream_get_contents($value);
            return $contents === false ? '' : $contents;
        }

        return (string) $value;
    }
}
