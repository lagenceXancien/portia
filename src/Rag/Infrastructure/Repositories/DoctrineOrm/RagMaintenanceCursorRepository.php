<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

/** Small non-secret scheduling cursors; no new schema or customer content. */
final readonly class RagMaintenanceCursorRepository implements RagMaintenanceCursorRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em) {}

    public function after(string $queue): ?Id
    {
        $key = $this->key($queue);
        $db = $this->em->getConnection();
        $value = $db->fetchOne('SELECT value FROM ' . $db->quoteIdentifier('option') . ' WHERE ' . $db->quoteIdentifier('key') . ' = ?', [$key]);
        if (!is_string($value) || $value === '') { return null; }
        try { return new Id($value); } catch (\Throwable) { return null; }
    }

    public function advance(string $queue, ?Id $id): void
    {
        $key = $this->key($queue);
        $db = $this->em->getConnection();
        $table = $db->quoteIdentifier('option');
        $keyColumn = $db->quoteIdentifier('key');
        $sql = 'INSERT INTO ' . $table . ' (id, ' . $keyColumn . ', value, created_at, updated_at) VALUES (?, ?, ?, ?, ?)';
        $sql .= $db->getDatabasePlatform() instanceof SQLitePlatform
            ? ' ON CONFLICT (' . $keyColumn . ') DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
            : ' ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)';
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $db->executeStatement($sql, [(new Id())->getValue()->getBytes(), $key, $id === null ? '' : (string) $id, $now, $now], [ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING]);
    }

    private function key(string $queue): string
    {
        if (!in_array($queue, ['sharepoint_access', 'rag_reconcile'], true)) {
            throw new \InvalidArgumentException('Unknown RAG maintenance queue.');
        }
        return 'rag_maintenance_' . $queue;
    }
}
