<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Microsoft\Domain\ValueObjects\SharePointProvenanceState;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Microsoft\Domain\ValueObjects\SharePointSourceState;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\ValueObjects\RagClassification;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Which indexed documents may be searched at all, before any per-member
 * right. Search and the availability card both use it, so the count shown
 * and what is searched can no longer drift apart.
 */
final class KnowledgeEligibility
{
    /**
     * Bindings that belong to a source the owner has not suspended. A
     * suspended source used to keep answering, and a document left by a
     * binding without a source (the 05/09 audit) could not be removed.
     *
     * @param iterable<SharePointSourceScopeEntity> $sources
     * @return array<string,true>
     */
    public static function searchableBindings(iterable $sources): array
    {
        $bindings = [];
        foreach ($sources as $source) {
            if ($source->getState() !== SharePointSourceState::SUSPENDED) {
                $bindings[(string) $source->getBinding()->getId()] = true;
            }
        }

        return $bindings;
    }

    /** @param array<string,true>|null $searchableBindings null skips the source check */
    public static function isSearchable(
        RagRemoteDocumentEntity $document,
        WorkspaceEntity $workspace,
        RagAssistantBindingEntity $assistant,
        ?array $searchableBindings,
    ): bool {
        $binding = $document->getBinding();

        return $document->getStatus() === RagDocumentStatus::READY
            && $document->getWorkspace()->getId()->equals($workspace->getId())
            && !in_array($document->getClassification(), [RagClassification::CONFIDENTIAL, RagClassification::CRITICAL], true)
            && $document->getAssistant()->getId()->equals($assistant->getId())
            && $document->getAclVersion() === $workspace->getAuthzVersion()
            && $binding->getSite()->isActive()
            && $binding->getSite()->getConnection()->isActive()
            && $binding->getDrive()->getState() === SharePointResourceState::ACTIVE
            && $binding->getState() === SharePointResourceState::ACTIVE
            && $document->getProvenance()->getState() === SharePointProvenanceState::CURRENT
            && ($searchableBindings === null || isset($searchableBindings[(string) $binding->getId()]));
    }
}
