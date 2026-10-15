<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

final readonly class SharePointDrive
{
    public function __construct(public string $id, public string $displayName, public string $webUrl, public string $type = 'documentLibrary')
    {
    }
}
