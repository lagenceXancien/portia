<?php

declare(strict_types=1);

namespace Category\Domain\Entities;

use Category\Domain\Exceptions\CategoryTargetRequiredException;
use Category\Domain\Target;
use Category\Domain\ValueObjects\Title;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'category')]
#[ORM\HasLifecycleCallbacks]
class CategoryEntity
{
    /**
     * A unique numeric identifier of the entity. Set this property
     * programmatically.
     */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Title::class, columnPrefix: false)]
    private Title $title;

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_for_promptkit', options: ['default' => true])]
    private bool $isForPromptKit = true;

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_for_assistants', options: ['default' => false])]
    private bool $isForAssistants = false;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /** @param list<string> $targets */
    public function __construct(
        Title $title,
        array $targets = ['promptkit'],
    ) {
        $this->id = new Id();
        $this->title = $title;
        $this->setTargets(
            in_array('promptkit', $targets, true),
            in_array('assistants', $targets, true),
        );
        $this->createdAt = new DateTimeImmutable();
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

    public function isForPromptKit(): bool
    {
        return $this->isForPromptKit;
    }

    public function isForAssistants(): bool
    {
        return $this->isForAssistants;
    }

    public function supports(Target $target): bool
    {
        return match ($target) {
            Target::PROMPTKIT => $this->isForPromptKit,
            Target::ASSISTANTS => $this->isForAssistants,
        };
    }

    /**
     * @throws CategoryTargetRequiredException
     */
    public function setTargets(
        bool $isForPromptKit,
        bool $isForAssistants,
    ): self {
        if (!$isForPromptKit && !$isForAssistants) {
            throw new CategoryTargetRequiredException();
        }

        $this->isForPromptKit = $isForPromptKit;
        $this->isForAssistants = $isForAssistants;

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
