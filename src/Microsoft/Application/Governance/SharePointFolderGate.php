<?php

declare(strict_types=1);

namespace Microsoft\Application\Governance;

use Access\Domain\Services\FolderVisibilityGateInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Psr\SimpleCache\CacheInterface;
use Rag\Application\Services\AxBrainSwitch;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * SharePoint's rights decide who sees a bound folder (AX Brain and
 * SharePoint, lot 4). The question is put to SharePoint with the person's
 * own Microsoft identity, and the answer is kept a few minutes per person
 * and per folder so that lists do not call Microsoft at every display. A
 * member without a linked Microsoft account sees no bound folder. An
 * unbound folder keeps the workspace's sharing. When AX Brain is off for
 * the workspace, nothing is hidden.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the binding, the identity, the credential, the library and the cache
 */
final class SharePointFolderGate implements FolderVisibilityGateInterface
{
    public const ALLOW = 'allow';
    public const DENY = 'deny';
    public const UNKNOWN = 'unknown';

    private const UNKNOWN_TTL = 30;
    private const DEFAULT_TTL = 900;
    private const DEFAULT_BUDGET = 40;

    /** @var array<string, string> Decisions already taken during this request */
    private array $memo = [];

    private int $liveChecks = 0;

    public function __construct(
        private SharePointBindingRepositoryInterface $bindings,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private DelegatedCredentialRepositoryInterface $credentials,
        private SharePointBrowserInterface $browser,
        private CacheInterface $cache,
        private ?AxBrainSwitch $axBrain = null,
    ) {
    }

    public function allows(UserEntity $user, WorkFolderEntity $folder): bool
    {
        $workspace = $folder->getWorkspace();
        if (!$this->enforced($workspace)) {
            return true;
        }
        for ($current = $folder; $current !== null; $current = $current->getParent()) {
            $binding = $this->bindings->findForWorkspaceWorkFolder($workspace->getId(), $current);
            if ($binding !== null && $this->decision($user, $binding) !== self::ALLOW) {
                return false;
            }
        }

        return true;
    }

    public function hiddenFolderIds(UserEntity $user, WorkspaceEntity $workspace): array
    {
        if (!$this->enforced($workspace)) {
            return [];
        }
        $hidden = [];
        foreach ($this->bindings->listActiveForWorkspace($workspace->getId()) as $binding) {
            if ($this->decision($user, $binding) !== self::ALLOW) {
                $hidden[] = $binding->getWorkFolder()->getId();
            }
        }

        return $hidden;
    }

    /**
     * What SharePoint says about this person and this folder: from the
     * request's memory, else the cache, else Microsoft, within a budget of
     * live calls per request. Over budget, the answer is unknown and the
     * folder stays hidden until the next request or the warm-up.
     */
    public function decision(UserEntity $user, SharePointBindingEntity $binding, ?int $budget = null): string
    {
        if ($binding->getState() !== SharePointResourceState::ACTIVE) {
            return self::ALLOW;
        }
        $key = $this->key($user, $binding);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $cached = $this->cached($key);
        if ($cached !== null) {
            return $this->memo[$key] = $cached;
        }
        if ($this->liveChecks >= ($budget ?? $this->budget())) {
            return self::UNKNOWN;
        }
        $this->liveChecks++;
        $decision = $this->ask($user, $binding);
        $this->remember($key, $decision);

        return $this->memo[$key] = $decision;
    }

    /** The live question, as the person: can they open the SharePoint folder? */
    private function ask(UserEntity $user, SharePointBindingEntity $binding): string
    {
        $context = $this->contextOf($user, $binding);
        if ($context === null) {
            return self::DENY;
        }
        try {
            $root = $binding->getFolderItemId();
            $item = $this->browser->itemWithinRoot($context, $binding->getDrive(), $root, $root);

            return $item->folder ? self::ALLOW : self::DENY;
        } catch (GraphClientException $error) {
            return in_array($error->httpStatus, [403, 404], true) ? self::DENY : self::UNKNOWN;
        } catch (Throwable) {
            return self::UNKNOWN;
        }
    }

    /**
     * The person's own Microsoft identity on the site's organization, with
     * a usable consent; null means SharePoint cannot be asked as them.
     */
    private function contextOf(UserEntity $user, SharePointBindingEntity $binding): ?GraphSecurityContext
    {
        $workspaceId = $binding->getWorkspace()->getId();
        $connection = $binding->getSite()->getConnection();
        $clientId = $connection->getDelegatedClientId();
        if ($clientId === null || !$connection->isActive()) {
            return null;
        }
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspaceId, $connection, $user);
        if ($identity === null || !$identity->isActive()) {
            return null;
        }
        $credential = $this->credentials
            ->findForWorkspaceIdentityAndApplication($workspaceId, $connection, $identity, $clientId);
        if ($credential === null || !$credential->isUsable()) {
            return null;
        }

        return new GraphSecurityContext(
            $workspaceId,
            $connection->getId(),
            $connection->getTenantId(),
            $clientId,
            GraphAccessMode::DELEGATED,
            'folder_access',
            $identity->getObjectId(),
        );
    }

    private function enforced(WorkspaceEntity $workspace): bool
    {
        return $this->axBrain === null || (bool) $this->axBrain->flags($workspace)['active'];
    }

    private function cached(string $key): ?string
    {
        try {
            $value = $this->cache->get($key);
        } catch (Throwable) {
            return null;
        }

        return in_array($value, [self::ALLOW, self::DENY], true) ? $value : null;
    }

    private function remember(string $key, string $decision): void
    {
        try {
            $this->cache->set($key, $decision, $decision === self::UNKNOWN ? self::UNKNOWN_TTL : $this->ttl());
        } catch (Throwable) {
            // A cache that cannot write only costs another question to Microsoft.
        }
    }

    private function key(UserEntity $user, SharePointBindingEntity $binding): string
    {
        return 'sp_folder_access_' . hash('sha256', implode('|', [
            (string) $binding->getWorkspace()->getId(),
            (string) $binding->getId(),
            (string) $user->getId(),
        ]));
    }

    /** The lifetime of the proofs on documents too: SHAREPOINT_ACCESS_CACHE_TTL_SECONDS, 15 minutes by default. */
    private function ttl(): int
    {
        return max(60, (int) (env('SHAREPOINT_ACCESS_CACHE_TTL_SECONDS') ?: self::DEFAULT_TTL));
    }

    private function budget(): int
    {
        return max(1, (int) (env('SHAREPOINT_FOLDER_ACCESS_BUDGET') ?: self::DEFAULT_BUDGET));
    }
}
