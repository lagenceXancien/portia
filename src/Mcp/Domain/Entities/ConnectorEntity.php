<?php

declare(strict_types=1);

namespace Mcp\Domain\Entities;

use Category\Domain\Entities\CategoryEntity;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mcp\Domain\ValueObjects\AuthMode;
use Mcp\Domain\ValueObjects\ClientId;
use Mcp\Domain\ValueObjects\ConnectorLinks;
use Mcp\Domain\ValueObjects\ConnectorScope;
use Mcp\Domain\ValueObjects\Description;
use Mcp\Domain\ValueObjects\HeaderSpecs;
use Mcp\Domain\ValueObjects\IconUrl;
use Mcp\Domain\ValueObjects\MaxTools;
use Mcp\Domain\ValueObjects\Name;
use Mcp\Domain\ValueObjects\OAuthClientMode;
use Mcp\Domain\ValueObjects\OAuthScopes;
use Mcp\Domain\ValueObjects\ProtocolEra;
use Mcp\Domain\ValueObjects\ProtocolVersion;
use Mcp\Domain\ValueObjects\Publisher;
use Mcp\Domain\ValueObjects\ServerUrl;
use Mcp\Domain\ValueObjects\Slug;
use Mcp\Domain\ValueObjects\Status;
use Mcp\Domain\ValueObjects\Tagline;
use Mcp\Domain\ValueObjects\ToolPreview;
use Mcp\Domain\ValueObjects\Verification;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Domain\ValueObjects\Ciphertext;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * An MCP server definition: where it is and how it authenticates.
 *
 * Holds nothing belonging to an individual user. Each user who connects gets
 * their own {@see ConnectionEntity} with their own credentials, so a server
 * one member adds to a workspace can be used by the others without anyone
 * acting under someone else's account.
 *
 * Catalogue and workspace connectors share this table on purpose, so a server
 * added by URL gets exactly the same pages, permissions and sync as a curated
 * one. The named constructors keep the pairing of scope and workspace
 * consistent.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_connector')]
#[ORM\Index(columns: ['scope', 'status'])]
#[ORM\HasLifecycleCallbacks]
class ConnectorEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: ConnectorScope::class, name: 'scope')]
    private ConnectorScope $scope;

    /** Null for a catalogue connector, which belongs to no workspace. */
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?WorkspaceEntity $workspace = null;

    /** Who added a workspace connector. Kept if they later leave. */
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $createdBy = null;

    #[ORM\Embedded(class: Slug::class, columnPrefix: false)]
    private Slug $slug;

    #[ORM\Embedded(class: Name::class, columnPrefix: false)]
    private Name $name;

    #[ORM\Embedded(class: Tagline::class, columnPrefix: false)]
    private Tagline $tagline;

    #[ORM\Embedded(class: Description::class, columnPrefix: false)]
    private Description $description;

    #[ORM\Embedded(class: IconUrl::class, columnPrefix: false)]
    private IconUrl $iconUrl;

    #[ORM\ManyToOne(targetEntity: CategoryEntity::class)]
    #[ORM\JoinColumn(name: 'category_id', nullable: true, onDelete: 'SET NULL')]
    private ?CategoryEntity $category = null;

    #[ORM\Embedded(class: Publisher::class, columnPrefix: false)]
    private Publisher $publisher;

    #[ORM\Embedded(class: ConnectorLinks::class, columnPrefix: false)]
    private ConnectorLinks $links;

    #[ORM\Embedded(class: ToolPreview::class, columnPrefix: false)]
    private ToolPreview $toolPreview;

    #[ORM\Column(type: Types::SMALLINT, enumType: Verification::class, name: 'verification', options: ['default' => 0])]
    private Verification $verification = Verification::UNVERIFIED;

    #[ORM\Embedded(class: ServerUrl::class, columnPrefix: false)]
    private ServerUrl $serverUrl;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: AuthMode::class, name: 'auth_mode')]
    private AuthMode $authMode;

    #[ORM\Column(
        type: Types::STRING,
        length: 16,
        enumType: OAuthClientMode::class,
        name: 'oauth_client_mode',
        nullable: true
    )]
    private ?OAuthClientMode $oauthClientMode = null;

    /** Set only for a manually registered OAuth client. */
    #[ORM\Embedded(class: ClientId::class, columnPrefix: 'oauth_')]
    private ClientId $oauthClientId;

    /** Encrypted under {@see encryptionContext()}('oauth_client_secret'). */
    #[ORM\Embedded(class: Ciphertext::class, columnPrefix: 'oauth_client_secret_')]
    private Ciphertext $oauthClientSecret;

    #[ORM\Embedded(class: OAuthScopes::class, columnPrefix: false)]
    private OAuthScopes $oauthScopes;

    #[ORM\Embedded(class: HeaderSpecs::class, columnPrefix: false)]
    private HeaderSpecs $headerSpecs;

    /**
     * Header values the administrator supplies for everyone -- a platform
     * API key offered as part of a plan, the way the built-in search tool
     * uses the operator's key. Catalogue connectors only: on a workspace
     * connector it would have every member act under one person's account.
     *
     * Encrypted under {@see encryptionContext()}('shared_credential').
     */
    #[ORM\Embedded(class: Ciphertext::class, columnPrefix: 'shared_credential_')]
    private Ciphertext $sharedCredential;

    /** The administrator's global switch, or a workspace's own. */
    #[ORM\Column(type: Types::SMALLINT, enumType: Status::class, name: 'status')]
    private Status $status = Status::ACTIVE;

    /**
     * Avatawork: the Agents a workspace's connector is open to, set by those
     * who manage it. Null opens it to every Agent that accepts connectors.
     *
     * @var null|list<string>
     */
    #[ORM\Column(type: Types::JSON, nullable: true, name: 'agent_ids')]
    private ?array $agentIds = null;

    #[ORM\Embedded(class: MaxTools::class, columnPrefix: false)]
    private MaxTools $maxTools;

    /**
     * Detected on first contact and cached here rather than per connection:
     * it belongs to the server, so every user's connection shares it.
     */
    #[ORM\Column(type: Types::STRING, length: 16, enumType: ProtocolEra::class, name: 'protocol_era')]
    private ProtocolEra $protocolEra = ProtocolEra::UNKNOWN;

    #[ORM\Embedded(class: ProtocolVersion::class, columnPrefix: false)]
    private ProtocolVersion $protocolVersion;

    /**
     * Whether the tool preview no longer matches the server: set for a new
     * connector and when its address, sign-in or request headers change,
     * so an administrator's save reads it again. Not stored -- it lasts the
     * request that made the change.
     */
    private bool $toolPreviewStale = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    private function __construct(
        ConnectorScope $scope,
        Name $name,
        ServerUrl $serverUrl,
        AuthMode $authMode,
    ) {
        $this->id = new Id();
        $this->scope = $scope;
        $this->slug = new Slug();
        $this->name = $name;
        $this->tagline = new Tagline();
        $this->description = new Description();
        $this->iconUrl = new IconUrl();
        $this->publisher = new Publisher();
        $this->links = new ConnectorLinks();
        $this->toolPreview = new ToolPreview();
        $this->serverUrl = $serverUrl;
        $this->authMode = $authMode;
        $this->oauthClientId = new ClientId();
        $this->oauthClientSecret = new Ciphertext();
        $this->oauthScopes = new OAuthScopes();
        $this->headerSpecs = new HeaderSpecs();
        $this->toolPreviewStale = true;
        $this->sharedCredential = new Ciphertext();
        $this->maxTools = new MaxTools();
        $this->protocolVersion = new ProtocolVersion();
        $this->createdAt = new DateTimeImmutable();
    }

    /**
     * A curated connector, offered to every workspace its plan allows.
     *
     * @throws InvalidValueException
     */
    public static function forCatalogue(
        Slug $slug,
        Name $name,
        ServerUrl $serverUrl,
        AuthMode $authMode,
    ): self {
        if ($slug->value === null) {
            throw new InvalidValueException('A catalogue connector needs a slug.');
        }

        $connector = new self(ConnectorScope::CATALOGUE, $name, $serverUrl, $authMode);
        $connector->slug = $slug;

        return $connector;
    }

    /**
     * A server a workspace added itself, by URL.
     */
    public static function forWorkspace(
        WorkspaceEntity $workspace,
        UserEntity $createdBy,
        Name $name,
        ServerUrl $serverUrl,
        AuthMode $authMode,
    ): self {
        $connector = new self(ConnectorScope::WORKSPACE, $name, $serverUrl, $authMode);
        $connector->workspace = $workspace;
        $connector->createdBy = $createdBy;

        return $connector;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getScope(): ConnectorScope
    {
        return $this->scope;
    }

    public function isCatalogue(): bool
    {
        return $this->scope === ConnectorScope::CATALOGUE;
    }

    public function getWorkspace(): ?WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getCreatedBy(): ?UserEntity
    {
        return $this->createdBy;
    }

    public function getSlug(): Slug
    {
        return $this->slug;
    }

    public function getName(): Name
    {
        return $this->name;
    }

    public function setName(Name $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function getDescription(): Description
    {
        return $this->description;
    }

    public function setDescription(Description $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function getOAuthScopes(): OAuthScopes
    {
        return $this->oauthScopes;
    }

    public function setOAuthScopes(OAuthScopes $oauthScopes): self
    {
        $this->oauthScopes = $oauthScopes;
        return $this;
    }

    public function getTagline(): Tagline
    {
        return $this->tagline;
    }

    public function setTagline(Tagline $tagline): self
    {
        $this->tagline = $tagline;
        return $this;
    }

    public function getCategory(): ?CategoryEntity
    {
        return $this->category;
    }

    public function setCategory(?CategoryEntity $category): self
    {
        $this->category = $category;
        return $this;
    }

    public function getPublisher(): Publisher
    {
        return $this->publisher;
    }

    public function setPublisher(Publisher $publisher): self
    {
        $this->publisher = $publisher;
        return $this;
    }

    public function getLinks(): ConnectorLinks
    {
        return $this->links;
    }

    public function setLinks(ConnectorLinks $links): self
    {
        $this->links = $links;
        return $this;
    }

    public function getToolPreview(): ToolPreview
    {
        return $this->toolPreview;
    }

    public function setToolPreview(ToolPreview $toolPreview): self
    {
        $this->toolPreview = $toolPreview;
        return $this;
    }

    public function isToolPreviewStale(): bool
    {
        return $this->toolPreviewStale;
    }

    /**
     * Records an attempt to read the tool preview from the server.
     *
     * @param ToolPreview|null $preview What it listed; null when it could
     *  not be asked, which keeps the preview there is.
     */
    public function recordToolPreview(?ToolPreview $preview): self
    {
        if ($preview !== null) {
            $this->toolPreview = $preview;
        }

        $this->toolPreviewStale = false;
        return $this;
    }

    /**
     * Whether the server lists its tools to anyone, so the preview can be
     * read without a member signing in. Request headers may still be
     * needed; see ToolPreviewer.
     */
    public function listsToolsWithoutSignIn(): bool
    {
        return $this->authMode === AuthMode::NONE
            || $this->authMode === AuthMode::OAUTH_ON_DEMAND;
    }

    public function getVerification(): Verification
    {
        return $this->verification;
    }

    public function setVerification(Verification $verification): self
    {
        $this->verification = $verification;
        return $this;
    }

    public function isVerified(): bool
    {
        return $this->verification === Verification::VERIFIED;
    }

    public function getIconUrl(): IconUrl
    {
        return $this->iconUrl;
    }

    public function setIconUrl(IconUrl $iconUrl): self
    {
        $this->iconUrl = $iconUrl;
        return $this;
    }

    public function getServerUrl(): ServerUrl
    {
        return $this->serverUrl;
    }

    public function setServerUrl(ServerUrl $serverUrl): self
    {
        if ($serverUrl->value !== $this->serverUrl->value) {
            // A different server may speak a different revision, and
            // offer different tools.
            $this->protocolEra = ProtocolEra::UNKNOWN;
            $this->protocolVersion = new ProtocolVersion();
            $this->toolPreviewStale = true;

            // Avatawork: a workspace's shared value was given for the old
            // server. Sent on to a new one, a member who manages the
            // connector could collect the owner's key.
            if (!$this->isCatalogue()) {
                $this->sharedCredential = new Ciphertext();
            }
        }

        $this->serverUrl = $serverUrl;
        return $this;
    }

    public function getAuthMode(): AuthMode
    {
        return $this->authMode;
    }

    public function setAuthMode(AuthMode $authMode): self
    {
        if ($authMode !== $this->authMode) {
            $this->toolPreviewStale = true;
        }

        $this->authMode = $authMode;
        return $this;
    }

    public function usesOAuth(): bool
    {
        return $this->authMode !== AuthMode::NONE;
    }

    public function getOAuthClientMode(): ?OAuthClientMode
    {
        return $this->oauthClientMode;
    }

    public function getOAuthClientId(): ClientId
    {
        return $this->oauthClientId;
    }

    public function getOAuthClientSecret(): Ciphertext
    {
        return $this->oauthClientSecret;
    }

    /**
     * @param Ciphertext $clientSecret Encrypted under
     *  encryptionContext('oauth_client_secret'); empty if the server issues
     *  public clients.
     * @throws InvalidValueException
     */
    public function useManualOAuthClient(
        ClientId $clientId,
        Ciphertext $clientSecret
    ): self {
        if ($clientId->isEmpty()) {
            throw new InvalidValueException('The OAuth client ID is required.');
        }

        $this->oauthClientMode = OAuthClientMode::MANUAL;
        $this->oauthClientId = $clientId;
        $this->oauthClientSecret = $clientSecret;
        return $this;
    }

    public function useDynamicOAuthClient(): self
    {
        $this->oauthClientMode = OAuthClientMode::DYNAMIC;
        $this->oauthClientId = new ClientId();
        $this->oauthClientSecret = new Ciphertext();
        return $this;
    }

    public function getHeaderSpecs(): HeaderSpecs
    {
        return $this->headerSpecs;
    }

    public function setHeaderSpecs(HeaderSpecs $headerSpecs): self
    {
        // The headers decide whether the server can be asked at all.
        if ($headerSpecs->all() !== $this->headerSpecs->all()) {
            $this->toolPreviewStale = true;
        }

        $this->headerSpecs = $headerSpecs;
        return $this;
    }

    public function getSharedCredential(): Ciphertext
    {
        return $this->sharedCredential;
    }

    /**
     * @param Ciphertext $credential Encrypted under
     *  encryptionContext('shared_credential').
     * @throws InvalidValueException
     */
    public function setSharedCredential(Ciphertext $credential): self
    {
        // Avatawork (k05): a workspace's own connector carries one too, set
        // by those who manage it -- the workspace's API key for every member.
        $this->sharedCredential = $credential;
        $this->toolPreviewStale = true;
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

    public function isEnabled(): bool
    {
        return $this->status === Status::ACTIVE;
    }

    /** @return null|list<string> */
    public function getAgentIds(): ?array
    {
        return $this->agentIds;
    }

    /** @param null|list<string> $agentIds Null: every Agent that accepts connectors. */
    public function setAgentIds(?array $agentIds): self
    {
        $this->agentIds = $agentIds === null ? null : array_values(array_unique(array_map('strval', $agentIds)));
        return $this;
    }

    public function opensToAgent(string $agentId): bool
    {
        return $this->agentIds === null || in_array($agentId, $this->agentIds, true);
    }

    public function getMaxTools(): MaxTools
    {
        return $this->maxTools;
    }

    public function setMaxTools(MaxTools $maxTools): self
    {
        $this->maxTools = $maxTools;
        return $this;
    }

    public function getProtocolEra(): ProtocolEra
    {
        return $this->protocolEra;
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return $this->protocolVersion;
    }

    public function recordProtocol(ProtocolEra $era, ProtocolVersion $version): self
    {
        $this->protocolEra = $era;
        $this->protocolVersion = $version;
        return $this;
    }

    /**
     * The associated data a secret on this row is encrypted under, so a
     * ciphertext copied onto another connector does not decrypt there.
     */
    public function encryptionContext(string $field): string
    {
        return sprintf('mcp_connector:%s:%s', $this->id->getValue(), $field);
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
