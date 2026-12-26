<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use AgentWork\Infrastructure\OtlpGauges;

/** Aggregate operational measures; no prompts, identities, file names or secrets. */
final class MissionObservability
{
    public function __construct(private Connection $db, private MissionStore $store, private RuntimeProfile $profile, private OtlpGauges $telemetry) {}
    private function withoutRun(): int
    {
        $live = "'" . implode("','", MissionService::LIVE) . "'";

        return (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM agent_work_record m WHERE m.kind = 'mission' AND m.status IN ($live)
                AND NOT EXISTS (SELECT 1 FROM agent_work_record r
                    WHERE r.kind = 'run' AND r.parent_id = m.id AND r.status = 'active')",
        );
    }

    public function sample(): array
    {
        $measurements = [];
        foreach ($this->db->fetchAllAssociative("SELECT kind, status, COUNT(*) AS total FROM agent_work_record WHERE kind IN ('run','attempt','operation','artifact','provider_file','input_upload','cleanup','privacy_document_delete','retention','accounting_retention','notification','vault','vault_operation','vault_reconciliation','credit_correction') GROUP BY kind, status") as $row) {
            $measurements[] = ['name' => 'records', 'value' => (int) $row['total'], 'attributes' => ['category' => $row['kind'], 'status' => $row['status']]];
        }
        $oldest = $this->db->fetchOne("SELECT MIN(CASE WHEN next_at = 0 THEN created_at ELSE next_at END) FROM agent_work_record WHERE kind = 'run' AND status = 'active'");
        $measurements[] = ['name' => 'oldest_due_run_seconds', 'value' => $oldest === null || $oldest === false ? 0 : max(0, time() - (int) $oldest)];
        $measurements[] = ['name' => 'sessions_without_run', 'value' => $this->withoutRun()];
        $measurements[] = ['name' => 'costs_pending_reconciliation', 'value' => (int) $this->db->fetchOne("SELECT COUNT(*) FROM agent_work_record WHERE kind IN ('mission','accounting') AND (status = 'reconciliation' OR payload LIKE '%\"financial_status\":\"reconciliation\"%')")];
        // Appels de fonction refusés par le fournisseur avant d'atteindre Avatawork.
        $measurements[] = ['name' => 'missions_with_provider_tool_failures', 'value' => (int) $this->db->fetchOne("SELECT COUNT(*) FROM agent_work_record WHERE kind = 'mission' AND payload LIKE '%\"provider_tool_failures\":%'")];
        // Les premières étapes du fournisseur sont le premier signal concret après la passation du chat.
        // Les mesures restent agrégées : aucun message, nom de fichier ou identifiant n'est exporté.
        $firstItem = $this->db->fetchOne("SELECT AVG(first_item_at - mission_created_at) FROM (
            SELECT m.created_at AS mission_created_at, MIN(i.created_at) AS first_item_at
            FROM agent_work_record m JOIN agent_work_record i ON i.parent_id = m.id AND i.kind = 'item'
            WHERE m.kind = 'mission' AND m.created_at >= ? AND m.payload LIKE '%\"created_by_trigger\":\"chat\"%'
            GROUP BY m.id
        ) first_steps", [time() - 86400]);
        $measurements[] = ['name' => 'chat_first_agent_item_seconds_24h', 'value' => $firstItem === null || $firstItem === false ? 0 : (float) $firstItem];
        $firstSession = $this->db->fetchOne("SELECT AVG(first_stage_at - mission_created_at) FROM (
            SELECT m.created_at AS mission_created_at, MIN(e.created_at) AS first_stage_at
            FROM agent_work_record m JOIN agent_work_event e ON e.mission_id = m.id AND e.type = 'mission.session_created'
            WHERE m.kind = 'mission' AND m.created_at >= ? AND m.payload LIKE '%\"created_by_trigger\":\"chat\"%'
            GROUP BY m.id
        ) first_stages", [time() - 86400]);
        $measurements[] = ['name' => 'chat_first_provider_ready_seconds_24h', 'value' => $firstSession === null || $firstSession === false ? 0 : (float) $firstSession];
        $measurements[] = ['name' => 'chat_no_first_item_after_15s_24h', 'value' => (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM agent_work_record m WHERE m.kind = 'mission' AND m.created_at BETWEEN ? AND ?
                AND m.status IN ('queued','running','reconciliation') AND m.payload LIKE '%\"created_by_trigger\":\"chat\"%'
                AND NOT EXISTS (SELECT 1 FROM agent_work_record i WHERE i.parent_id = m.id AND i.kind = 'item')",
            [time() - 86400, time() - 15])];
        $measurements[] = ['name' => 'chat_active_without_progress_30s_24h', 'value' => (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM agent_work_record m WHERE m.kind = 'mission' AND m.created_at >= ?
                AND m.status = 'running' AND m.payload LIKE '%\"created_by_trigger\":\"chat\"%'
                AND COALESCE((SELECT MAX(i.created_at) FROM agent_work_record i WHERE i.parent_id = m.id AND i.kind = 'item'), m.created_at) <= ?",
            [time() - 86400, time() - 30], [ParameterType::INTEGER, ParameterType::INTEGER])];
        // Recette 26/09 : 57 s entre la création et le départ, faute de démarrage immédiat.
        $start = $this->db->fetchOne("SELECT AVG(first_attempt_at - mission_created_at) FROM (
            SELECT m.created_at AS mission_created_at, MIN(a.created_at) AS first_attempt_at
            FROM agent_work_record m JOIN agent_work_record a ON a.parent_id = m.id AND a.kind = 'attempt'
            WHERE m.kind = 'mission' AND m.created_at >= ? AND m.payload LIKE '%\"created_by_trigger\":\"chat\"%'
            GROUP BY m.id
        ) starts", [time() - 86400]);
        $measurements[] = ['name' => 'chat_start_seconds_24h', 'value' => $start === null || $start === false ? 0 : (float) $start];
        // Une demande produit au plus une tâche : la même consigne deux fois dans une conversation est un doublon possible.
        $measurements[] = ['name' => 'chat_possible_duplicate_missions_24h', 'value' => (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(total - 1), 0) FROM (
                SELECT COUNT(*) AS total FROM agent_work_record
                WHERE kind = 'mission' AND created_at >= ? AND payload LIKE '%\"created_by_trigger\":\"chat\"%'
                GROUP BY JSON_EXTRACT(payload, '$.conversation_id'), JSON_EXTRACT(payload, '$.prompt') HAVING COUNT(*) > 1
            ) repeated", [time() - 86400])];
        // Travaux garés depuis plus d'une heure (budget, rapprochement) : ils occupaient le worker le 26/09.
        $measurements[] = ['name' => 'missions_parked_over_1h', 'value' => (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM agent_work_record m WHERE m.kind = 'mission'
                AND ((m.status = 'waiting_budget' AND JSON_EXTRACT(m.payload, '$.waiting_since') + 0 <= ?)
                    OR (m.status = 'reconciliation' AND m.created_at <= ?))
                AND EXISTS (SELECT 1 FROM agent_work_record r WHERE r.kind = 'run' AND r.parent_id = m.id AND r.status = 'active')",
            [time() - 3600, time() - 3600])];
        // Livrables des Agents du chat effectivement ouverts (première ouverture, sans identité).
        $delivered = $this->db->fetchAssociative(
            "SELECT COUNT(*) AS total, SUM(CASE WHEN a.payload LIKE '%\"opened_at\":%' THEN 1 ELSE 0 END) AS opened,
                SUM(CASE WHEN a.payload LIKE '%\"edited_at\":%' THEN 1 ELSE 0 END) AS edited
            FROM agent_work_record a JOIN agent_work_record m ON m.id = a.parent_id AND m.kind = 'mission'
            WHERE a.kind = 'artifact' AND a.status = 'done' AND a.created_at >= ? AND a.payload LIKE '%\"path\":%'
                AND m.payload LIKE '%\"created_by_trigger\":\"chat\"%'", [time() - 86400]) ?: ['total' => 0, 'opened' => 0, 'edited' => 0];
        $measurements[] = ['name' => 'chat_deliverables_24h', 'value' => (int) $delivered['total']];
        $measurements[] = ['name' => 'chat_deliverables_opened_percent_24h', 'value' => (int) $delivered['total'] > 0
            ? round(100 * (int) $delivered['opened'] / (int) $delivered['total'], 1) : 0];
        // Modifiés par la personne dans le Canvas du chat ou l'éditeur (DeliverableEdits).
        $measurements[] = ['name' => 'chat_deliverables_edited_percent_24h', 'value' => (int) $delivered['total'] > 0
            ? round(100 * (int) $delivered['edited'] / (int) $delivered['total'], 1) : 0];
        $measurements[] = ['name' => 'chat_message_commands_rejected_24h', 'value' => (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM agent_work_record WHERE kind = 'command' AND status = 'rejected' AND created_at >= ? AND payload LIKE '%\"type\":\"message\"%'",
            [time() - 86400])];
        $alerts = [];
        $thresholds = $this->profile->get('alert_thresholds', []);
        $measurementsBeforeAlerts = $measurements;
        foreach ($measurementsBeforeAlerts as $measurement) {
            if (($measurement['attributes'] ?? []) !== [] || !isset($thresholds[$measurement['name']]) || !is_numeric($thresholds[$measurement['name']])) { continue; }
            $triggered = $measurement['value'] > (float) $thresholds[$measurement['name']];
            $alerts[] = ['metric' => $measurement['name'], 'state' => $triggered ? 'alert' : 'ok', 'value' => $measurement['value'],
                'threshold' => (float) $thresholds[$measurement['name']], 'operator_path' => '/admin/settings/missions'];
            $incident = $this->store->create('incident', 'platform', MissionAccountingArchive::OWNER, 'metric:' . $measurement['name'],
                ['metric' => $measurement['name'], 'operator_path' => '/admin/settings/missions']);
            $incident['status'] = $triggered ? 'alert' : 'resolved';
            $incident['payload'] += ['metric' => $measurement['name'], 'operator_path' => '/admin/settings/missions'];
            $incident['payload']['value'] = $measurement['value']; $incident['payload']['threshold'] = (float) $thresholds[$measurement['name']];
            $incident['payload']['sampled_at'] = time(); $this->store->save($incident);
            $measurements[] = ['name' => 'alert_state', 'value' => $triggered ? 1 : 0, 'attributes' => ['metric' => $measurement['name']]];
        }
        $heartbeat = $this->store->create('health', 'platform', MissionAccountingArchive::OWNER, 'mission-dispatcher', []);
        $heartbeat['payload'] = ['sampled_at' => time(), 'measurements' => $measurements, 'alerts' => $alerts]; $this->store->save($heartbeat);
        $this->telemetry->gauges($measurements, 'agent_work', 'AGENT_WORK_OTEL_ENDPOINT');
        return $measurements;
    }
    public function isFresh(): bool
    {
        if ($this->profile->get('enabled') !== true) { return true; }
        $limit = $this->profile->get('dispatcher_max_staleness_seconds');
        if (!is_int($limit) || $limit <= 0) { return false; }
        try {
            $heartbeat = $this->store->byKey('health', 'platform', 'mission-dispatcher');
            return $heartbeat !== null && ($heartbeat['payload']['sampled_at'] ?? 0) >= time() - $limit;
        } catch (\Throwable) { return false; }
    }
}
