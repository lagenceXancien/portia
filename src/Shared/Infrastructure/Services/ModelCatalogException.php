<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use RuntimeException;

/** Why a catalog could not be read or a model added, in words the admin may read (06/12). */
final class ModelCatalogException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
