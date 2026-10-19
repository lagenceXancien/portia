<?php

declare(strict_types=1);

namespace Dataset\Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use File\Domain\Entities\FileEntity;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
class FileUnitEntity extends AbstractDataUnitEntity
{
    #[ORM\ManyToOne(targetEntity: FileEntity::class, cascade: ['persist', 'remove'])]
    private FileEntity $file;

    public function __construct(
        FileEntity $file,
        ?Id $id = null,
    ) {
        parent::__construct($id);
        $this->file = $file;
    }

    public function getFile(): FileEntity
    {
        return $this->file;
    }
}
