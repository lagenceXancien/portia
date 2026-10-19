<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DomainException;
use Throwable;

final class WatchInvalidConfigurationException extends DomainException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Watch provider configuration is invalid.', previous: $previous);
    }
}
