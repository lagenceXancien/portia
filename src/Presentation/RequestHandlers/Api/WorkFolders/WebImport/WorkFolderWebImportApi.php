<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebImport;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;
use Presentation\RequestHandlers\Api\WorkFolders\WorkFoldersApi;

#[Path('/work-folders/[uuid:folder_id]/web-import')]
abstract class WorkFolderWebImportApi extends WorkFoldersApi
{
    use AuthorizesWorkFolderAccess;
    use FindsWorkFolder;
}
