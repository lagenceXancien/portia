<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Ai\Domain\ValueObjects\ArtifactFormat;
use Ai\Domain\ValueObjects\ArtifactKind;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A document the assistant authored into the Canvas panel.
 *
 * The identifier is chosen by the model and is the handle it addresses on
 * later turns, so it must stay stable for the life of the artifact. Every
 * edit bumps the version and archives the previous content, which is what
 * lets the model patch a document instead of reprinting it.
 */
#[ORM\Entity]
class ArtifactEntity extends AbstractLibraryItemEntity
{
    #[ORM\Embedded(class: Content::class, columnPrefix: false)]
    private Content $content;

    #[ORM\Column(type: Types::STRING, name: 'artifact_identifier', length: 128)]
    private string $identifier;

    #[ORM\Column(
        type: Types::STRING,
        name: 'artifact_format',
        length: 24,
        enumType: ArtifactFormat::class
    )]
    private ArtifactFormat $format;

    /**
     * What the document is, which is what decides whether it is shown in the
     * thread or in the panel. See ArtifactKind.
     */
    #[ORM\Column(
        type: Types::STRING,
        name: 'artifact_kind',
        length: 24,
        enumType: ArtifactKind::class
    )]
    private ArtifactKind $kind;

    #[ORM\Column(
        type: Types::STRING,
        name: 'artifact_language',
        length: 64,
        nullable: true
    )]
    private ?string $language = null;

    #[ORM\Column(type: Types::INTEGER, name: 'artifact_version')]
    private int $version = 1;

    /**
     * The conversation the artifact was written in. Nullable so an artifact
     * outlives its thread and stays reachable from the Library.
     */
    #[ORM\ManyToOne(targetEntity: ConversationEntity::class)]
    #[ORM\JoinColumn(name: 'conversation_id', onDelete: 'SET NULL')]
    private ?ConversationEntity $conversation = null;

    /** @var Collection<int,ArtifactVersionEntity> */
    #[ORM\OneToMany(
        targetEntity: ArtifactVersionEntity::class,
        mappedBy: 'artifact',
        cascade: ['persist', 'remove'],
        orphanRemoval: true
    )]
    #[ORM\OrderBy(['version' => 'ASC'])]
    private Collection $versions;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,

        string $identifier,
        Title $title,
        ArtifactFormat $format,
        Content $content,

        ?ArtifactKind $kind = null,
        ?string $language = null,
        ?ConversationEntity $conversation = null,
        ?CreditCount $cost = null,
        ?Visibility $visibility = null,
    ) {
        parent::__construct(
            $workspace,
            $user,
            $model,
            $title,
            null,
            $cost,
            $visibility
        );

        $this->identifier = $identifier;
        $this->format = $format;
        $this->kind = ArtifactKind::forFormat($format, $kind);
        $this->content = $content;
        $this->language = $language;
        $this->conversation = $conversation;
        $this->versions = new ArrayCollection();
        $this->state = State::COMPLETED;

        $this->versions->add(new ArtifactVersionEntity(
            $this,
            $this->version,
            $content
        ));
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function getContent(): Content
    {
        return $this->content;
    }

    /**
     * Replace the content, archiving what was there as a new version.
     */
    public function setContent(Content $content): self
    {
        if ($content->value === $this->content->value) {
            return $this;
        }

        $this->content = $content;
        $this->version++;
        $this->versions->add(new ArtifactVersionEntity(
            $this,
            $this->version,
            $content
        ));

        return $this;
    }

    public function getFormat(): ArtifactFormat
    {
        return $this->format;
    }

    public function setFormat(ArtifactFormat $format): self
    {
        $this->format = $format;
        $this->kind = ArtifactKind::forFormat($format, $this->kind);
        return $this;
    }

    public function getKind(): ArtifactKind
    {
        return $this->kind;
    }

    /**
     * Reclassifying is normalised against the format the same way creating is,
     * so a document can never be relocated into the thread by asking for a
     * kind its format cannot take.
     */
    public function setKind(ArtifactKind $kind): self
    {
        $this->kind = ArtifactKind::forFormat($this->format, $kind);
        return $this;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setLanguage(?string $language): self
    {
        $this->language = $language;
        return $this;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getConversation(): ?ConversationEntity
    {
        return $this->conversation;
    }

    /** @return Traversable<int,ArtifactVersionEntity> */
    public function getVersions(): Traversable
    {
        return $this->versions->getIterator();
    }
}
