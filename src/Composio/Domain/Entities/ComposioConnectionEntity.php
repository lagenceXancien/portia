<?php

declare(strict_types=1);

namespace Composio\Domain\Entities;

use Composio\Domain\ValueObjects\ComposioConnectionState;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One person's authorization to one Composio toolkit, inside one workspace.
 *
 * The connection belongs to the PERSON, not to the workspace: a shared
 * conversation replayed by a colleague finds no connection of their own and
 * therefore no tool, instead of acting on someone else's mailbox. The
 * workspace is carried alongside so a membership can be withdrawn without
 * hunting through Composio.
 *
 * No token is stored here. Composio holds the credentials; we only hold the
 * identifier of the account it created.
 */
#[ORM\Entity]
#[ORM\Table(name: 'composio_connection')]
#[ORM\UniqueConstraint(
    name: 'UNIQ_COMPOSIO_CONNECTION',
    columns: ['workspace_id', 'user_id', 'toolkit'],
)]
class ComposioConnectionEntity
{
    /** Composio toolkit slugs are lowercase identifiers such as `gmail`. */
    private const TOOLKIT_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'toolkit', type: Types::STRING, length: 64)]
    private string $toolkit;

    #[ORM\Column(name: 'connected_account_id', type: Types::STRING, length: 64, nullable: true)]
    private ?string $connectedAccountId = null;

    #[ORM\Column(name: 'state', type: Types::STRING, enumType: ComposioConnectionState::class, length: 16)]
    private ComposioConnectionState $state;

    /**
     * What the person decided for an action, by its slug: "always" or
     * "never". An action not listed asks before writing and runs when it
     * only reads (k07, like the 5.1 connectors).
     *
     * @var null|array<string,string>
     */
    #[ORM\Column(name: 'permissions', type: Types::JSON, nullable: true)]
    private ?array $permissions = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $toolkit,
    ) {
        if (!$workspace->hasUser($user)) {
            throw new DomainException('A Composio connection belongs to a member of its workspace.');
        }

        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->toolkit = self::normalizeToolkit($toolkit);
        $this->state = ComposioConnectionState::PENDING;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public const ALWAYS = 'always';
    public const ASK = 'ask';
    public const NEVER = 'never';

    /** "always", "ask" or "never" for one action, with its default when unset. */
    public function permission(string $action, bool $readOnly): string
    {
        return $this->permissions[$action] ?? ($readOnly ? self::ALWAYS : self::ASK);
    }

    /**
     * The app's actions in the order the AI is offered them, up to the cap (trou n°17): those the
     * person chose first, then the mail essentials, then the catalogue's own order.
     *
     * @template T of array{slug:string}
     * @param list<T> $actions
     * @param array<string,int> $priority the mail essentials, by slug
     * @return list<T>
     */
    public function offerOrder(array $actions, array $priority): array
    {
        $chosen = array_filter($this->permissions ?? [], static fn (string $value): bool => $value !== self::NEVER);
        $rank = static fn (array $action): array => [
            isset($chosen[$action['slug']]) ? 0 : 1,
            $priority[$action['slug']] ?? PHP_INT_MAX,
        ];
        usort($actions, static fn (array $left, array $right): int => $rank($left) <=> $rank($right));

        return $actions;
    }

    /** @return array<string,string> the decisions taken, by action slug */
    public function getPermissions(): array
    {
        return $this->permissions ?? [];
    }

    /**
     * Null forgets the decision. Any other value is kept, its default included: an action the
     * person chose (« Always » or « Ask ») goes ahead of those they never touched (trou n°17).
     * $readOnly is kept for the callers that still pass it.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function setPermission(string $action, ?string $permission, bool $readOnly): void
    {
        if ($permission !== null && !in_array($permission, [self::ALWAYS, self::ASK, self::NEVER], true)) {
            throw new DomainException('Unknown permission.');
        }

        $permissions = $this->permissions ?? [];
        unset($permissions[$action]);
        if ($permission !== null) {
            $permissions[$action] = $permission;
        }

        $this->permissions = $permissions === [] ? null : $permissions;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getToolkit(): string
    {
        return $this->toolkit;
    }

    public function getConnectedAccountId(): ?string
    {
        return $this->connectedAccountId;
    }

    public function getState(): ComposioConnectionState
    {
        return $this->state;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Usable means an action may actually be executed with it. Everything
     * else — pending, failed, revoked — hides the toolkit from the model
     * rather than letting it call something that will fail.
     */
    public function isUsable(): bool
    {
        return $this->state === ComposioConnectionState::ACTIVE
            && $this->connectedAccountId !== null;
    }

    /**
     * Records the account Composio opened for an authorization still under
     * way. The connection stays pending: an account exists, but nobody has
     * consented yet, and nothing may be executed with it.
     */
    public function reserve(string $connectedAccountId): void
    {
        $connectedAccountId = trim($connectedAccountId);
        if ($connectedAccountId === '') {
            throw new DomainException('A reserved Composio account needs an id.');
        }
        if ($this->state !== ComposioConnectionState::PENDING) {
            throw new DomainException('Only a pending Composio connection can be reserved.');
        }

        $this->connectedAccountId = $connectedAccountId;
        $this->touch();
    }

    /**
     * Returns a connection nobody ever authorized to a clean pending state,
     * so a person whose first attempt failed can simply try again.
     *
     * Refused for an active connection on purpose: there a live credential
     * exists at Composio, and forgetting the account id here would strand it.
     * That case is a disconnect followed by a fresh connection, not a reset.
     */
    public function restart(): void
    {
        if (
            $this->state !== ComposioConnectionState::PENDING
            && $this->state !== ComposioConnectionState::FAILED
        ) {
            throw new DomainException('Only an unauthorized Composio connection can be restarted.');
        }

        $this->connectedAccountId = null;
        $this->state = ComposioConnectionState::PENDING;
        $this->touch();
    }

    /** The person came back from Composio and the account exists. */
    public function activate(string $connectedAccountId): void
    {
        $connectedAccountId = trim($connectedAccountId);
        if ($connectedAccountId === '') {
            throw new DomainException('An active Composio connection needs a connected account id.');
        }
        if ($this->state === ComposioConnectionState::REVOKED) {
            throw new DomainException('A revoked Composio connection cannot be reactivated.');
        }

        $this->connectedAccountId = $connectedAccountId;
        $this->state = ComposioConnectionState::ACTIVE;
        $this->touch();
    }

    /** Authorization was refused, abandoned, or reported broken by Composio. */
    public function fail(): void
    {
        $this->state = ComposioConnectionState::FAILED;
        $this->touch();
    }

    /**
     * Call this only once Composio has confirmed the revocation: a local row
     * saying "revoked" while the credential still lives there would be a lie
     * on the one screen a person checks to be reassured.
     */
    public function revoke(): void
    {
        $this->state = ComposioConnectionState::REVOKED;
        $this->touch();
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }

    private static function normalizeToolkit(string $toolkit): string
    {
        $toolkit = strtolower(trim($toolkit));

        if (preg_match(self::TOOLKIT_PATTERN, $toolkit) !== 1) {
            throw new DomainException('Invalid Composio toolkit slug.');
        }

        return $toolkit;
    }
}
