<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use DomainException;

final class SharePointWorkFolderAlreadyBoundException extends DomainException
{
    public function __construct()
    {
        parent::__construct('This WorkFolder already has a different SharePoint binding.');
    }
}
