<?php

declare(strict_types=1);

namespace Chatbot\Domain\Entities;

use Billing\Domain\ValueObjects\CreditCount;
use Chatbot\Domain\Exceptions\MessageNotFoundException;
use Chatbot\Domain\ValueObjects\Title;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Shared\Domain\ValueObjects\Id;
use Traversable;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'chatbot_conversation')]
#[ORM\HasLifecycleCallbacks]
class ConversationEntity
{
    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Title::class, columnPrefix: false)]
    private Title $title;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'used_credit_')]
    private CreditCount $cost;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: ChatbotEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ChatbotEntity $chatbot = null;

    #[ORM\ManyToOne(targetEntity: ContactEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ContactEntity $contact;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    /** @var Collection<int,MessageEntity> */
    #[ORM\OneToMany(targetEntity: MessageEntity::class, mappedBy: 'conversation', cascade: ['persist', 'remove'])]
    private Collection $messages;

    public function __construct(
        ContactEntity $contact,
    ) {
        $bot = $contact->getChatbot();

        if (!$bot) {
            throw new DomainException(
                sprintf(
                    'Unable to create conversation with contact<%s>',
                    (string)$contact->getId()
                )
            );
        }

        $this->id = new Id();
        $this->title = new Title();
        $this->cost = new CreditCount();
        $this->createdAt = new DateTimeImmutable();

        // Entities should always have an updatedAt value. Otherwise sorting by 
        // updated_at will fail. 
        $this->updatedAt = new DateTime();
        $this->chatbot = $contact->getChatbot();
        $this->contact = $contact;
        $this->workspace = $contact->getWorkspace();
        $this->messages = new ArrayCollection();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getTitle(): Title
    {
        return $this->title;
    }

    public function setTitle(Title $title): self
    {
        $this->title = $title;
        return $this;
    }

    public function getCost(): CreditCount
    {
        return $this->cost;
    }

    public function setCost(CreditCount $cost): void
    {
        $this->cost = $cost;
    }

    public function addCost(CreditCount $cost): self
    {
        $this->cost = new CreditCount(
            (float) $this->cost->value + (float) $cost->value
        );

        return $this;
    }

    public function deductCost(CreditCount $cost): self
    {
        $value = (float) $this->cost->value - (float) $cost->value;

        if ($value < 0) {
            $value = 0;
        }

        $this->cost = new CreditCount($value);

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

    public function getChatbot(): ?ChatbotEntity
    {
        return $this->chatbot;
    }

    public function getContact(): ContactEntity
    {
        return $this->contact;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function addMessage(MessageEntity $message): self
    {
        $this->messages->add($message);

        $this->cost = new CreditCount(
            (float) $this->cost->value + (float) $message->getCost()->value
        );

        return $this;
    }

    /**
     * @return Traversable<MessageEntity>
     */
    public function getMessages(
        int $start = 0,
        ?int $limit = null
    ): Traversable {
        yield from $this->messages->slice($start, $limit);
    }

    public function findMessage(Id|MessageEntity $id): MessageEntity
    {
        if ($id instanceof MessageEntity) {
            $id = $id->getId();
        }

        /** @var MessageEntity */
        foreach ($this->messages as $message) {
            if ($message->getId()->equals($id)) {
                return $message;
            }
        }

        throw new MessageNotFoundException($id);
    }

    public function getLastMessage(): ?MessageEntity
    {
        return  $this->messages->last() ?: null;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
