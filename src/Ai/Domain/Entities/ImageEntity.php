<?php

namespace Ai\Domain\Entities;

use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use File\Domain\Entities\ImageFileEntity;
use Override;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
class ImageEntity extends AbstractLibraryItemEntity
{
    #[ORM\ManyToOne(targetEntity: ImageFileEntity::class, cascade: ['persist', 'remove'])]
    #[ORM\JoinColumn(onDelete: 'CASCADE', name: 'output_file_id')]
    private ?ImageFileEntity $outputFile = null;

    /** @var Collection<int, ImageFileEntity> Additional outputs; the cover stays in outputFile. */
    #[ORM\ManyToMany(targetEntity: ImageFileEntity::class, cascade: ['persist', 'remove'])]
    #[ORM\JoinTable(name: 'library_image_output_file')]
    #[ORM\JoinColumn(name: 'library_item_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'file_id', referencedColumnName: 'id', onDelete: 'CASCADE', unique: true)]
    private Collection $additionalOutputFiles;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,

        Model $model,
        ?RequestParams $request = null,
        ?CreditCount $cost = null,
        ?Visibility $visibility = null,
    ) {
        $this->additionalOutputFiles = new ArrayCollection();
        parent::__construct(
            $workspace,
            $user,
            $model,
            null,
            $request,
            $cost,
            $visibility
        );
    }

    /** The community feed is a gallery of image generations. */
    #[Override]
    public function isCommunityShareable(): bool
    {
        return true;
    }

    public function setOutputFile(ImageFileEntity $outputFile): void
    {
        $this->outputFile = $outputFile;
    }

    public function getOutputFile(): ?ImageFileEntity
    {
        return $this->outputFile;
    }

    public function addOutputFile(ImageFileEntity $file): void
    {
        if ($this->outputFile === null) {
            $this->setOutputFile($file);
        } elseif ($this->outputFile !== $file && !$this->additionalOutputFiles->contains($file)) {
            $this->additionalOutputFiles->add($file);
        }
    }

    /** @return list<ImageFileEntity> */
    public function getOutputFiles(): array
    {
        $files = $this->additionalOutputFiles->toArray();
        usort($files, static fn (ImageFileEntity $a, ImageFileEntity $b): int =>
            (int) $a->getMeta('output_index') <=> (int) $b->getMeta('output_index'));

        return $this->outputFile ? [$this->outputFile, ...$files] : $files;
    }

    #[Override]
    public function getFiles(): Traversable
    {
        foreach (parent::getFiles() as $file) {
            yield $file;
        }
        foreach ($this->getOutputFiles() as $file) {
            yield $file;
        }
    }
}
