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
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use File\Domain\Entities\FileEntity;
use Preset\Domain\Entities\PresetEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
class DocumentEntity extends AbstractLibraryItemEntity
{
    #[ORM\ManyToOne(targetEntity: \File\Domain\Entities\FileEntity::class)]
    #[ORM\JoinColumn(name: 'document_file_id', nullable: true, onDelete: 'SET NULL')]
    private ?FileEntity $attachment = null;

    /** What an Agent's deliverable that is no text says in place of its content. */
    public const DELIVERABLE = 'Livrable : ';

    /** @var Collection<int,EditorDocumentRevisionEntity> */
    #[ORM\OneToMany(targetEntity: EditorDocumentRevisionEntity::class, mappedBy: 'document')]
    private Collection $revisions;

    public function attachFile(FileEntity $file): void { $this->invalidateMissionShare(); $this->attachment = $file; }
    private function invalidateMissionShare(): void
    {
        if ($this->hasMeta('agent_privacy_decision')) {
            $this->addMeta('agent_privacy_review', ['required' => true, 'reason' => 'reviewed_version_changed', 'subject_digests' => $this->getMeta('agent_privacy_decision')['subject_digests'] ?? []]);
            $this->removeMeta('agent_privacy_decision'); parent::setVisibility(Visibility::PRIVATE);
        }
        if ($this->hasMeta('agent_share_validation')) { $this->removeMeta('agent_share_validation'); parent::setVisibility(Visibility::PRIVATE); }
    }
    public function setTitle(Title $title): self { $this->invalidateMissionShare(); parent::setTitle($title); return $this; }
    public function getAttachment(): ?FileEntity { return $this->attachment; }

    /**
     * The file this document is, or null when it is a text: written in Portia, or handed over by an Agent, whose
     * file keeps the first wording while the person corrects the text.
     */
    public function getSourceFile(): ?FileEntity
    {
        $text = $this->hasMeta('agent_mission_id')
            && preg_match('/\.(md|txt)$/i', (string) $this->attachment?->getObjectKey()->value) === 1
            && !str_starts_with((string) $this->content->value, self::DELIVERABLE);

        return $text ? null : $this->attachment;
    }

    /** @return array<string,FileEntity> by id, the files of the versions before */
    public function getFormerFiles(): array
    {
        $files = [];
        foreach ($this->revisions as $revision) {
            $file = $revision->getAttachment();
            if ($file !== null && $file !== $this->attachment) {
                $files[(string) $file->getId()] = $file;
            }
        }

        return $files;
    }
    public function getFiles(): \Traversable { if ($this->attachment !== null) { yield $this->attachment; } }
    public function missionShareFingerprint(): string
    {
        return hash('sha256', json_encode([(string) $this->getTitle()->value, $this->content->value, $this->editorValue, (string) ($this->attachment?->getId() ?? '')], JSON_THROW_ON_ERROR));
    }
    public function setVisibility(Visibility $visibility): void
    {
        if ($visibility !== Visibility::PRIVATE && $this->hasMeta('agent_mission_id')
            && ($this->hasMeta('agent_privacy_review') || ($this->getMeta('agent_share_validation')['fingerprint'] ?? '') !== $this->missionShareFingerprint())) {
            throw new \DomainException('deliverable_review_required');
        }
        parent::setVisibility($visibility);
    }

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
        $this->revisions = new ArrayCollection();
        $this->setPreset($preset);
        $this->state = State::COMPLETED;
    }

    public function getContent(): Content
    {
        return $this->content;
    }

    public function setContent(Content $content): self
    {
        $this->invalidateMissionShare();
        $this->content = $content;
        return $this;
    }

    public function getEditorValue(): ?array
    {
        return $this->editorValue;
    }

    public function setEditorValue(?array $editorValue, ?int $version = null): self
    {
        $this->invalidateMissionShare();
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
}
