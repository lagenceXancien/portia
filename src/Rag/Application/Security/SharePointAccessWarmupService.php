<?php

declare(strict_types=1);

namespace Rag\Application\Security;

use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;

final readonly class SharePointAccessWarmupService
{
    public function __construct(
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private RagRemoteDocumentRepositoryInterface $documents,
        private SharePointEffectiveAccessService $access,
        private \Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface $cursors,
    ) {
    }

    public function warm(int $budget = 20): int
    {
        $budget = min(100, max(1, $budget));
        $checked = 0;
        $now = new \DateTimeImmutable();
        $pending = [];
        $after = $this->cursors->after('sharepoint_access');
        $page = $this->connections->listActiveAfter($after, 20);
        if ($page === [] && $after !== null) {
            $page = $this->connections->listActiveAfter(null, 20);
        }
        // Persist the selected page before remote work. A failing connection
        // cannot keep every later page out of the next scheduler run.
        $this->cursors->advance('sharepoint_access', $page === [] ? null : $page[array_key_last($page)]->getId());
        foreach ($page as $connection) {
            $workspace = $connection->getWorkspace();
            $documents = $this->documents->findReadyForWorkspace($workspace->getId(), 1000);
            foreach ($this->identities->listForWorkspaceConnection($workspace->getId(), $connection->getId()) as $identity) {
                if (!$identity->isActive()) {
                    continue;
                }
                $user = $identity->getUser();
                if (!$workspace->hasUser($user)) {
                    continue;
                }
                foreach ($documents as $document) {
                    $due = $this->access->refreshDueAt($user, $workspace, $document);
                    if ($due <= $now) {
                        $key = (string) $workspace->getId() . ':' . (string) $user->getId() . ':' . (string) $document->getId();
                        $pending[$key] = [$due, $user, $workspace, $document];
                    }
                }
            }
        }

        // First exhaust never-checked pairs, then oldest overdue proofs
        // across all scanned identities. Loop order cannot starve later users
        // when an earlier user's corpus takes longer than the cache TTL.
        usort($pending, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach (array_slice($pending, 0, $budget) as [, $user, $workspace, $document]) {
            $this->access->verify($user, $workspace, $document);
            $checked++;
        }

        return $checked;
    }
}
