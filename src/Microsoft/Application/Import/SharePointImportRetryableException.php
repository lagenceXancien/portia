<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

use RuntimeException;
use Throwable;

final class SharePointImportRetryableException extends RuntimeException
{
    public function __construct(
        public readonly string $publicCode,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct('SharePoint import dependency is temporarily unavailable.', 0, $previous);
    }
}
