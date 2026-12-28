<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Tools;

use Ai\Infrastructure\Services\Tools\CallException;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ToolEntity;
use Mcp\Infrastructure\Client\Exceptions\McpException;
use Mcp\Infrastructure\Client\Exceptions\McpUnauthorizedException;
use Mcp\Infrastructure\Client\McpClient;
use Mcp\Infrastructure\Client\McpSession;
use Mcp\Infrastructure\Client\ProtocolMemory;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\Challenge;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\Security\UntrustedText;

/**
 * Sends a request to a connection's server as its user: a tool call, for the
 * model or for the tool's interface, or a resource read for an interface.
 *
 * Retried only after the server refused the token, which it does before
 * running anything. Any other failure is reported, never retried: a tool
 * may already have run.
 */
final class ToolRunner
{
    public function __construct(
        private readonly McpClient $client,
        private readonly CredentialStore $credentials,
        private readonly ProtocolMemory $memory,
    ) {
    }

    /**
     * @param array<string,mixed> $arguments
     * @return array<string,mixed> The CallToolResult as the server sent it.
     *  Untrusted.
     * @throws CallException With a message fit for the model or the user.
     */
    public function call(ToolEntity $tool, array $arguments): array
    {
        return $this->run(
            $tool->getConnection(),
            fn (McpSession $session): array => $session->callTool(
                $tool->getRemoteName()->value,
                $arguments,
                $tool->getHeaderParams()
            )
        );
    }

    /**
     * @return array<string,mixed> The ReadResourceResult as the server sent
     *  it. Untrusted.
     * @throws CallException
     */
    public function readResource(ConnectionEntity $connection, string $uri): array
    {
        return $this->run(
            $connection,
            fn (McpSession $session): array => $session->readResource($uri)
        );
    }

    /**
     * @param callable(McpSession):array<string,mixed> $request
     * @return array<string,mixed>
     * @throws CallException
     */
    private function run(ConnectionEntity $connection, callable $request): array
    {
        $session = $this->session($connection, false);

        try {
            try {
                return $request($session);
            } catch (McpUnauthorizedException $e) {
                $challenge = Challenge::fromHeader($e->wwwAuthenticate);

                if ($challenge?->isInsufficientScope()) {
                    throw new CallException(sprintf(
                        '%s needs more access for this. Ask the user to reconnect it in their connector settings.',
                        self::connectorName($connection)
                    ));
                }

                $this->memory->remember($connection, $session->state());
                $session = $this->session($connection, true);

                try {
                    return $request($session);
                } catch (McpUnauthorizedException) {
                    try {
                        $this->credentials->signOut($connection, new SignInRequiredException());
                    } catch (SignInRequiredException) {
                        throw $this->signInRequired($connection);
                    }
                }
            }
        } catch (McpException $e) {
            throw new CallException(sprintf(
                '%s could not complete the request: %s',
                self::connectorName($connection),
                $e->getMessage()
            ), 0, $e);
        } finally {
            $this->memory->remember($connection, $session->state());
        }
    }

    /**
     * @throws CallException
     */
    private function session(ConnectionEntity $connection, bool $refresh): McpSession
    {
        try {
            $endpoint = $this->credentials->endpoint($connection, $refresh);
        } catch (SignInRequiredException) {
            throw $this->signInRequired($connection);
        } catch (OAuthException $e) {
            throw new CallException(sprintf(
                '%s could not be reached: %s',
                self::connectorName($connection),
                $e->getMessage()
            ));
        }

        return $this->client->session($endpoint, $this->memory->recall($connection));
    }

    private function signInRequired(ConnectionEntity $connection): CallException
    {
        return new CallException(sprintf(
            '%s needs the user to sign in again before its tools can be used. '
                . 'Tell the user to reconnect it in their connector settings.',
            self::connectorName($connection)
        ));
    }

    public static function connectorName(ConnectionEntity $connection): string
    {
        return UntrustedText::clean($connection->getConnector()->getName()->value, 60);
    }
}
