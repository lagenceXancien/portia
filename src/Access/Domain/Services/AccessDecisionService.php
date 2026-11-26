<?php

declare(strict_types=1);

namespace Access\Domain\Services;

use Access\Application\Services\AdminOverrideAuditService;
use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\AccessScope;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\PublicationState;
use Access\Domain\ValueObjects\ResourceType;
use Ai\Application\Services\MeetingReportService;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Psr\Log\LoggerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

final class AccessDecisionService
{
    private bool $requestCacheEnabled = false;

    /** @var array<string,array<string,list<ResourceAccessGrantEntity>>> */
    private array $workspaceGrantCache = [];

    public function __construct(
        private ResourceAccessGrantRepositoryInterface $grants,
        private AccessResourceDescriptorFactory $descriptors,
        private ?AdminOverrideAuditService $adminAudit = null,
        private ?LoggerInterface $logger = null,
        private ?WorkspaceMembershipRepositoryInterface $memberships = null,
        private ?LibraryItemRepositoryInterface $items = null,
    ) {
    }

    /** A meeting's shared report is decided as its meeting is (29/10). */
    private function governing(object $resource): object
    {
        $meetingId = $resource instanceof DocumentEntity ? $resource->getMeta(MeetingReportService::META) : null;
        if (!is_string($meetingId) || $meetingId === '' || $this->items === null) {
            return $resource;
        }

        try {
            $meeting = $this->items->ofId(new Id($meetingId));
        } catch (\Throwable) {
            return $resource;
        }

        return $meeting instanceof TranscriptionEntity
            && $meeting->getWorkspace()->getId()->equals($resource->getWorkspace()->getId())
            ? $meeting
            : $resource;
    }

    public function beginRequest(): void
    {
        $this->workspaceGrantCache = [];
        $this->requestCacheEnabled = true;
        $this->adminAudit?->beginRequest();
    }

    public function endRequest(): void
    {
        $this->workspaceGrantCache = [];
        $this->requestCacheEnabled = false;
    }

    public function invalidateCache(): void
    {
        $this->workspaceGrantCache = [];
    }

    public function decide(
        UserEntity $user,
        object $resource,
        ?ResourceType $type = null,
        ?AccessCapability $requestedCapability = null,
    ): AccessDecision {
        $resource = $this->governing($resource);
        $descriptor = $this->descriptors->describe($resource, $type);

        // Opening the users' content needs admin.content.bypass (admin roles, lot 4).
        $isAdmin = $user->canAdmin(AdminPermission::CONTENT_BYPASS);
        $membership = $descriptor->workspace === null
            ? null
            : $this->memberships?->findForWorkspaceAndUser(
                $descriptor->workspace->getId(),
                $user->getId(),
            );
        $member = $descriptor->workspace === null
            || $descriptor->workspace->getOwner()->getId()->equals($user->getId())
            || ($membership === null
                ? $descriptor->workspace->hasUser($user)
                : $membership->isActive());
        $state = $this->stateFor($user, $descriptor, $member, false);
        $inherited = [];

        $folder = $descriptor->folder;
        $seen = [];
        $blockedByTrashedAncestor = false;
        // A folder reserved to certain people (decision 5 of « Projets »): above it, only the owners still reach it.
        $cut = $resource instanceof WorkFolderEntity && $resource->isRestricted();
        while ($folder instanceof WorkFolderEntity) {
            $folderId = (string) $folder->getId();
            if (isset($seen[$folderId])) {
                break;
            }
            $seen[$folderId] = true;

            $folderDescriptor = $this->descriptors->describe($folder);
            if ($folderDescriptor->trashed) {
                $blockedByTrashedAncestor = true;
            }
            $folderState = $this->stateFor($user, $folderDescriptor, $member, true);
            if ($cut) {
                $folderState = [
                    'role' => $folderState['owned'],
                    'workspaceRole' => null,
                    'owned' => $folderState['owned'],
                    'hasUserGrant' => false,
                    'hasWorkspaceGrant' => false,
                ];
            }
            if ($folderState['role'] !== null) {
                $state['role'] = AccessRole::highest($state['role'], $folderState['role']);
                $inherited[] = [
                    'type' => strtoupper(ResourceType::WORK_FOLDER->value),
                    'id' => $folderId,
                    'name' => (string) $folder->getName(),
                    'role' => strtoupper($folderState['role']->value),
                ];
            }
            $state['workspaceRole'] = AccessRole::highest(
                $state['workspaceRole'],
                $folderState['workspaceRole'],
            );
            $state['owned'] = $this->higher($state['owned'], $folderState['owned']);
            $state['hasUserGrant'] = $state['hasUserGrant'] || $folderState['hasUserGrant'];
            $state['hasWorkspaceGrant'] = $state['hasWorkspaceGrant'] || $folderState['hasWorkspaceGrant'];
            $cut = $cut || $folder->isRestricted();
            $folder = $folder->getParent();
        }

        // The role this user would hold without their platform privilege. It
        // decides nothing here — it only answers the question the override
        // journal exists to answer: did being an admin actually change the
        // outcome? Auditing on `$isAdmin` alone logged an admin reading their
        // own private resources, once per serialized row, and buried the real
        // bypasses under hundreds of entries.
        $naturalRole = $this->normalizeRole($state['role'], $descriptor);
        if (method_exists($resource, 'hasMeta') && $resource->hasMeta('agent_privacy_review')) { $naturalRole = null; }
        // The workspace role caps only what others shared: what a member created
        // stays theirs in full. A member without a role counts as an editor (trou n°5).
        $isWorkspaceOwner = $descriptor->workspace?->getOwner()->getId()->equals($user->getId()) ?? false;
        if ($member && !$isWorkspaceOwner) {
            $naturalRole = $this->higher(
                $this->capByMembership($naturalRole, $membership?->getRole() ?? WorkspaceMembershipRole::EDITOR),
                $this->normalizeRole($state['owned'], $descriptor),
            );
        }
        if (
            ($descriptor->trashed && $naturalRole !== AccessRole::OWNER)
            || $blockedByTrashedAncestor
        ) {
            $naturalRole = null;
        }

        $role = $isAdmin ? AccessRole::ADMIN : $naturalRole;
        $scope = $state['hasWorkspaceGrant']
            ? AccessScope::WORKSPACE
            : ($state['hasUserGrant'] ? AccessScope::RESTRICTED : AccessScope::PRIVATE);
        if ($isAdmin && $this->isAdminBypass($descriptor, $naturalRole, $requestedCapability)) {
            $this->adminAudit?->record($user, $descriptor, $scope, $requestedCapability);
        }

        $decision = $this->decisionForRole(
            $descriptor,
            $role,
            $scope,
            $state['workspaceRole'],
            $inherited,
        );
        if ($requestedCapability !== null && !$decision->grants($requestedCapability)) {
            $this->logger?->warning('access_denial_total', [
                'metric' => 'access_denial_total',
                'resource_type' => $descriptor->type->value,
                'resource_id' => (string) $descriptor->id,
                'workspace_id' => $descriptor->workspace ? (string) $descriptor->workspace->getId() : null,
                'user_id' => (string) $user->getId(),
                'capability' => $requestedCapability->value,
                'policy_mode' => AccessPolicyMode::current()->value,
            ]);
        }

        return $decision;
    }

    public function isGranted(
        AccessCapability $capability,
        UserEntity $user,
        object $resource,
        ?ResourceType $type = null,
    ): bool {
        return $this->decide($user, $resource, $type, $capability)->grants($capability);
    }

    public function compareLegacyDecision(
        bool $legacyGranted,
        AccessCapability $capability,
        UserEntity $user,
        object $resource,
        ?ResourceType $type = null,
    ): void {
        if (AccessPolicyMode::current() !== AccessPolicyMode::SHADOW) {
            return;
        }

        try {
            $decision = $this->decide($user, $resource, $type, $capability);
            $newGranted = $decision->grants($capability);
            if ($newGranted === $legacyGranted) {
                return;
            }

            $descriptor = $this->descriptors->describe($resource, $type);
            $this->logger?->warning('access_shadow_difference_total', [
                'metric' => 'access_shadow_difference_total',
                'resource_type' => $descriptor->type->value,
                'resource_id' => (string) $descriptor->id,
                'workspace_id' => $descriptor->workspace ? (string) $descriptor->workspace->getId() : null,
                'user_id' => (string) $user->getId(),
                'capability' => $capability->value,
                'legacy_granted' => $legacyGranted,
                'new_granted' => $newGranted,
                'effective_role' => $decision->role?->value,
            ]);
        } catch (\Throwable $exception) {
            $this->logger?->error('access_shadow_error_total', [
                'metric' => 'access_shadow_error_total',
                'resource_class' => $resource::class,
                'user_id' => (string) $user->getId(),
                'capability' => $capability->value,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @return array{
     *   role:?AccessRole,
     *   workspaceRole:?AccessRole,
     *   owned:?AccessRole,
     *   hasUserGrant:bool,
     *   hasWorkspaceGrant:bool
     * }
     */
    private function stateFor(
        UserEntity $user,
        AccessResourceDescriptor $descriptor,
        bool $member,
        bool $inherited,
    ): array {
        $role = null;
        $workspaceRole = null;
        $hasUserGrant = false;
        $hasWorkspaceGrant = false;

        if ($member && $descriptor->owner?->getId()->equals($user->getId())) {
            $role = $inherited ? AccessRole::MANAGER : AccessRole::OWNER;
        }
        $owned = $role;

        // External publication is deliberately independent from internal
        // access. Only SYSTEM resources retain their product-wide read role;
        // PUBLIC/PUBLIC_LINK are resolved exclusively by their public routes.
        if ($descriptor->publication === PublicationState::SYSTEM) {
            $role = AccessRole::highest($role, AccessRole::VIEWER);
        }

        foreach ($this->resourceGrants($descriptor) as $grant) {
            if (!$grant instanceof ResourceAccessGrantEntity) {
                continue;
            }
            if (
                $descriptor->workspace === null
                || !$grant->getWorkspace()->getId()->equals($descriptor->workspace->getId())
            ) {
                continue;
            }

            if ($grant->getPrincipalType() === PrincipalType::WORKSPACE) {
                if (
                    $descriptor->workspace !== null
                    && $grant->getPrincipalId()->equals($descriptor->workspace->getId())
                ) {
                    $hasWorkspaceGrant = true;
                    $workspaceRole = AccessRole::highest($workspaceRole, $grant->getRole());
                    if ($member) {
                        $role = AccessRole::highest($role, $grant->getRole());
                    }
                }
                continue;
            }

            $hasUserGrant = true;
            if ($member && $grant->getPrincipalId()->equals($user->getId())) {
                $role = AccessRole::highest($role, $grant->getRole());
            }
        }

        if (
            $member
            && $hasWorkspaceGrant
            && $descriptor->workspace?->getOwner()->getId()->equals($user->getId())
        ) {
            $role = AccessRole::highest($role, AccessRole::MANAGER);
        }

        if ($inherited && $role === AccessRole::OWNER) {
            $role = AccessRole::MANAGER;
        }

        return compact('role', 'workspaceRole', 'owned', 'hasUserGrant', 'hasWorkspaceGrant');
    }

    /** @return list<ResourceAccessGrantEntity> */
    private function resourceGrants(AccessResourceDescriptor $descriptor): array
    {
        if (!$this->requestCacheEnabled || $descriptor->workspace === null) {
            return $this->grants->ofResource($descriptor->type, $descriptor->id);
        }

        $workspaceKey = (string) $descriptor->workspace->getId();
        if (!isset($this->workspaceGrantCache[$workspaceKey])) {
            $indexed = [];
            foreach ($this->grants->ofWorkspace($descriptor->workspace) as $grant) {
                $key = $grant->getResourceType()->canonical()->value . ':' . (string) $grant->getResourceId();
                $indexed[$key][] = $grant;
            }
            $this->workspaceGrantCache[$workspaceKey] = $indexed;
        }

        $resourceKey = $descriptor->type->canonical()->value . ':' . (string) $descriptor->id;
        return $this->workspaceGrantCache[$workspaceKey][$resourceKey] ?? [];
    }

    private function normalizeRole(
        ?AccessRole $role,
        AccessResourceDescriptor $descriptor,
    ): ?AccessRole {
        if ($role === AccessRole::COMMENTER && !$descriptor->supportsComments) {
            return AccessRole::VIEWER;
        }

        return $role;
    }

    private function higher(?AccessRole $first, ?AccessRole $second): ?AccessRole
    {
        if ($first === null || $second === null) {
            return $first ?? $second;
        }

        return $first->level() >= $second->level() ? $first : $second;
    }

    private function capByMembership(
        ?AccessRole $role,
        WorkspaceMembershipRole $membershipRole,
    ): ?AccessRole {
        if ($role === null) {
            return null;
        }

        // A reader reads what is shared with them. An editor keeps a « manager »
        // share chosen for them on one resource; the manager role adds the workspace settings.
        $cap = match ($membershipRole) {
            WorkspaceMembershipRole::VIEWER => AccessRole::VIEWER,
            WorkspaceMembershipRole::EDITOR, WorkspaceMembershipRole::MANAGER => AccessRole::MANAGER,
        };

        return $role->level() > $cap->level() ? $cap : $role;
    }

    /**
     * Whether the platform privilege actually granted something the user's own
     * standing would have refused.
     *
     * With no capability named the caller is inspecting rather than acting, so
     * the question becomes whether they had any standing at all. A capability
     * the resource does not support (`minimumRole()` returning null) is
     * refused to admins too, so nothing was bypassed there either.
     */
    private function isAdminBypass(
        AccessResourceDescriptor $descriptor,
        ?AccessRole $naturalRole,
        ?AccessCapability $requestedCapability,
    ): bool {
        if ($requestedCapability === null) {
            return $naturalRole === null;
        }

        $required = $descriptor->minimumRole($requestedCapability);
        if ($required === null) {
            return false;
        }

        return $naturalRole === null || !$naturalRole->includes($required);
    }

    /** @param list<array{type:string,id:string,name?:string,role:string}> $inherited */
    private function decisionForRole(
        AccessResourceDescriptor $descriptor,
        ?AccessRole $role,
        AccessScope $scope,
        ?AccessRole $workspaceRole,
        array $inherited = [],
    ): AccessDecision {
        $capabilities = [];
        foreach (AccessCapability::cases() as $capability) {
            $required = $descriptor->minimumRole($capability);
            $capabilities[$capability->value] = $role !== null
                && $required !== null
                && $role->includes($required);
        }

        return new AccessDecision(
            $role,
            $scope,
            $workspaceRole,
            $descriptor->publication,
            $capabilities,
            $inherited,
        );
    }
}
