<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Domain\ValueObjects\ProtocolEra;
use Mcp\Infrastructure\Client\Exceptions\McpTransportException;

/**
 * Works out which generation of the protocol a server speaks.
 *
 * The probe is server/discover, sent the modern way. Modern servers are
 * required to implement it; legacy servers have never heard of it. That
 * makes it the one request that is both decisive and harmless: the protocol
 * warns that a legacy server sent a modern request might process it anyway
 * under its own rules, so probing with a tool call could run the tool.
 *
 * A reply in the modern shape, or a modern-only error, means modern.
 * Anything else a server could plausibly say -- method not found, a 4xx
 * with no modern error, a request refused for lacking a session -- means
 * legacy, and the handshake is tried instead.
 */
final class EraDetector
{
    /**
     * @param array{name:string,version:string} $clientInfo
     */
    public function __construct(
        private readonly Exchange $exchange,
        private readonly array $clientInfo,
    ) {
    }

    /**
     * @return array{0:ProtocolState,1:ServerInfo|null} The detected state,
     *  and the server's self-description when the probe returned one.
     * @throws McpTransportException
     */
    public function detect(Endpoint $endpoint): array
    {
        $version = ProtocolVersions::latestModern();

        $reply = $this->exchange->request(
            $endpoint,
            Limits::listing(),
            ['MCP-Protocol-Version' => $version, 'Mcp-Method' => 'server/discover'],
            JsonRpc::request('discover', 'server/discover', [
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => $version,
                    'io.modelcontextprotocol/clientInfo' => $this->clientInfo,
                    'io.modelcontextprotocol/clientCapabilities' => ClientCapabilities::declared(),
                ],
            ]),
            false
        );

        if ($reply->message === null) {
            if ($reply->status >= 500) {
                // Says nothing about the era; do not cache a guess.
                throw new McpTransportException(sprintf(
                    'The server failed while being contacted (HTTP %d).',
                    $reply->status
                ));
            }

            return [$this->legacy(), null];
        }

        $error = JsonRpc::error($reply->message);

        if ($error === null) {
            $result = JsonRpc::result($reply->message);

            return [
                new ProtocolState(ProtocolEra::MODERN, $version),
                ServerInfo::fromResult($result, true),
            ];
        }

        if (!$error->isModernSignal()) {
            return [$this->legacy(), null];
        }

        if ($error->errorCode !== ProtocolVersions::UNSUPPORTED_PROTOCOL_VERSION) {
            // Modern, but it objected to how the probe was framed.
            return [new ProtocolState(ProtocolEra::MODERN, $version), null];
        }

        $supported = $error->supportedVersions();
        $modern = ProtocolVersions::pick($supported, ProtocolVersions::MODERN);

        if ($modern !== null) {
            return [new ProtocolState(ProtocolEra::MODERN, $modern), null];
        }

        if (ProtocolVersions::pick($supported, ProtocolVersions::LEGACY) !== null) {
            // A dual-era server whose modern revision is newer than any this
            // client knows. It still speaks one of the old ones.
            return [$this->legacy(), null];
        }

        throw new McpTransportException(sprintf(
            'The server only supports protocol versions this application does not: %s.',
            mb_substr(implode(', ', $supported), 0, 200)
        ));
    }

    private function legacy(): ProtocolState
    {
        // The version is settled by the handshake, not here.
        return new ProtocolState(ProtocolEra::LEGACY);
    }
}
