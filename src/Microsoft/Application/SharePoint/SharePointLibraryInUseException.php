<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use DomainException;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;

/** A library cannot be left while an Avatawork folder is bound to it (AX Brain and SharePoint, lot 2). */
final class SharePointLibraryInUseException extends DomainException
{
    public function __construct(public readonly SharePointDriveSelectionEntity $drive)
    {
        parent::__construct('This SharePoint library is used by a folder of the workspace.');
    }
}
