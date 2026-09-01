<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use RuntimeException;

final class GenerationInProgressException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Une génération est déjà en cours pour cette conversation.');
    }
}
