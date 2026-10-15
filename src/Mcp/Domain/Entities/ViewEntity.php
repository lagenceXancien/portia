<?php

declare(strict_types=1);

namespace Mcp\Domain\Entities;

use Ai\Domain\Entities\ConversationEntity;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mcp\Domain\ValueObjects\CallArguments;
use Mcp\Domain\ValueObjects\CallResult;
use Mcp\Domain\ValueObjects\ModelContext;
use Mcp\Domain\ValueObjects\ToolName;
use Mcp\Domain\ValueObjects\UiResourceUri;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * One connector interface (an MCP App) shown in a chat: the result of one
 * tool call, kept so the interface can be drawn -- and drawn again when the
 * conversation is reopened.
 *
 * Its id is what ties a transcript's tool call to it: the id rides on the
 * fenced result the model reads, because the tool never learns the call's
 * own id.
 *
 * Belongs to the user whose connection ran the call, and only ever shown to
 * them. The interface itself is fetched from the server when drawn; only the
 * call's input and output are stored here.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_view')]
#[ORM\Index(columns: ['conversation_id', 'context_updated_at'])]
class ViewEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: ConnectionEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ConnectionEntity $connection;

    /** The tool as its server names it; matched again when drawn. */
    #[ORM\Embedded(class: ToolName::class, columnPrefix: false)]
    private ToolName $remoteName;

    /** The interface as the tool declared it at the time of the call. */
    #[ORM\Embedded(class: UiResourceUri::class, columnPrefix: false)]
    private UiResourceUri $uiResourceUri;

    #[ORM\Embedded(class: CallArguments::class, columnPrefix: false)]
    private CallArguments $arguments;

    #[ORM\Embedded(class: CallResult::class, columnPrefix: false)]
    private CallResult $result;

    #[ORM\Embedded(class: ModelContext::class, columnPrefix: false)]
    private ModelContext $modelContext;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'context_updated_at', nullable: true)]
    private ?DateTimeInterface $contextUpdatedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(
        ConversationEntity $conversation,
        ToolEntity $tool,
        CallArguments $arguments,
        CallResult $result,
    ) {
        $this->id = new Id();
        $this->conversation = $conversation;
        $this->connection = $tool->getConnection();
        $this->user = $tool->getConnection()->getUser();
        $this->remoteName = $tool->getRemoteName();
        $this->uiResourceUri = $tool->getUiResourceUri();
        $this->arguments = $arguments;
        $this->result = $result;
        $this->modelContext = new ModelContext();
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getConversation(): ConversationEntity
    {
        return $this->conversation;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getConnection(): ConnectionEntity
    {
        return $this->connection;
    }

    public function getRemoteName(): ToolName
    {
        return $this->remoteName;
    }

    public function getUiResourceUri(): UiResourceUri
    {
        return $this->uiResourceUri;
    }

    public function getArguments(): CallArguments
    {
        return $this->arguments;
    }

    public function getResult(): CallResult
    {
        return $this->result;
    }

    public function getModelContext(): ModelContext
    {
        return $this->modelContext;
    }

    /** Each update replaces the last, as the protocol has it. */
    public function setModelContext(ModelContext $context): self
    {
        $this->modelContext = $context;
        $this->contextUpdatedAt = $context->isEmpty() ? null : new DateTimeImmutable();
        return $this;
    }

    public function getContextUpdatedAt(): ?DateTimeInterface
    {
        return $this->contextUpdatedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    /** The tool this view was made by, if the connection still has it. */
    public function findTool(): ?ToolEntity
    {
        foreach ($this->connection->getTools() as $tool) {
            if ($tool->getRemoteName()->value === $this->remoteName->value) {
                return $tool;
            }
        }

        return null;
    }
}
