<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * What finishing a sign-in needs, fixed when the sign-in starts: the
 * authorization server's issuer and token endpoint, the client identity,
 * the redirect URI, the resource being authorised and the scope asked for.
 *
 * Recorded up front so the callback trusts nothing it is sent beyond the
 * code, the state and the issuer it is checked against. Nothing in it is
 * secret.
 */
#[ORM\Embeddable]
class AuthorizationContext implements JsonSerializable
{
    /**
     * @var array{
     *  issuer:string,
     *  token_endpoint:string,
     *  client_id:string,
     *  client_source:string,
     *  client_auth:string,
     *  redirect_uri:string,
     *  resource:string,
     *  scope:string|null,
     *  iss_required:bool
     * }
     */
    #[ORM\Column(type: Types::JSON, name: 'context')]
    public readonly array $value;

    /**
     * @param bool $issRequired Whether the authorization server promised to
     *  name itself in its response (RFC 9207), so a response without it
     *  must be refused.
     * @throws InvalidValueException
     */
    public function __construct(
        Issuer $issuer,
        string $tokenEndpoint,
        ClientId $clientId,
        OAuthClientSource $clientSource,
        ClientAuthMethod $clientAuth,
        RedirectUri $redirectUri,
        string $resource,
        ?string $scope = null,
        bool $issRequired = false,
    ) {
        foreach (['token endpoint' => $tokenEndpoint, 'resource' => $resource] as $label => $url) {
            if (parse_url($url, PHP_URL_HOST) === null) {
                throw new InvalidValueException(sprintf(
                    'The sign-in %s is not a usable URL.',
                    $label
                ));
            }
        }

        if ($clientId->isEmpty()) {
            throw new InvalidValueException('The sign-in has no client ID.');
        }

        $this->value = [
            'issuer' => $issuer->value,
            'token_endpoint' => $tokenEndpoint,
            'client_id' => (string) $clientId->value,
            'client_source' => $clientSource->value,
            'client_auth' => $clientAuth->value,
            'redirect_uri' => $redirectUri->value,
            'resource' => $resource,
            'scope' => $scope === null || trim($scope) === '' ? null : $scope,
            'iss_required' => $issRequired,
        ];
    }

    /**
     * Rebuild a context from its serialised form -- as kept alongside the
     * tokens it produced, to refresh them later.
     *
     * @param array<array-key,mixed> $value
     * @throws InvalidValueException
     */
    public static function fromArray(array $value): self
    {
        $string = static function (string $key) use ($value): string {
            if (!is_string($value[$key] ?? null)) {
                throw new InvalidValueException('The stored sign-in context is incomplete.');
            }

            return $value[$key];
        };

        $source = OAuthClientSource::tryFrom($string('client_source'));
        $auth = ClientAuthMethod::tryFrom($string('client_auth'));

        if ($source === null || $auth === null) {
            throw new InvalidValueException('The stored sign-in context is incomplete.');
        }

        return new self(
            new Issuer($string('issuer')),
            $string('token_endpoint'),
            new ClientId($string('client_id')),
            $source,
            $auth,
            new RedirectUri($string('redirect_uri')),
            $string('resource'),
            is_string($value['scope'] ?? null) ? $value['scope'] : null,
            ($value['iss_required'] ?? false) === true,
        );
    }

    /** The same sign-in, asking for a different scope. */
    public function withScope(?string $scope): self
    {
        return self::fromArray(['scope' => $scope] + $this->value);
    }

    public function issuer(): Issuer
    {
        return new Issuer($this->value['issuer']);
    }

    public function tokenEndpoint(): string
    {
        return $this->value['token_endpoint'];
    }

    public function clientId(): ClientId
    {
        return new ClientId($this->value['client_id']);
    }

    public function clientSource(): OAuthClientSource
    {
        return OAuthClientSource::from($this->value['client_source']);
    }

    public function clientAuth(): ClientAuthMethod
    {
        return ClientAuthMethod::from($this->value['client_auth']);
    }

    public function redirectUri(): RedirectUri
    {
        return new RedirectUri($this->value['redirect_uri']);
    }

    public function resource(): string
    {
        return $this->value['resource'];
    }

    public function scope(): ?string
    {
        return $this->value['scope'];
    }

    public function issRequired(): bool
    {
        return $this->value['iss_required'];
    }

    /** @return array<string,string|bool|null> */
    #[Override]
    public function jsonSerialize(): array
    {
        return $this->value;
    }
}
