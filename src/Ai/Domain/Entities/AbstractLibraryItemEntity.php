<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Access\Domain\Entities\Traits\TrashableResource;
use Ai\Domain\Exceptions\CommunitySharingNotSupportedException;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Meta;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\PrivateSessionId;
use Ai\Domain\ValueObjects\Progress;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\ValueObjects\CreditCount;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use File\Domain\Entities\AbstractFileEntity;
use Preset\Domain\Entities\PresetEntity;
use Shared\Domain\ValueObjects\Id;
use Traversable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'library_item')]
#[ORM\HasLifecycleCallbacks]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: "discr", type: Types::STRING)]
#[ORM\Index(columns: ['external_id'])]
#[ORM\Index(columns: ['is_pinned'], name: 'IDX_LIBRARY_ITEM_IS_PINNED')]
#[ORM\Index(columns: ['pinned_at'], name: 'IDX_LIBRARY_ITEM_PINNED_AT')]
#[ORM\Index(columns: ['expires_at'], name: 'IDX_LIBRARY_ITEM_EXPIRES_AT')]
// Colonne portee par MemoryEntity, mais l'index se declare sur la racine :
// l'heritage est en table unique. Sans cette ligne, schema-tool le supprimerait.
#[ORM\Index(columns: ['memory_hash'], name: 'IDX_LIBRARY_ITEM_MEMORY_HASH')]
#[ORM\Index(columns: ['memory_kind'], name: 'IDX_LIBRARY_ITEM_MEMORY_KIND')]
#[ORM\Index(columns: ['memory_valid_until'], name: 'IDX_LIBRARY_ITEM_MEMORY_VALID_UNTIL')]
#[ORM\Index(columns: ['visibility', 'discr'])]
#[ORM\Index(columns: ['is_community', 'discr', 'community_shared_at'])]
#[ORM\Index(columns: ['private_session'])]
#[ORM\DiscriminatorMap([
    'document' => DocumentEntity::class,
    'image' => ImageEntity::class,
    'transcription' => TranscriptionEntity::class,
    'speech' => SpeechEntity::class,
    'conversation' => ConversationEntity::class,
    'isolated_voice' => IsolatedVoiceEntity::class,
    'classification' => ClassificationEntity::class,
    'composition' => CompositionEntity::class,
    'video' => VideoEntity::class,
    'memory' => MemoryEntity::class,
    'artifact' => ArtifactEntity::class,
])]
abstract class AbstractLibraryItemEntity
{
    use TrashableResource;

    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Model::class, columnPrefix: false)]
    private Model $model;

    #[ORM\Column(type: Types::SMALLINT, enumType: Visibility::class, name: 'visibility')]
    protected Visibility $visibility;

    /**
     * Whether the item is listed in the community feed.
     *
     * Deliberately separate from $visibility, which answers a different
     * question: visibility is who can *reach* the item, this is whether it is
     * *listed*. They come apart -- a public link is reachable but unlisted --
     * so collapsing them into one enum rung would make "unlisted" unsayable.
     */
    #[ORM\Column(type: Types::BOOLEAN, name: 'is_community', nullable: false, options: ['default' => false])]
    private bool $isCommunity = false;

    /** When the item was published to the feed. Orders it. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'community_shared_at', nullable: true)]
    private ?DateTimeImmutable $communitySharedAt = null;

    /** This is required for all kind of items for the search function to work properly */
    #[ORM\Embedded(class: Title::class, columnPrefix: false)]
    private Title $title;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'used_credit_')]
    protected CreditCount $cost;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_pinned', options: ['default' => false])]
    private bool $isPinned = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'pinned_at', nullable: true)]
    private ?DateTimeInterface $pinnedAt = null;

    /** When set, the item is considered temporary and will be purged after this date. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'expires_at', nullable: true)]
    private ?DateTimeImmutable $expiresAt = null;

    /** The private-mode session the item was created in; set with $expiresAt. */
    #[ORM\Embedded(class: PrivateSessionId::class, columnPrefix: false)]
    private PrivateSessionId $privateSession;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class)]
    #[ORM\JoinColumn(name: 'work_folder_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?WorkFolderEntity $workFolder = null;

    /**
     * The preset this item came from, if any.
     *
     * Lives on the root rather than on DocumentEntity because two kinds of item
     * now originate from a preset: a document from the legacy writer, and a
     * conversation started through the preset wizard. `preset_id` has been a
     * column on `library_item` since Version200, so this is schema-neutral.
     */
    #[ORM\ManyToOne(targetEntity: PresetEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?PresetEntity $preset = null;

    #[ORM\Column(type: Types::SMALLINT, enumType: State::class, name: 'state')]
    protected State $state;

    #[ORM\Embedded(class: Progress::class, columnPrefix: false)]
    protected Progress $progress;

    #[ORM\Embedded(class: ExternalId::class, columnPrefix: false)]
    protected ExternalId $externalId;

    #[ORM\Embedded(class: Meta::class, columnPrefix: false)]
    protected Meta $meta;

    #[ORM\Column(type: Types::JSON, name: 'request_params')]
    private $requestParams; //! Fix this

    /**
     * Media the user submitted with the generation request -- reference images
     * on Imagine, keyframes on Video.
     *
     * Real file entities rather than descriptors in `request_params`, following
     * MessageEntity::$files. That buys URL resolution through
     * ImageFileResource (signed URLs expire, so a frozen one is worthless) and
     * deletion for free: getFiles() below feeds
     * DeleteLibraryItemCommandHandler, which clears the CDN objects, while the
     * cascade clears the rows.
     *
     * @var Collection<int,AbstractFileEntity>
     */
    #[ORM\ManyToMany(targetEntity: AbstractFileEntity::class, cascade: ['persist', 'remove'])]
    #[ORM\JoinTable(name: 'library_item_input_file')]
    #[ORM\JoinColumn(name: 'library_item_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'file_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Collection $inputFiles;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?Title $title = null,
        ?RequestParams $requestParams = null,
        ?CreditCount $cost = null,
        ?Visibility $visibility = null,
    ) {
        $this->id = new Id();
        $this->visibility = $visibility ?? Visibility::PRIVATE;
        $this->cost = $cost ?? new CreditCount(0);
        $this->model = $model;
        $this->title = $title ?? new Title();
        $this->requestParams = $requestParams ?: new RequestParams();
        $this->createdAt = new DateTimeImmutable();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->state = State::DRAFT;
        $this->progress = new Progress();
        $this->meta = new Meta();
        $this->externalId = new ExternalId();
        $this->privateSession = new PrivateSessionId();
        $this->inputFiles = new ArrayCollection();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getVisibility(): Visibility
    {
        return $this->visibility;
    }

    public function setVisibility(Visibility $visibility): void
    {
        $this->visibility = $visibility;

        // An item nobody outside the workspace can reach cannot stay listed
        // in a feed everybody reads.
        if ($visibility !== Visibility::PUBLIC) {
            $this->unshareFromCommunity();
        }
    }

    public function isSharedToCommunity(): bool
    {
        return $this->isCommunity;
    }

    public function getCommunitySharedAt(): ?DateTimeImmutable
    {
        return $this->communitySharedAt;
    }

    /**
     * Whether this kind of item can be published to the community feed.
     *
     * False here rather than true: the feed is a gallery of generated media,
     * and image and video items opt in by overriding this. Anything else has
     * nowhere to appear, so letting it be shared would only make it publicly
     * reachable without ever listing it.
     */
    public function isCommunityShareable(): bool
    {
        return false;
    }

    /**
     * Publishing implies public reachability; the two are set together.
     *
     * @throws CommunitySharingNotSupportedException
     */
    public function shareToCommunity(): void
    {
        if (!$this->isCommunityShareable()) {
            throw new CommunitySharingNotSupportedException(static::class);
        }

        $this->visibility = Visibility::PUBLIC;
        $this->isCommunity = true;
        $this->communitySharedAt ??= new DateTimeImmutable();
    }

    public function unshareFromCommunity(): void
    {
        $this->isCommunity = false;
        $this->communitySharedAt = null;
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

    public function getModel(): Model
    {
        return $this->model;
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

    public function getRequestParams(): RequestParams
    {
        return is_array($this->requestParams)
            ? RequestParams::fromArray($this->requestParams) : $this->requestParams;
    }

    public function setRequestParams(RequestParams $requestParams): void
    {
        $this->requestParams = $requestParams;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    /**
     * Dates of origin for an item that existed elsewhere before it was
     * imported: the history shows it where it belongs in time.
     */
    public function setOriginalDates(DateTimeInterface $createdAt, ?DateTimeInterface $updatedAt = null): void
    {
        $this->createdAt = new DateTimeImmutable($createdAt->format(DATE_RFC3339_EXTENDED));
        $this->updatedAt = $updatedAt === null ? null : new DateTime($updatedAt->format(DATE_RFC3339_EXTENDED));
    }

    public function isPinned(): bool
    {
        return $this->isPinned;
    }

    public function getPinnedAt(): ?DateTimeInterface
    {
        return $this->pinnedAt;
    }

    public function pin(): void
    {
        $this->isPinned = true;
        $this->pinnedAt = new DateTimeImmutable();
    }

    public function unpin(): void
    {
        $this->isPinned = false;
        $this->pinnedAt = null;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function transferTo(UserEntity $user): self
    {
        if (!$this->workspace->hasUser($user)) {
            throw new \DomainException('The new owner must belong to the resource workspace.');
        }

        $this->user = $user;
        return $this;
    }

    public function getWorkFolder(): ?WorkFolderEntity
    {
        return $this->workFolder;
    }

    public function setWorkFolder(?WorkFolderEntity $folder): self
    {
        if ($folder !== null && !$folder->getWorkspace()->getId()->equals($this->workspace->getId())) {
            throw new \DomainException('Library item and work folder must belong to the same workspace.');
        }

        $this->workFolder = $folder;
        if ($folder !== null) {
            $this->addMeta('work_folder_id', (string) $folder->getId());
        } else {
            $this->removeMeta('work_folder_id');
        }

        return $this;
    }

    public function getPreset(): ?PresetEntity
    {
        return $this->preset;
    }

    /** A locked template keeps its recipe (prompt, model, pinned params) back from everyone. */
    public function isRecipeWithheld(): bool
    {
        return $this->preset instanceof PresetEntity && $this->preset->isLocked();
    }

    public function setPreset(?PresetEntity $preset): self
    {
        $this->preset = $preset;
        return $this;
    }

    public function getState(): State
    {
        return $this->state;
    }

    public function setState(State $state): void
    {
        $this->state = $state;
    }

    /**
     * Mark a generation as finished successfully. The item stays unread until
     * the user opens it, which is what drives the status dot in the sidebar.
     */
    public function markCompleted(): self
    {
        $this->state = State::UNREAD;
        return $this;
    }

    /**
     * Clear the unread marker. Any other state is left alone: an item that
     * failed or is still running has not been "read".
     */
    public function markRead(): self
    {
        if ($this->state === State::UNREAD) {
            $this->state = State::COMPLETED;
        }

        return $this;
    }

    /**
     * Restore the unread marker, so the user can flag something to come back
     * to. Only a read item can go back to unread — this must not resurrect a
     * failed generation or interrupt one that is still running.
     */
    public function markUnread(): self
    {
        if ($this->state === State::COMPLETED) {
            $this->state = State::UNREAD;
        }

        return $this;
    }

    public function getProgress(): Progress
    {
        return $this->progress;
    }

    public function setProgress(Progress $progress): void
    {
        $this->progress = $progress;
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

    public function getExternalId(): ExternalId
    {
        return $this->externalId;
    }

    public function setExternalId(ExternalId $externalId): void
    {
        $this->externalId = $externalId;
    }

    public function isTemporary(): bool
    {
        return $this->expiresAt !== null;
    }

    public function getExpiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getPrivateSession(): PrivateSessionId
    {
        return $this->privateSession;
    }

    /**
     * Makes the item temporary: purged after $expiresAt, and reachable only
     * from the private-mode session that created it.
     */
    public function markTemporary(
        DateTimeImmutable $expiresAt,
        PrivateSessionId $session
    ): void {
        $this->expiresAt = $expiresAt;
        $this->privateSession = $session;

        // A temporary item is never shared: it vanishes at expiry, and the
        // link would go with it.
        $this->visibility = Visibility::PRIVATE;
        $this->unshareFromCommunity();
    }

    /**
     * Whether a request in private-mode session $session may reach this item.
     * Permanent items are always reachable; temporary ones only from their own
     * session.
     */
    public function isAccessibleIn(?PrivateSessionId $session): bool
    {
        if (!$this->isTemporary()) {
            return true;
        }

        return $session !== null && $this->privateSession->equals($session);
    }

    public function makePermanent(): void
    {
        $this->expiresAt = null;
        $this->privateSession = new PrivateSessionId();
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }

    public function addInputFile(AbstractFileEntity $file): self
    {
        if (!$this->inputFiles->contains($file)) {
            $this->inputFiles->add($file);
        }

        return $this;
    }

    /**
     * @return Collection<int,AbstractFileEntity>
     */
    public function getInputFiles(): Collection
    {
        return $this->inputFiles;
    }

    /**
     * Every file the item owns, output and input alike. Subclasses that add
     * output files must yield from parent so the inputs stay in the set --
     * this is what the delete handler walks to clear the CDN.
     *
     * @return Traversable<AbstractFileEntity>
     */
    public function getFiles(): Traversable
    {
        yield from $this->inputFiles;
    }
}
