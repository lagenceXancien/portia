<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync;

use Mcp\Domain\ValueObjects\AuthMode;
use Mcp\Domain\ValueObjects\OAuthClientSource;
use Mcp\Domain\ValueObjects\ServerUrl;
use Mcp\Infrastructure\Client\Endpoint;
use Mcp\Infrastructure\Client\Exceptions\McpException;
use Mcp\Infrastructure\Client\Exceptions\McpUnauthorizedException;
use Mcp\Infrastructure\Client\McpClient;
use Mcp\Infrastructure\OAuth\Challenge;
use Mcp\Infrastructure\OAuth\ClientMetadata;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\MetadataDiscovery;

/**
 * Checks a server before it is added: can it be reached, does it speak MCP,
 * does it need signing in, and if so, can this site sign in to it without
 * a hand-registered client.
 *
 * Contacts only the server and its sign-in servers, through the guarded
 * client. Nothing is stored and no tool is called.
 */
final class ServerProbe
{
    public function __construct(
        private readonly McpClient $client,
        private readonly MetadataDiscovery $discovery,
        private readonly ClientMetadata $metadata,
    ) {
    }

    /**
     * @param array<string,string> $headers Request headers the user entered,
     *  sent as they would be on a real connection.
     */
    public function probe(ServerUrl $url, array $headers = []): ProbeReport
    {
        $report = new ProbeReport();
        $step = 'Connecting to the server';

        try {
            $info = $this->client->session(new Endpoint($url, $headers))->discover();
        } catch (McpUnauthorizedException $e) {
            $report->step($step, true, (string) $e->status);

            return $this->probeSignIn($url, $e, $report);
        } catch (McpException $e) {
            $report->step($step, false, $e->getMessage());
            $report->message = $e->getMessage();

            return $report;
        }

        $report->step($step, true, '200');
        $report->found = true;
        $report->auth = AuthMode::NONE;
        $report->serverName = $info->name;

        // Some servers -- Google's among them -- answer and list their tools
        // to anyone, and ask for sign-in only when a tool is called.
        if ($this->discovery->publishesMetadata($url)) {
            return $this->probeSignIn($url, null, $report, AuthMode::OAUTH_ON_DEMAND);
        }

        return $report;
    }

    private function probeSignIn(
        ServerUrl $url,
        ?McpUnauthorizedException $refusal,
        ProbeReport $report,
        AuthMode $mode = AuthMode::OAUTH,
    ): ProbeReport {
        // A server that refuses without asking for OAuth wants credentials
        // some other way -- normally request headers.
        $report->found = true;
        $challenge = $refusal ? Challenge::fromHeader($refusal->wwwAuthenticate) : null;

        try {
            $found = $this->discovery->discover($url, $challenge);
        } catch (OAuthException $e) {
            $report->step('Looking up sign-in settings', false, $e->getMessage());

            // It answered without credentials: usable as it is, at least
            // for what needs no sign-in.
            if ($refusal === null) {
                return $report;
            }

            $report->message = $challenge === null
                // Shown in the add-connector window, in the person's language (14/11: it read in English).
                ? __('The server requires credentials but does not offer sign-in. Add them as request headers.')
                : $e->getMessage();

            return $report;
        }

        $issuer = (string) parse_url($found->server->issuer->value, PHP_URL_HOST);
        $report->step('Looking up sign-in settings', true, $issuer);
        $report->auth = $mode;

        if ($found->server->metadataDocumentSupported && $this->metadata->documentUrl() !== null) {
            $report->clientSource = OAuthClientSource::METADATA_DOCUMENT;
            $report->step('Checking the sign-in provider', true, 'Client metadata document');
        } elseif ($found->server->registrationEndpoint !== null) {
            $report->clientSource = OAuthClientSource::REGISTRATION;
            $report->step('Checking the sign-in provider', true, 'Automatic registration');
        } else {
            $report->clientSource = OAuthClientSource::MANUAL;
            $report->clientIdRequired = true;
            $report->step('Checking the sign-in provider', false, 'Needs a client ID');
            $report->message = __('This server’s sign-in provider needs an OAuth client registered by hand. Enter its client ID under OAuth client.');
        }

        return $report;
    }
}
