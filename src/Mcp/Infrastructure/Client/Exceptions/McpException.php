<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client\Exceptions;

use RuntimeException;

/**
 * Base for every failure talking to an MCP server.
 */
class McpException extends RuntimeException
{
}
