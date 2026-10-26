<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Contracts\RagContextQuery;
use Rag\Application\Contracts\RagContextSnippet;
use Rag\Application\Contracts\RagDocumentAccessPolicyInterface;
use Rag\Application\Contracts\RagRetrievalScope;
use Rag\Application\Contracts\WorkspaceKnowledgeCitation;
use Rag\Application\Contracts\WorkspaceKnowledgePassage;
use Rag\Application\Contracts\WorkspaceKnowledgeResult;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\RagUsageMetricEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagAssistantStatus;
use Rag\Domain\ValueObjects\RagProvider;
use Rag\Domain\ValueObjects\RagUsageKind;
use Rag\Application\Security\SharePointEffectiveAccessService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Shared\Domain\ValueObjects\Id;

final readonly class WorkspaceKnowledgeRetrievalService
{
    public function __construct(
        private ManagedRagProviderInterface $provider,
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private RagAssistantBindingRepositoryInterface $assistants,
        private RagRemoteDocumentRepositoryInterface $documents,
        private RagUsageMetricRepositoryInterface $usage,
        private RagDocumentAccessPolicyInterface $access,
        private OpaqueRagReferenceService $references,
        private WorkspaceKnowledgePolicyService $policy,
        private EntityManagerInterface $em,
        private ?LoggerInterface $logger = null,
        private ?SharePointEffectiveAccessService $effectiveAccess = null,
        private ?\Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface $sources = null,
    ) {
    }

    /**
     * $workspaceFallback false keeps an Agent to its folder (trou n°10): no document there, no answer.
     *
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
     */
    public function search(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $query,
        int $topK = 12,
        ?Id $workFolderId = null,
        ?string $personQuestion = null,
        bool $workspaceFallback = true,
    ): WorkspaceKnowledgeResult {
        if (trim($query) === '') {
            return WorkspaceKnowledgeResult::abstain('QUERY_EMPTY');
        }
        if (!$this->policy->canUse($user, $workspace)) {
            return WorkspaceKnowledgeResult::abstain(
                $this->policy->workspaceReason($workspace) ?? 'WORKSPACE_ACCESS_FORBIDDEN'
            );
        }
        if (!$this->references->globallyEnabled()) {
            return WorkspaceKnowledgeResult::abstain('MANAGED_RAG_DISABLED');
        }
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if (
            $connection === null
            || !$connection->isEnabled()
            || !($connection->getFeatureFlags()['context_api'] ?? false)
            || !($connection->getFeatureFlags()['sharepoint_effective_access_v2'] ?? false)
        ) {
            return WorkspaceKnowledgeResult::abstain('WORKSPACE_RAG_DISABLED');
        }
        $assistant = $this->assistants->findForWorkspace($workspace->getId());
        if (
            $assistant === null
            || !$assistant->getWorkspace()->getId()->equals($workspace->getId())
            || $assistant->getStatus() !== RagAssistantStatus::READY
        ) {
            return WorkspaceKnowledgeResult::abstain('ASSISTANT_UNAVAILABLE');
        }

        $readyDocuments = $this->documents->findReadyForWorkspace($workspace->getId(), 1001);
        if (count($readyDocuments) > 1000) {
            return WorkspaceKnowledgeResult::abstain('KNOWLEDGE_CORPUS_LIMIT_EXCEEDED');
        }
        // A folder covers its subfolders. A folder holding no SharePoint
        // document searches the whole workspace instead of abstaining in silence.
        $folders = $workFolderId === null ? null : $this->folderTree($workFolderId);
        $searched = $folders === null ? 'workspace' : 'folder';
        // An Agent kept to its folder (trou n°10) abstains instead of searching the whole workspace.
        if ($folders !== null && $workspaceFallback && !$this->anyInFolders($readyDocuments, $folders)) {
            $folders = null;
            $searched = 'workspace_fallback';
        }
        $eligible = $this->eligibleDocuments($user, $workspace, $assistant, $folders, $readyDocuments);
        if ($eligible === []) {
            return WorkspaceKnowledgeResult::abstain('NO_AUTHORIZED_SOURCE')->withScope($searched);
        }
        $scope = $this->scope($workspace, $eligible);
        // Each search costs Pinecone context tokens (~15 000 at 12 × 2048):
        // both sizes can be lowered on the server to fit the plan.
        $topK = max(1, min(64, (int) (env('PINECONE_CONTEXT_TOP_K') ?: $topK)));
        $queries = [$query];
        // The model's keyword rewrite of a question can lose what the person
        // meant (q09, 02/10: « date pressentie » dropped, every passage on it
        // missed), and merging both into one query dilutes them both. Their own
        // words are searched too, each with two thirds of the passages.
        if ($personQuestion !== null && $this->distinct($personQuestion, $query)) {
            $queries = [mb_substr(trim($personQuestion), 0, 4000), $query];
            $topK = max(1, intdiv($topK * 2, 3));
        }
        $snippets = [];
        foreach ($queries as $text) {
            foreach ($this->context($workspace, $assistant, $scope, $text, $topK) as $snippet) {
                $key = $snippet->providerFileId . "\0" . md5($snippet->content);
                if (!isset($snippets[$key]) || $snippet->score > $snippets[$key]->score) {
                    $snippets[$key] = $snippet;
                }
            }
        }
        usort($snippets, static fn (RagContextSnippet $a, RagContextSnippet $b): int => $b->score <=> $a->score);

        return $this->validatedResult($user, $workspace, $assistant, $eligible, $snippets)->withScope($searched);
    }

    /** @return list<RagContextSnippet> */
    private function context(
        WorkspaceEntity $workspace,
        RagAssistantBindingEntity $assistant,
        RagRetrievalScope $scope,
        string $query,
        int $topK,
    ): array {
        $started = hrtime(true);
        $context = $this->provider->retrieveContext(
            $workspace->getId(),
            $this->assistantReference($assistant),
            new RagContextQuery($query, $scope, $topK, max(512, min(8192, (int) (env('PINECONE_CONTEXT_SNIPPET_SIZE') ?: 2048)))),
        );
        $this->usage->add(new RagUsageMetricEntity(
            $assistant,
            RagUsageKind::CONTEXT,
            1,
            'query',
            $context->promptTokens,
            max(0, (int) ((hrtime(true) - $started) / 1_000_000)),
        ));
        $this->em->flush();

        return $context->snippets;
    }

    /** Two wordings worth both searching: not the same words once case and accents are set aside. */
    private function distinct(string $a, string $b): bool
    {
        $words = static fn (string $s): array => array_values(array_unique(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim($s)), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        $wa = $words($a);
        $wb = $words($b);
        sort($wa);
        sort($wb);

        return $wa !== [] && $wa !== $wb;
    }

    /** @return array<string,true> the folder and every folder below it */
    private function folderTree(Id $folderId): array
    {
        $folders = [(string) $folderId => true];
        $descendants = $this->em->getConnection()->fetchFirstColumn(
            'SELECT descendant_folder_id FROM work_folder_closure WHERE ancestor_folder_id = :folder',
            ['folder' => $folderId->getValue()->getBytes()],
            ['folder' => \Doctrine\DBAL\ParameterType::BINARY],
        );
        foreach ($descendants as $bytes) {
            if (is_string($bytes) && strlen($bytes) === 16) {
                $folders[(string) new Id(\Ramsey\Uuid\Uuid::fromBytes($bytes)->toString())] = true;
            }
        }

        return $folders;
    }

    /** @param list<RagRemoteDocumentEntity> $documents @param array<string,true> $folders */
    private function anyInFolders(array $documents, array $folders): bool
    {
        foreach ($documents as $document) {
            if (isset($folders[(string) $document->getBinding()->getWorkFolder()->getId()])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,true>|null $folders
     * @param list<RagRemoteDocumentEntity> $readyDocuments
     * @return array<string,RagRemoteDocumentEntity>
     */
    private function eligibleDocuments(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagAssistantBindingEntity $assistant,
        ?array $folders,
        array $readyDocuments,
    ): array {
        $eligible = [];
        $searchableBindings = $this->sources === null
            ? null
            : KnowledgeEligibility::searchableBindings($this->sources->listForWorkspace($workspace->getId()));
        foreach ($readyDocuments as $document) {
            if (
                !KnowledgeEligibility::isSearchable($document, $workspace, $assistant, $searchableBindings)
                || ($folders !== null && !isset($folders[(string) $document->getBinding()->getWorkFolder()->getId()]))
                || ($this->effectiveAccess !== null
                    // Each returned passage is still verified live below.
                    ? !$this->effectiveAccess->hasCurrentAllow($user, $workspace, $document, SharePointEffectiveAccessService::SEARCH_ELIGIBILITY_SECONDS)
                    : !$this->access->canRead($user, $workspace, $document))
            ) {
                continue;
            }
            $eligible[$document->getProviderFileId()] = $document;
        }

        return $eligible;
    }

    /** @param array<string,RagRemoteDocumentEntity> $documents */
    private function scope(WorkspaceEntity $workspace, array $documents): RagRetrievalScope
    {
        $tenantRefs = [];
        $bindingRefs = [];
        $documentRefs = [];
        foreach ($documents as $document) {
            $tenantRefs[] = $this->references->reference('tenant', $document->getTenantId());
            $bindingRefs[] = $this->references->reference('binding', (string) $document->getBinding()->getId());
            $documentRefs[] = $this->documentReference($document);
        }

        return new RagRetrievalScope(
            $this->references->reference('workspace', (string) $workspace->getId()),
            array_values(array_unique($tenantRefs)),
            array_values(array_unique($bindingRefs)),
            array_values(array_unique($documentRefs)),
            $workspace->getAuthzVersion(),
        );
    }

    /**
     * @param array<string,RagRemoteDocumentEntity> $eligible
     * @param list<RagContextSnippet> $snippets
     */
    private function validatedResult(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagAssistantBindingEntity $assistant,
        array $eligible,
        array $snippets,
    ): WorkspaceKnowledgeResult {
        $passages = [];
        $citations = [];
        $citationIds = [];
        $minimumScore = max(0.0, min(1.0, (float) (env('PINECONE_MIN_SCORE') ?: 0)));
        // Several passages often come from one document: check it live once.
        $readable = [];
        foreach ($snippets as $snippet) {
            $document = $eligible[$snippet->providerFileId] ?? null;
            // One code per cause: a single catch-all label hid for weeks that
            // every rejection was a failed Microsoft check.
            $reason = match (true) {
                $document === null => 'OUT_OF_SCOPE',
                trim($snippet->content) === '' => 'EMPTY_PASSAGE',
                $snippet->score < $minimumScore => 'BELOW_MIN_SCORE',
                !$document->getAssistant()->getId()->equals($assistant->getId()),
                $document->getAclVersion() !== $workspace->getAuthzVersion() => 'STALE_AUTHORIZATION',
                !($readable[(string) $document->getId()] ??= $this->access->canRead($user, $workspace, $document)) => 'ACCESS_NOT_CONFIRMED',
                !$this->metadataMatches($workspace, $document, $snippet->metadata) => 'METADATA_MISMATCH',
                default => null,
            };
            if ($reason !== null) {
                $this->logger?->warning('managed_rag_result_rejected', [
                    'metric' => 'managed_rag_result_rejected',
                    'workspace_ref' => $this->references->reference('workspace', (string) $workspace->getId()),
                    'reason' => $reason,
                ]);
                continue;
            }
            $sourceId = (string) $document->getProvenance()->getId();
            if (!isset($citationIds[$sourceId])) {
                // D for document: web search already numbers its pages S1, S2…
                $citationId = 'D' . (count($citationIds) + 1);
                $citationIds[$sourceId] = $citationId;
                $citations[] = $this->citation($citationId, $document, $snippet->pages);
            }
            $passages[] = new WorkspaceKnowledgePassage(
                $snippet->content,
                $snippet->score,
                $citationIds[$sourceId],
                $snippet->pages,
            );
        }

        if ($passages === []) {
            return WorkspaceKnowledgeResult::abstain('NO_SUFFICIENT_AUTHORIZED_SOURCE');
        }

        return new WorkspaceKnowledgeResult('sources_found', $passages, $citations);
    }

    /** @param array<string,mixed> $metadata */
    private function metadataMatches(
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
        array $metadata,
    ): bool {
        $expected = [
            'workspace_ref' => $this->references->reference('workspace', (string) $workspace->getId()),
            'binding_ref' => $this->references->reference('binding', (string) $document->getBinding()->getId()),
            'tenant_ref' => $this->references->reference('tenant', $document->getTenantId()),
            'document_ref' => $this->documentReference($document),
            'version' => $document->getVersion(),
            'acl_version' => $workspace->getAuthzVersion(),
            'classification' => $document->getClassification()->value,
            'untrusted_external_content' => true,
        ];
        foreach ($expected as $key => $value) {
            $actual = $metadata[$key] ?? null;
            // JSON numeric metadata may round-trip as 1.0. Accept only an
            // equal finite number, never strings, booleans or fractional ACLs.
            if (is_int($value) && is_float($actual) && is_finite($actual) && $actual === (float) $value) {
                continue;
            }
            if (!array_key_exists($key, $metadata) || $actual !== $value) {
                return false;
            }
        }

        return true;
    }

    private function documentReference(RagRemoteDocumentEntity $document): string
    {
        return $this->references->reference('document', implode(':', [
            (string) $document->getWorkspace()->getId(),
            (string) $document->getBinding()->getId(),
            $document->getItemId(),
        ]));
    }

    /** @param list<int> $pages */
    private function citation(
        string $citationId,
        RagRemoteDocumentEntity $document,
        array $pages,
    ): WorkspaceKnowledgeCitation {
        $url = $document->getProvenance()->getWebUrl();
        // The file's own name: the address ends in Doc.aspx for Office files.
        $title = trim($document->getProvenance()->getSourceName());
        // « Source SharePoint » is the provenance's placeholder for no name.
        if ($title === '' || $title === 'Source SharePoint') {
            $path = is_string(parse_url($url, PHP_URL_PATH)) ? (string) parse_url($url, PHP_URL_PATH) : '';
            $title = rawurldecode(basename($path));
        }
        if ($title === '' || $title === '/' || $title === '.') {
            $title = 'SharePoint document';
        }

        return new WorkspaceKnowledgeCitation(
            $citationId,
            (string) $document->getProvenance()->getId(),
            $title,
            $url,
            $pages,
        );
    }

    private function assistantReference(RagAssistantBindingEntity $assistant): RagAssistantReference
    {
        return new RagAssistantReference(
            'pinecone',
            $assistant->getAssistantName(),
            $assistant->getDataHost(),
            $assistant->getRegion(),
            $assistant->getStatus()->value,
        );
    }
}
