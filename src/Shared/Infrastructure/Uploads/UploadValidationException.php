<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

use Shared\Domain\Exceptions\InvalidValueException;

final class UploadValidationException extends InvalidValueException
{
}
