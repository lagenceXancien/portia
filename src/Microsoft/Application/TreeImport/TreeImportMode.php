<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** What a run of the tree association is allowed to do. */
enum TreeImportMode: string
{
    /** Nothing is written: the report says what would happen. */
    case DRY_RUN = 'dry-run';

    /** Folders are created and bound. */
    case APPLY = 'apply';
}
