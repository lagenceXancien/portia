<?php

declare(strict_types=1);

namespace Voice\Domain\Exceptions;

use DomainException;

final class VoiceNotAccessibleException extends DomainException
{
    public function __construct()
    {
        parent::__construct('Voice is not accessible.');
    }
}
