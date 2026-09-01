<?php

declare(strict_types=1);

namespace Chatbot\Domain\Entities;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Chatbot\Domain\ValueObjects\Config;
use Chatbot\Domain\ValueObjects\Name;
use Chatbot\Domain\ValueObjects\SecretKey;
use Chatbot\Domain\ValueObjects\Status;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Interfaces\DatasetOwnerInterface;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Override;
use Shared\Domain\ValueObjects\Id;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'chatbot')]
#[ORM\HasLifecycleCallbacks]
class ChatbotEntity implements DatasetOwnerInterface, VectorSearchContextInterface
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Name::class, columnPrefix: false)]
    private Name $name;

    #[ORM\Embedded(class: SecretKey::class, columnPrefix: false)]
    private SecretKey $secretKey;

    #[ORM\Column(type: Types::SMALLINT, enumType: Status::class, name: 'status')]
    private Status $status;

    #[ORM\Embedded(class: Config::class, columnPrefix: false)]
    private Config $config;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private UserEntity $user;

    /** @var Collection<int,AbstractDataUnitEntity> */
    #[ORM\ManyToMany(targetEntity: AbstractDataUnitEntity::class, cascade: ['persist'])]
    #[ORM\JoinTable(name: 'chatbot_data_unit')]
    #[ORM\JoinColumn(name: 'chatbot_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'data_unit_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Collection $dataset;

    public function __construct(
        Name $name,
        WorkspaceEntity $workspace,
        UserEntity $user
    ) {
        $this->id = new Id();
        $this->name = $name;
        $this->secretKey = new SecretKey();
        $this->status = Status::INACTIVE;
        $this->config = new Config();
        $this->createdAt = new DateTimeImmutable();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->dataset = new ArrayCollection();
    }

    public function getId(): Id
    {
        return $this->id;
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

    public function getSecretKey(): SecretKey
    {
        return $this->secretKey;
    }

    public function generateSecretKey(): void
    {
        $this->secretKey = new SecretKey();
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

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function setConfig(Config $config): self
    {
        $this->config = $config;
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

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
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

    public function addDataUnit(AbstractDataUnitEntity $unit): void
    {
        $this->dataset->add($unit);
    }

    public function removeDataUnit(Id|AbstractDataUnitEntity $unit): ?AbstractDataUnitEntity
    {
        if ($unit instanceof Id) {
            $unit = $this->dataset->filter(
                fn(AbstractDataUnitEntity $dataUnit) => $dataUnit->getId()->equals($unit)
            )->first();
        }

        if ($this->dataset->contains($unit)) {
            $this->dataset->removeElement($unit);
            return $unit;
        }

        return null;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }

    #[Override]
    public function getSearchNamespace(): string
    {
        return 'chatbot_' . $this->getId();
    }

    #[Override]
    public function getDatasetIds(): iterable
    {
        foreach ($this->getDataset() as $unit) {
            yield $unit->getId();
        }
    }
}
