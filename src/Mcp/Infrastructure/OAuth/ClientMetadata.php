<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use Easy\Container\Attributes\Inject;
use Mcp\Domain\ValueObjects\RedirectUri;
use Shared\Infrastructure\Helpers\SiteUrlHelper;

/**
 * How this site describes itself to authorization servers as an OAuth
 * client: the callback users return to, and the metadata document whose
 * URL can serve as the client ID.
 *
 * The metadata document (draft-ietf-oauth-client-id-metadata-document) is
 * what the MCP specification prefers to registration: an authorization
 * server fetches it on demand, so nothing is registered or stored. It only
 * works when authorization servers can reach this site, which rules out a
 * site on plain HTTP or on a local address -- those register instead.
 */
final class ClientMetadata
{
    public const DOCUMENT_PATH = '/connectors/client-metadata.json';
    public const CALLBACK_PATH = '/app/connectors/callback';

    public function __construct(
        private readonly SiteUrlHelper $urls,
        #[Inject('option.site.name')]
        private readonly ?string $siteName = null,
    ) {
    }

    public function redirectUri(): RedirectUri
    {
        return new RedirectUri($this->urls->generate(self::CALLBACK_PATH));
    }

    /**
     * The metadata document's URL, which is also the client ID it
     * identifies; null if authorization servers could not fetch it.
     */
    public function documentUrl(): ?string
    {
        $url = $this->urls->generate(self::DOCUMENT_PATH);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (
            strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.test')
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
        ) {
            return null;
        }

        return $url;
    }

    /**
     * The metadata document itself, as served at {@see DOCUMENT_PATH}.
     *
     * @return array<string,mixed>
     */
    public function document(): array
    {
        return ['client_id' => $this->urls->generate(self::DOCUMENT_PATH)]
            + $this->registration();
    }

    /**
     * What a client asks to be registered as: a public web client using the
     * authorization code flow with PKCE, and refresh tokens.
     *
     * @return array<string,mixed>
     */
    public function registration(): array
    {
        $name = trim((string) $this->siteName);

        return [
            'client_name' => $name === '' ? 'Avatawork' : $name,
            'client_uri' => $this->urls->generate('/'),
            'redirect_uris' => [$this->redirectUri()->value],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'application_type' => 'web',
        ];
    }
}
