<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Temporal;

/** Contains no SharePoint content, URL, token or user data. */
final readonly class SharePointImportWorkflowInput
{
    public function __construct(public string $importId) {}
}
