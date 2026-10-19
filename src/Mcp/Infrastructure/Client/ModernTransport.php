<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Domain\ValueObjects\ProtocolEra;
use Mcp\Infrastructure\Client\Exceptions\McpProtocolException;
use Mcp\Infrastructure\Client\Exceptions\McpTransportException;
use Override;

/**
 * Revision 2026-07-28 onward: stateless. Every request carries its version,
 * the client's identity and its capabilities in _meta, and mirrors the
 * method and target into headers that must match the body exactly.
 *
 * This client declares only the MCP Apps extension (see ClientCapabilities).
 * The protocol forbids a server from relying on a capability it was not told
 * about, so a tool needing, say, sampling fails with a clear error instead of
 * pausing for input this client cannot give.
 */
final class ModernTransport implements TransportInterface
{
    private int $nextId = 1;

    /**
     * @param array{name:string,version:string} $clientInfo
     */
    public function __construct(
        private readonly Exchange $exchange,
        private readonly Endpoint $endpoint,
        private ProtocolState $state,
        private readonly array $clientInfo,
    ) {
    }

    #[Override]
    public function request(string $method, array $params, Limits $limits, array $headers = []): array
    {
        for ($attempt = 0;; $attempt++) {
            $version = $this->state->version ?? ProtocolVersions::latestModern();

            $params['_meta'] = [
                'io.modelcontextprotocol/protocolVersion' => $version,
                'io.modelcontextprotocol/clientInfo' => $this->clientInfo,
                'io.modelcontextprotocol/clientCapabilities' => ClientCapabilities::declared(),
            ];

            $protocolHeaders = [
                'MCP-Protocol-Version' => $version,
                'Mcp-Method' => $method,
            ];

            $target = $params['name'] ?? $params['uri'] ?? null;

            if (is_string($target) && in_array($method, ['tools/call', 'resources/read', 'prompts/get'], true)) {
                $protocolHeaders['Mcp-Name'] = HeaderEncoder::encode($target);
            }

            $reply = $this->exchange->request(
                $this->endpoint,
                $limits,
                $headers + $protocolHeaders,
                JsonRpc::request($this->nextId++, $method, $params),
                false
            );

            if ($reply->message === null) {
                throw new McpTransportException(sprintf(
                    'The server answered with HTTP %d and no result.',
                    $reply->status
                ));
            }

            $error = JsonRpc::error($reply->message);

            if (
                $attempt === 0
                && $error !== null
                && $error->errorCode === ProtocolVersions::UNSUPPORTED_PROTOCOL_VERSION
            ) {
                // Refused before acting. Retry with a version it listed, if
                // this client speaks one; otherwise let the caller decide
                // whether to fall back to the legacy handshake.
                $supported = ProtocolVersions::pick($error->supportedVersions(), ProtocolVersions::MODERN);

                if ($supported !== null && $supported !== $version) {
                    $this->state = $this->state->withEra(ProtocolEra::MODERN, $supported);
                    continue;
                }
            }

            return $this->complete(JsonRpc::result($reply->message));
        }
    }

    #[Override]
    public function state(): ProtocolState
    {
        return $this->state;
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     * @throws McpProtocolException
     * @throws McpTransportException
     */
    private function complete(array $result): array
    {
        // Servers before this revision send no resultType; the protocol says
        // to read that as complete.
        $type = $result['resultType'] ?? 'complete';

        if ($type === 'input_required') {
            throw new McpProtocolException(
                0,
                'The server asked for input partway through, which this '
                    . 'application cannot provide.'
            );
        }

        if ($type !== 'complete') {
            throw new McpTransportException(
                'The server replied with a result type this application does not recognise.'
            );
        }

        return $result;
    }
}
