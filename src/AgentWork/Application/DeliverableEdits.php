<?php
declare(strict_types=1);
namespace AgentWork\Application;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ArtifactEntity;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;

/**
 * The first time a person edits an Agent's deliverable, in the chat's Canvas
 * or in the editor, for the "deliverables edited" measure (recette 26/09).
 * Only the moment is kept, never who; an Agent's own new version is not an
 * edit, since it never goes through these saves. What is corrected in the
 * Canvas is carried over to the Library's document, which the team reads.
 */
final class DeliverableEdits
{
    public function __construct(private MissionStore $store, private ?MissionArtifacts $artifacts = null) {}

    public function record(AbstractLibraryItemEntity $item, ?UserEntity $by = null): void
    {
        $missionId = $item->getMeta('agent_mission_id');
        if (!is_string($missionId) || $missionId === '') { return; }
        $workspace = (string) $item->getWorkspace()->getId();
        try {
            if ($item instanceof ArtifactEntity && $by !== null) {
                $last = $this->artifacts?->lastShown((string) $item->getId());
                if ($last !== null) {
                    $this->artifacts->inStep($last, $by);
                }
            }
            $artifactId = $item->getMeta('agent_artifact_id');
            $artifact = is_string($artifactId) && $artifactId !== ''
                ? $this->store->get($artifactId, $workspace)
                : $this->byDocument($workspace, $missionId, (string) $item->getId());
            if (!$artifact || $artifact['kind'] !== 'artifact' || $artifact['parent_id'] !== $missionId || !empty($artifact['payload']['edited_at'])) { return; }
            $artifact['payload']['edited_at'] = time();
            $this->store->save($artifact);
        } catch (\Throwable) {
            // A measure never stands in the way of saving the person's work.
        }
    }

    private function byDocument(string $workspace, string $missionId, string $documentId): ?array
    {
        foreach ($this->store->all('artifact', $workspace, $missionId) as $artifact) {
            if (($artifact['payload']['document_id'] ?? null) === $documentId) { return $artifact; }
        }
        return null;
    }
}
