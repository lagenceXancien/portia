<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

/**
 * A tool whose parameters are someone else's JSON Schema, sent as written
 * -- a connector's tools, defined by the server they come from.
 *
 * Such schemas are not written for strict function calling. The Responses
 * API turns strict mode on unless told otherwise, and strict mode makes
 * every property required: the model then invents values for optional
 * ones, such as a pagination cursor, and the server refuses the call.
 * Providers send these tools with strict mode off.
 */
interface ExternalSchemaToolInterface extends ToolInterface
{
}
