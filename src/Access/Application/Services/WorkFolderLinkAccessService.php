<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\LinkShareMode;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\PublicationState;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessResourceResolver;
use DomainException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;

final class WorkFolderLinkAccessService
{
    public function __construct(
        private ResourceAccessGrantRepositoryInterface $grants,
        private AccessDecisionService $access,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessResourceResolver $resolver,
        private SecurityAuditTrail $audit,
    ) {
    }

    /** @return array<string,mixed> */
    public function preview(
        UserEntity $actor,
        WorkFolderEntity $folder,
        ResourceType $targetType,
        object $target,
    ): array {
        $targetDescriptor = $this->descriptors->describe($target, $targetType);
        $crossWorkspace = $targetDescriptor->workspace !== null
            && !$targetDescriptor->workspace->getId()->equals($folder->getWorkspace()->getId());
        $published = in_array($targetDescriptor->publication, [
            PublicationState::PUBLIC,
            PublicationState::PUBLIC_LINK,
            PublicationState::SYSTEM,
        ], true);
        if (
            !$published
            && !$this->access->isGranted(AccessCapability::READ, $actor, $target, $targetType)
        ) {
            throw new DomainException('Linked object was not found.');
        }
        if ($crossWorkspace && !$published) {
            throw new DomainException('Private cross-workspace links are forbidden.');
        }

        $canManage = !$crossWorkspace
            && $this->access->isGranted(AccessCapability::SHARE, $actor, $target, $targetType);
        $allowed = [strtoupper(LinkShareMode::LOCKED->value)];
        if ($canManage && !$published) {
            $allowed[] = strtoupper(LinkShareMode::VIEWER->value);
            $allowed[] = strtoupper(LinkShareMode::FOLDER_ROLE->value);
        }

        return [
            'object' => 'work_folder_link_access_preview',
            'folder_id' => (string) $folder->getId(),
            'target' => [
                'type' => strtoupper($targetDescriptor->type->value),
                'id' => (string) $targetDescriptor->id,
                'publication' => strtoupper($targetDescriptor->publication->value),
            ],
            'can_manage_target' => $canManage,
            'cross_workspace' => $crossWorkspace,
            'allowed_modes' => $allowed,
            'default_mode' => $canManage && !$published
                ? strtoupper(LinkShareMode::VIEWER->value)
                : strtoupper(LinkShareMode::LOCKED->value),
        ];
    }

    public function apply(
        UserEntity $actor,
        WorkFolderLinkEntity $link,
        object $target,
        LinkShareMode $mode,
    ): void {
        $targetType = $link->getType()->resourceType();
        $preview = $this->preview($actor, $link->getFolder(), $targetType, $target);
        if (!in_array(strtoupper($mode->value), $preview['allowed_modes'], true)) {
            throw new DomainException('The selected link sharing mode is not allowed.');
        }

        $this->materialize($actor, $link, $target, $mode);
    }

    public function remove(WorkFolderLinkEntity $link): int
    {
        $removed = $this->grants->removeOrigin(self::origin($link));
        $this->access->invalidateCache();
        return $removed;
    }

    public function reconcile(WorkFolderLinkEntity $link, UserEntity $actor): void
    {
        $targetType = $link->getType()->resourceType();
        $target = $this->resolver->resolve($targetType, $link->getResourceId());
        $descriptor = $this->descriptors->describe($target, $targetType);
        if (
            $descriptor->workspace !== null
            && !$descriptor->workspace->getId()->equals($link->getFolder()->getWorkspace()->getId())
        ) {
            $this->grants->removeOrigin(self::origin($link));
            $this->access->invalidateCache();
            return;
        }

        $this->materialize($actor, $link, $target, $link->getShareMode());
    }

    public static function origin(WorkFolderLinkEntity $link): string
    {
        return 'work_folder_link:' . (string) $link->getId();
    }

    private function materialize(
        UserEntity $actor,
        WorkFolderLinkEntity $link,
        object $target,
        LinkShareMode $mode,
    ): void {
        $targetType = $link->getType()->resourceType();

        $origin = self::origin($link);
        $this->grants->removeOrigin($origin);
        $link->setShareMode($mode);
        if ($mode === LinkShareMode::LOCKED) {
            $this->record($actor, $link, $mode, 0);
            $this->access->invalidateCache();
            return;
        }

        $targetDescriptor = $this->descriptors->describe($target, $targetType);
        $principals = $this->folderPrincipals($link->getFolder());
        $created = 0;
        foreach ($principals as $principal) {
            $role = $mode === LinkShareMode::VIEWER
                ? AccessRole::VIEWER
                : $principal['role']->asLinkedRole();
            if ($role === AccessRole::COMMENTER && !$targetDescriptor->supportsComments) {
                $role = AccessRole::VIEWER;
            }
            $this->grants->add(new ResourceAccessGrantEntity(
                $targetDescriptor->workspace ?? $link->getFolder()->getWorkspace(),
                $targetDescriptor->type,
                $targetDescriptor->id,
                $principal['type'],
                $principal['id'],
                $role,
                $actor,
                $origin,
            ));
            $created++;
        }

        $this->record($actor, $link, $mode, $created);
        $this->access->invalidateCache();
    }

    /**
     * @return list<array{type:PrincipalType,id:\Shared\Domain\ValueObjects\Id,role:AccessRole}>
     */
    private function folderPrincipals(WorkFolderEntity $folder): array
    {
        $principals = [];
        $cursor = $folder;
        $seen = [];
        $cut = false;
        while ($cursor instanceof WorkFolderEntity) {
            // Above a folder reserved to certain people, only the owners still reach it (decision 5 of « Projets »).
            foreach ($cut ? [] : $this->grants->ofResource(ResourceType::WORK_FOLDER, $cursor->getId()) as $grant) {
                $key = $grant->getPrincipalType()->value . ':' . (string) $grant->getPrincipalId();
                $existing = $principals[$key]['role'] ?? null;
                if ($existing === null || $grant->getRole()->level() > $existing->level()) {
                    $principals[$key] = [
                        'type' => $grant->getPrincipalType(),
                        'id' => $grant->getPrincipalId(),
                        'role' => $grant->getRole(),
                    ];
                }
            }

            $owner = $cursor->getOwner();
            if ($owner !== null && $folder->getWorkspace()->hasUser($owner)) {
                $key = PrincipalType::USER->value . ':' . (string) $owner->getId();
                $principals[$key] ??= [
                    'type' => PrincipalType::USER,
                    'id' => $owner->getId(),
                    'role' => AccessRole::EDITOR,
                ];
            }

            $id = (string) $cursor->getId();
            if (isset($seen[$id])) {
                break;
            }
            $seen[$id] = true;
            $cut = $cut || $cursor->isRestricted();
            $cursor = $cursor->getParent();
        }

        return array_values($principals);
    }

    private function record(
        UserEntity $actor,
        WorkFolderLinkEntity $link,
        LinkShareMode $mode,
        int $grantCount,
    ): void {
        $this->audit->recordBestEffort(
            'access.link_propagation',
            'success',
            'user',
            (string) $actor->getId(),
            'work_folder_link',
            (string) $link->getId(),
            (string) $link->getFolder()->getWorkspace()->getId(),
            ['mode' => $mode->value, 'grant_count' => $grantCount],
        );
    }
}
