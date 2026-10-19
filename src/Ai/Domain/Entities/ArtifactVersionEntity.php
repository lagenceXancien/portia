<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Ai\Domain\ValueObjects\Content;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

/**
 * A snapshot of an artifact's content, written every time the artifact is
 * edited so the panel can step back through revisions.
 */
#[ORM\Entity]
#[ORM\Table(name: 'artifact_version')]
#[ORM\UniqueConstraint(columns: ['artifact_id', 'version'])]
class ArtifactVersionEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: ArtifactEntity::class, inversedBy: 'versions')]
    #[ORM\JoinColumn(name: 'artifact_id', nullable: false, onDelete: 'CASCADE')]
    private ArtifactEntity $artifact;

    #[ORM\Column(type: Types::INTEGER, name: 'version')]
    private int $version;

    #[ORM\Embedded(class: Content::class, columnPrefix: false)]
    private Content $content;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(
        ArtifactEntity $artifact,
        int $version,
        Content $content,
    ) {
        $this->id = new Id();
        $this->artifact = $artifact;
        $this->version = $version;
        $this->content = $content;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getArtifact(): ArtifactEntity
    {
        return $this->artifact;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getContent(): Content
    {
        return $this->content;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
