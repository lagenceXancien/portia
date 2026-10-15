<?php

declare(strict_types=1);

namespace Access\Domain\Services;

use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PublicationState;
use Access\Domain\ValueObjects\ResourceType;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class AccessResourceDescriptor
{
    public function __construct(
        public object $resource,
        public ResourceType $type,
        public Id $id,
        public ?WorkspaceEntity $workspace,
        public ?UserEntity $owner,
        public ?WorkFolderEntity $folder,
        public PublicationState $publication,
        public bool $supportsComments = false,
        public bool $trashed = false,
    ) {
    }

    public function minimumRole(AccessCapability $capability): ?AccessRole
    {
        if ($capability === AccessCapability::COMMENT && !$this->supportsComments) {
            return null;
        }

        if (
            $this->type === ResourceType::VISUAL_STUDIO_PROJECT
            && $capability === AccessCapability::USE
        ) {
            return AccessRole::EDITOR;
        }

        return $capability->minimumRole();
    }
}
