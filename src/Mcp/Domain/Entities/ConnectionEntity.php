<?php

declare(strict_types=1);

namespace Mcp\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mcp\Domain\ValueObjects\ConnectionState;
use Mcp\Domain\ValueObjects\Handle;
use Mcp\Domain\ValueObjects\SessionId;
use Mcp\Domain\ValueObjects\StateMessage;
use Mcp\Domain\ValueObjects\Status;
use Mcp\Domain\ValueObjects\SyncAttempts;
use Mcp\Domain\ValueObjects\ToolName;
use Shared\Domain\ValueObjects\Ciphertext;
use Shared\Domain\ValueObjects\Id;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One user's link to a connector, within one workspace.
 *
 * Per user rather than per workspace because it holds that user's
 * credentials. Were it shared, a member signing in to their own Notion would
 * have every other member's chats acting under their account. The same
 * reasoning makes tool permissions per user: they live on this connection's
 * tools, so "always allow" is one person's decision about their own account.
 *
 * Per workspace as well as per user, because a person in two workspaces is
 * subject to two plans and may want two accounts connected.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_connection')]
#[ORM\UniqueConstraint(columns: ['connector_id', 'workspace_id', 'user_id'])]
#[ORM\Index(columns: ['workspace_id', 'user_id'])]
#[ORM\Index(columns: ['state', 'tools_refresh_at'])]
#[ORM\HasLifecycleCallbacks]
class ConnectionEntity
{
    /** How long a tool listing stays fresh when the server gives no hint. */
    public const REFRESH_DEFAULT = 6 * 3600;

    /**
     * The bounds on a server's own hint. Tools rarely change: a server
     * asking for a fresh listing every few seconds would have every cron
     * run call it, and one asking for a week would leave a changed tool
     * failing for days.
     */
    public const REFRESH_MIN = 3600;
    public const REFRESH_MAX = 24 * 3600;

    /** The wait after a first failure; it doubles with each one after. */
    public const RETRY_BASE = 30 * 60;
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: ConnectorEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ConnectorEntity $connector;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Embedded(class: Handle::class, columnPrefix: false)]
    private Handle $handle;

    /**
     * This user's request header values and OAuth tokens, as one encrypted
     * JSON document under {@see encryptionContext()}('credential').
     */
    #[ORM\Embedded(class: Ciphertext::class, columnPrefix: 'credential_')]
    private Ciphertext $credential;

    /** Where the connection is in its lifecycle; decided by the system. */
    #[ORM\Column(type: Types::STRING, length: 16, enumType: ConnectionState::class, name: 'state')]
    private ConnectionState $state = ConnectionState::PENDING;

    #[ORM\Embedded(class: StateMessage::class, columnPrefix: false)]
    private StateMessage $stateMessage;

    #[ORM\Embedded(class: SessionId::class, columnPrefix: false)]
    private SessionId $sessionId;

    /** The user's own switch, short of disconnecting. */
    #[ORM\Column(type: Types::SMALLINT, enumType: Status::class, name: 'status')]
    private Status $status = Status::ACTIVE;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'connected_at', nullable: true)]
    private ?DateTimeInterface $connectedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'tools_synced_at', nullable: true)]
    private ?DateTimeInterface $toolsSyncedAt = null;

    /** When the tool listing is next due to be refreshed. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'tools_refresh_at', nullable: true)]
    private ?DateTimeInterface $toolsRefreshAt = null;

    #[ORM\Embedded(class: SyncAttempts::class, columnPrefix: false)]
    private SyncAttempts $syncAttempts;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /** @var Collection<int,ToolEntity> */
    #[ORM\OneToMany(
        targetEntity: ToolEntity::class,
        mappedBy: 'connection',
        cascade: ['persist', 'remove'],
        orphanRemoval: true
    )]
    #[ORM\OrderBy(['sortOrder.value' => 'ASC'])]
    private Collection $tools;

    public function __construct(
        ConnectorEntity $connector,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ) {
        $this->id = new Id();
        $this->connector = $connector;
        $this->workspace = $workspace;
        $this->user = $user;
        $this->handle = new Handle();
        $this->credential = new Ciphertext();
        $this->stateMessage = new StateMessage();
        $this->sessionId = new SessionId();
        $this->syncAttempts = new SyncAttempts();
        $this->createdAt = new DateTimeImmutable();
        $this->tools = new ArrayCollection();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getConnector(): ConnectorEntity
    {
        return $this->connector;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getHandle(): Handle
    {
        return $this->handle;
    }

    public function getCredential(): Ciphertext
    {
        return $this->credential;
    }

    /**
     * @param Ciphertext $credential Encrypted under
     *  encryptionContext('credential').
     */
    public function setCredential(Ciphertext $credential): self
    {
        $this->credential = $credential;
        return $this;
    }

    public function getState(): ConnectionState
    {
        return $this->state;
    }

    public function getStateMessage(): StateMessage
    {
        return $this->stateMessage;
    }

    public function markReady(): self
    {
        $this->state = ConnectionState::READY;
        $this->stateMessage = new StateMessage();
        $this->connectedAt ??= new DateTime();
        return $this;
    }

    public function markNeedsAuth(StateMessage $message = new StateMessage()): self
    {
        $this->state = ConnectionState::NEEDS_AUTH;
        $this->stateMessage = $message;
        // A new sign-in starts a new session.
        $this->sessionId = new SessionId();
        return $this;
    }

    public function markError(StateMessage $message): self
    {
        $this->state = ConnectionState::ERROR;
        $this->stateMessage = $message;
        return $this;
    }

    public function getSessionId(): SessionId
    {
        return $this->sessionId;
    }

    public function setSessionId(SessionId $sessionId): self
    {
        $this->sessionId = $sessionId;
        return $this;
    }

    public function getStatus(): Status
    {
        return $this->status;
    }

    public function setStatus(Status $status): self
    {
        $this->status = $status;
        return $this;
    }

    /**
     * Whether the connection's tools can be offered to the model. The plan
     * and the feature switches are checked separately, by whoever asks.
     */
    public function isUsable(): bool
    {
        return $this->status === Status::ACTIVE
            && $this->state === ConnectionState::READY
            && $this->connector->isEnabled();
    }

    public function getConnectedAt(): ?DateTimeInterface
    {
        return $this->connectedAt;
    }

    public function getToolsSyncedAt(): ?DateTimeInterface
    {
        return $this->toolsSyncedAt;
    }

    public function getSyncAttempts(): SyncAttempts
    {
        return $this->syncAttempts;
    }

    public function getToolsRefreshAt(): ?DateTimeInterface
    {
        return $this->toolsRefreshAt;
    }

    /**
     * @param null|int $ttl How long the server said its listing stays
     *  fresh, in seconds, if it said.
     */
    public function recordSync(?int $ttl = null): self
    {
        $ttl = max(self::REFRESH_MIN, min($ttl ?? self::REFRESH_DEFAULT, self::REFRESH_MAX));

        $this->toolsSyncedAt = new DateTime();
        $this->syncAttempts = new SyncAttempts();
        $this->scheduleRefresh($ttl);
        return $this;
    }

    /**
     * Back off a server that keeps failing: 30 minutes, then an hour, two,
     * four... never more than a day apart.
     */
    public function recordFailedSync(): self
    {
        $this->syncAttempts = $this->syncAttempts->increment();

        $exponent = min($this->syncAttempts->value - 1, 10);
        $this->scheduleRefresh(min(self::RETRY_BASE * 2 ** $exponent, self::REFRESH_MAX));
        return $this;
    }

    /**
     * Push the next refresh back by this many seconds.
     */
    public function scheduleRefresh(int $seconds): self
    {
        $this->toolsRefreshAt = new DateTime('+' . max(0, $seconds) . ' seconds');
        return $this;
    }

    /** @return Traversable<int,ToolEntity> */
    public function getTools(): Traversable
    {
        return $this->tools->getIterator();
    }

    public function findTool(ToolName $name): ?ToolEntity
    {
        foreach ($this->tools as $tool) {
            if ($tool->getRemoteName()->value === $name->value) {
                return $tool;
            }
        }

        return null;
    }

    public function addTool(ToolEntity $tool): self
    {
        if (!$this->tools->contains($tool)) {
            $this->tools->add($tool);
        }

        return $this;
    }

    public function removeTool(ToolEntity $tool): self
    {
        $this->tools->removeElement($tool);
        return $this;
    }

    /**
     * The associated data a secret on this row is encrypted under, so a
     * ciphertext copied onto another user's connection does not decrypt.
     */
    public function encryptionContext(string $field): string
    {
        return sprintf('mcp_connection:%s:%s', $this->id->getValue(), $field);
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
