<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use DomainException;

/** The association cannot start: the API tells the screen why, by code. */
final class TreeImportRefusedException extends DomainException
{
    public const SITE_UNAVAILABLE = 'SITE_UNAVAILABLE';
    public const DELEGATED_IDENTITY_REQUIRED = 'DELEGATED_IDENTITY_REQUIRED';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::DELEGATED_IDENTITY_REQUIRED
                => 'Link your Microsoft account in this workspace before reading the library.',
            default => 'This SharePoint site is not active in the workspace.',
        });
    }
}
