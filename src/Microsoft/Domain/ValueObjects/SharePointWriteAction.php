<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum SharePointWriteAction: string
{
    case CREATE_FOLDER = 'create_folder';
    case UPLOAD_FILE = 'upload_file';
}
