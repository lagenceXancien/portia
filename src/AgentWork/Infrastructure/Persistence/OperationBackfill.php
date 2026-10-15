<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Persistence;
use Doctrine\DBAL\Connection;
/** Infer old operation context only when its original fingerprint proves it. */
final class OperationBackfill
{
    public static function statements(Connection $db): iterable
    {
        if (!$db->createSchemaManager()->tablesExist(['agent_work_record'])) { return; }
        foreach ($db->fetchAllAssociative("SELECT * FROM agent_work_record WHERE kind = 'operation'") as $row) {
            $p = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (isset($p['intent_fingerprint'])) { continue; }
            $candidates = $db->fetchAllAssociative("SELECT * FROM agent_work_record WHERE kind = 'attempt' AND workspace_id = ? AND parent_id = ? ORDER BY created_at, id", [$row['workspace_id'], $row['parent_id']]);
            foreach ($candidates as $candidate) {
                $attempt = json_decode($candidate['payload'], true, 512, JSON_THROW_ON_ERROR);
                $connections = $attempt['configuration']['connections'] ?? [];
                $intent = [$p['name'] ?? '', $p['arguments'] ?? [], $connections];
                if (($p['fingerprint'] ?? '') !== MissionStore::fingerprint([...$intent, $p['context'] ?? []])) { continue; }
                $p['intent_fingerprint'] = MissionStore::fingerprint($intent); $p['attempt_id'] = $candidate['id'];
                break;
            }
            if (!isset($p['intent_fingerprint'])) { $p['legacy_context_unresolved'] = true; }
            yield ['UPDATE agent_work_record SET payload = ?, revision = revision + 1 WHERE id = ?', [MissionStore::json($p), $row['id']]];
        }
    }
}
