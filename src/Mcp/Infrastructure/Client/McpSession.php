<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Domain\ValueObjects\HeaderParams;
use Mcp\Domain\ValueObjects\ProtocolEra;
use Mcp\Infrastructure\Client\Exceptions\McpProtocolException;
use Mcp\Infrastructure\Client\Exceptions\McpTransportException;
use Mcp\Infrastructure\Client\Exceptions\McpUnauthorizedException;
use stdClass;

/**
 * A conversation with one MCP server for the length of one PHP request:
 * discover it, list its tools, call them.
 *
 * Starts from whatever was remembered about the server -- its era, version
 * and session -- and detects the rest on first use. {@see state()} hands
 * back what should be remembered next time.
 */
final class McpSession
{
    /** Pages of tools/list followed before stopping. */
    private const MAX_PAGES = 20;

    /**
     * Tools kept from one server. Far more than any model could use at once;
     * the point is that a misbehaving server cannot fill the database.
     */
    private const MAX_TOOLS = 500;

    private ?TransportInterface $transport = null;
    private ?ServerInfo $serverInfo = null;

    /** How long the last tool listing stays fresh, in seconds, if said. */
    private ?int $listingTtl = null;

    /**
     * Whether the era came from memory rather than from a probe made in this
     * session -- and so may be out of date.
     */
    private bool $inherited;

    /**
     * @param array{name:string,version:string} $clientInfo
     */
    public function __construct(
        private readonly Exchange $exchange,
        private readonly Endpoint $endpoint,
        private ProtocolState $state,
        private readonly array $clientInfo,
    ) {
        $this->inherited = $state->era !== ProtocolEra::UNKNOWN;
    }

    /**
     * What the server says about itself. Always contacts the server, and so
     * also serves as a connection test.
     *
     * @throws McpProtocolException
     * @throws McpTransportException
     * @throws McpUnauthorizedException
     */
    public function discover(): ServerInfo
    {
        $transport = $this->transport();

        if ($this->serverInfo !== null) {
            return $this->serverInfo;
        }

        if ($transport instanceof LegacyTransport) {
            return $this->serverInfo = $transport->serverInfo() ?? $transport->initialize();
        }

        return $this->serverInfo = ServerInfo::fromResult(
            $this->request('server/discover', [], Limits::listing()),
            true
        );
    }

    /**
     * Every tool the server offers, following pagination.
     *
     * @return list<array<string,mixed>> Tool definitions as the server sent
     *  them. Untrusted: sanitising is the caller's job.
     * @throws McpProtocolException
     * @throws McpTransportException
     * @throws McpUnauthorizedException
     */
    public function listTools(): array
    {
        $tools = [];
        $cursor = null;
        $seen = [];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $result = $this->request(
                'tools/list',
                $cursor === null ? [] : ['cursor' => $cursor],
                Limits::listing()
            );

            if ($page === 0) {
                $this->listingTtl = $this->ttl($result);
            }

            foreach (is_array($result['tools'] ?? null) ? $result['tools'] : [] as $tool) {
                if (is_array($tool) && count($tools) < self::MAX_TOOLS) {
                    $tools[] = $tool;
                }
            }

            $cursor = $result['nextCursor'] ?? null;

            if (
                !is_string($cursor) || $cursor === ''
                || isset($seen[$cursor])
                || count($tools) >= self::MAX_TOOLS
            ) {
                // A cursor seen before would loop forever.
                break;
            }

            $seen[$cursor] = true;
        }

        return $tools;
    }

    /**
     * How long the server said the last tool listing stays fresh, in
     * seconds -- the `ttlMs` hint of the 2026-07-28 revision. Null when it
     * gave none, as legacy servers never do.
     */
    public function listingTtl(): ?int
    {
        return $this->listingTtl;
    }

    /**
     * Call a tool.
     *
     * Never retried after a failure in flight: the tool may already have
     * run, and running it twice is worse than reporting the failure.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed> The raw CallToolResult.
     * @throws McpProtocolException
     * @throws McpTransportException
     * @throws McpUnauthorizedException
     */
    public function callTool(
        string $name,
        array $arguments,
        HeaderParams $headerParams = new HeaderParams(),
    ): array {
        $transport = $this->transport();

        return $this->send(
            $transport,
            'tools/call',
            ['name' => $name, 'arguments' => $arguments === [] ? new stdClass() : $arguments],
            Limits::call(),
            $transport instanceof ModernTransport
                ? HeaderEncoder::paramHeaders($arguments, $headerParams)
                : [],
            false
        );
    }

    /**
     * Read one resource -- for this client, an MCP App's interface or a
     * resource its interface asks for.
     *
     * @return array<string,mixed> The ReadResourceResult as the server sent
     *  it. Untrusted.
     * @throws McpProtocolException
     * @throws McpTransportException
     * @throws McpUnauthorizedException
     */
    public function readResource(string $uri): array
    {
        return $this->request('resources/read', ['uri' => $uri], Limits::listing());
    }

    /** What to remember about the server for next time. */
    public function state(): ProtocolState
    {
        return $this->transport?->state() ?? $this->state;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function request(string $method, array $params, Limits $limits): array
    {
        return $this->send($this->transport(), $method, $params, $limits, [], true);
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    private function send(
        TransportInterface $transport,
        string $method,
        array $params,
        Limits $limits,
        array $headers,
        bool $idempotent,
    ): array {
        try {
            return $transport->request($method, $params, $limits, $headers);
        } catch (McpProtocolException $e) {
            // A modern server that turned down every modern version this
            // client speaks, but still speaks a legacy one. Refused before
            // acting, so switching and retrying is safe.
            if (
                $e->errorCode === ProtocolVersions::UNSUPPORTED_PROTOCOL_VERSION
                && $transport instanceof ModernTransport
                && ProtocolVersions::pick($e->supportedVersions(), ProtocolVersions::LEGACY) !== null
            ) {
                $this->state = new ProtocolState(ProtocolEra::LEGACY);
                $this->transport = null;

                return $this->transport()->request($method, $params, $limits, []);
            }

            throw $e;
        } catch (McpTransportException $e) {
            // The remembered era may be out of date -- a server upgraded or
            // replaced. Re-detect and try once more, but only for requests
            // that are safe to repeat. A tool call is not.
            if ($idempotent && $this->inherited) {
                $this->inherited = false;
                $this->state = $this->state->forgotten();
                $this->transport = null;

                return $this->transport()->request($method, $params, $limits, $headers);
            }

            if (!$idempotent) {
                // Not retried, but not trusted either: the next listing
                // re-detects the era before anything else is called. The
                // transport goes too, since state() reads through it.
                $this->state = $this->state->forgotten();
                $this->transport = null;
            }

            throw $e;
        }
    }

    /**
     * The transport for the server's era, detecting the era first if it is
     * not known yet.
     */
    private function transport(): TransportInterface
    {
        if ($this->transport !== null) {
            return $this->transport;
        }

        if ($this->state->era === ProtocolEra::UNKNOWN) {
            [$this->state, $this->serverInfo] = (new EraDetector($this->exchange, $this->clientInfo))
                ->detect($this->endpoint);
        }

        $this->transport = $this->state->era === ProtocolEra::MODERN
            ? new ModernTransport($this->exchange, $this->endpoint, $this->state, $this->clientInfo)
            : new LegacyTransport($this->exchange, $this->endpoint, $this->state, $this->clientInfo);

        return $this->transport;
    }

    /**
     * @param array<string,mixed> $result
     */
    private function ttl(array $result): ?int
    {
        $ms = $result['ttlMs'] ?? null;

        if ((!is_int($ms) && !is_float($ms)) || $ms < 0) {
            return null;
        }

        return (int) min($ms / 1000, PHP_INT_MAX);
    }
}
