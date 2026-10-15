<?php

declare(strict_types=1);

namespace Mcp\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mcp\Domain\ValueObjects\ClientAuthMethod;
use Mcp\Domain\ValueObjects\ClientId;
use Mcp\Domain\ValueObjects\Issuer;
use Mcp\Domain\ValueObjects\RedirectUri;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Domain\ValueObjects\Ciphertext;
use Shared\Domain\ValueObjects\Id;

/**
 * A client registration obtained automatically from an authorization server
 * (RFC 7591 dynamic client registration).
 *
 * One per authorization server, not per user or per connector: registration
 * identifies this installation, and registering again for every person who
 * connects would leave a busy server holding thousands of registrations for
 * the same application.
 *
 * Registrations are bound to a redirect URI. If the site's domain changes,
 * the stored one no longer matches and the client registers again.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_oauth_client')]
#[ORM\HasLifecycleCallbacks]
class OAuthClientEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Issuer::class, columnPrefix: false)]
    private Issuer $issuer;

    #[ORM\Embedded(class: RedirectUri::class, columnPrefix: false)]
    private RedirectUri $redirectUri;

    #[ORM\Embedded(class: ClientId::class, columnPrefix: false)]
    private ClientId $clientId;

    /**
     * Only for servers that issue confidential clients. Encrypted under
     * {@see encryptionContext()}('client_secret').
     */
    #[ORM\Embedded(class: Ciphertext::class, columnPrefix: 'client_secret_')]
    private Ciphertext $clientSecret;

    /** How the token endpoint expects this client to authenticate. */
    #[ORM\Column(
        type: Types::STRING,
        length: 32,
        enumType: ClientAuthMethod::class,
        name: 'token_endpoint_auth_method'
    )]
    private ClientAuthMethod $authMethod = ClientAuthMethod::NONE;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'client_secret_expires_at', nullable: true)]
    private ?DateTimeInterface $clientSecretExpiresAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /**
     * @throws InvalidValueException
     */
    public function __construct(
        Issuer $issuer,
        RedirectUri $redirectUri,
        ClientId $clientId,
    ) {
        $this->id = new Id();
        $this->issuer = $issuer;
        $this->createdAt = new DateTimeImmutable();
        $this->register($redirectUri, $clientId, new Ciphertext(), ClientAuthMethod::NONE, null);
    }

    /**
     * Replace the registration, e.g. after the redirect URI changed or the
     * secret expired. The issuer stays the same.
     *
     * @param Ciphertext $clientSecret Encrypted under
     *  encryptionContext('client_secret'); empty for a public client.
     * @throws InvalidValueException
     */
    public function register(
        RedirectUri $redirectUri,
        ClientId $clientId,
        Ciphertext $clientSecret,
        ClientAuthMethod $authMethod,
        ?DateTimeInterface $clientSecretExpiresAt,
    ): self {
        if ($clientId->isEmpty()) {
            throw new InvalidValueException(
                'The authorization server returned no client ID.'
            );
        }

        $this->redirectUri = $redirectUri;
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->authMethod = $authMethod;
        $this->clientSecretExpiresAt = $clientSecretExpiresAt;
        return $this;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getIssuer(): Issuer
    {
        return $this->issuer;
    }

    public function getRedirectUri(): RedirectUri
    {
        return $this->redirectUri;
    }

    public function getClientId(): ClientId
    {
        return $this->clientId;
    }

    public function getClientSecret(): Ciphertext
    {
        return $this->clientSecret;
    }

    public function getAuthMethod(): ClientAuthMethod
    {
        return $this->authMethod;
    }

    public function getClientSecretExpiresAt(): ?DateTimeInterface
    {
        return $this->clientSecretExpiresAt;
    }

    /**
     * Whether this registration can be used for the given redirect URI now,
     * or the client has to register again first.
     */
    public function isUsableFor(RedirectUri $redirectUri): bool
    {
        if ($redirectUri->value !== $this->redirectUri->value) {
            return false;
        }

        return $this->clientSecretExpiresAt === null
            || $this->clientSecretExpiresAt > new DateTimeImmutable('+1 minute');
    }

    public function encryptionContext(string $field): string
    {
        return sprintf('mcp_oauth_client:%s:%s', $this->id->getValue(), $field);
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
