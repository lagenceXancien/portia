<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\AccessControls\{LibraryItemAccessControl, Permission};
use Presentation\Resources\Api\MediaDownloadName;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
final class MissionDeliverableSharing
{
    public function __construct(private MissionStore $store, private MissionAccess $access, private EntityManagerInterface $em, private LibraryItemAccessControl $library,
        private MissionArtifacts $artifacts) {}
    public function canvas(array $mission, WorkspaceEntity $workspace, UserEntity $user, string $artifactId): array
    {
        $this->access->assert($mission, $workspace, $user, true);
        $artifact = $this->store->get($artifactId, (string) $workspace->getId());
        if ($artifact['kind'] !== 'artifact' || $artifact['parent_id'] !== $mission['id'] || $artifact['status'] !== 'done') { throw new MissionException('artifact_not_found', 404); }
        $document = empty($artifact['payload']['document_id']) ? null : $this->em->find(DocumentEntity::class, new Id($artifact['payload']['document_id']));
        if (!$document || $document->hasMeta('agent_privacy_review') || !$document->getWorkspace()->getId()->equals($workspace->getId())) { throw new MissionException('artifact_not_available', 404); }
        $this->library->denyUnlessGranted(Permission::LIBRARY_ITEM_EDIT, $user, $document);
        return $this->artifacts->ensureCanvas($mission, $artifact, $user);
    }
    /**
     * The first time a deliverable is opened, for the "deliverables opened"
     * measure (recette 26/09). Only the moment is kept, never who opened it.
     */
    public function opened(array $mission, WorkspaceEntity $workspace, UserEntity $user, string $artifactId): array
    {
        $this->access->assert($mission, $workspace, $user, false, false);
        $artifact = $this->store->get($artifactId, (string) $workspace->getId());
        if ($artifact['kind'] !== 'artifact' || $artifact['parent_id'] !== $mission['id']) { throw new MissionException('artifact_not_found', 404); }
        if (empty($artifact['payload']['opened_at'])) {
            $artifact['payload']['opened_at'] = time();
            $artifact = $this->store->save($artifact);
        }
        return ['opened_at' => $artifact['payload']['opened_at']];
    }
    public function share(array $mission, WorkspaceEntity $workspace, UserEntity $user, string $artifactId, array $input, string $key): array
    {
        $this->access->assert($mission, $workspace, $user, true);
        $artifact = $this->store->get($artifactId, (string) $workspace->getId());
        if ($artifact['kind'] !== 'artifact' || $artifact['parent_id'] !== $mission['id'] || $artifact['status'] !== 'done') { throw new MissionException('artifact_not_found', 404); }
        $document = empty($artifact['payload']['document_id']) ? null : $this->em->find(DocumentEntity::class, new Id($artifact['payload']['document_id']));
        if (!$document || !$document->getWorkspace()->getId()->equals($workspace->getId()) || $document->hasMeta('agent_privacy_review')) { throw new MissionException('artifact_not_available', 404); }
        $this->library->denyUnlessGranted(Permission::LIBRARY_ITEM_EDIT, $user, $document);
        $fingerprint = $document->missionShareFingerprint();
        if (($input['approved'] ?? false) !== true || ($input['fingerprint'] ?? '') !== $fingerprint || ($input['visibility'] ?? '') !== 'workspace') { throw new MissionException('deliverable_review_required', 422); }
        return $this->store->transaction(function () use ($mission, $artifact, $document, $user, $key, $fingerprint) {
            $review = $this->store->create('artifact_review', $mission['workspace_id'], (string) $user->getId(), $artifact['id'] . ':' . $key, ['fingerprint' => $fingerprint], $mission['id']);
            if ($review['payload']['fingerprint'] !== $fingerprint) { throw new MissionException('approval_stale'); }
            if ($review['status'] !== 'done') {
                $document->addMeta('agent_share_validation', ['fingerprint' => $fingerprint, 'reviewer' => (string) $user->getId(), 'at' => time()]);
                $document->setVisibility(Visibility::WORKSPACE); $this->em->flush();
                $artifact['payload']['validated_share'] = true; $this->store->save($artifact);
                $review['status'] = 'done'; $this->store->save($review);
            }
            return ['status' => 'shared', 'document_id' => (string) $document->getId()];
        });
    }
    /** The first words of a document, for its card: its own, not its author's message (audit 22/12). */
    public static function excerpt(string $content): string
    {
        $words = strip_tags(mb_substr($content, 0, 4000));
        $plain = preg_replace(['/^[\s|:-]+$/m', '/[#*`>\[\]|]+/', '/\s+/u'], ['', ' ', ' '], $words);
        return mb_substr(trim((string) $plain), 0, 160);
    }

    /** @SuppressWarnings(PHPMD.StaticAccess) the naming rule is shared with the JSON resources */
    public function view(array $artifact, UserEntity $user): array
    {
        $payload = $artifact['payload'] + ['id' => $artifact['id'], 'created_at' => $artifact['created_at'] ?? null];
        $payload['origin'] = ['type' => 'agent_mission', 'id' => $artifact['parent_id']];
        // Une image ou une vidéo remise par l'Agent : l'élément de la Bibliothèque, tel quel.
        if (!empty($payload['library_item_id'])) {
            $item = $this->em->find(\Ai\Domain\Entities\AbstractLibraryItemEntity::class, new Id($payload['library_item_id']));
            if (!$item || !$this->library->isGranted(Permission::LIBRARY_ITEM_READ, $user, $item)) {
                return ['id' => $artifact['id'], 'status' => 'restricted', 'review_required' => true];
            }
            // A rendered film is watched in its light copy (t24); downloaded, it is the original.
            if (is_string($light = $item->getMeta('light_url'))) { $payload['preview_url'] = $light; }
            // Downloaded through the Library's route, under the creation's name (#718), checked
            // again for this viewer at download time. Only the route: the name is the route's to give.
            $output = $item instanceof ImageEntity || $item instanceof VideoEntity ? $item->getOutputFile() : null;
            if ($output !== null) {
                $payload['download_url'] = MediaDownloadName::url($item, $output);
            }
            $payload['operations'] = match ($payload['kind'] ?? '') {
                'image' => ['download', 'chat_canvas', 'image_studio'],
                'video' => ['download', 'chat_canvas', 'video_studio'],
                default => ['download'],
            };
            return $payload;
        }
        $document = empty($payload['document_id']) ? null : $this->em->find(DocumentEntity::class, new Id($payload['document_id']));
        if (!$document || $document->hasMeta('agent_privacy_review') || !$this->library->isGranted(Permission::LIBRARY_ITEM_READ, $user, $document)) {
            return ['id' => $artifact['id'], 'status' => 'restricted', 'review_required' => true];
        }
        $payload['share_fingerprint'] = $document->missionShareFingerprint();
        // A text shows its words of today; a file, those read when it was handed over.
        $words = $document->getSourceFile() === null ? $document->getContent()->value : $payload['excerpt'] ?? '';
        $payload['excerpt'] = self::excerpt((string) $words);
        if (!empty($payload['canvas_artifact_id'])) {
            $canvas = $this->em->find(\Ai\Domain\Entities\ArtifactEntity::class, new Id($payload['canvas_artifact_id']));
            if (!$canvas || !$this->library->isGranted(Permission::LIBRARY_ITEM_READ, $user, $canvas)) {
                unset($payload['canvas_artifact_id'], $payload['canvas_version']);
            }
        }
        $payload['operations'] = array_values(array_filter([
            !empty($payload['url']) ? 'download' : null,
            !empty($payload['editable']) ? 'edit' : null,
            !empty($payload['canvas_artifact_id']) ? 'chat_canvas' : null,
        ]));
        return $payload;
    }
}
