<?php

declare(strict_types=1);

namespace Category\Domain\Exceptions;

use Category\Domain\Target;
use DomainException;

class CategoryNotAvailableForTargetException extends DomainException
{
    public function __construct(Target $target)
    {
        parent::__construct(sprintf(
            'The selected category is not available for %s.',
            $target->value
        ));
    }
}
