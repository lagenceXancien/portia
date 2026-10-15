<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Persistence;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
/** Produces SQL so Doctrine dry runs never mutate state. */
final class AttemptBackfill
{
    public static function statements(Connection $db): iterable
    {
        if (!$db->createSchemaManager()->tablesExist(['agent_work_record'])) { return; }
        foreach ($db->fetchAllAssociative("SELECT * FROM agent_work_record WHERE kind = 'mission'") as $mission) {
            $p = json_decode($mission['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (empty($p['attempt_id'])) {
                $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'avatawork:attempt:' . $mission['id'])->toString();
                $attemptPayload = ['number' => 1, 'session_id' => $p['session_id'] ?? null, 'configuration' => $p['configuration'], 'sources' => $p['sources'], 'provider_credits' => $p['current_provider_credits'] ?? null];
                yield ['INSERT INTO agent_work_record (id, workspace_id, owner_id, kind, parent_id, dedup_key, status, revision, payload, created_at, updated_at, next_at, lease_until) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, 0, 0)',
                    [$id, $mission['workspace_id'], $mission['owner_id'], 'attempt', $mission['id'], hash('sha256', $mission['id'] . ':first'), $mission['status'], MissionStore::json($attemptPayload), $mission['created_at'], $mission['updated_at']]];
                $p['attempt_id'] = $id; $p['attempt_number'] = 1;
                $p['financial_status'] = ($p['charged_credits'] ?? null) !== null ? 'settled' : 'reserved'; $p['cleanup_status'] = 'retained';
                yield ['UPDATE agent_work_record SET payload = ?, revision = revision + 1 WHERE id = ?', [MissionStore::json($p), $mission['id']]];
            }
        }
    }
}
