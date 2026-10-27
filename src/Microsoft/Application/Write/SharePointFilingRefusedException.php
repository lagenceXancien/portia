<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use DomainException;

/** « Ranger dans SharePoint » cannot start: the screen reads the reason by code. */
final class SharePointFilingRefusedException extends DomainException
{
    public const ITEM_NOT_IN_FOLDER = 'ITEM_NOT_IN_FOLDER';
    public const FOLDER_NOT_BOUND = 'FOLDER_NOT_BOUND';
    public const DELEGATED_IDENTITY_REQUIRED = 'DELEGATED_IDENTITY_REQUIRED';
    public const ITEM_HAS_NO_FILE = 'ITEM_HAS_NO_FILE';
    public const WRITE_REFUSED = 'SHAREPOINT_WRITE_REFUSED';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::ITEM_NOT_IN_FOLDER => 'Put the item in a folder first.',
            self::FOLDER_NOT_BOUND => 'This folder is not bound to a SharePoint folder.',
            self::DELEGATED_IDENTITY_REQUIRED => 'Link your Microsoft account in this workspace first.',
            self::ITEM_HAS_NO_FILE => 'This item has no file to send yet.',
            default => 'SharePoint refused the write: check the site allows writing and your Microsoft account.',
        });
    }
}
