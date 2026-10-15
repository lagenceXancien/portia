<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use User\Infrastructure\Privacy\{PrivacyGovernance, PrivacySubjectHasher};

/** Uses the existing Privacy hold registry for every destructive mission operation. */
final class MissionPrivacyGuard
{
    public function __construct(private Connection $db, private PrivacyGovernance $governance, private PrivacySubjectHasher $hasher) {}
    public function subjectDigest(string $id): ?string
    {
        return Uuid::isValid($id) ? $this->hasher->forBytes(Uuid::fromString($id)->getBytes()) : null;
    }
    public function subjects(array $mission): array
    {
        $ids = [$mission['owner_id']];
        foreach ($this->db->fetchFirstColumn('SELECT target_id FROM agent_work_dependency WHERE mission_id = ? AND target_type = ?', [$mission['id'], 'user']) as $id) { $ids[] = $id; }
        $digests = $mission['payload']['privacy_subject_digests'] ?? [];
        foreach (array_unique($ids) as $id) {
            if (Uuid::isValid($id) && $id !== MissionAccountingArchive::OWNER) { $digests[] = $this->hasher->forBytes(Uuid::fromString($id)->getBytes()); }
        }
        return array_values(array_unique($digests));
    }
    public function assert(array $digests): void
    {
        if (!$this->governance->executionIsConfigured()) { throw new MissionException('privacy_governance_unavailable'); }
        foreach ($digests as $digest) {
            $decision = $this->governance->decision($digest);
            if (!$decision->allowed) { throw new MissionException($decision->legalHold ? 'privacy_legal_hold' : 'privacy_governance_unavailable'); }
        }
    }
    public function documentSubjects(\Ai\Domain\Entities\DocumentEntity $document): array
    {
        return array_values(array_unique([
            $this->hasher->forUser($document->getUser()),
            $this->hasher->forUser($document->getWorkspace()->getOwner()),
            ...($document->getMeta('agent_privacy_review')['subject_digests'] ?? []),
        ]));
    }
    public function documentNotBefore(\Ai\Domain\Entities\DocumentEntity $document): int
    {
        $until = (int) ($document->getMeta('agent_retention_not_before') ?? 0);
        $missionId = $document->getMeta('agent_mission_id');
        if (is_string($missionId)) {
            $row = $this->db->fetchAssociative("SELECT payload, created_at FROM agent_work_record WHERE kind = 'mission' AND id = ?", [$missionId]);
            if ($row) {
                $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
                $until = max($until, ($payload['finished_at'] ?? (int) $row['created_at']) + (int) ($payload['retention']['categories']['deliverables']['minimum_days'] ?? 0) * 86400);
            }
        }
        return $until;
    }
}
