<?php

declare(strict_types=1);

namespace Chatbot\Domain\Entities;

use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Billing\Domain\ValueObjects\CreditCount;
use Chatbot\Domain\ValueObjects\Content;
use Chatbot\Domain\ValueObjects\MessageRole;
use Chatbot\Domain\ValueObjects\MessageStatus;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[ORM\Entity]
#[ORM\Table(name: 'chatbot_message')]
#[ORM\HasLifecycleCallbacks]
class MessageEntity
{
    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Model::class, columnPrefix: false)]
    private Model $model;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'used_credit_')]
    private CreditCount $cost;

    #[ORM\Column(type: Types::STRING, enumType: MessageRole::class, name: 'role', length: 24)]
    private MessageRole $role;

    #[ORM\Embedded(class: Content::class, columnPrefix: false)]
    private Content $content;

    #[ORM\Embedded(class: Parts::class, columnPrefix: false)]
    private Parts $parts;

    #[ORM\Column(type: Types::STRING, enumType: MessageStatus::class, name: 'status', length: 16)]
    private MessageStatus $status;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class, inversedBy: 'messages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    #[ORM\ManyToOne(targetEntity: ContactEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?ContactEntity $contact = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?UserEntity $user = null;

    #[ORM\ManyToOne(targetEntity: MessageEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?MessageEntity $parent = null;

    public function __construct(
        ConversationEntity $conversation,
        MessageRole $role,
        Content $content,
        MessageStatus $status = MessageStatus::IN_PROGRESS,
        ?Model $model = null,
        ?ContactEntity $contact = null,
        ?UserEntity $user = null,
        ?MessageEntity $parent = null,
    ) {
        $this->id = new Id();
        $this->model = $model ?? new Model();
        $this->cost = new CreditCount();
        $this->role = $role;
        $this->status = $status;
        $this->content = $content;
        $this->setParts($content);
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = null;
        $this->conversation = $conversation;
        $this->contact = $contact;
        $this->user = $user;
        $this->parent = $parent;

        $conversation->addMessage($this);
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getModel(): Model
    {
        return $this->model;
    }

    public function getCost(): CreditCount
    {
        return $this->cost;
    }

    public function getRole(): MessageRole
    {
        return $this->role;
    }

    public function getContent(): Content
    {
        return $this->content;
    }

    public function setContent(Content $content): self
    {
        $this->content = $content;

        if (!isset($this->parts) || $this->parts->toCollection()->isEmpty()) {
            $this->parts = new Parts(
                new PartCollection([new TextPart($content->value ?? '')])
            );
        }
        return $this;
    }

    public function getParts(): PartCollection
    {
        return $this->parts->toCollection();
    }

    public function setParts(Content|PartCollection $parts): self
    {
        if ($parts instanceof Content) {
            $this->content = $parts;
            $parts = new PartCollection([new TextPart($parts->value ?? '')]);
        }

        $this->parts = new Parts($parts);
        $plainText = $parts->toPlainText();
        if ($plainText !== null) {
            $this->content = new Content($plainText);
        }
        return $this;
    }

    public function getText(): ?string
    {
        $fromParts = $this->getParts()->toPlainText();
        if ($fromParts !== null) {
            return $fromParts;
        }

        return $this->content->value;
    }

    public function getStatus(): MessageStatus
    {
        return $this->status;
    }

    public function setStatus(MessageStatus $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function setCost(CreditCount $cost): self
    {
        $this->conversation->deductCost($this->cost);
        $this->conversation->addCost($cost);
        $this->cost = $cost;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getConversation(): ConversationEntity
    {
        return $this->conversation;
    }

    public function getContact(): ?ContactEntity
    {
        return $this->contact;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getParent(): ?MessageEntity
    {
        return $this->parent;
    }
}
