<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync\Exceptions;

use RuntimeException;

/**
 * A tool definition this application cannot offer to a model. The message
 * is shown to the user beside the tool, under "Unavailable tools", so it
 * says why in plain words and never repeats the server's own text.
 */
class InvalidToolException extends RuntimeException
{
}
