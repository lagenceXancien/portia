<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use DomainException;
use Microsoft\Application\Graph\DelegatedWriteContextFactory;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * « Ranger dans SharePoint » (AX Brain and SharePoint, lot 6): a library
 * item goes to the SharePoint folder bound to its work folder, as the
 * person, with the person's rights. SharePoint's answer is the answer:
 * nothing is worked around.
 */
final class SharePointFiling
{
    public function __construct(
        private SharePointBindingRepositoryInterface $bindings,
        private DelegatedWriteContextFactory $contexts,
        private LibraryItemFiling $items,
        private SharePointWriteService $writes,
    ) {
    }

    /** @throws SharePointFilingRefusedException */
    public function file(
        UserEntity $actor,
        AbstractLibraryItemEntity $item,
        WorkFolderEntity $folder,
        string $idempotencyKey,
    ): SharePointWriteOperationEntity {
        $workspaceId = $folder->getWorkspace()->getId();
        $binding = $this->bindings->findForWorkspaceWorkFolder($workspaceId, $folder);
        if ($binding === null) {
            throw new SharePointFilingRefusedException(SharePointFilingRefusedException::FOLDER_NOT_BOUND);
        }
        try {
            $context = $this->contexts->create($workspaceId, $binding, $actor);
        } catch (DomainException $exception) {
            throw new SharePointFilingRefusedException(SharePointFilingRefusedException::DELEGATED_IDENTITY_REQUIRED);
        }
        $source = $this->items->source($item);
        try {
            return $this->writes->file($actor, $binding, $context, $source, $idempotencyKey);
        } catch (GraphClientException | DomainException $exception) {
            throw new SharePointFilingRefusedException(SharePointFilingRefusedException::WRITE_REFUSED);
        } finally {
            $source->close();
        }
    }
}
