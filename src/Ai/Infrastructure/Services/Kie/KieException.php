<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie;

use RuntimeException;

/** kie.ai said no, or the task ended badly: fal takes the request over. */
final class KieException extends RuntimeException
{
}
