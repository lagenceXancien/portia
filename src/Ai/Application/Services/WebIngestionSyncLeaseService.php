<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\WebIngestionJobEntity;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final class WebIngestionSyncLeaseService
{
    public function __construct(
        private ?EntityManagerInterface $entityManager = null,
    ) {
    }

    public function acquire(WebIngestionJobEntity $job): ?string
    {
        $token = bin2hex(random_bytes(16));
        $now = new DateTimeImmutable();
        if ($this->entityManager === null) {
            return $job->acquireSyncLease($token, $now) ? $token : null;
        }

        $expiresAt = $now->modify('+120 seconds');
        $claimed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE web_ingestion_job'
                . ' SET sync_lease_token = ?, sync_lease_expires_at = ?'
                . ' WHERE id = ?'
                . ' AND (sync_lease_expires_at IS NULL OR sync_lease_expires_at <= ?)',
            [
                $token,
                $expiresAt->format('Y-m-d H:i:s'),
                Uuid::fromString((string) $job->getId())->getBytes(),
                $now->format('Y-m-d H:i:s'),
            ],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
            ]
        );
        if ($claimed !== 1) {
            return null;
        }
        $this->entityManager->refresh($job);

        return $token;
    }

    public function release(WebIngestionJobEntity $job, string $token): void
    {
        if ($this->entityManager !== null) {
            $this->entityManager->getConnection()->executeStatement(
                'UPDATE web_ingestion_job'
                    . ' SET sync_lease_token = NULL, sync_lease_expires_at = NULL'
                    . ' WHERE id = ? AND sync_lease_token = ?',
                [
                    Uuid::fromString((string) $job->getId())->getBytes(),
                    $token,
                ],
                [ParameterType::BINARY, ParameterType::STRING]
            );
        }

        if ($this->entityManager === null) {
            $job->releaseSyncLease($token);
        }
    }

    public function renew(
        WebIngestionJobEntity $job,
        string $token,
    ): bool {
        $now = new DateTimeImmutable();
        if ($this->entityManager === null) {
            return $job->renewSyncLease($token, $now);
        }

        $expiresAt = $now->modify('+120 seconds');
        $renewed = $this->entityManager
            ->getConnection()
            ->executeStatement(
                'UPDATE web_ingestion_job'
                    . ' SET sync_lease_expires_at = ?'
                    . ' WHERE id = ? AND sync_lease_token = ?',
                [
                    $expiresAt->format('Y-m-d H:i:s'),
                    Uuid::fromString((string) $job->getId())->getBytes(),
                    $token,
                ],
                [
                    ParameterType::STRING,
                    ParameterType::BINARY,
                    ParameterType::STRING,
                ],
            );
        if ($renewed !== 1) {
            return false;
        }

        return true;
    }

    /**
     * Publishes job state only while the caller still owns the lease. The
     * conditional UPDATE is the fencing token; refreshing afterwards prevents
     * a later broad ORM flush from replaying stale metadata or lease columns.
     *
     * @param array<string,mixed> $metadata
     */
    public function publish(
        WebIngestionJobEntity $job,
        string $token,
        string $status,
        int $creditsUsed,
        array $metadata,
    ): bool {
        if ($this->entityManager === null) {
            if ($job->getSyncLeaseToken() !== $token) {
                return false;
            }
            $job->applySynchronizationState(
                $status,
                $creditsUsed,
                $metadata,
            );

            return true;
        }

        $mergedMetadata = [
            ...$job->getMetadata(),
            ...$metadata,
        ];
        $published = $this->entityManager
            ->getConnection()
            ->executeStatement(
                'UPDATE web_ingestion_job'
                    . ' SET status = ?, credits_used = ?, metadata = ?,'
                    . ' updated_at = ?'
                    . ' WHERE id = ? AND sync_lease_token = ?',
                [
                    $status,
                    max(0, $creditsUsed),
                    json_encode(
                        $mergedMetadata,
                        JSON_THROW_ON_ERROR
                            | JSON_UNESCAPED_SLASHES
                            | JSON_UNESCAPED_UNICODE,
                    ),
                    (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                    Uuid::fromString((string) $job->getId())->getBytes(),
                    $token,
                ],
                [
                    ParameterType::STRING,
                    ParameterType::INTEGER,
                    ParameterType::STRING,
                    ParameterType::STRING,
                    ParameterType::BINARY,
                    ParameterType::STRING,
                ],
            );
        if ($published !== 1) {
            return false;
        }

        $this->entityManager->refresh($job);

        return true;
    }

    /**
     * Persists a recovered idempotent launch before lease acquisition refreshes
     * the managed entity.
     */
    public function persistRecoveredLaunch(
        WebIngestionJobEntity $job,
        string $token,
    ): void {
        if ($this->entityManager === null) {
            if ($job->getSyncLeaseToken() !== $token) {
                throw new WebIngestionLeaseLostException(
                    'Web ingestion synchronization lease was lost.',
                );
            }
            return;
        }

        $persisted = $this->entityManager->getConnection()->executeStatement(
            'UPDATE web_ingestion_job'
                . ' SET status = ?, provider_job_id = ?, credits_used = ?,'
                . ' metadata = ?, updated_at = ?'
                . " WHERE id = ? AND status = 'launching'"
                . ' AND sync_lease_token = ?',
            [
                $job->getStatus(),
                $job->getProviderJobId(),
                $job->getCreditsUsed(),
                json_encode(
                    $job->getMetadata(),
                    JSON_THROW_ON_ERROR
                        | JSON_UNESCAPED_SLASHES
                        | JSON_UNESCAPED_UNICODE,
                ),
                (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                Uuid::fromString((string) $job->getId())->getBytes(),
                $token,
            ],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
            ],
        );
        if ($persisted !== 1) {
            // completeLaunch() already mutated the managed entity. Discard
            // that stale state before any later broad ORM flush can publish it
            // without the fencing predicate.
            $this->entityManager->refresh($job);
            throw new WebIngestionLeaseLostException(
                'Web ingestion synchronization lease was lost.',
            );
        }
        $this->entityManager->refresh($job);
    }
}
