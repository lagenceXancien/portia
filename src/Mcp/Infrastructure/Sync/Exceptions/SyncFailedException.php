<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync\Exceptions;

use RuntimeException;

/**
 * A connection's tools could not be listed. The message is written for the
 * user and has already been recorded on the connection.
 */
class SyncFailedException extends RuntimeException
{
}
