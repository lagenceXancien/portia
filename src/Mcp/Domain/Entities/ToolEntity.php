<?php

declare(strict_types=1);

namespace Mcp\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mcp\Domain\ValueObjects\Annotations;
use Mcp\Domain\ValueObjects\Description;
use Mcp\Domain\ValueObjects\HeaderParams;
use Mcp\Domain\ValueObjects\JsonSchema;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\SortOrder;
use Mcp\Domain\ValueObjects\Title;
use Mcp\Domain\ValueObjects\ToolGroup;
use Mcp\Domain\ValueObjects\ToolKey;
use Mcp\Domain\ValueObjects\ToolName;
use Mcp\Domain\ValueObjects\ToolVisibility;
use Mcp\Domain\ValueObjects\UiResourceUri;
use Mcp\Domain\ValueObjects\Validity;
use Shared\Domain\ValueObjects\Id;

/**
 * One tool a connection's server offers, as last discovered.
 *
 * Cached rather than fetched per message: listing a server's tools is a
 * network round trip, and the list of tools is needed on every chat request.
 *
 * Everything the server said about the tool -- title, description, schema,
 * annotations -- is untrusted text from a third party. It is shown to the
 * model only after sanitising, and never treated as an instruction.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_tool')]
#[ORM\UniqueConstraint(columns: ['connection_id', 'remote_name'])]
#[ORM\Index(columns: ['connection_id', 'sort_order'])]
#[ORM\HasLifecycleCallbacks]
class ToolEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: ConnectionEntity::class, inversedBy: 'tools')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ConnectionEntity $connection;

    #[ORM\Embedded(class: ToolKey::class, columnPrefix: false)]
    private ToolKey $toolKey;

    #[ORM\Embedded(class: ToolName::class, columnPrefix: false)]
    private ToolName $remoteName;

    #[ORM\Embedded(class: Title::class, columnPrefix: false)]
    private Title $title;

    #[ORM\Embedded(class: Description::class, columnPrefix: false)]
    private Description $description;

    #[ORM\Embedded(class: JsonSchema::class, columnPrefix: 'input_')]
    private JsonSchema $inputSchema;

    #[ORM\Embedded(class: JsonSchema::class, columnPrefix: 'output_')]
    private JsonSchema $outputSchema;

    #[ORM\Embedded(class: Annotations::class, columnPrefix: false)]
    private Annotations $annotations;

    #[ORM\Embedded(class: HeaderParams::class, columnPrefix: false)]
    private HeaderParams $headerParams;

    #[ORM\Embedded(class: UiResourceUri::class, columnPrefix: false)]
    private UiResourceUri $uiResourceUri;

    #[ORM\Embedded(class: ToolVisibility::class, columnPrefix: false)]
    private ToolVisibility $visibility;

    /** "group" is a reserved word in SQL, hence the column name. */
    #[ORM\Column(type: Types::STRING, length: 16, enumType: ToolGroup::class, name: 'tool_group')]
    private ToolGroup $group = ToolGroup::OTHER;

    /**
     * This user's choice. New tools start at "ask" whatever their group:
     * a tool reporting itself read-only is still only taking its own word.
     */
    #[ORM\Column(type: Types::STRING, length: 16, enumType: Permission::class, name: 'permission')]
    private Permission $permission = Permission::ASK;

    #[ORM\Embedded(class: Validity::class, columnPrefix: false)]
    private Validity $validity;

    #[ORM\Embedded(class: SortOrder::class, columnPrefix: false)]
    private SortOrder $sortOrder;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(
        ConnectionEntity $connection,
        ToolKey $toolKey,
        ToolName $remoteName,
    ) {
        $this->id = new Id();
        $this->connection = $connection;
        $this->toolKey = $toolKey;
        $this->remoteName = $remoteName;
        $this->title = new Title();
        $this->description = new Description();
        $this->inputSchema = new JsonSchema();
        $this->outputSchema = new JsonSchema();
        $this->annotations = new Annotations();
        $this->headerParams = new HeaderParams();
        $this->uiResourceUri = new UiResourceUri();
        $this->visibility = new ToolVisibility();
        $this->validity = Validity::valid();
        $this->sortOrder = new SortOrder();
        $this->createdAt = new DateTimeImmutable();
    }

    /**
     * Update what the server says about the tool, from a fresh listing.
     * Leaves the user's permission alone.
     */
    public function describe(
        Title $title,
        Description $description,
        JsonSchema $inputSchema,
        JsonSchema $outputSchema,
        Annotations $annotations,
        HeaderParams $headerParams,
        UiResourceUri $uiResourceUri,
        ToolVisibility $visibility,
        ToolGroup $group,
        SortOrder $sortOrder,
    ): self {
        $this->title = $title;
        $this->description = $description;
        $this->inputSchema = $inputSchema;
        $this->outputSchema = $outputSchema;
        $this->annotations = $annotations;
        $this->headerParams = $headerParams;
        $this->uiResourceUri = $uiResourceUri;
        $this->visibility = $visibility;
        $this->group = $group;
        $this->sortOrder = $sortOrder;
        return $this;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getConnection(): ConnectionEntity
    {
        return $this->connection;
    }

    public function getToolKey(): ToolKey
    {
        return $this->toolKey;
    }

    public function getRemoteName(): ToolName
    {
        return $this->remoteName;
    }

    public function getTitle(): Title
    {
        return $this->title;
    }

    /** The title if the server gave one, otherwise its name. */
    public function getLabel(): string
    {
        return $this->title->value ?? $this->remoteName->value;
    }

    public function getDescription(): Description
    {
        return $this->description;
    }

    public function getInputSchema(): JsonSchema
    {
        return $this->inputSchema;
    }

    public function getOutputSchema(): JsonSchema
    {
        return $this->outputSchema;
    }

    public function getAnnotations(): Annotations
    {
        return $this->annotations;
    }

    public function getHeaderParams(): HeaderParams
    {
        return $this->headerParams;
    }

    public function getUiResourceUri(): UiResourceUri
    {
        return $this->uiResourceUri;
    }

    public function getVisibility(): ToolVisibility
    {
        return $this->visibility;
    }

    public function getGroup(): ToolGroup
    {
        return $this->group;
    }

    public function getPermission(): Permission
    {
        return $this->permission;
    }

    public function setPermission(Permission $permission): self
    {
        $this->permission = $permission;
        return $this;
    }

    public function getValidity(): Validity
    {
        return $this->validity;
    }

    public function setValidity(Validity $validity): self
    {
        $this->validity = $validity;
        return $this;
    }

    /**
     * Whether the tool can be offered to the model at all. The user's
     * connection, plan and feature switches are checked by the caller.
     */
    public function isOfferable(): bool
    {
        return $this->validity->isValid
            && $this->visibility->isModelVisible()
            && $this->permission !== Permission::NEVER;
    }

    /**
     * Whether the connection's own interfaces may call the tool. Permission
     * still applies: the caller asks first for "ask" and refuses "never".
     */
    public function isCallableFromInterface(): bool
    {
        return $this->validity->isValid && $this->visibility->isAppVisible();
    }

    public function getSortOrder(): SortOrder
    {
        return $this->sortOrder;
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
