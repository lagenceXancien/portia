<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Preset\Domain\Entities\PresetEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
class DocumentEntity extends AbstractLibraryItemEntity
{
    #[ORM\Embedded(class: Content::class, columnPrefix: false)]
    private Content $content;

    #[ORM\Column(type: Types::JSON, name: 'editor_value', nullable: true)]
    private ?array $editorValue = null;

    #[ORM\Column(type: Types::INTEGER, name: 'editor_version', options: ['default' => 0])]
    private int $editorVersion = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'editor_updated_at', nullable: true)]
    private ?DateTimeInterface $editorUpdatedAt = null;

    #[ORM\Column(type: Types::JSON, name: 'editor_review_state', nullable: true)]
    private ?array $editorReviewState = null;

    #[ORM\Column(type: Types::INTEGER, name: 'editor_review_version', options: ['default' => 0])]
    private int $editorReviewVersion = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'editor_review_updated_at', nullable: true)]
    private ?DateTimeInterface $editorReviewUpdatedAt = null;

    #[ORM\ManyToOne(targetEntity: PresetEntity::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?PresetEntity $preset = null;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,

        Title $title,
        ?PresetEntity $preset = null,

        ?RequestParams $requestParams = null,
        ?CreditCount $cost = null,
        ?Visibility $visibility = null,
    ) {
        parent::__construct(
            $workspace,
            $user,
            $model,
            $title,
            $requestParams,
            $cost,
            $visibility
        );

        $this->content = new Content();
        $this->preset = $preset;
        $this->state = State::COMPLETED;
    }

    public function getContent(): Content
    {
        return $this->content;
    }

    public function setContent(Content $content): self
    {
        $this->content = $content;
        return $this;
    }

    public function getEditorValue(): ?array
    {
        return $this->editorValue;
    }

    public function setEditorValue(?array $editorValue, ?int $version = null): self
    {
        $this->editorValue = $editorValue;
        $this->editorVersion = $version === null
            ? $this->editorVersion + 1
            : max($this->editorVersion + 1, $version + 1);
        $this->editorUpdatedAt = new DateTimeImmutable();

        return $this;
    }

    public function getEditorVersion(): int
    {
        return $this->editorVersion;
    }

    public function getEditorUpdatedAt(): ?DateTimeInterface
    {
        return $this->editorUpdatedAt;
    }

    public function getEditorReviewState(): array
    {
        return $this->editorReviewState ?? [
            'comments' => [],
        ];
    }

    public function setEditorReviewState(array $state, ?int $version = null): self
    {
        $this->editorReviewState = $state;
        $this->editorReviewVersion = $version === null
            ? $this->editorReviewVersion + 1
            : max($this->editorReviewVersion + 1, $version + 1);
        $this->editorReviewUpdatedAt = new DateTimeImmutable();

        return $this;
    }

    public function getEditorReviewVersion(): int
    {
        return $this->editorReviewVersion;
    }

    public function getEditorReviewUpdatedAt(): ?DateTimeInterface
    {
        return $this->editorReviewUpdatedAt;
    }

    public function getPreset(): ?PresetEntity
    {
        return $this->preset;
    }
}
