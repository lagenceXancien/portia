<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Domain\ValueObjects\ProtocolEra;
use Mcp\Infrastructure\Client\Exceptions\McpTransportException;
use Override;

/**
 * Revisions 2025-03-26 through 2025-11-25: an initialize handshake first,
 * then requests carrying the agreed version and -- if the server assigned
 * one -- the session.
 *
 * The session is remembered across requests, so a handshake is not paid on
 * every tool call. When it lapses the server answers 404, and the client
 * starts a new one and tries again. A server that needs a session but was
 * sent none answers 400, handled the same way. Both refusals happen before
 * the server acts, so retrying is safe even for a tool call.
 */
final class LegacyTransport implements TransportInterface
{
    private int $nextId = 1;
    private bool $initialized = false;
    private ?ServerInfo $serverInfo = null;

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

    /**
     * Run the handshake, starting a new session.
     *
     * @throws McpTransportException
     */
    public function initialize(): ServerInfo
    {
        $reply = $this->exchange->request(
            $this->endpoint,
            Limits::listing(),
            [],
            JsonRpc::request($this->nextId++, 'initialize', [
                'protocolVersion' => ProtocolVersions::latestLegacy(),
                'capabilities' => ClientCapabilities::declared(),
                'clientInfo' => $this->clientInfo,
            ]),
            true
        );

        if ($reply->message === null) {
            throw new McpTransportException(sprintf(
                'The server did not complete the handshake (HTTP %d).',
                $reply->status
            ));
        }

        $result = JsonRpc::result($reply->message);
        $version = $result['protocolVersion'] ?? null;

        if (!is_string($version) || !ProtocolVersions::isLegacy($version)) {
            // The server is free to answer with a different revision; it is
            // only usable if it is one this client speaks.
            throw new McpTransportException(sprintf(
                'The server speaks protocol version "%s", which is not supported.',
                is_string($version) ? mb_substr($version, 0, 32) : 'unknown'
            ));
        }

        $session = $reply->header('mcp-session-id');

        if ($session !== '' && !preg_match('/^[\x21-\x7e]{1,512}$/', $session)) {
            throw new McpTransportException(
                'The server assigned a session ID that cannot be sent back.'
            );
        }

        $this->state = new ProtocolState(ProtocolEra::LEGACY, $version, $session ?: null);

        $ack = $this->exchange->notify(
            $this->endpoint,
            Limits::listing(),
            $this->headers(),
            JsonRpc::notification('notifications/initialized')
        );

        if (!$ack->isSuccess()) {
            throw new McpTransportException(sprintf(
                'The server did not accept the end of the handshake (HTTP %d).',
                $ack->status
            ));
        }

        $this->initialized = true;

        return $this->serverInfo = ServerInfo::fromResult($result, false);
    }

    public function serverInfo(): ?ServerInfo
    {
        return $this->serverInfo;
    }

    #[Override]
    public function request(string $method, array $params, Limits $limits, array $headers = []): array
    {
        if ($this->state->version === null) {
            $this->initialize();
        }

        for ($attempt = 0;; $attempt++) {
            $reply = $this->exchange->request(
                $this->endpoint,
                $limits,
                $this->headers() + $headers,
                JsonRpc::request($this->nextId++, $method, $params),
                true
            );

            if ($attempt === 0 && !$this->initialized) {
                // 404 on a session means it has ended; 400 with no session
                // means the server wants one. Either way the request was
                // turned away unprocessed, so a fresh handshake and one retry
                // is safe.
                $expired = $reply->status === 404 && $this->state->sessionId !== null;
                $needsOne = $reply->status === 400 && $this->state->sessionId === null;

                if ($expired || $needsOne) {
                    $this->initialize();
                    continue;
                }
            }

            if ($reply->message === null) {
                throw new McpTransportException(sprintf(
                    'The server answered with HTTP %d and no result.',
                    $reply->status
                ));
            }

            return JsonRpc::result($reply->message);
        }
    }

    #[Override]
    public function state(): ProtocolState
    {
        return $this->state;
    }

    /**
     * @return array<string,string>
     */
    private function headers(): array
    {
        $headers = [];

        if ($this->state->version !== null) {
            $headers['MCP-Protocol-Version'] = $this->state->version;
        }

        if ($this->state->sessionId !== null) {
            $headers['Mcp-Session-Id'] = $this->state->sessionId;
        }

        return $headers;
    }
}
