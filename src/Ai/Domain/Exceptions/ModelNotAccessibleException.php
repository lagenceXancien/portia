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
        ?Throwable $previous = null
    ) {
        parent::__construct(
            'Ce modèle n’est pas disponible dans votre forfait. Choisissez un autre modèle.',
            $code,
            $previous
        );
    }
}
