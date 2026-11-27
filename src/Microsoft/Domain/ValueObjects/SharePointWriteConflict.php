<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

/** What Graph does when the target name already exists (AX Brain and SharePoint, lot 6). */
enum SharePointWriteConflict: string
{
    /** The write is refused: the Agents' approved uploads keep this. */
    case FAIL = 'fail';

    /** The file becomes a new version of the existing one: « Ranger dans SharePoint ». */
    case REPLACE = 'replace';
}
