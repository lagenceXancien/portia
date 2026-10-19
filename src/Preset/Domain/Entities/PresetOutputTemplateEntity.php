<?php

declare(strict_types=1);

namespace Preset\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use File\Domain\Entities\FileEntity;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'preset_output_template')]
#[ORM\Index(columns: ['preset_id'], name: 'IDX_PRESET_OUTPUT_TEMPLATE_PRESET')]
#[ORM\Index(columns: ['file_id'], name: 'IDX_PRESET_OUTPUT_TEMPLATE_FILE')]
#[ORM\Index(columns: ['is_default'], name: 'IDX_PRESET_OUTPUT_TEMPLATE_DEFAULT')]
#[ORM\HasLifecycleCallbacks]
class PresetOutputTemplateEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: PresetEntity::class, inversedBy: 'outputTemplates')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private PresetEntity $preset;

    #[ORM\ManyToOne(targetEntity: FileEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private FileEntity $file;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $title;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $format;

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_default', options: ['default' => false])]
    private bool $isDefault = false;

    /**
     * The fields this template asks for, read from the file itself.
     *
     * Null means never analysed — templates uploaded before the inventory
     * existed. An analysed template that asks for nothing stores an empty
     * inventory, which is a different thing and must stay distinguishable.
     *
     * @var null|array{fields: array<int,string>, collections: array<string,array<int,string>>}
     */
    #[ORM\Column(type: Types::JSON, name: 'inventory', nullable: true)]
    private ?array $inventory = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(
        PresetEntity $preset,
        FileEntity $file,
        string $title,
        string $format,
    ) {
        $this->id = new Id();
        $this->preset = $preset;
        $this->file = $file;
        $this->title = trim($title);
        $this->format = strtolower(trim($format));
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getPreset(): PresetEntity
    {
        return $this->preset;
    }

    public function setPreset(PresetEntity $preset): self
    {
        $this->preset = $preset;

        return $this;
    }

    public function getFile(): FileEntity
    {
        return $this->file;
    }

    public function setFile(FileEntity $file): self
    {
        $this->file = $file;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = trim($title);

        return $this;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    public function setFormat(string $format): self
    {
        $this->format = strtolower(trim($format));

        return $this;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function setDefault(bool $isDefault): self
    {
        $this->isDefault = $isDefault;

        return $this;
    }

    /**
     * @return null|array{fields: array<int,string>, collections: array<string,array<int,string>>}
     */
    public function getInventory(): ?array
    {
        return $this->inventory;
    }

    /**
     * @param null|array{fields: array<int,string>, collections: array<string,array<int,string>>} $inventory
     */
    public function setInventory(?array $inventory): self
    {
        $this->inventory = $inventory;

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

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
