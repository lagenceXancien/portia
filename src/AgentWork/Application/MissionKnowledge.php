<?php
declare(strict_types=1);
namespace AgentWork\Application;
use Ai\Domain\ValueObjects\Model;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;
use Rag\Application\Services\WorkspaceKnowledgeRetrievalService;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
final class MissionKnowledge
{
    public function __construct(private WorkspaceKnowledgeRetrievalService $knowledge, private RagRemoteDocumentRepositoryInterface $documents,
        private MissionAccess $access, private MissionStore $store) {}
    public function search(array $mission, string $query, Id $folder): array
    {
        // The chat refuses internal documents to a model outside the allowed
        // list; an Agent must not be the way around it.
        $model = (string) ($mission['payload']['configuration']['model'] ?? '');
        if (!(new ApprovedKnowledgeModelPolicy())->allows(new Model($model))) {
            throw new MissionException('knowledge_model_not_approved', 403);
        }
        [$workspace, $user] = $this->access->identities($mission);
        $settings = $mission['payload']['configuration']['portia_access'] ?? null;
        $workspaceWide = (new PortiaAccess(is_array($settings) ? $settings : null))->searchesWorkspace();
        $result = $this->knowledge->search($user, $workspace, $query, 12, $folder, workspaceFallback: $workspaceWide);
        $fresh = $this->store->get($mission['id']);
        $sources = [];
        foreach ($fresh['payload']['sources'] as $source) { $sources[MissionStore::fingerprint($source)] = $source; }
        foreach ($result->citations as $citation) {
            $document = $this->documents->findForProvenance($workspace->getId(), new Id($citation->sourceId));
            if (!$document) { throw new MissionException('rag_source_unavailable'); }
            $sources['rag_document:' . $document->getId()] = ['type' => 'rag_document', 'id' => (string) $document->getId()];
        }
        $fresh['payload']['sources'] = array_values($sources);
        $this->access->audience($fresh);
        $this->store->save($fresh, 'mission.sources_expanded');
        return $result->jsonSerialize();
    }
}
