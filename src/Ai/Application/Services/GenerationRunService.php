<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\GenerationInProgressException;
use Ai\Domain\Exceptions\WorkspaceGenerationLimitException;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\UuidFactory;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Durable single-flight guard for conversation generations.
 *
 * The nullable, unique active_conversation_id column provides the database
 * invariant on both MySQL and SQLite without relying on process-local locks.
 */
final class GenerationRunService
{
    private const STALE_AFTER = '-5 minutes';

    /**
     * Concurrent chat generations one workspace may hold. Each one pins a
     * PHP worker for the whole stream, so a tenant must be bounded; ten is
     * the independence the durability test already guarantees to a team.
     */
    public const MAX_RUNNING_PER_WORKSPACE = 10;
    private const ABSOLUTE_LIMIT = '-1 hour';

    private UuidFactory $uuidFactory;

    public function __construct(
        private EntityManagerInterface $entityManager,
        ?UuidFactory $uuidFactory = null,
    ) {
        $this->uuidFactory = $uuidFactory ?? new UuidFactory();
    }

    public function start(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $idempotencyKey,
    ): GenerationRun {
        $connection = $this->entityManager->getConnection();
        $now = new DateTimeImmutable();
        $stale = $now->modify(self::STALE_AFTER)->format('Y-m-d H:i:s');
        $absolute = $now->modify(self::ABSOLUTE_LIMIT)->format('Y-m-d H:i:s');

        return $connection->transactional(function (Connection $connection) use (
            $conversation,
            $workspace,
            $user,
            $idempotencyKey,
            $now,
            $stale,
            $absolute,
        ): GenerationRun {
            $this->expireStaleRuns($connection, $stale, $absolute, $now);

            $existing = $connection->fetchAssociative(
                'SELECT id, status, message_id FROM conversation_generation_run'
                    . ' WHERE workspace_id = ? AND conversation_id = ?'
                    . ' AND idempotency_key = ?',
                [
                    $this->bytes((string) $workspace->getId()),
                    $this->bytes((string) $conversation->getId()),
                    $idempotencyKey,
                ],
                [
                    ParameterType::BINARY,
                    ParameterType::BINARY,
                    ParameterType::STRING,
                ]
            );

            if ($existing !== false) {
                $run = $this->hydrate($existing);
                if ($run->isTerminal()) {
                    return $run;
                }

                throw new GenerationInProgressException();
            }

            // Single-flight was per conversation only: one account could open
            // fifty conversations and hold fifty PHP workers. Credits bound
            // the cost, nothing bounded the sockets.
            $running = (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM conversation_generation_run'
                    . " WHERE workspace_id = ? AND status = 'running'",
                [$this->bytes((string) $workspace->getId())],
                [ParameterType::BINARY]
            );
            if ($running >= self::MAX_RUNNING_PER_WORKSPACE) {
                throw new WorkspaceGenerationLimitException(self::MAX_RUNNING_PER_WORKSPACE);
            }

            $runId = $this->uuidFactory->uuid7();
            try {
                $connection->insert('conversation_generation_run', [
                    'id' => $runId->getBytes(),
                    'conversation_id' => $this->bytes((string) $conversation->getId()),
                    'active_conversation_id' => $this->bytes((string) $conversation->getId()),
                    'workspace_id' => $this->bytes((string) $workspace->getId()),
                    'user_id' => $this->bytes((string) $user->getId()),
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'running',
                    'started_at' => $now->format('Y-m-d H:i:s'),
                    'heartbeat_at' => $now->format('Y-m-d H:i:s'),
                    'expires_at' => $now->modify('+1 hour')->format('Y-m-d H:i:s'),
                ], [
                    'id' => ParameterType::BINARY,
                    'conversation_id' => ParameterType::BINARY,
                    'active_conversation_id' => ParameterType::BINARY,
                    'workspace_id' => ParameterType::BINARY,
                    'user_id' => ParameterType::BINARY,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new GenerationInProgressException();
            }

            return new GenerationRun($runId->toString(), 'running');
        });
    }

    /** @return bool whether it goes on: false once the person stopped it */
    public function heartbeat(string $runId): bool
    {
        $connection = $this->entityManager->getConnection();
        $connection->update(
            'conversation_generation_run',
            ['heartbeat_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s')],
            ['id' => $this->bytes($runId), 'status' => 'running'],
            ['id' => ParameterType::BINARY]
        );

        return 'running' === $connection->fetchOne(
            'SELECT status FROM conversation_generation_run WHERE id = ?',
            [$this->bytes($runId)],
            [ParameterType::BINARY]
        );
    }

    /**
     * The person stops the answer being written there. Closing the page no longer does (25/12): the answer goes on
     * without its reader, so a stop has to be said. The next message may leave at once.
     */
    public function stop(string $conversationId): void
    {
        $this->entityManager->getConnection()->update(
            'conversation_generation_run',
            [
                'status' => 'cancelled',
                'active_conversation_id' => null,
                'finished_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
            ['conversation_id' => $this->bytes($conversationId), 'status' => 'running'],
            ['conversation_id' => ParameterType::BINARY]
        );
    }

    public function complete(string $runId, MessageEntity $message): void
    {
        $this->finish($runId, 'completed', $message);
    }

    public function fail(string $runId, ?string $messageId = null): void
    {
        $this->finish($runId, 'failed', $messageId);
    }

    public function cancel(string $runId, ?string $messageId = null): void
    {
        $this->finish($runId, 'cancelled', $messageId);
    }

    private function finish(
        string $runId,
        string $status,
        MessageEntity|string|null $message = null,
    ): void {
        $data = [
            'status' => $status,
            'active_conversation_id' => null,
            'finished_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];
        $types = ['id' => ParameterType::BINARY];

        if ($message !== null) {
            $messageId = $message instanceof MessageEntity
                ? (string) $message->getId()
                : $message;
            $data['message_id'] = $this->bytes($messageId);
            $types['message_id'] = ParameterType::BINARY;
        }

        $this->entityManager->getConnection()->update(
            'conversation_generation_run',
            $data,
            ['id' => $this->bytes($runId), 'status' => 'running'],
            $types
        );
    }

    private function expireStaleRuns(
        Connection $connection,
        string $stale,
        string $absolute,
        DateTimeImmutable $now,
    ): void {
        $connection->executeStatement(
            "UPDATE conversation_generation_run SET status = 'failed',"
                . ' active_conversation_id = NULL, finished_at = ?'
                . " WHERE status = 'running' AND (heartbeat_at < ? OR started_at < ?)",
            [$now->format('Y-m-d H:i:s'), $stale, $absolute]
        );
    }

    /** @param array<string,mixed> $row */
    private function hydrate(array $row): GenerationRun
    {
        $status = (string) $row['status'];
        if ($status === 'completed' && $row['message_id'] === null) {
            $status = 'failed';
        }

        return new GenerationRun(
            $this->uuid((string) $row['id']),
            $status,
            $row['message_id'] === null ? null : $this->uuid((string) $row['message_id'])
        );
    }

    private function bytes(string $uuid): string
    {
        return $this->uuidFactory->fromString($uuid)->getBytes();
    }

    private function uuid(string $bytes): string
    {
        return $this->uuidFactory->fromBytes($bytes)->toString();
    }
}
