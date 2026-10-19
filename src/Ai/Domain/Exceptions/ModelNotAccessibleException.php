<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Ai\Domain\ValueObjects\Model;
use Exception;
use Throwable;

class ModelNotAccessibleException extends Exception
{
    public function __construct(
        public readonly Model $model,
        int $code = 0,
        ?Throwable $previous = null,
        ?string $reason = null,
    ) {
        parent::__construct(
            $reason ?? 'This model isn’t included in your plan. Choose another model.',
            $code,
            $previous
        );
    }
}
