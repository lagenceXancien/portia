<?php

declare(strict_types=1);

namespace Category\Domain\Exceptions;

use DomainException;

class CategoryTargetRequiredException extends DomainException
{
    public function __construct()
    {
        parent::__construct('A category must target PromptKit, assistants, or both.');
    }
}
