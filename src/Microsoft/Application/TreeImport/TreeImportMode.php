<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** What a run of the tree import is allowed to do. */
enum TreeImportMode: string
{
    /** Nothing is written: the report says what would happen. */
    case DRY_RUN = 'dry-run';

    /** Folders are created and bound. */
    case APPLY = 'apply';

    /** Folders are created and bound, and each binding gets a source whose first sync is run. */
    case APPLY_AND_SYNC = 'apply-and-sync';
}
