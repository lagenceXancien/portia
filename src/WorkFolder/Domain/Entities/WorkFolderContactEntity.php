<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'work_folder_contact')]
#[ORM\Index(columns: ['folder_id', 'is_primary'], name: 'IDX_WORK_FOLDER_CONTACT_FOLDER_PRIMARY')]
#[ORM\Index(columns: ['folder_id'], name: 'IDX_WORK_FOLDER_CONTACT_FOLDER')]
#[ORM\HasLifecycleCallbacks]
class WorkFolderContactEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'name')]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'email', nullable: true)]
    private ?string $email = null;

    #[ORM\Column(type: Types::STRING, length: 80, name: 'phone', nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'role', nullable: true)]
    private ?string $role = null;

    #[ORM\Column(type: Types::TEXT, name: 'notes', nullable: true)]
    private ?string $notes = null;

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_primary', options: ['default' => false])]
    private bool $isPrimary = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class, inversedBy: 'contacts')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    public function __construct(WorkFolderEntity $folder, string $name)
    {
        $this->id = new Id();
        $this->folder = $folder;
        $this->name = trim($name);
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getFolder(): WorkFolderEntity
    {
        return $this->folder;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = trim($name);
        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): self
    {
        $this->email = $email ? trim($email) : null;
        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): self
    {
        $this->phone = $phone ? trim($phone) : null;
        return $this;
    }

    public function getRole(): ?string
    {
        return $this->role;
    }

    public function setRole(?string $role): self
    {
        $this->role = $role ? trim($role) : null;
        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): self
    {
        $this->notes = $notes ? trim($notes) : null;
        return $this;
    }

    public function isPrimary(): bool
    {
        return $this->isPrimary;
    }

    public function setIsPrimary(bool $isPrimary): self
    {
        $this->isPrimary = $isPrimary;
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
