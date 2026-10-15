<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use Mcp\Domain\ValueObjects\ClientAuthMethod;
use Mcp\Domain\ValueObjects\ClientId;
use Mcp\Domain\ValueObjects\OAuthClientSource;
use SensitiveParameter;

/**
 * The client identity for one authorization server, with its secret already
 * decrypted. Lives only as long as the request that needs it.
 */
final class ClientCredentials
{
    public function __construct(
        public readonly ClientId $clientId,
        public readonly OAuthClientSource $source,
        public readonly ClientAuthMethod $authMethod = ClientAuthMethod::NONE,
        #[SensitiveParameter]
        public readonly ?string $secret = null,
    ) {
    }

    /**
     * The fields and headers that authenticate this client at a token
     * endpoint.
     *
     * @return array{0:array<string,string>,1:array<string,string>}
     */
    public function tokenRequestAuth(): array
    {
        $id = (string) $this->clientId->value;

        if ($this->secret === null || $this->authMethod === ClientAuthMethod::NONE) {
            return [['client_id' => $id], []];
        }

        if ($this->authMethod === ClientAuthMethod::CLIENT_SECRET_POST) {
            return [['client_id' => $id, 'client_secret' => $this->secret], []];
        }

        // RFC 6749 section 2.3.1: both parts form-encoded before joining.
        return [[], [
            'Authorization' => 'Basic ' . base64_encode(
                urlencode($id) . ':' . urlencode($this->secret)
            ),
        ]];
    }
}
