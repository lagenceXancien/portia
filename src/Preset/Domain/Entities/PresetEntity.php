<?php

declare(strict_types=1);

namespace Preset\Domain\Entities;

use Access\Domain\Entities\Traits\TrashableResource;
use Ai\Domain\ValueObjects\Model;
use Category\Domain\Entities\CategoryEntity;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Dataset\Domain\Interfaces\DatasetOwnerInterface;
use DomainException;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\ImageFileEntity;
use Preset\Domain\ValueObjects\Color;
use Preset\Domain\ValueObjects\Description;
use Preset\Domain\ValueObjects\Image;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Settings;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Template;
use Preset\Domain\ValueObjects\Title;
use Preset\Domain\ValueObjects\Type;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\Position;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'preset')]
#[ORM\Index(columns: ['scope'], name: 'IDX_9B979B8D2CAF0140')]
#[ORM\Index(columns: ['workspace_id'], name: 'IDX_9B979B8D82D40A1F')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_9B979B8DA76ED395')]
#[ORM\HasLifecycleCallbacks]
class PresetEntity implements DatasetOwnerInterface
{
    use TrashableResource;

    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, enumType: Type::class, name: 'type')]
    private Type $type;

    #[ORM\Column(type: Types::SMALLINT, enumType: Status::class, name: 'status')]
    private Status $status;

    #[ORM\Column(type: Types::STRING, enumType: Scope::class, name: 'scope', options: ['default' => 'system'])]
    private Scope $scope;

    #[ORM\Embedded(class: Title::class, columnPrefix: false)]
    private Title $title;

    #[ORM\Embedded(class: Description::class, columnPrefix: false)]
    private Description $description;

    #[ORM\Embedded(class: Template::class, columnPrefix: false)]
    private Template $template;

    #[ORM\Embedded(class: Image::class, columnPrefix: false)]
    private Image $image;

    #[ORM\Embedded(class: Color::class, columnPrefix: false)]
    private Color $color;

    /**
     * The model the preset's author nominates for it. A suggestion the wizard
     * opens on, not a constraint: the user can pick another, and a workspace
     * whose plan does not grant this one never sees it.
     *
     * Stored in Avatawork's `default_model` column, which already held this
     * recommendation before V5 introduced its own `model` column.
     */
    #[ORM\Embedded(class: Model::class, columnPrefix: 'default_')]
    private Model $model;

    #[ORM\Embedded(class: Position::class, columnPrefix: false)]
    private Position $position;

    /**
     * A locked preset hides its prompt, its model and the params its author
     * pinned from the end user, who may still change everything else. Admins
     * toggle it freely; it is not a one-way door.
     */
    #[ORM\Column(type: Types::BOOLEAN, name: "is_locked", nullable: false)]
    private bool $isLocked = false;

    /** Params, input-image requirements and prompt policy. Empty for Writer presets. */
    #[ORM\Embedded(class: Settings::class, columnPrefix: false)]
    private Settings $settings;

    /**
     * The still shown on the template card.
     *
     * Cascades persist: the file is created alongside the preset it belongs
     * to and is reachable only through it, so callers should not have to
     * remember to persist it separately. Without this the flush blows up
     * *after* the response has been written -- valid JSON with an exception
     * appended, and nothing saved.
     */
    #[ORM\ManyToOne(targetEntity: ImageFileEntity::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'preview_file_id', onDelete: "SET NULL")]
    private ?ImageFileEntity $previewFile = null;

    /** Optional motion preview (gif/webp/mp4) swapped in on hover. */
    #[ORM\ManyToOne(targetEntity: AbstractFileEntity::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'hover_file_id', onDelete: "SET NULL")]
    private ?AbstractFileEntity $hoverFile = null;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: CategoryEntity::class)]
    #[ORM\JoinColumn(onDelete: "SET NULL")]
    private ?CategoryEntity $category = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?WorkspaceEntity $workspace = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?UserEntity $user = null;

    /** @var Collection<int,AbstractDataUnitEntity> */
    #[ORM\ManyToMany(targetEntity: AbstractDataUnitEntity::class, cascade: ['persist'])]
    #[ORM\JoinTable(name: 'preset_data_unit')]
    #[ORM\JoinColumn(name: 'preset_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'data_unit_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Collection $dataset;

    /** @var Collection<int,PresetOutputTemplateEntity> */
    #[ORM\OneToMany(mappedBy: 'preset', targetEntity: PresetOutputTemplateEntity::class, cascade: ['persist'])]
    #[ORM\OrderBy(['createdAt' => 'ASC'])]
    private Collection $outputTemplates;

    public function __construct(
        Type $type,
        Title $title,
        Status $status = Status::ACTIVE
    ) {
        $this->id = new Id();
        $this->type = $type;
        $this->status = $status;
        $this->scope = Scope::SYSTEM;
        $this->title = $title;
        $this->description = new Description();
        $this->template = new Template();
        $this->image = new Image();
        $this->color = new Color();
        $this->model = new Model();
        $this->settings = new Settings();
        $this->position = new Position();
        $this->createdAt = new DateTimeImmutable();
        $this->dataset = new ArrayCollection();
        $this->outputTemplates = new ArrayCollection();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getType(): Type
    {
        return $this->type;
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

    public function getScope(): Scope
    {
        return $this->scope;
    }

    public function setScope(Scope $scope): self
    {
        $this->scope = $scope;
        return $this;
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

    public function getDescription(): Description
    {
        return $this->description;
    }

    public function setDescription(Description $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function getTemplate(): Template
    {
        return $this->template;
    }

    public function setTemplate(Template $template): self
    {
        $this->template = $template;
        return $this;
    }

    public function getImage(): Image
    {
        return $this->image;
    }

    public function setImage(Image $image): self
    {
        $this->image = $image;
        return $this;
    }

    public function getColor(): Color
    {
        return $this->color;
    }

    public function setColor(Color $color): self
    {
        $this->color = $color;
        return $this;
    }

    public function getModel(): Model
    {
        return $this->model;
    }

    public function setModel(Model $model): self
    {
        $this->model = $model;
        return $this;
    }

    public function getPosition(): Position
    {
        return $this->position;
    }

    public function placeBetween(
        ?PresetEntity $after,
        ?PresetEntity $before
    ): self {
        if ($after && $before) {
            $position = ($after->getPosition()->value + $before->getPosition()->value) / 2;
        } elseif ($after) {
            $position = $after->getPosition()->value * 1.001;
        } elseif ($before) {
            $position = $before->getPosition()->value * 0.999;
        } else {
            throw new DomainException('Either after or before preset must be provided');
        }

        $this->position = new Position($position);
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

    public function getCategory(): ?CategoryEntity
    {
        return $this->category;
    }

    public function setCategory(?CategoryEntity $category): self
    {
        $this->category = $category;
        return $this;
    }

    public function getWorkspace(): ?WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function setOwner(
        ?WorkspaceEntity $workspace,
        ?UserEntity $user,
    ): self {
        $this->workspace = $workspace;
        $this->user = $user;
        return $this;
    }

    public function addDataUnit(AbstractDataUnitEntity $unit): void
    {
        if (!$this->dataset->contains($unit)) {
            $this->dataset->add($unit);
        }
    }

    public function removeDataUnit(Id|AbstractDataUnitEntity $unit): ?AbstractDataUnitEntity
    {
        if ($unit instanceof Id) {
            $unit = $this->dataset->filter(
                fn(AbstractDataUnitEntity $dataUnit) => $dataUnit->getId()->equals($unit)
            )->first();
        }

        if ($unit instanceof AbstractDataUnitEntity && $this->dataset->contains($unit)) {
            $this->dataset->removeElement($unit);
            return $unit;
        }

        return null;
    }

    /**
     * @return Traversable<AbstractDataUnitEntity>
     */
    public function getDataset(): Traversable
    {
        return $this->dataset->getIterator();
    }

    public function hasDataset(): bool
    {
        return !$this->dataset->isEmpty();
    }

    /**
     * @return Traversable<PresetOutputTemplateEntity>
     */
    public function getOutputTemplates(): Traversable
    {
        return $this->outputTemplates->getIterator();
    }

    public function addOutputTemplate(PresetOutputTemplateEntity $template): self
    {
        if (!$this->outputTemplates->contains($template)) {
            $this->outputTemplates->add($template);
        }

        $template->setPreset($this);

        if ($template->isDefault()) {
            $this->setDefaultOutputTemplate($template);
        }

        return $this;
    }

    public function removeOutputTemplate(PresetOutputTemplateEntity $template): self
    {
        $this->outputTemplates->removeElement($template);

        return $this;
    }

    public function getDefaultOutputTemplate(): ?PresetOutputTemplateEntity
    {
        foreach ($this->outputTemplates as $template) {
            if ($template->isDefault()) {
                return $template;
            }
        }

        return null;
    }

    public function setDefaultOutputTemplate(PresetOutputTemplateEntity $selected): self
    {
        foreach ($this->outputTemplates as $template) {
            $template->setDefault($template === $selected);
        }

        if (!$this->outputTemplates->contains($selected)) {
            $selected->setDefault(true);
            $this->outputTemplates->add($selected);
        }

        $selected->setPreset($this);

        return $this;
    }

    public function getSettings(): Settings
    {
        return $this->settings;
    }

    public function setSettings(Settings $settings): self
    {
        $this->settings = $settings;
        return $this;
    }

    public function getPreviewFile(): ?ImageFileEntity
    {
        return $this->previewFile;
    }

    public function setPreviewFile(?ImageFileEntity $file): self
    {
        $this->previewFile = $file;
        return $this;
    }

    public function getHoverFile(): ?AbstractFileEntity
    {
        return $this->hoverFile;
    }

    public function setHoverFile(?AbstractFileEntity $file): self
    {
        $this->hoverFile = $file;
        return $this;
    }

    /**
     * Locking withholds the prompt, the model and the pinned params from the
     * end user. It is a presentation rule, not an immutability rule -- the
     * admin who locked a preset can unlock it again.
     */
    public function lock(): void
    {
        $this->isLocked = true;
    }

    public function unlock(): void
    {
        $this->isLocked = false;
    }

    public function setLocked(bool $locked): self
    {
        $this->isLocked = $locked;
        return $this;
    }

    public function isLocked(): bool
    {
        return $this->isLocked;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
