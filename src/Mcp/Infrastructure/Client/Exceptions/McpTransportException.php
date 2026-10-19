<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client\Exceptions;

/**
 * The server could not be reached, or answered with something that is not
 * the protocol: a network failure, a refused address, an oversized or
 * malformed reply, a stream that ended without an answer.
 *
 * The message is written for the user and never describes the server's
 * network beyond what the user already supplied.
 */
class McpTransportException extends McpException
{
}
