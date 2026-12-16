<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use DomainException;

/** « Ranger dans SharePoint » cannot start: the screen reads the reason by code. */
final class SharePointFilingRefusedException extends DomainException
{
    public const DELEGATED_IDENTITY_REQUIRED = 'DELEGATED_IDENTITY_REQUIRED';
    public const ITEM_HAS_NO_FILE = 'ITEM_HAS_NO_FILE';
    public const WRITE_REFUSED = 'SHAREPOINT_WRITE_REFUSED';
    public const LIBRARY_UNAVAILABLE = 'LIBRARY_UNAVAILABLE';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::messageFor($reason));
    }

    /** The fixed sentence shown for a reason: never anything Graph sent. */
    public static function messageFor(string $reason): string
    {
        return match ($reason) {
            self::DELEGATED_IDENTITY_REQUIRED => 'Link your Microsoft account in this workspace first.',
            self::ITEM_HAS_NO_FILE => 'This item has no file to send yet.',
            self::LIBRARY_UNAVAILABLE => 'This SharePoint library is not available for filing.',
            default => 'SharePoint refused the write: check the site allows writing and your Microsoft account.',
        };
    }
}
