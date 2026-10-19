<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

final readonly class SharePointPage
{
    /** @param list<SharePointItem> $items */
    public function __construct(public array $items, public ?string $continuation, public string $correlationId)
    {
    }
}
