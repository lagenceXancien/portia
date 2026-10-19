<?php

declare(strict_types=1);

namespace Mcp\Application\Services;

use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Services\HeaderValuesPolicy;
use Mcp\Domain\ValueObjects\ClientId;
use Mcp\Infrastructure\Credentials\Credential;
use Mcp\Infrastructure\Secrets;
use SensitiveParameter;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;

/**
 * Writes the secrets an administrator or workspace sets on a connector:
 * a hand-registered OAuth client's secret, and header values shared by
 * every user of a catalogue connector. Both are encrypted to the row.
 */
final class ConnectorSecrets
{
    public function __construct(
        private readonly Secrets $secrets,
        private readonly HeaderValuesPolicy $policy,
    ) {
    }

    /**
     * @param string|null $secret Null keeps the stored secret, if the
     *  client is unchanged; an empty string removes it.
     * @throws InvalidValueException
     * @throws CryptoException
     */
    public function setOAuthClient(
        ConnectorEntity $connector,
        ClientId $clientId,
        #[SensitiveParameter]
        ?string $secret,
    ): void {
        if ($clientId->isEmpty()) {
            $connector->useDynamicOAuthClient();
            return;
        }

        $sameClient = $connector->getOAuthClientId()->value === $clientId->value;
        $ciphertext = $secret === null && $sameClient
            ? $connector->getOAuthClientSecret()
            : $this->secrets->seal($secret, $connector->encryptionContext('oauth_client_secret'));

        $connector->useManualOAuthClient($clientId, $ciphertext);
    }

    /**
     * @param array<array-key,mixed> $headers
     * @throws InvalidValueException
     * @throws CryptoException
     */
    public function setSharedHeaders(ConnectorEntity $connector, #[SensitiveParameter] array $headers): void
    {
        $values = $this->policy->normalise($connector->getHeaderSpecs(), $headers, false);

        // The edit form sends the saved values back; sealing them again
        // would look like a change.
        $saved = $this->reveal($connector)['shared_headers'];
        ksort($values);
        ksort($saved);

        if ($values === $saved && $connector->getSharedCredential()->isEmpty() === ($saved === [])) {
            return;
        }

        $connector->setSharedCredential(
            $this->secrets->seal(
                $values === [] ? null : (new Credential($values))->toJson(),
                $connector->encryptionContext('shared_credential')
            )
        );
    }

    /**
     * The saved secrets in the clear, for the administrator's edit form.
     * A value that can no longer be decrypted reads as unset.
     *
     * @return array{oauth_client_secret:?string,shared_headers:array<string,string>}
     */
    public function reveal(ConnectorEntity $connector): array
    {
        try {
            $secret = $this->secrets->open(
                $connector->getOAuthClientSecret(),
                $connector->encryptionContext('oauth_client_secret')
            );
        } catch (CryptoException) {
            $secret = null;
        }

        try {
            $json = $this->secrets->open(
                $connector->getSharedCredential(),
                $connector->encryptionContext('shared_credential')
            );
        } catch (CryptoException) {
            $json = null;
        }

        return [
            'oauth_client_secret' => $secret,
            'shared_headers' => $json === null ? [] : Credential::fromJson($json)->headers,
        ];
    }
}
