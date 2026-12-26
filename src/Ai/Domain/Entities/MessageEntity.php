<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Comments;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Meta;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Billing\Domain\ValueObjects\CreditCount;
use Assistant\Domain\Entities\AssistantEntity;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Quote;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use Shared\Domain\ValueObjects\Id;
use Traversable;
use User\Domain\Entities\UserEntity;

#[ORM\Entity]
#[ORM\Table(name: 'message')]
class MessageEntity
{
    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Model::class, columnPrefix: false)]
    private Model $model;

    #[ORM\Column(type: Types::STRING, enumType: MessageRole::class, name: 'role', length: 24)]
    private MessageRole $role;

    #[ORM\Embedded(class: Content::class, columnPrefix: false)]
    private Content $content;

    #[ORM\Embedded(class: Parts::class, columnPrefix: false)]
    private Parts $parts;

    #[ORM\Embedded(class: Quote::class, columnPrefix: false)]
    private Quote $quote;

    #[ORM\Embedded(class: Comments::class, columnPrefix: false)]
    private Comments $comments;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'used_credit_')]
    private CreditCount $cost;

    #[ORM\Embedded(class: Meta::class, columnPrefix: false)]
    private Meta $meta;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\ManyToOne(targetEntity: ConversationEntity::class, inversedBy: 'messages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ConversationEntity $conversation;

    #[ORM\ManyToOne(targetEntity: MessageEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?MessageEntity $parent = null;

    #[ORM\ManyToOne(targetEntity: AssistantEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?AssistantEntity $assistant = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?UserEntity $user = null;

    /** @var Collection<int,AbstractFileEntity> */
    #[ORM\ManyToMany(targetEntity: AbstractFileEntity::class, cascade: ['persist', 'remove'])]
    #[ORM\JoinTable(name: 'message_file')]
    #[ORM\JoinColumn(name: 'message_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'file_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Collection $files;

    #[ORM\ManyToOne(targetEntity: FileEntity::class, cascade: ['persist', 'remove'])]
    #[ORM\JoinColumn(onDelete: 'CASCADE', name: 'speech_file_id')]
    private ?FileEntity $speech = null;

    /** @var Collection<int,AbstractLibraryItemEntity> */
    #[ORM\ManyToMany(targetEntity: AbstractLibraryItemEntity::class, cascade: ['persist'])]
    #[ORM\JoinTable(name: 'message_library_item')]
    #[ORM\JoinColumn(name: 'message_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'library_item_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Collection $items;

    /**
     * @param null|AbstractFileEntity|AbstractFileEntity[] $files
     */
    public static function userMessage(
        ConversationEntity $conversation,
        Content|PartCollection $parts,
        UserEntity $user,
        Model $model,
        CreditCount $cost,
        ?MessageEntity $parent = null,
        ?AssistantEntity $assistant = null,
        ?Quote $quote = null,
        ?Comments $comments = null,

        // Backward compatibility for single file (used in migration plugin)
        null|array|AbstractFileEntity $files = []
    ): self {
        $entity = new self();
        $entity->id = new Id();
        $entity->model = $model;
        $entity->role = MessageRole::USER;
        $entity->content = new Content();
        $entity->setParts($parts);
        $entity->quote = $quote ?? new Quote();
        $entity->comments = $comments ?? new Comments();
        $entity->cost = $cost;
        $entity->meta = new Meta();
        $entity->createdAt = new DateTimeImmutable();
        $entity->conversation = $conversation;
        $entity->user = $user;
        $entity->parent = $parent;
        $entity->assistant = $assistant;

        if ($files instanceof AbstractFileEntity) {
            $entity->files->add($files);
        } elseif (is_array($files)) {
            foreach ($files as $file) {
                $entity->files->add($file);
            }
        }

        $conversation->addMessage($entity);

        return $entity;
    }

    public static function assistantMessage(
        ConversationEntity $conversation,
        Content|PartCollection $parts,
        MessageEntity $parent,
        CreditCount $cost,
        Model $model,
        ?AssistantEntity $assistant = null,
    ): self {
        $entity = new self();

        $entity->id = new Id();
        $entity->role = MessageRole::ASSISTANT;
        $entity->content = new Content(null);
        $entity->setParts($parts);
        $entity->quote = new Quote();
        $entity->comments = new Comments();
        $entity->cost = $cost;
        $entity->meta = new Meta();
        $entity->createdAt = new DateTimeImmutable();
        $entity->conversation = $conversation;
        $entity->parent = $parent;
        $entity->assistant = $assistant;
        $entity->model = $model;

        $conversation->addMessage($entity);

        return $entity;
    }

    private function __construct()
    {
        $this->files = new ArrayCollection();
        $this->items = new ArrayCollection();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getModel(): Model
    {
        return $this->model;
    }

    public function getRole(): MessageRole
    {
        return $this->role;
    }

    public function getContent(): Content
    {
        return $this->content;
    }

    public function setContent(Content $content): void
    {
        $this->content = $content;

        if (!isset($this->parts) || $this->parts->toCollection()->isEmpty()) {
            $this->parts = new Parts(
                new PartCollection([new TextPart($content->value ?? '')])
            );
        }
    }

    public function getParts(): PartCollection
    {
        return $this->parts->toCollection();
    }

    public function setParts(Content|PartCollection $parts): void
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
    }

    public function getText(): ?string
    {
        $fromParts = $this->getParts()->toPlainText();
        if ($fromParts !== null) {
            return $fromParts;
        }

        return $this->content->value;
    }

    /**
     * The text the model should read, which differs from getText() only for a
     * preset seed message: there getText() returns the answers the user gave
     * and this returns the filled preset template.
     */
    public function getModelText(): ?string
    {
        $fromParts = $this->getParts()->toModelText();
        if ($fromParts !== null) {
            return $fromParts;
        }

        return $this->content->value;
    }

    public function getQuote(): Quote
    {
        return $this->quote;
    }

    public function getComments(): Comments
    {
        return $this->comments;
    }

    public function getCost(): CreditCount
    {
        return $this->cost;
    }

    public function hasMeta(string $key): bool
    {
        return array_key_exists($key, $this->meta->data ?? []);
    }

    public function getMeta(?string $key = null): mixed
    {
        if ($key === null) {
            return $this->meta;
        }

        return $this->meta->data[$key] ?? null;
    }

    public function setMeta(Meta $meta): void
    {
        $this->meta = $meta;
    }

    public function addMeta(string $key, mixed $value): self
    {
        $data = $this->meta->data ?? [];
        $data[$key] = $value;
        $this->meta = new Meta($data);

        return $this;
    }

    public function removeMeta(string $key): self
    {
        $data = $this->meta->data ?? [];
        unset($data[$key]);
        $this->meta = new Meta($data);

        return $this;
    }

    public function setCost(CreditCount $cost): void
    {
        $this->conversation->deductCost($this->cost);
        $this->conversation->addCost($cost);
        $this->cost = $cost;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    /**
     * Set the creation timestamp.
     *
     * Note: This method is primarily intended for migration scenarios where
     * original timestamps from imported conversations need to be preserved.
     * In normal application flow, the timestamp is set during entity creation
     * via the factory methods (userMessage/assistantMessage).
     *
     * @param DateTimeInterface $createdAt The creation timestamp
     */
    public function setCreatedAt(DateTimeInterface $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getConversation(): ConversationEntity
    {
        return $this->conversation;
    }

    public function getParent(): ?MessageEntity
    {
        return $this->parent;
    }

    /**
     * The person's message this turn answers. A turn that waited for answers goes on from the message that asked, which
     * knows neither the files nor the choices that came with the request.
     */
    public function getPersonMessage(): self
    {
        $message = $this;
        while ($message->role !== MessageRole::USER && $message->parent !== null) {
            $message = $message->parent;
        }

        return $message;
    }

    /**
     * Set the parent message.
     *
     * Note: This method is primarily intended for migration scenarios where
     * parent-child relationships need to be established after entity creation.
     * In normal application flow, the parent is set during entity creation
     * via the factory methods (userMessage/assistantMessage).
     *
     * @param MessageEntity|null $parent The parent message entity
     */
    public function setParent(?MessageEntity $parent): void
    {
        $this->parent = $parent;
    }

    public function getAssistant(): ?AssistantEntity
    {
        return $this->assistant;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    /**
     * Whose conversation this is.
     *
     * getUser() is who *wrote* the message, so it is null on every assistant
     * message. Callers that want an identity for the request — the API's user
     * identifier, whose tool preferences apply — want this instead, because a
     * turn can legitimately be generated from an assistant message: resuming a
     * clarifying-questions call replays from the message that asked.
     */
    public function getOwner(): UserEntity
    {
        return $this->user ?? $this->conversation->getUser();
    }

    public function addFile(AbstractFileEntity $file): void
    {
        $this->files->add($file);
    }

    /**
     * @return ImageFileEntity[]
     */
    public function getImages(): array
    {
        $images = [];
        foreach ($this->files as $file) {
            if ($file instanceof ImageFileEntity) {
                $images[] = $file;
            }
        }

        return $images;
    }

    public function getSpeechFile(): ?FileEntity
    {
        return $this->speech;
    }

    public function setSpeechFile(FileEntity $speech): void
    {
        $this->speech = $speech;
    }

    public function addLibraryItem(
        AbstractLibraryItemEntity $libraryItem
    ): void {
        $this->items->add($libraryItem);
    }

    /**
     * @return AbstractLibraryItemEntity[]
     */
    public function getLibraryItems(): array
    {
        return $this->items->toArray();
    }

    /**
     * @return Traversable<AbstractFileEntity>
     */
    public function getFiles(): Traversable
    {
        yield from $this->files;

        if ($this->speech) {
            yield $this->speech;
        }
    }
}
