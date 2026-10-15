<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client\Exceptions;

use Mcp\Infrastructure\Client\ProtocolVersions;

/**
 * The server answered with a JSON-RPC error.
 *
 * The message is the server's own words: third-party text, to be shown to a
 * model only once sanitised, never trusted as an instruction.
 */
class McpProtocolException extends McpException
{
    public function __construct(
        public readonly int $errorCode,
        string $message,
        public readonly mixed $data = null,
    ) {
        parent::__construct(mb_substr($message, 0, 1000), $errorCode);
    }

    /**
     * Whether this error could only have come from a server speaking the
     * modern protocol -- which is how a client tells the two eras apart.
     */
    public function isModernSignal(): bool
    {
        return in_array($this->errorCode, [
            ProtocolVersions::HEADER_MISMATCH,
            ProtocolVersions::MISSING_REQUIRED_CLIENT_CAPABILITY,
            ProtocolVersions::UNSUPPORTED_PROTOCOL_VERSION,
        ], true);
    }

    /**
     * The versions a server listed when refusing ours, if it did.
     *
     * @return list<string>
     */
    public function supportedVersions(): array
    {
        $supported = is_array($this->data) ? ($this->data['supported'] ?? []) : [];

        return array_values(array_filter(
            is_array($supported) ? $supported : [],
            'is_string'
        ));
    }
}
