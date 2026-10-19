<?php

declare(strict_types=1);

namespace Rag\Application\Security;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\SharePointDocumentUserAccessEntity;
use Rag\Domain\Repositories\SharePointDocumentUserAccessRepositoryInterface;
use Rag\Domain\ValueObjects\SharePointAccessDecision;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

/**
 * Fail-closed proof of effective SharePoint read access.
 *
 * A local Avatawork folder grant is deliberately absent from this decision.
 */
final readonly class SharePointEffectiveAccessService
{
    public function __construct(
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private DelegatedCredentialRepositoryInterface $credentials,
        private SharePointDocumentUserAccessRepositoryInterface $decisions,
        private SharePointBrowserInterface $browser,
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * How long an ALLOW may narrow the provider search. Every passage the
     * provider returns is verified live before it reaches the model, so the
     * pre-filter can trust an older proof. With the 15-min proof window, two
     * members already saw 11 of 28 allowed documents vanish from search
     * between warm-up passes; twenty members would have searched a random
     * fraction of the corpus.
     */
    public const SEARCH_ELIGIBILITY_SECONDS = 86400;

    public function hasCurrentAllow(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
        ?int $maxAgeSeconds = null,
    ): bool {
        $decision = $this->decisions->find($workspace->getId(), $document, $user->getId());
        if ($decision === null || $decision->getSourceVersion() !== $document->getVersion()) {
            return false;
        }
        $ttl = $maxAgeSeconds ?? $this->cacheTtl();

        return $decision->getDecision() === SharePointAccessDecision::ALLOW
            && $decision->getCheckedAt() >= new \DateTimeImmutable(sprintf('-%d seconds', $ttl));
    }

    /** @param list<RagRemoteDocumentEntity> $documents @return array<string,SharePointAccessDecision> */
    public function currentDecisions(UserEntity $user, WorkspaceEntity $workspace, array $documents, ?int $maxAgeSeconds = null): array
    {
        $cutoff = new \DateTimeImmutable(sprintf('-%d seconds', $maxAgeSeconds ?? $this->cacheTtl()));
        $current = [];
        foreach ($this->decisions->findForDocuments($workspace->getId(), $documents, $user->getId()) as $decision) {
            $document = $decision->getDocument();
            if (!$decision->getWorkspace()->getId()->equals($workspace->getId())
                || !$decision->getUser()->getId()->equals($user->getId())
                || $decision->getSourceVersion() !== $document->getVersion()
                || $decision->getCheckedAt() < $cutoff) {
                continue;
            }
            $current[(string) $document->getId()] = $decision->getDecision();
        }
        return $current;
    }

    public function needsRefresh(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
    ): bool {
        return $this->refreshDueAt($user, $workspace, $document) <= new \DateTimeImmutable();
    }

    public function refreshDueAt(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
    ): \DateTimeImmutable {
        $decision = $this->decisions->find($workspace->getId(), $document, $user->getId());
        if ($decision === null || $decision->getSourceVersion() !== $document->getVersion()) {
            return new \DateTimeImmutable('@0');
        }
        $ttl = $decision->getDecision() === SharePointAccessDecision::UNKNOWN
            ? 30
            : $this->cacheTtl();

        return $decision->getCheckedAt()->modify(sprintf('+%d seconds', $ttl));
    }

    public function hasCurrentDeny(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
    ): bool {
        $decision = $this->decisions->find($workspace->getId(), $document, $user->getId());
        return $decision !== null
            && $decision->getDecision() === SharePointAccessDecision::DENY
            && $decision->getSourceVersion() === $document->getVersion()
            && !$this->needsRefresh($user, $workspace, $document);
    }

    public function verify(UserEntity $user, WorkspaceEntity $workspace, RagRemoteDocumentEntity $document): bool
    {
        $belongsToWorkspace = $workspace->getOwner()->getId()->equals($user->getId())
            || $workspace->hasUser($user);
        if (!$belongsToWorkspace || !$document->getWorkspace()->getId()->equals($workspace->getId())) {
            return false;
        }
        $connection = $document->getBinding()->getSite()->getConnection();
        if (!$connection->isActive() || !hash_equals($connection->getTenantId()->value, $document->getTenantId())) {
            return $this->record($user, $workspace, $document, SharePointAccessDecision::DENY, 'TENANT_OR_CONNECTION_MISMATCH');
        }
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $connection, $user);
        $clientId = $connection->getDelegatedClientId();
        if ($identity === null || !$identity->isActive() || $clientId === null) {
            return $this->record($user, $workspace, $document, SharePointAccessDecision::UNKNOWN, 'MICROSOFT_LINK_REQUIRED');
        }
        $credential = $this->credentials->findForWorkspaceIdentityAndApplication(
            $workspace->getId(),
            $connection,
            $identity,
            $clientId,
        );
        if ($credential === null || !$credential->isUsable()) {
            return $this->record($user, $workspace, $document, SharePointAccessDecision::UNKNOWN, 'MICROSOFT_RECONNECT_REQUIRED');
        }

        try {
            $item = $this->browser->itemWithinRoot(
                new GraphSecurityContext(
                    $workspace->getId(),
                    $connection->getId(),
                    $connection->getTenantId(),
                    $clientId,
                    GraphAccessMode::DELEGATED,
                    'effective_access',
                    $identity->getObjectId(),
                ),
                $document->getBinding()->getDrive(),
                $document->getItemId(),
                $document->getBinding()->getFolderItemId(),
            );
            if ($item->folder || !hash_equals($document->getItemId(), $item->id)) {
                return $this->record($user, $workspace, $document, SharePointAccessDecision::DENY, 'DOCUMENT_MISMATCH');
            }

            // Effective permission alone cannot authorize an obsolete passage.
            // Keep delegated uncertainty local to this user; source synchronization
            // remains responsible for the shared document/provenance lifecycle.
            $indexedEtag = $document->getEtag();
            if ($indexedEtag === null || $indexedEtag === '' || $item->etag === null || $item->etag === '') {
                return $this->record($user, $workspace, $document, SharePointAccessDecision::UNKNOWN, 'SOURCE_VERSION_UNCONFIRMED');
            }
            if (!hash_equals($indexedEtag, $item->etag)) {
                return $this->record($user, $workspace, $document, SharePointAccessDecision::UNKNOWN, 'SOURCE_VERSION_CHANGED');
            }

            return $this->record($user, $workspace, $document, SharePointAccessDecision::ALLOW, 'GRAPH_READ_CONFIRMED');
        } catch (GraphClientException $error) {
            if (in_array($error->httpStatus, [403, 404], true)) {
                return $this->record($user, $workspace, $document, SharePointAccessDecision::DENY, 'GRAPH_READ_DENIED');
            }
            return $this->uncertain($user, $workspace, $document, $error);
        } catch (Throwable $error) {
            return $this->uncertain($user, $workspace, $document, $error);
        }
    }

    /**
     * A technical failure says nothing about the member's rights. Keep a proof
     * that is still valid (at most the cache TTL old, the same window search
     * eligibility already trusts) instead of erasing it: a Graph or token
     * hiccup used to turn every fresh ALLOW into UNKNOWN. A refusal (403/404)
     * still wins immediately.
     */
    private function uncertain(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
        Throwable $error,
    ): bool {
        $this->logUncertain($workspace, $error);
        if ($this->hasCurrentAllow($user, $workspace, $document)) {
            return true;
        }

        return $this->record($user, $workspace, $document, SharePointAccessDecision::UNKNOWN, 'GRAPH_READ_UNCERTAIN');
    }

    /**
     * An uncertain decision hides documents from the member, so its cause must
     * be visible to operators. Class names and public codes only: never tokens
     * or Microsoft messages.
     */
    private function logUncertain(WorkspaceEntity $workspace, Throwable $error): void
    {
        $previous = $error->getPrevious();
        $this->logger?->warning('sharepoint_effective_access_uncertain', [
            'workspace_id' => (string) $workspace->getId(),
            'error_class' => $error::class,
            'origin' => basename($error->getFile()) . ':' . $error->getLine(),
            'public_code' => $error instanceof GraphClientException ? $error->publicCode : null,
            'http_status' => $error instanceof GraphClientException ? $error->httpStatus : null,
            'previous_class' => $previous !== null ? $previous::class : null,
        ]);
    }

    private function cacheTtl(): int
    {
        $processValue = getenv('SHAREPOINT_ACCESS_CACHE_TTL_SECONDS');
        $value = $processValue === false ? env('SHAREPOINT_ACCESS_CACHE_TTL_SECONDS', 900) : $processValue;
        $seconds = filter_var($value, FILTER_VALIDATE_INT);
        return $seconds === false ? 900 : max(60, $seconds);
    }

    private function record(
        UserEntity $user,
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
        SharePointAccessDecision $decision,
        string $reason,
    ): bool {
        $cached = $this->decisions->find($workspace->getId(), $document, $user->getId());
        if ($cached === null) {
            $this->decisions->add(new SharePointDocumentUserAccessEntity($workspace, $document, $user, $decision, $reason));
        } else {
            $cached->record($decision, $document->getVersion(), $reason);
        }
        $this->em->flush();
        $this->audit?->recordBestEffort(
            'sharepoint.document_effective_access',
            $decision === SharePointAccessDecision::ALLOW ? 'success' : 'failed',
            'user',
            (string) $user->getId(),
            'sharepoint_document',
            substr(hash('sha256', (string) $document->getId()), 0, 16),
            (string) $workspace->getId(),
            ['decision' => $decision->value, 'reason' => $reason],
        );

        return $decision === SharePointAccessDecision::ALLOW;
    }
}
