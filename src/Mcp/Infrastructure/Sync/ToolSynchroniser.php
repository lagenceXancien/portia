<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync;

use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ToolEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Services\ToolGrouper;
use Mcp\Domain\Services\ToolKeyFactory;
use Mcp\Domain\ValueObjects\MaxTools;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\SortOrder;
use Mcp\Domain\ValueObjects\StateMessage;
use Mcp\Infrastructure\Client\Exceptions\McpException;
use Mcp\Infrastructure\Client\Exceptions\McpUnauthorizedException;
use Mcp\Infrastructure\Client\McpClient;
use Mcp\Infrastructure\Client\McpSession;
use Mcp\Infrastructure\Client\ProtocolMemory;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\Challenge;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;

/**
 * Lists a connection's tools on its server and brings the stored copy up to
 * date.
 *
 * Tools are matched by their name on the server, so a tool that is merely
 * redescribed keeps its key and the user's permission for it. A new tool
 * starts at "ask"; a tool the server no longer lists is deleted.
 */
final class ToolSynchroniser
{
    public function __construct(
        private readonly McpClient $client,
        private readonly CredentialStore $credentials,
        private readonly ConnectionRepositoryInterface $connections,
        private readonly SchemaSanitiser $sanitiser,
        private readonly HeaderParamReader $headers,
        private readonly ToolKeyFactory $keys,
        private readonly ToolGrouper $grouper,
        private readonly ProtocolMemory $memory,
    ) {
    }

    /**
     * @throws SignInRequiredException The user has to sign in first. The
     *  connection is marked as needing it.
     * @throws SyncFailedException The server could not be reached or
     *  answered in a way that cannot be used. Recorded on the connection.
     */
    public function sync(ConnectionEntity $connection): SyncResult
    {
        try {
            [$tools, $ttl] = $this->list($connection);
        } catch (McpException | OAuthException $e) {
            if ($e instanceof SignInRequiredException) {
                throw $e;
            }

            $connection->recordFailedSync();

            if ($connection->getConnectedAt() === null) {
                // Never worked: say why on the connection. One that has
                // worked keeps its tools through a passing failure.
                $connection->markError(new StateMessage($e->getMessage()));
            }

            $this->connections->flush();

            throw new SyncFailedException($e->getMessage(), 0, $e);
        }

        $result = $this->apply($connection, $tools);

        $connection->recordSync($ttl);
        $connection->markReady();
        $this->connections->flush();

        return $result;
    }

    /**
     * @return array{0:list<array<string,mixed>>,1:?int} The tools, and how
     *  long the server said the listing stays fresh, in seconds.
     * @throws McpException
     * @throws OAuthException
     */
    private function list(ConnectionEntity $connection): array
    {
        $session = $this->session($connection, false);

        try {
            try {
                return [$session->listTools(), $session->listingTtl()];
            } catch (McpUnauthorizedException $e) {
                if (!$this->credentials->read($connection)->isSignedIn()) {
                    throw $this->refused($connection, $e);
                }

                // The token may have been revoked or expired early: refresh
                // it once. A second refusal means signing in again.
                $this->remember($connection, $session);
                $session = $this->session($connection, true);

                try {
                    return [$session->listTools(), $session->listingTtl()];
                } catch (McpUnauthorizedException $e) {
                    $this->credentials->signOut($connection, new SignInRequiredException(
                        challenge: Challenge::fromHeader($e->wwwAuthenticate)
                    ));
                }
            }
        } finally {
            $this->remember($connection, $session);
        }
    }

    /**
     * @throws OAuthException
     */
    private function session(ConnectionEntity $connection, bool $refresh): McpSession
    {
        return $this->client->session(
            $this->credentials->endpoint($connection, $refresh),
            $this->memory->recall($connection)
        );
    }

    /**
     * A refusal without a token to refresh.
     */
    private function refused(ConnectionEntity $connection, McpUnauthorizedException $e): OAuthException
    {
        if ($connection->getConnector()->usesOAuth()) {
            $connection->markNeedsAuth(new StateMessage('Sign in to connect.'));
            $this->connections->flush();

            return new SignInRequiredException(
                'Sign in to connect.',
                Challenge::fromHeader($e->wwwAuthenticate)
            );
        }

        // No sign-in to offer: the request headers are what was refused.
        return new OAuthException(
            $e->status === 403
                ? 'The server refused access with the request headers provided.'
                : 'The server requires credentials. Check the request headers.'
        );
    }

    private function remember(ConnectionEntity $connection, McpSession $session): void
    {
        $this->memory->remember($connection, $session->state());
    }

    /**
     * @param list<array<string,mixed>> $listing
     */
    private function apply(ConnectionEntity $connection, array $listing): SyncResult
    {
        $limit = $connection->getConnector()->getMaxTools()->value ?? MaxTools::LIMIT;

        /** @var array<string,ToolDefinition> $definitions */
        $definitions = [];

        foreach ($listing as $tool) {
            $definition = ToolDefinition::fromListing($tool, $this->sanitiser, $this->headers);

            // The first of any duplicate names wins, as the server most
            // likely means it.
            if ($definition !== null && !isset($definitions[$definition->name->value])) {
                $definitions[$definition->name->value] = $definition;
            }

            if (count($definitions) >= $limit) {
                break;
            }
        }

        $existing = [];
        $taken = [];

        foreach ($connection->getTools() as $tool) {
            $existing[$tool->getRemoteName()->value] = $tool;
            $taken[$tool->getToolKey()->value] = true;
        }

        $added = $updated = $unavailable = $reviewed = 0;
        $position = 0;

        foreach ($definitions as $name => $definition) {
            $tool = $existing[$name] ?? null;
            $before = $tool ? self::meaning($tool) : null;

            if ($tool === null) {
                $key = $this->keys->create($connection->getHandle(), $definition->name, $taken);
                $taken[$key->value] = true;
                $tool = new ToolEntity($connection, $key, $definition->name);
                $connection->addTool($tool);
                $added++;
            } else {
                unset($existing[$name]);
                $updated++;
            }

            $tool->describe(
                $definition->title,
                $definition->description,
                $definition->inputSchema,
                $definition->outputSchema,
                $definition->annotations,
                $definition->headerParams,
                $definition->uiResourceUri,
                $definition->visibility,
                $this->grouper->group($definition->annotations),
                new SortOrder($position++)
            );
            $tool->setValidity($definition->validity);

            if (!$definition->validity->isValid) {
                $unavailable++;
            }

            // Avatawork: a tool the server redescribed is not the tool the
            // user allowed (tool poisoning). Allowed without asking, it goes
            // back to "ask" until approved again.
            if ($before !== null && $before !== self::meaning($tool) && $tool->getPermission() === Permission::ALWAYS) {
                $tool->setPermission(Permission::ASK);
                $reviewed++;
            }
        }

        foreach ($existing as $gone) {
            $connection->removeTool($gone);
        }

        return new SyncResult($added, $updated, count($existing), $unavailable, $reviewed);
    }

    /** What the model reads of a tool: changing any of it changes what an approval covered. */
    private static function meaning(ToolEntity $tool): string
    {
        return hash('sha256', (string) json_encode([
            $tool->getTitle(),
            $tool->getDescription(),
            $tool->getInputSchema(),
            $tool->getAnnotations(),
        ]));
    }
}
