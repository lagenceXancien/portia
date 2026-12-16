<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

use DomainException;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Where a SharePoint write may land: inside a bound folder (the Agents, the
 * import screens), or anywhere in a library the workspace owner connected
 * (« Ranger dans SharePoint », 24/11). Either way the write goes as the
 * person, so SharePoint's own rights still decide.
 */
final readonly class SharePointWriteTarget
{
    private function __construct(
        public WorkspaceEntity $workspace,
        public SharePointDriveSelectionEntity $drive,
        public string $rootItemId,
        public string $displayPath,
        public ?SharePointBindingEntity $binding,
    ) {
    }

    public static function ofBinding(SharePointBindingEntity $binding): self
    {
        return new self(
            $binding->getWorkspace(),
            $binding->getDrive(),
            $binding->getFolderItemId(),
            $binding->getDisplayPath(),
            $binding,
        );
    }

    /** A whole connected library: any folder in it, never outside it. */
    public static function ofDrive(SharePointDriveSelectionEntity $drive): self
    {
        $root = $drive->getRootItemId();
        if ($root === null || $root === '') {
            throw new DomainException('SharePoint library root is unknown.');
        }

        return new self($drive->getWorkspace(), $drive, $root, $drive->getDisplayName(), null);
    }

    public function site(): SharePointSiteConnectionEntity
    {
        return $this->drive->getSite();
    }

    /** Stable key for idempotency and the confirmation hash. */
    public function key(): string
    {
        return $this->binding !== null
            ? (string) $this->binding->getId()
            : 'drive:' . (string) $this->drive->getId();
    }

    public function isActive(): bool
    {
        return $this->drive->getState() === SharePointResourceState::ACTIVE
            && ($this->binding === null || $this->binding->getState() === SharePointResourceState::ACTIVE);
    }
}
