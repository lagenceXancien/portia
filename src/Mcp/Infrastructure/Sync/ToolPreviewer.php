<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync;

use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\ValueObjects\ProtocolVersion;
use Mcp\Domain\ValueObjects\ToolPreview;
use Mcp\Infrastructure\Client\Endpoint;
use Mcp\Infrastructure\Client\Exceptions\McpException;
use Mcp\Infrastructure\Client\McpClient;
use Mcp\Infrastructure\Client\McpSession;
use Mcp\Infrastructure\Client\ProtocolState;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Reads the names of a server's tools for its listing page, before anyone
 * connects.
 *
 * Only for servers that list their tools to anyone: no sign-in, or sign-in
 * only when a tool is called; and every required request header with a
 * value the administrator shares. Any other server keeps the preview it
 * has -- the catalogue's, if it came with one -- until a member connects
 * and their own connection shows the real tools.
 *
 * Display only, like the preview itself: what a member can use is what
 * their connection finds.
 */
final class ToolPreviewer
{
    public function __construct(
        private readonly McpClient $client,
        private readonly CredentialStore $credentials,
        private readonly SchemaSanitiser $sanitiser,
        private readonly HeaderParamReader $headers,
    ) {
    }

    /**
     * Asks the server and records the attempt on the connector. A server
     * that cannot be asked, or does not answer, leaves the preview as it is.
     */
    public function refresh(ConnectorEntity $connector): void
    {
        $connector->recordToolPreview($this->read($connector));
    }

    private function read(ConnectorEntity $connector): ?ToolPreview
    {
        if (!$connector->listsToolsWithoutSignIn()) {
            return null;
        }

        try {
            $shared = $this->credentials->sharedHeaders($connector);
        } catch (OAuthException) {
            return null;
        }

        $given = array_map('strtolower', array_keys($shared));

        foreach ($connector->getHeaderSpecs()->requiredNames() as $name) {
            if (!in_array(strtolower($name), $given, true)) {
                // Only each member has a value for it.
                return null;
            }
        }

        $session = $this->client->session(
            new Endpoint($connector->getServerUrl(), $shared),
            new ProtocolState(
                $connector->getProtocolEra(),
                $connector->getProtocolVersion()->value
            )
        );

        try {
            $listing = $session->listTools();
        } catch (McpException) {
            return null;
        } finally {
            $this->remember($connector, $session);
        }

        return $this->names($listing);
    }

    /**
     * The names of the tools a member could be offered: valid ones the AI
     * can see, never more than a preview holds.
     *
     * @param list<array<string,mixed>> $listing
     */
    private function names(array $listing): ?ToolPreview
    {
        $names = [];

        foreach ($listing as $tool) {
            $definition = ToolDefinition::fromListing($tool, $this->sanitiser, $this->headers);

            if (
                $definition === null
                || !$definition->validity->isValid
                || !$definition->visibility->isModelVisible()
                || mb_strlen($definition->name->value) > ToolPreview::MAX_NAME_LENGTH
            ) {
                continue;
            }

            $names[$definition->name->value] = true;

            if (count($names) >= ToolPreview::MAX) {
                break;
            }
        }

        try {
            return new ToolPreview(array_keys($names));
        } catch (InvalidValueException) {
            return null;
        }
    }

    /** What was learned about the server's protocol, for every user. */
    private function remember(ConnectorEntity $connector, McpSession $session): void
    {
        $state = $session->state();

        try {
            $connector->recordProtocol($state->era, new ProtocolVersion($state->version));
        } catch (InvalidValueException) {
            // Keep what was known.
        }
    }
}
