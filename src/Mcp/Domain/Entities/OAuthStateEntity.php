<?php

declare(strict_types=1);

namespace Mcp\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mcp\Domain\ValueObjects\AuthorizationContext;
use Mcp\Domain\ValueObjects\StateToken;
use Shared\Domain\ValueObjects\Ciphertext;
use Shared\Domain\ValueObjects\Id;

/**
 * A sign-in that has been started and not yet finished: the user was sent
 * to the authorization server and is expected back at the callback.
 *
 * The state value ties the callback to this record, and through the
 * connection to the user who started it -- the callback must be completed by
 * that same signed-in user, or a crafted link could attach someone else's
 * account to a victim's connection. The PKCE verifier proves to the
 * authorization server that whoever exchanges the code is whoever asked for
 * it.
 *
 * Short-lived and single use: consumed by the callback, and pruned by cron
 * once expired.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_oauth_state')]
#[ORM\Index(columns: ['expires_at'])]
class OAuthStateEntity
{
    /** How long a user has to complete sign-in. */
    public const TTL_SECONDS = 600;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: StateToken::class, columnPrefix: false)]
    private StateToken $state;

    #[ORM\ManyToOne(targetEntity: ConnectionEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ConnectionEntity $connection;

    /** Encrypted under {@see encryptionContext()}('code_verifier'). */
    #[ORM\Embedded(class: Ciphertext::class, columnPrefix: 'code_verifier_')]
    private Ciphertext $codeVerifier;

    #[ORM\Embedded(class: AuthorizationContext::class, columnPrefix: false)]
    private AuthorizationContext $context;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'expires_at')]
    private DateTimeInterface $expiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(
        ConnectionEntity $connection,
        AuthorizationContext $context,
    ) {
        $this->id = new Id();
        $this->state = new StateToken();
        $this->connection = $connection;
        $this->codeVerifier = new Ciphertext();
        $this->context = $context;
        $this->createdAt = new DateTimeImmutable();
        $this->expiresAt = new DateTimeImmutable(
            sprintf('+%d seconds', self::TTL_SECONDS)
        );
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getState(): StateToken
    {
        return $this->state;
    }

    public function getConnection(): ConnectionEntity
    {
        return $this->connection;
    }

    public function getCodeVerifier(): Ciphertext
    {
        return $this->codeVerifier;
    }

    /**
     * @param Ciphertext $codeVerifier Encrypted under
     *  encryptionContext('code_verifier').
     */
    public function setCodeVerifier(Ciphertext $codeVerifier): self
    {
        $this->codeVerifier = $codeVerifier;
        return $this;
    }

    public function getContext(): AuthorizationContext
    {
        return $this->context;
    }

    public function getExpiresAt(): DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new DateTimeImmutable();
    }

    public function encryptionContext(string $field): string
    {
        return sprintf('mcp_oauth_state:%s:%s', $this->id->getValue(), $field);
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
