<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use DomainException;
use Microsoft\Application\Graph\DelegatedWriteContextFactory;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Microsoft\Domain\ValueObjects\SharePointWriteTarget;
use User\Domain\Entities\UserEntity;

/**
 * « Ranger dans SharePoint » (24/11): a library item goes to the folder the
 * person chose in a library the workspace owner connected, as the person,
 * with the person's rights. SharePoint's answer is the answer: nothing is
 * worked around, and nothing is bound or imported.
 */
final class SharePointFiling
{
    public function __construct(
        private DelegatedWriteContextFactory $contexts,
        private LibraryItemFiling $items,
        private SharePointWriteService $writes,
    ) {
    }

    /** @throws SharePointFilingRefusedException */
    public function file(
        UserEntity $actor,
        AbstractLibraryItemEntity $item,
        SharePointDriveSelectionEntity $drive,
        string $folderItemId,
        string $idempotencyKey,
    ): SharePointWriteOperationEntity {
        try {
            $target = SharePointWriteTarget::ofDrive($drive);
            $context = $this->contexts->create($drive->getWorkspace()->getId(), $target, $actor);
        } catch (DomainException) {
            throw new SharePointFilingRefusedException(SharePointFilingRefusedException::DELEGATED_IDENTITY_REQUIRED);
        }
        $source = $this->items->source($item);
        try {
            return $this->writes->file($actor, $target, $context, $source, $idempotencyKey, $folderItemId);
        } catch (GraphClientException | DomainException) {
            throw new SharePointFilingRefusedException(SharePointFilingRefusedException::WRITE_REFUSED);
        } finally {
            $source->close();
        }
    }
}
