<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Exceptions;

use DomainException;
use Throwable;

class ClientPresentationCommentNotFoundException extends DomainException
{
    public function __construct(string|object $id = '', ?Throwable $previous = null)
    {
        parent::__construct('Client presentation comment not found.', 0, $previous);
    }
}
