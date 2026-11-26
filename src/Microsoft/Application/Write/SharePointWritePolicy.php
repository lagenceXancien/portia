<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use DomainException;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Microsoft\Domain\ValueObjects\SharePointWriteTarget;

final class SharePointWritePolicy
{
    private const RESERVED = ['CON', 'PRN', 'AUX', 'NUL', 'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9', 'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9'];

    public function __construct(
        private GraphCapabilityGateInterface $gate,
        private SharePointBrowserInterface $browser,
    ) {
    }

    /**
     * A write goes as the person, to an active site that allows delegated
     * writing, inside the target: the bound folder, or the connected
     * library (« Ranger dans SharePoint »). SharePoint then applies the
     * person's own rights.
     */
    public function assertWritable(
        GraphSecurityContext $context,
        SharePointBindingEntity|SharePointWriteTarget $target,
        string $parentItemId,
        string $name,
    ): void {
        $target = $target instanceof SharePointBindingEntity ? SharePointWriteTarget::ofBinding($target) : $target;
        $site = $target->site();
        if (
            $context->mode !== GraphAccessMode::DELEGATED
            || !$target->workspace->getId()->equals($context->workspaceId)
            || !$target->isActive()
            || !$site->isActive()
            || $site->getDelegatedRole() !== SelectedGrantRole::WRITE
            || $site->getServiceRole() !== SelectedGrantRole::READ
        ) {
            throw new DomainException('SharePoint write target is unavailable.');
        }
        $this->assertName($name);
        $this->gate->assertAllowed($context, GraphCapability::WRITE);
        $parent = $this->browser->itemWithinRoot(
            $context,
            $target->drive,
            $parentItemId,
            $target->rootItemId,
        );
        if (!$parent->folder) {
            throw new DomainException('SharePoint write parent must be a folder within the binding root.');
        }
    }

    public function assertName(string $name): void
    {
        $name = trim($name);
        $base = strtoupper(pathinfo($name, PATHINFO_FILENAME));
        if (
            $name === '' || mb_strlen($name) > 255 || $name !== rtrim($name, " .")
            || preg_match('/["*:<>?\\\\\/|#%]/u', $name) === 1
            || str_contains($name, '..') || in_array($base, self::RESERVED, true)
        ) {
            throw new DomainException('SharePoint name is not allowed.');
        }
    }
}
