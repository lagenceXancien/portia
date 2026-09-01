<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Shared\Domain\ValueObjects\Id;
use Throwable;

final class WebIngestionJobNotFoundException extends \Exception
{
    public function __construct(Id $id, ?Throwable $previous = null)
    {
        parent::__construct('Web ingestion job not found: ' . (string) $id, previous: $previous);
    }
}
