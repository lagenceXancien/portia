<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Ai\Domain\Memory\MemoryText;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\MemoryKind;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
class MemoryEntity extends AbstractLibraryItemEntity
{
    #[ORM\Embedded(class: Content::class, columnPrefix: false)]
    private Content $content;

    /**
     * Empreinte du contenu normalise. Recalculee par setContent(), pour qu'aucun
     * chemin d'ecriture — outil, API, ou futur — ne puisse l'oublier.
     */
    #[ORM\Column(type: Types::STRING, length: 64, name: 'memory_hash', nullable: true)]
    private ?string $memoryHash = null;

    /**
     * Empreinte du contenu au moment ou il a ete vectorise. L'ecart avec
     * memoryHash est ce qui signale un souvenir a reindexer ; un souvenir
     * anterieur a cette colonne a les deux a null et sera indexe au premier
     * rappel.
     */
    #[ORM\Column(type: Types::STRING, length: 64, name: 'memory_indexed_hash', nullable: true)]
    private ?string $memoryIndexedHash = null;

    /**
     * Categorie du souvenir (`preference`, `fact`, `project_state`, `reference`).
     * Null sur les souvenirs anterieurs -> lu comme `MemoryKind::FACT`.
     */
    #[ORM\Column(type: Types::STRING, length: 24, name: 'memory_kind', nullable: true)]
    private ?string $memoryKind = null;

    /**
     * Echance metier d'un souvenir temporaire (ex. jalon de projet).
     * Volontairement distincte de `AbstractLibraryItemEntity::$expiresAt`, qui
     * definit le mode prive temporaire (`isTemporary()`).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'memory_valid_until', nullable: true)]
    private ?DateTimeImmutable $memoryValidUntil = null;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Content $content,
        ?CreditCount $cost = null,
        ?Visibility $visibility = null,
        ?MemoryKind $kind = null,
        ?DateTimeImmutable $validUntil = null,
    ) {
        // Le coût et la visibilité sont passés au parent, qui applique ses
        // valeurs par défaut sur un argument nul. Les réaffecter ici écrasait
        // ces défauts par null sur des propriétés non nullables.
        parent::__construct(
            $workspace,
            $user,
            new Model(),
            null,
            null,
            $cost,
            $visibility,
        );

        $this->content = $content;
        $this->memoryHash = $this->hashOf($content);
        $this->memoryKind = ($kind ?? MemoryKind::FACT)->value;
        $this->memoryValidUntil = $validUntil;

        $this->state = State::COMPLETED;
    }

    public function getKind(): MemoryKind
    {
        return MemoryKind::fromInput($this->memoryKind);
    }

    public function setKind(MemoryKind $kind): self
    {
        $this->memoryKind = $kind->value;

        return $this;
    }

    public function getValidUntil(): ?DateTimeImmutable
    {
        return $this->memoryValidUntil;
    }

    public function setValidUntil(?DateTimeImmutable $validUntil): self
    {
        $this->memoryValidUntil = $validUntil;

        return $this;
    }

    public function isExpired(?DateTimeImmutable $now = null): bool
    {
        if ($this->memoryValidUntil === null) {
            return false;
        }

        return $this->memoryValidUntil <= ($now ?? new DateTimeImmutable());
    }

    public function getContent(): Content
    {
        return $this->content;
    }

    public function setContent(Content $content): self
    {
        $this->content = $content;
        $this->memoryHash = $this->hashOf($content);

        return $this;
    }

    public function getMemoryHash(): ?string
    {
        return $this->memoryHash;
    }

    /**
     * Un souvenir dont l'empreinte indexee ne correspond plus au contenu doit
     * etre revectorise. Un souvenir cree avant cette colonne a memoryHash a
     * null et tombe lui aussi dans ce cas.
     */
    public function needsIndexing(): bool
    {
        return $this->memoryHash === null
            || $this->memoryHash !== $this->memoryIndexedHash;
    }

    public function markIndexed(): self
    {
        $this->memoryHash ??= $this->hashOf($this->content);
        $this->memoryIndexedHash = $this->memoryHash;

        return $this;
    }

    public function markUnindexed(): self
    {
        $this->memoryIndexedHash = null;

        return $this;
    }

    private function hashOf(Content $content): string
    {
        return (new MemoryText())->fingerprint((string) $content->value);
    }
}
