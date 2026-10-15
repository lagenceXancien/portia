<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;

final class SharePointServiceReader
{
    public function __construct(private GraphClientInterface $graph)
    {
    }
    /** @return list<array<string,mixed>> */
    public function children(GraphSecurityContext $context, SharePointDriveSelectionEntity $drive, string $parentId): array
    {
        if ($context->mode !== GraphAccessMode::SERVICE || !$drive->getWorkspace()->getId()->equals($context->workspaceId)) {
            throw new GraphClientException('SHAREPOINT_SERVICE_CONTEXT_INVALID', 'SharePoint service context is unavailable.');
        }
        return $this->graph->paginate($context, GraphCapability::IMPORT, new GraphRequest('GET', '/v1.0/drives/' . rawurlencode($drive->getDriveId()) . '/items/' . rawurlencode($parentId) . '/children?$select=id,eTag,lastModifiedDateTime,file,folder'), 20, 1000);
    }
}
