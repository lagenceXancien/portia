<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

use DateTimeImmutable;
use Microsoft\Application\Graph\MicrosoftTokenEndpointException;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Microsoft\Application\Graph\MicrosoftTokenResult;
use Microsoft\Domain\ValueObjects\GraphScopeSet;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class MicrosoftTokenEndpoint implements MicrosoftTokenEndpointInterface
{
    public function __construct(private HttpClientInterface $client)
    {
    }

    public function exchangeDelegatedCode(
        MicrosoftTenantId $tenantId,
        MicrosoftClientId $clientId,
        string $clientAssertion,
        string $code,
        string $codeVerifier,
        string $redirectUri,
        GraphScopeSet $scopes,
    ): MicrosoftTokenResult {
        if (!str_starts_with($redirectUri, 'https://') && !str_starts_with($redirectUri, 'http://localhost')) {
            throw new MicrosoftTokenEndpointException('REDIRECT_URI_INVALID');
        }
        return $this->request($tenantId, [
            'client_id' => $clientId->value,
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $clientAssertion,
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $codeVerifier,
            'redirect_uri' => $redirectUri,
            'scope' => $scopes->asOAuthValue(),
        ]);
    }

    public function refreshDelegated(
        MicrosoftTenantId $tenantId,
        MicrosoftClientId $clientId,
        string $clientAssertion,
        string $refreshToken,
        GraphScopeSet $scopes,
    ): MicrosoftTokenResult {
        return $this->request($tenantId, [
            'client_id' => $clientId->value,
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $clientAssertion,
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'scope' => $scopes->asOAuthValue(),
        ]);
    }

    public function acquireApplication(
        MicrosoftTenantId $tenantId,
        MicrosoftClientId $clientId,
        string $clientAssertion,
    ): MicrosoftTokenResult {
        return $this->request($tenantId, [
            'client_id' => $clientId->value,
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $clientAssertion,
            'grant_type' => 'client_credentials',
            'scope' => GraphScopeSet::service()->asOAuthValue(),
        ]);
    }

    /** @param array<string, string> $parameters */
    private function request(MicrosoftTenantId $tenantId, array $parameters): MicrosoftTokenResult
    {
        $url = 'https://login.microsoftonline.com/' . $tenantId->value . '/oauth2/v2.0/token';
        try {
            $response = $this->client->request('POST', $url, [
                'body' => $parameters,
                'headers' => ['Accept' => 'application/json'],
                'timeout' => 5,
                'max_duration' => 10,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
            $payload = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (TransportExceptionInterface | \JsonException $error) {
            throw new MicrosoftTokenEndpointException('TOKEN_ENDPOINT_UNAVAILABLE');
        }
        if (!is_array($payload) || $status < 200 || $status >= 300) {
            $code = is_array($payload) ? ($payload['error'] ?? null) : null;
            throw new MicrosoftTokenEndpointException(match ($code) {
                'invalid_grant' => 'REAUTH_REQUIRED',
                'interaction_required', 'consent_required' => 'CONSENT_REQUIRED',
                default => 'TOKEN_ENDPOINT_REJECTED',
            });
        }
        $accessToken = $payload['access_token'] ?? null;
        $expiresIn = $payload['expires_in'] ?? null;
        $refreshToken = $payload['refresh_token'] ?? null;
        $idToken = $payload['id_token'] ?? null;
        $scope = $payload['scope'] ?? '';
        if (
            !is_string($accessToken)
            || (!is_int($expiresIn) && !is_numeric($expiresIn))
            || ((int) $expiresIn) < 60
            || ($refreshToken !== null && !is_string($refreshToken))
            || ($idToken !== null && !is_string($idToken))
            || !is_string($scope)
        ) {
            throw new MicrosoftTokenEndpointException('TOKEN_RESPONSE_INVALID');
        }
        $scopes = array_values(array_filter(explode(' ', trim($scope))));

        return new MicrosoftTokenResult(
            $accessToken,
            $refreshToken,
            (new DateTimeImmutable())->modify('+' . ((int) $expiresIn) . ' seconds'),
            $scopes,
            $idToken,
        );
    }

}
